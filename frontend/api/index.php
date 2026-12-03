<?php
declare(strict_types=1);

ini_set('display_errors', '0');
if (PHP_SAPI === 'cli') {
    ini_set('memory_limit', '1024M');
    set_time_limit(0);
}

$configFile = __DIR__ . '/config.php';
$config = is_file($configFile) ? require $configFile : [];
if (!is_array($config)) {
    $config = [];
}

function setting(string $name, string $default = ''): string
{
    global $config;
    $value = $config[$name] ?? getenv($name);
    return is_string($value) ? $value : $default;
}

function response(int $status, $value, array $headers = []): void
{
    http_response_code($status);
    foreach ($headers as $name => $valueHeader) {
        header($name . ': ' . $valueHeader);
    }
    if ($value !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

function fail(int $status, string $message): void
{
    response($status, ['error' => $message]);
}

function db(): PDO
{
    static $connection = null;
    if ($connection instanceof PDO) {
        return $connection;
    }
    $host = setting('DB_HOST');
    $name = setting('DB_NAME');
    $user = setting('DB_USER');
    $password = setting('DB_PASSWORD');
    if (!$host || !$name || !$user) {
        throw new RuntimeException('Configure DB_HOST, DB_NAME, DB_USER, and DB_PASSWORD.');
    }
    $charset = setting('DB_CHARSET', 'utf8mb4');
    $connection = new PDO(
        "mysql:host={$host};dbname={$name};charset={$charset}",
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $connection->exec(
        'CREATE TABLE IF NOT EXISTS cm_app_data (' .
        'data_key VARCHAR(190) NOT NULL PRIMARY KEY,' .
        'json_data LONGTEXT NOT NULL,' .
        'updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP' .
        ') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'
    );
    return $connection;
}

function readValue(string $key, bool $lock = false)
{
    $sql = 'SELECT json_data FROM cm_app_data WHERE data_key = ?' . ($lock ? ' FOR UPDATE' : '');
    $statement = db()->prepare($sql);
    $statement->execute([$key]);
    $raw = $statement->fetchColumn();
    return $raw === false ? null : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
}

function writeValue(string $key, $value): void
{
    $statement = db()->prepare(
        'INSERT INTO cm_app_data (data_key, json_data) VALUES (?, ?) ' .
        'ON DUPLICATE KEY UPDATE json_data = VALUES(json_data)'
    );
    $statement->execute([
        $key,
        json_encode($value, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
    ]);
}

function nowMilliseconds(): int
{
    return (int) floor(microtime(true) * 1000);
}

function b64urlEncode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function b64urlDecode(string $value): string|false
{
    $padding = (4 - strlen($value) % 4) % 4;
    return base64_decode(strtr($value, '-_', '+/') . str_repeat('=', $padding), true);
}

function secureRequest(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function setCookieValue(string $name, string $value, int $maxAge, string $sameSite): void
{
    setcookie($name, $value, [
        'expires' => time() + $maxAge,
        'path' => '/',
        'secure' => secureRequest(),
        'httponly' => true,
        'samesite' => $sameSite,
    ]);
}

function clearCookieValue(string $name, string $sameSite): void
{
    setcookie($name, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => secureRequest(),
        'httponly' => true,
        'samesite' => $sameSite,
    ]);
}

function adminConfigurationReady(): bool
{
    return strlen(setting('ADMIN_USERNAME')) > 0
        && strlen(setting('ADMIN_PASSWORD')) >= 12
        && strlen(setting('SESSION_SECRET')) >= 32;
}

function createAdminToken(): string
{
    $payload = b64urlEncode(json_encode(['issuedAt' => nowMilliseconds()], JSON_THROW_ON_ERROR));
    $signature = b64urlEncode(hash_hmac('sha256', $payload, setting('SESSION_SECRET'), true));
    return $payload . '.' . $signature;
}

function verifySignedToken(string $token, string $secret, string $prefix, bool $customer): ?string
{
    $parts = explode('.', $token);
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
        return null;
    }
    [$payload, $signature] = $parts;
    $signingInput = $customer ? $prefix . $payload : $payload;
    $expected = hash_hmac('sha256', $signingInput, $secret, true);
    $actual = b64urlDecode($signature);
    if ($actual === false || !hash_equals($expected, $actual)) {
        return null;
    }
    $decoded = b64urlDecode($payload);
    if ($decoded === false) {
        return null;
    }
    $claims = json_decode($decoded, true);
    if (!is_array($claims)) {
        return null;
    }
    $now = nowMilliseconds();
    if ($customer) {
        if (!is_string($claims['sub'] ?? null) || $claims['sub'] === ''
            || !is_int($claims['iat'] ?? null) || !is_int($claims['exp'] ?? null)
            || $claims['iat'] > $now + 60000 || $claims['exp'] <= $now
            || $claims['exp'] - $claims['iat'] > 30 * 24 * 60 * 60 * 1000) {
            return null;
        }
        return $claims['sub'];
    }
    if (!is_int($claims['issuedAt'] ?? null)
        || $claims['issuedAt'] > $now + 60000
        || $now - $claims['issuedAt'] >= 8 * 60 * 60 * 1000) {
        return null;
    }
    return 'admin';
}

function cookieToken(string $name): string
{
    $value = $_COOKIE[$name] ?? '';
    return is_string($value) ? $value : '';
}

function isAdmin(): bool
{
    return adminConfigurationReady()
        && verifySignedToken(cookieToken('cm_admin_session'), setting('SESSION_SECRET'), '', false) === 'admin';
}

function customerSecret(): string
{
    return setting('CUSTOMER_SESSION_SECRET') ?: setting('SESSION_SECRET');
}

function customerConfigurationReady(): bool
{
    return strlen(customerSecret()) >= 32;
}

function customerId(): ?string
{
    if (!customerConfigurationReady()) {
        return null;
    }
    return verifySignedToken(
        cookieToken('cm_customer_session'),
        customerSecret(),
        'customer:',
        true
    );
}

function createCustomerToken(string $id): string
{
    $now = nowMilliseconds();
    $payload = b64urlEncode(json_encode([
        'sub' => $id,
        'iat' => $now,
        'exp' => $now + 30 * 24 * 60 * 60 * 1000,
    ], JSON_THROW_ON_ERROR));
    return $payload . '.' . b64urlEncode(hash_hmac('sha256', 'customer:' . $payload, customerSecret(), true));
}

function setAdminCookie(): void
{
    setCookieValue('cm_admin_session', createAdminToken(), 8 * 60 * 60, 'Strict');
}

function setCustomerCookie(string $id): void
{
    setCookieValue('cm_customer_session', createCustomerToken($id), 30 * 24 * 60 * 60, 'Lax');
}

function requireJson(): array
{
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (!preg_match('/^application\/json(?:\s*;|$)/', $contentType)) {
        fail(415, 'Expected an application/json request');
    }
    $raw = file_get_contents('php://input');
    try {
        $body = json_decode($raw === false ? '' : $raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $error) {
        fail(400, 'Invalid JSON request');
    }
    if (!is_array($body)) {
        fail(400, 'Invalid JSON request');
    }
    return $body;
}

function randomId(): string
{
    return bin2hex(random_bytes(16));
}

function validEmail($value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $email = strtolower(trim($value));
    return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
}

function publicCustomer(array $customer): array
{
    return [
        'id' => $customer['id'],
        'name' => $customer['name'],
        'email' => $customer['email'],
    ];
}

function notifyCustomerSignIn(array $customer, string $method): void
{
    $socket = null;
    try {
        $settings = readValue('cm_settings');
        $recipient = setting('CUSTOMER_SIGNIN_NOTIFY_EMAIL');
        if ($recipient === '' && is_array($settings)) {
            $recipient = is_string($settings['email'] ?? null) ? trim($settings['email']) : '';
        }
        $from = setting('CUSTOMER_SIGNIN_FROM_EMAIL');
        $host = setting('SMTP_HOST');
        $username = setting('SMTP_USERNAME');
        $password = setting('SMTP_PASSWORD');
        $port = (int) setting('SMTP_PORT', '465');
        $encryption = strtolower(setting('SMTP_ENCRYPTION', 'ssl'));
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || !filter_var($from, FILTER_VALIDATE_EMAIL)
            || !filter_var($username, FILTER_VALIDATE_EMAIL)
            || $password === ''
            || !preg_match('/^[a-zA-Z0-9.-]{1,253}$/', $host)
            || !in_array($port, [465, 587], true)
            || !in_array($encryption, ['ssl', 'tls'], true)) {
            error_log('Customer sign-in SMTP settings are incomplete or invalid.');
            return;
        }

        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $host,
        ]]);
        $transport = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
        $socket = @stream_socket_client(
            $transport . $host . ':' . $port,
            $errorNumber,
            $errorMessage,
            15,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (!is_resource($socket)) {
            throw new RuntimeException('SMTP connection failed (' . (int) $errorNumber . ').');
        }
        stream_set_timeout($socket, 15);
        smtpExpect($socket, [220]);
        $serverName = preg_replace('/[^a-zA-Z0-9.-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'templatemanager.shop'));
        if ($serverName === '') $serverName = 'templatemanager.shop';
        smtpCommand($socket, 'EHLO ' . $serverName, [250]);
        if ($encryption === 'tls') {
            smtpCommand($socket, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP TLS negotiation failed.');
            }
            smtpCommand($socket, 'EHLO ' . $serverName, [250]);
        }
        smtpCommand($socket, 'AUTH LOGIN', [334]);
        smtpCommand($socket, base64_encode($username), [334]);
        smtpCommand($socket, base64_encode($password), [235]);
        smtpCommand($socket, 'MAIL FROM:<' . $from . '>', [250]);
        smtpCommand($socket, 'RCPT TO:<' . $recipient . '>', [250, 251]);
        smtpCommand($socket, 'DATA', [354]);

        $name = preg_replace('/[\r\n]+/', ' ', trim((string) ($customer['name'] ?? 'Customer')));
        $email = trim((string) ($customer['email'] ?? ''));
        $message = "From: Template Store Alerts <{$from}>\r\n"
            . "To: <{$recipient}>\r\n"
            . "Reply-To: {$from}\r\n"
            . "Subject: Customer signed in to your template store\r\n"
            . 'Date: ' . gmdate(DATE_RFC2822) . "\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: 8bit\r\n\r\n"
            . "A customer signed in to your template store.\r\n\r\n"
            . "Name: {$name}\r\n"
            . "Email: {$email}\r\n"
            . "Method: {$method}\r\n"
            . 'Time (UTC): ' . gmdate('Y-m-d H:i:s') . "\r\n";
        $message = preg_replace('/(^|\r\n)\./', '$1..', $message);
        smtpWrite($socket, $message . ".\r\n");
        smtpExpect($socket, [250]);
        smtpCommand($socket, 'QUIT', [221]);
    } catch (Throwable $error) {
        error_log('Could not send customer sign-in SMTP notification: ' . $error->getMessage());
    } finally {
        if (is_resource($socket)) {
            fclose($socket);
        }
    }
}

function smtpWrite($socket, string $data): void
{
    $offset = 0;
    $length = strlen($data);
    while ($offset < $length) {
        $written = fwrite($socket, substr($data, $offset));
        if ($written === false || $written === 0) {
            throw new RuntimeException('SMTP connection closed while sending data.');
        }
        $offset += $written;
    }
}

function smtpExpect($socket, array $expectedCodes): void
{
    $response = '';
    do {
        $line = fgets($socket, 516);
        if ($line === false) {
            throw new RuntimeException('SMTP server closed the connection.');
        }
        $response .= $line;
        if (strlen($line) < 4 || !ctype_digit(substr($line, 0, 3))) {
            throw new RuntimeException('SMTP server returned an invalid response.');
        }
    } while (($line[3] ?? ' ') === '-');

    $code = (int) substr($response, 0, 3);
    if (!in_array($code, $expectedCodes, true)) {
        throw new RuntimeException('SMTP server rejected a command with response ' . $code . '.');
    }
}

function smtpCommand($socket, string $command, array $expectedCodes): void
{
    smtpWrite($socket, $command . "\r\n");
    smtpExpect($socket, $expectedCodes);
}

function findCustomer(string $id): ?array
{
    $customers = readValue('cm_customers');
    if (!is_array($customers)) {
        return null;
    }
    foreach ($customers as $customer) {
        if (is_array($customer) && ($customer['id'] ?? null) === $id) {
            return $customer;
        }
    }
    return null;
}

function publicTemplateData($data): array
{
    $result = [];
    foreach (['cm_templates', 'cm_categories'] as $key) {
        if (!array_key_exists($key, $data)) {
            continue;
        }
        if ($key !== 'cm_templates' || !is_array($data[$key])) {
            $result[$key] = $data[$key];
            continue;
        }
        $result[$key] = [];
        foreach ($data[$key] as $template) {
            if (!is_array($template) || ($template['status'] ?? null) !== 'Published') {
                continue;
            }
            $id = (string) ($template['id'] ?? '');
            $hasAppFiles = isset($template['appData']) && is_array($template['appData'])
                && count($template['appData']) > 0;
            unset($template['appData'], $template['sales'], $template['views']);
            $template['hasAppData'] = ($template['hasAppData'] ?? false) === true || $hasAppFiles;
            $template['assetKey'] = templateAssetKey($id);
            $template['image'] = publicDataImage($id, $template['image'] ?? null, 'image');
            if (is_array($template['gallery'] ?? null)) {
                foreach ($template['gallery'] as $index => $image) {
                    $template['gallery'][$index] = publicDataImage($id, $image, 'gallery/' . $index);
                }
            }
            $result[$key][] = $template;
        }
    }
    return $result;
}

function adminTemplateData(array $data): array
{
    if (is_array($data['cm_templates'] ?? null)) {
        foreach ($data['cm_templates'] as &$template) {
            if (is_array($template)) {
                $template['assetKey'] = templateAssetKey((string) ($template['id'] ?? ''));
            }
        }
        unset($template);
    }
    unset($data['cm_customers']);
    return $data;
}

function templateAssetKey(string $id): string
{
    return bin2hex($id);
}

function staticRoot(): string
{
    return __DIR__ . '/../public/assets/static/templates';
}

function normalizeAssetPath(string $assetPath): ?string
{
    $assetPath = str_replace('\\', '/', $assetPath);
    $parts = [];
    foreach (explode('/', $assetPath) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..' || str_contains($part, "\0")) {
            return null;
        }
        $parts[] = $part;
    }
    return $parts ? implode('/', $parts) : null;
}

function dataUri(string $value): ?array
{
    if (!preg_match('~^data:([^,]*?),(.*)$~s', $value, $match)) {
        return null;
    }
    $metadata = explode(';', $match[1]);
    $contentType = array_shift($metadata) ?: 'text/plain';
    $encoded = in_array('base64', $metadata, true);
    $contents = $encoded ? base64_decode($match[2], true) : rawurldecode($match[2]);
    if ($contents === false) {
        return null;
    }
    return ['contentType' => $contentType, 'contents' => $contents];
}

function contentTypeFor(string $path): string
{
    $types = [
        'css' => 'text/css; charset=utf-8', 'html' => 'text/html; charset=utf-8',
        'htm' => 'text/html; charset=utf-8', 'js' => 'text/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8', 'svg' => 'image/svg+xml',
        'txt' => 'text/plain; charset=utf-8', 'xml' => 'application/xml; charset=utf-8',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif',
        'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
        'pdf' => 'application/pdf',
    ];
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    return $types[$extension] ?? 'application/octet-stream';
}

function writeStaticAsset(string $templateId, string $relativePath, string $contents): void
{
    $safePath = normalizeAssetPath($relativePath);
    if ($safePath === null) {
        throw new RuntimeException('Invalid template asset path');
    }
    $destination = staticRoot() . DIRECTORY_SEPARATOR . templateAssetKey($templateId)
        . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $safePath);
    $directory = dirname($destination);
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create the template asset directory');
    }
    if (file_put_contents($destination, $contents, LOCK_EX) === false) {
        throw new RuntimeException('Could not save a template asset');
    }
}

function staticAssetUrl(string $templateId, string $path): string
{
    $encodedPath = implode('/', array_map('rawurlencode', explode('/', $path)));
    return '/api/assets/static/templates/' . rawurlencode(templateAssetKey($templateId)) . '/' . $encodedPath;
}

function saveImageIfEmbedded(string $templateId, $value, string $path)
{
    if (!is_string($value) || !str_starts_with($value, 'data:')) {
        return $value;
    }
    $asset = dataUri($value);
    if ($asset === null) {
        throw new RuntimeException('Invalid embedded template image');
    }
    $extensionByType = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
        'image/webp' => 'webp', 'image/svg+xml' => 'svg', 'image/avif' => 'avif',
    ];
    $extension = $extensionByType[strtolower($asset['contentType'])] ?? 'bin';
    $base = $path === 'image' ? 'cover' : $path;
    $filePath = $base . '.' . $extension;
    writeStaticAsset($templateId, $filePath, $asset['contents']);
    return staticAssetUrl($templateId, $filePath);
}

function prepareTemplates($templates): array
{
    if (!is_array($templates)) {
        return [];
    }
    foreach ($templates as &$template) {
        if (!is_array($template) || !isset($template['id'])) {
            continue;
        }
        $id = (string) $template['id'];
        $appData = $template['appData'] ?? null;
        if (is_array($appData)) {
            foreach ($appData as $assetPath => $contents) {
                if (!is_string($contents)) {
                    continue;
                }
                $safePath = normalizeAssetPath((string) $assetPath);
                if ($safePath === null) {
                    throw new RuntimeException('Invalid template app file path');
                }
                $embedded = dataUri($contents);
                writeStaticAsset($id, 'app/' . $safePath, $embedded['contents'] ?? $contents);
            }
            if ($appData) {
                $template['hasAppData'] = true;
                $template['staticAssets'] = true;
            }
            unset($template['appData']);
        }
        $template['assetKey'] = templateAssetKey($id);
        $template['image'] = saveImageIfEmbedded($id, $template['image'] ?? null, 'image');
        if (is_array($template['gallery'] ?? null)) {
            foreach ($template['gallery'] as $index => $image) {
                $template['gallery'][$index] = saveImageIfEmbedded($id, $image, 'gallery/' . $index);
            }
        }
    }
    unset($template);
    return $templates;
}

class TemplateUploadValidationError extends RuntimeException
{
    public int $statusCode;

    public function __construct(int $statusCode, string $message)
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;
    }
}

function removeDirectoryTree(string $directory): void
{
    if (is_link($directory)) {
        if (!unlink($directory)) {
            throw new RuntimeException('Could not remove the previous template assets');
        }
        return;
    }
    if (!is_dir($directory)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $path = $item->getPathname();
        $removed = $item->isLink() || !$item->isDir()
            ? unlink($path)
            : rmdir($path);
        if (!$removed) {
            throw new RuntimeException('Could not remove the previous template assets');
        }
    }
    if (!rmdir($directory)) {
        throw new RuntimeException('Could not remove the previous template assets');
    }
}

function uploadTemplateApp(string $templateId, string $uploadedFile): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new TemplateUploadValidationError(503, 'The PHP ZipArchive extension is required for template uploads');
    }

    $zip = new ZipArchive();
    if ($zip->open($uploadedFile) !== true) {
        throw new TemplateUploadValidationError(400, 'The uploaded file is not a valid ZIP archive');
    }

    $stagingDirectory = null;
    try {
        $maxFiles = 2000;
        $maxUncompressedBytes = 200 * 1024 * 1024;
        if ($zip->numFiles > $maxFiles) {
            throw new TemplateUploadValidationError(413, 'The ZIP contains too many files');
        }

        $assetDirectory = staticRoot() . DIRECTORY_SEPARATOR . templateAssetKey($templateId);
        if (is_link($assetDirectory)) {
            throw new RuntimeException('The template asset directory must not be a symbolic link');
        }
        if (!is_dir($assetDirectory) &&
            !mkdir($assetDirectory, 0755, true) && !is_dir($assetDirectory)) {
            throw new RuntimeException('Could not create the template asset directory');
        }

        $stagingDirectory = $assetDirectory . DIRECTORY_SEPARATOR . '.app-upload-' . bin2hex(random_bytes(8));
        if (!mkdir($stagingDirectory, 0755)) {
            throw new RuntimeException('Could not create a temporary template directory');
        }

        $declaredBytes = 0;
        $actualBytes = 0;
        $fileCount = 0;
        $seenPaths = [];
        $rootIndexPaths = [];
        $indexPaths = [];
        $htmlPaths = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            $entryName = is_array($entry) ? ($entry['name'] ?? null) : null;
            if (!is_string($entryName) || $entryName === '' ||
                str_starts_with(str_replace('\\', '/', $entryName), '/') ||
                preg_match('/^[a-zA-Z]:/', $entryName) ||
                str_contains($entryName, "\0")) {
                throw new TemplateUploadValidationError(400, 'The ZIP contains an invalid file path');
            }

            $attributes = 0;
            $operatingSystem = 0;
            if ($zip->getExternalAttributesIndex($index, $operatingSystem, $attributes) &&
                $operatingSystem === ZipArchive::OPSYS_UNIX &&
                (($attributes >> 16) & 0170000) === 0120000) {
                throw new TemplateUploadValidationError(400, 'The ZIP must not contain symbolic links');
            }

            if (str_ends_with(str_replace('\\', '/', $entryName), '/')) {
                continue;
            }

            $relativePath = normalizeAssetPath($entryName);
            if ($relativePath === null || str_contains($relativePath, ':')) {
                throw new TemplateUploadValidationError(400, 'The ZIP contains an invalid file path');
            }
            $lowerPath = strtolower($relativePath);
            if (isset($seenPaths[$lowerPath])) {
                throw new TemplateUploadValidationError(400, 'The ZIP contains duplicate file paths');
            }
            $seenPaths[$lowerPath] = true;

            $basename = strtolower(basename($relativePath));
            $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
            if (in_array($basename, ['.htaccess', '.user.ini'], true) ||
                in_array($extension, [
                    'php', 'php3', 'php4', 'php5', 'php7', 'php8',
                    'phtml', 'phar', 'cgi', 'fcgi', 'shtml',
                ], true)) {
                throw new TemplateUploadValidationError(400, 'The ZIP contains a server-executable file');
            }

            $declaredFileSize = (int) ($entry['size'] ?? 0);
            $declaredBytes += $declaredFileSize;
            if ($declaredBytes > $maxUncompressedBytes) {
                throw new TemplateUploadValidationError(413, 'The uncompressed ZIP is too large');
            }

            $destination = $stagingDirectory . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
            $directory = dirname($destination);
            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new RuntimeException('Could not create a template asset directory');
            }

            $input = $zip->getStream($entryName);
            if ($input === false) {
                throw new TemplateUploadValidationError(400, 'A ZIP file could not be read');
            }
            $output = fopen($destination, 'wb');
            if ($output === false) {
                fclose($input);
                throw new RuntimeException('Could not save a template asset');
            }

            $fileActualBytes = 0;
            try {
                while (!feof($input)) {
                    $chunk = fread($input, 8192);
                    if ($chunk === false) {
                        throw new RuntimeException('Could not read a template asset');
                    }
                    $chunkLength = strlen($chunk);
                    $fileActualBytes += $chunkLength;
                    $actualBytes += $chunkLength;
                    if ($actualBytes > $maxUncompressedBytes) {
                        throw new TemplateUploadValidationError(413, 'The uncompressed ZIP is too large');
                    }

                    $offset = 0;
                    while ($offset < $chunkLength) {
                        $written = fwrite($output, substr($chunk, $offset));
                        if ($written === false || $written === 0) {
                            throw new RuntimeException('Could not save a template asset');
                        }
                        $offset += $written;
                    }
                }
            } finally {
                fclose($input);
                fclose($output);
            }
            if ($fileActualBytes !== $declaredFileSize) {
                throw new TemplateUploadValidationError(400, 'A ZIP file is incomplete');
            }

            $fileCount++;
            $lowerPath = strtolower($relativePath);
            if ($lowerPath === 'index.html') {
                $rootIndexPaths[] = $relativePath;
            } elseif ($lowerPath === 'index.htm') {
                $rootIndexPaths[] = $relativePath;
            } elseif (in_array(strtolower(basename($relativePath)), ['index.html', 'index.htm'], true)) {
                $indexPaths[] = $relativePath;
            } elseif (preg_match('/\.html?$/i', $relativePath)) {
                $htmlPaths[] = $relativePath;
            }
        }

        if ($fileCount === 0 || (count($rootIndexPaths) === 0 && count($indexPaths) === 0 && count($htmlPaths) === 0)) {
            throw new TemplateUploadValidationError(422, 'The ZIP must contain at least one HTML entry page');
        }
        if (!$zip->close()) {
            throw new RuntimeException('Could not finish reading the ZIP archive');
        }

        $appEntry = $rootIndexPaths[0] ?? $indexPaths[0] ?? $htmlPaths[0];
        $appDirectory = $assetDirectory . DIRECTORY_SEPARATOR . 'app';
        $backupDirectory = $assetDirectory . DIRECTORY_SEPARATOR . '.app-backup-' . bin2hex(random_bytes(8));
        $hadPreviousApp = file_exists($appDirectory) || is_link($appDirectory);
        if ($hadPreviousApp && (is_link($appDirectory) || !is_dir($appDirectory))) {
            throw new RuntimeException('The existing template app path is invalid');
        }
        if ($hadPreviousApp && !rename($appDirectory, $backupDirectory)) {
            throw new RuntimeException('Could not replace the previous template app');
        }
        if (!rename($stagingDirectory, $appDirectory)) {
            if ($hadPreviousApp && !rename($backupDirectory, $appDirectory)) {
                throw new RuntimeException('Could not restore the previous template app');
            }
            throw new RuntimeException('Could not install the uploaded template');
        }
        $stagingDirectory = null;
        if ($hadPreviousApp) {
            removeDirectoryTree($backupDirectory);
        }

        return [
            'assetKey' => templateAssetKey($templateId),
            'appEntry' => $appEntry,
            'fileCount' => $fileCount,
        ];
    } catch (Throwable $error) {
        $zip->close();
        if ($stagingDirectory !== null) {
            removeDirectoryTree($stagingDirectory);
        }
        throw $error;
    }
}

function validateUploadedTemplateImage(array $upload): array
{
    $uploadError = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError !== UPLOAD_ERR_OK) {
        if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new TemplateUploadValidationError(413, 'An image exceeds the server upload limit');
        }
        if ($uploadError === UPLOAD_ERR_PARTIAL) {
            throw new TemplateUploadValidationError(400, 'An image upload was incomplete');
        }
        throw new TemplateUploadValidationError(400, 'Could not receive an image upload');
    }

    $temporaryFile = $upload['tmp_name'] ?? '';
    if (!is_string($temporaryFile) || !is_uploaded_file($temporaryFile)) {
        throw new TemplateUploadValidationError(400, 'An uploaded image is invalid');
    }
    $size = filesize($temporaryFile);
    if ($size === false) {
        throw new TemplateUploadValidationError(400, 'Could not read an uploaded image');
    }
    if ($size > 5 * 1024 * 1024) {
        throw new TemplateUploadValidationError(413, 'Each image must be 5 MB or smaller');
    }
    $imageInfo = getimagesize($temporaryFile);
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];
    $contentType = is_array($imageInfo) ? ($imageInfo['mime'] ?? '') : '';
    if (!isset($extensions[$contentType])) {
        throw new TemplateUploadValidationError(400, 'Images must be JPG, PNG, GIF, or WebP files');
    }

    return [
        'temporaryFile' => $temporaryFile,
        'extension' => $extensions[$contentType],
        'size' => $size,
    ];
}

function saveUploadedTemplateImage(string $templateId, string $assetPath, array $image): string
{
    $contents = file_get_contents($image['temporaryFile']);
    if ($contents === false) {
        throw new RuntimeException('Could not read the uploaded image');
    }
    $relativePath = $assetPath . '.' . $image['extension'];
    writeStaticAsset($templateId, $relativePath, $contents);
    return staticAssetUrl($templateId, $relativePath);
}

function publicDataImage(string $templateId, $image, string $assetPath)
{
    if (is_string($image) && str_starts_with($image, 'data:')) {
        return '/api/assets/' . rawurlencode($templateId) . '/'
            . implode('/', array_map('rawurlencode', explode('/', $assetPath)));
    }
    return $image;
}

function jsonRequest(): bool
{
    return (bool) preg_match(
        '/^application\/json(?:\s*;|$)/i',
        (string) ($_SERVER['CONTENT_TYPE'] ?? '')
    );
}

function requestMethod(): string
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
}

function stripeRequest(string $endpoint, ?array $parameters = null): array
{
    $secret = setting('STRIPE_SECRET_KEY');
    if ($secret === '') {
        fail(503, 'Stripe checkout is not configured');
    }
    if (!function_exists('curl_init')) {
        fail(503, 'The PHP cURL extension is required for Stripe checkout');
    }
    $handle = curl_init('https://api.stripe.com/v1/' . $endpoint);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $secret],
    ]);
    if ($parameters !== null) {
        curl_setopt($handle, CURLOPT_POST, true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($parameters));
    }
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    if ($body === false) {
        $error = curl_error($handle);
        curl_close($handle);
        error_log('Stripe API request failed: ' . $error);
        fail(502, 'Could not contact Stripe. Please try again.');
    }
    curl_close($handle);
    $result = json_decode($body, true);
    if ($status < 200 || $status >= 300 || !is_array($result)) {
        error_log('Stripe API request failed with HTTP ' . $status);
        fail(502, 'Could not complete the Stripe request. Please try again.');
    }
    return $result;
}

function checkoutBaseUrl(): string
{
    $configured = setting('PUBLIC_APP_URL');
    if ($configured !== '') {
        $url = filter_var($configured, FILTER_VALIDATE_URL);
        if (!$url) {
            fail(503, 'PUBLIC_APP_URL must be a valid site URL');
        }
        $parts = parse_url($configured);
        if (($parts['scheme'] ?? '') !== 'https'
            && !in_array($parts['host'] ?? '', ['localhost', '127.0.0.1'], true)) {
            fail(503, 'PUBLIC_APP_URL must use HTTPS');
        }
        return $parts['scheme'] . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $scheme = secureRequest() ? 'https' : 'http';
    if ($host !== '' && (secureRequest() || in_array($_SERVER['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1'], true))) {
        return $scheme . '://' . $host;
    }
    fail(503, 'Set PUBLIC_APP_URL to enable secure checkout redirects');
}

function validateTemplateIds($body): array
{
    $ids = $body['templateIds'] ?? null;
    if (!is_array($ids) || count($ids) < 1 || count($ids) > 50) {
        fail(400, 'Select between 1 and 50 templates to check out');
    }
    $unique = [];
    foreach ($ids as $id) {
        if (!is_string($id) || trim($id) === '' || strlen(trim($id)) > 128) {
            fail(400, 'Invalid template in cart');
        }
        $unique[trim($id)] = true;
    }
    return array_keys($unique);
}

function makeOrderItems(array $ids, $templates): array
{
    if (!is_array($templates)) {
        fail(503, 'Templates are temporarily unavailable');
    }
    $items = [];
    foreach ($ids as $id) {
        $template = null;
        foreach ($templates as $candidate) {
            if (is_array($candidate) && (string) ($candidate['id'] ?? '') === $id
                && ($candidate['status'] ?? null) === 'Published') {
                $template = $candidate;
                break;
            }
        }
        if ($template === null) {
            fail(409, 'A template in your cart is no longer available');
        }
        $price = filter_var($template['price'] ?? null, FILTER_VALIDATE_FLOAT);
        $amount = $price === false ? -1 : (int) round((float) $price * 100);
        if ($price < 0 || $amount < 0 || !is_finite((float) $price)) {
            fail(409, 'A template in your cart has an invalid price');
        }
        $items[] = [
            'templateId' => $id,
            'title' => substr((string) ($template['title'] ?? 'Untitled template'), 0, 200),
            'unitAmount' => $amount,
            'currency' => 'usd',
        ];
    }
    return $items;
}

function successfulCheckout(array $session): bool
{
    return ($session['status'] ?? null) === 'complete'
        && in_array($session['payment_status'] ?? null, ['paid', 'no_payment_required'], true);
}

function completeOrder(array $order, array $session): array
{
    if (($session['metadata']['orderId'] ?? null) !== ($order['id'] ?? null)
        || ($session['metadata']['customerId'] ?? null) !== ($order['customerId'] ?? null)
        || !successfulCheckout($session)) {
        fail(409, 'Checkout payment has not been confirmed');
    }
    $order['status'] = 'Completed';
    $order['stripeSessionId'] = (string) ($session['id'] ?? '');
    $paymentIntent = $session['payment_intent'] ?? null;
    $order['paymentIntentId'] = is_string($paymentIntent)
        ? $paymentIntent
        : (is_array($paymentIntent) ? (string) ($paymentIntent['id'] ?? '') : '');
    $order['amount'] = is_int($session['amount_total'] ?? null)
        ? $session['amount_total'] : $order['amount'];
    $order['currency'] = is_string($session['currency'] ?? null)
        ? $session['currency'] : $order['currency'];
    $order['email'] = (string) ($session['customer_details']['email'] ?? $order['email']);
    $order['completedAt'] = gmdate('c');
    return $order;
}

function fulfillCheckout(array $session): array
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $orders = readValue('cm_orders', true);
        $orderIndex = null;
        foreach (is_array($orders) ? $orders : [] as $index => $candidate) {
            if (($candidate['id'] ?? null) === ($session['metadata']['orderId'] ?? null)) {
                $orderIndex = $index;
                break;
            }
        }
        if ($orderIndex === null) {
            fail(503, 'Checkout order was not found');
        }
        $order = $orders[$orderIndex];
        if (($order['status'] ?? null) === 'Completed') {
            $pdo->commit();
            return $order;
        }
        $completed = completeOrder($order, $session);
        $sales = readValue('cm_sales', true);
        $sales = is_array($sales) ? $sales : [];
        $newSales = [];
        foreach ($order['items'] as $item) {
            $saleId = 'stripe_' . $order['id'] . '_' . $item['templateId'];
            $exists = false;
            foreach ($sales as $sale) {
                if (($sale['id'] ?? null) === $saleId) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $newSales[] = [
                    'id' => $saleId, 'orderId' => $order['id'],
                    'templateId' => $item['templateId'], 'title' => $item['title'],
                    'buyer' => $order['customerName'] ?: 'Customer', 'email' => $order['email'],
                    'amount' => $item['unitAmount'] / 100, 'status' => 'Completed',
                    'date' => $completed['completedAt'],
                ];
            }
        }
        $allSales = array_merge($newSales, $sales);
        $counts = [];
        foreach ($allSales as $sale) {
            $id = (string) ($sale['templateId'] ?? '');
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }
        $templates = readValue('cm_templates', true);
        if (!is_array($templates)) {
            fail(503, 'Templates are temporarily unavailable');
        }
        foreach ($templates as &$template) {
            $count = $counts[(string) ($template['id'] ?? '')] ?? 0;
            if ($count > 0) {
                $template['sales'] = max((int) ($template['sales'] ?? 0), $count);
            }
        }
        unset($template);
        $orders[$orderIndex] = $completed;
        writeValue('cm_sales', $allSales);
        writeValue('cm_templates', $templates);
        writeValue('cm_orders', $orders);
        $pdo->commit();
        return $completed;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function verifyStripeWebhook(string $rawBody, string $header, string $secret): bool
{
    $timestamp = null;
    $signatures = [];
    foreach (explode(',', $header) as $part) {
        $pair = explode('=', trim($part), 2);
        if (count($pair) !== 2) {
            continue;
        }
        if ($pair[0] === 't') {
            $timestamp = $pair[1];
        } elseif ($pair[0] === 'v1') {
            $signatures[] = $pair[1];
        }
    }
    if (!is_string($timestamp) || !ctype_digit($timestamp) || !$signatures
        || abs(time() - (int) $timestamp) > 300) {
        return false;
    }
    $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    foreach ($signatures as $signature) {
        if (preg_match('/^[a-f0-9]{64}$/i', $signature) && hash_equals($expected, $signature)) {
            return true;
        }
    }
    return false;
}

function serveAsset(string $path, string $contentType): void
{
    if (!preg_match(
        '/^[a-zA-Z0-9!#$&^_.+-]+\/[a-zA-Z0-9!#$&^_.+-]+(?:;\s*charset=[a-zA-Z0-9._-]+)?$/',
        $contentType
    )) {
        $contentType = 'application/octet-stream';
    }
    header('Content-Type: ' . $contentType);
    header('Cache-Control: public, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    echo $path;
    exit;
}

function serveStaticTemplateAsset(string $assetKey, string $assetPath): void
{
    $safePath = normalizeAssetPath($assetPath);
    if (!preg_match('/^[a-f0-9]+$/i', $assetKey) || $safePath === null) {
        fail(404, 'Template asset not found');
    }

    $root = realpath(staticRoot());
    $file = realpath(staticRoot() . DIRECTORY_SEPARATOR . $assetKey . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $safePath));
    if ($root === false || $file === false ||
        !str_starts_with($file, $root . DIRECTORY_SEPARATOR) ||
        !is_file($file) || !is_readable($file)) {
        fail(404, 'Template asset not found');
    }

    $contents = file_get_contents($file);
    if ($contents === false) {
        fail(404, 'Template asset not found');
    }
    serveAsset($contents, contentTypeFor($file));
}

function serveTemplateAsset(string $templateId, string $assetPath): void
{
    $assetPath = normalizeAssetPath($assetPath);
    if ($assetPath === null || str_contains($assetPath, '..')) {
        fail(400, 'Invalid asset path');
    }
    $templates = readValue('cm_templates');
    $template = null;
    foreach (is_array($templates) ? $templates : [] as $candidate) {
        if (is_array($candidate) && (string) ($candidate['id'] ?? '') === $templateId) {
            $template = $candidate;
            break;
        }
    }
    if ($template === null) {
        fail(404, 'Template asset not found');
    }
    $appData = $template['appData'] ?? null;
    $requested = $assetPath;
    if (str_starts_with($requested, 'gallery/')) {
        $index = substr($requested, strlen('gallery/'));
        $image = $template['gallery'][(int) $index] ?? null;
        $asset = is_string($image) ? dataUri($image) : null;
        if ($asset !== null && (string) (int) $index === $index) {
            serveAsset($asset['contents'], $asset['contentType']);
        }
        fail(404, 'Template asset not found');
    }
    if ($requested === 'image') {
        $asset = is_string($template['image'] ?? null) ? dataUri($template['image']) : null;
        if ($asset !== null) {
            serveAsset($asset['contents'], $asset['contentType']);
        }
        fail(404, 'Template asset not found');
    }
    if (!is_array($appData)) {
        fail(404, 'Template asset not found');
    }
    $value = $appData[$requested] ?? null;
    if (!is_string($value)) {
        $matches = [];
        foreach ($appData as $filePath => $contents) {
            if (basename(str_replace('\\', '/', (string) $filePath)) === basename($requested)) {
                $matches[] = $contents;
            }
        }
        $value = count($matches) === 1 ? $matches[0] : null;
    }
    if (!is_string($value)) {
        fail(404, 'Template asset not found');
    }
    $embedded = dataUri($value);
    serveAsset(
        $embedded['contents'] ?? $value,
        $embedded['contentType'] ?? contentTypeFor($requested)
    );
}

function sendGoogleProfile(string $credential): array
{
    $clientId = setting('GOOGLE_CLIENT_ID');
    if ($clientId === '') {
        fail(503, 'Google sign-in is not configured yet');
    }
    if (strlen($credential) > 10000) {
        fail(401, 'Invalid Google sign-in credential');
    }
    if (!function_exists('curl_init')) {
        fail(503, 'The PHP cURL extension is required for Google sign-in');
    }
    $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($credential);
    $handle = curl_init($url);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);
    if ($body === false) {
        fail(502, 'Could not verify Google sign-in. Please try again.');
    }
    $claims = json_decode($body, true);
    if ($status !== 200 || !is_array($claims)
        || !in_array($claims['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)
        || ($claims['aud'] ?? null) !== $clientId || empty($claims['sub'])
        || !($claims['email_verified'] === 'true' || $claims['email_verified'] === true)
        || !is_numeric($claims['exp'] ?? null) || (int) $claims['exp'] * 1000 <= nowMilliseconds()) {
        fail(401, 'Google sign-in could not be verified');
    }
    $email = validEmail($claims['email'] ?? null);
    if ($email === null) {
        fail(401, 'Google sign-in could not be verified');
    }
    return [
        'googleSub' => (string) $claims['sub'],
        'email' => $email,
        'name' => substr(trim((string) ($claims['name'] ?? '')) ?: $email, 0, 120),
    ];
}

function runImport(string $filePath): void
{
    if (!is_file($filePath) || !is_readable($filePath)) {
        throw new RuntimeException('The JSON import file is missing or unreadable.');
    }
    $raw = file_get_contents($filePath);
    if ($raw === false) {
        throw new RuntimeException('Could not read the JSON import file.');
    }
    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException('The JSON import must contain an object of data keys.');
    }
    if (is_array($data['cm_templates'] ?? null)) {
        $data['cm_templates'] = prepareTemplates($data['cm_templates']);
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach ($data as $key => $value) {
            if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]{1,190}$/', $key)) {
                throw new RuntimeException('Invalid data key in JSON import.');
            }
            writeValue($key, $value);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
    echo 'Imported ' . count($data) . " data collections.\n";
}

if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') !== '--import-json' || !isset($argv[2])) {
        fwrite(STDERR, "Usage: php api/index.php --import-json path/to/db.json\n");
        exit(2);
    }
    try {
        runImport($argv[2]);
    } catch (Throwable $error) {
        fwrite(STDERR, 'Import failed: ' . $error->getMessage() . "\n");
        exit(1);
    }
    exit(0);
}

$requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/api');
$requestPath = rawurldecode((string) (parse_url($requestUri, PHP_URL_PATH) ?: '/api'));
$route = (string) ($_GET['route'] ?? '');
if ($route === 'dashboard') {
    if (!isAdmin()) {
        header('Location: /login.html', true, 302);
        exit;
    }
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/../dashboard.html');
    exit;
}
if ($route === 'health' || $requestPath === '/health' || $requestPath === '/health/') {
    response(200, ['status' => 'ok']);
}
if (!str_starts_with($requestPath, '/api')) {
    fail(404, 'Not found');
}
$path = substr($requestPath, 4);
$path = $path === '' ? '/' : $path;
$method = requestMethod();

if ($path === '/data' && $method === 'GET') {
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $allowedOrigins = array_filter(array_map(
        'trim',
        explode(',', setting('CORS_ALLOWED_ORIGINS'))
    ));
    if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }
}

try {
    if (preg_match('#^/assets/static/templates/([a-f0-9]+)/(.+)$#i', $path, $match) &&
        $method === 'GET') {
        serveStaticTemplateAsset($match[1], $match[2]);
    }

    if ($path === '/auth/login' && $method === 'POST') {
        header('Cache-Control: no-store');
        $body = requireJson();
        if (!adminConfigurationReady()) {
            fail(503, 'Authentication is not configured');
        }
        if (!is_string($body['username'] ?? null) || !is_string($body['password'] ?? null)
            || !hash_equals(setting('ADMIN_USERNAME'), $body['username'])
            || !hash_equals(setting('ADMIN_PASSWORD'), $body['password'])) {
            fail(401, 'Invalid username or password');
        }
        setAdminCookie();
        response(200, ['success' => true]);
    }
    if ($path === '/auth/session' && $method === 'GET') {
        header('Cache-Control: no-store');
        if (!adminConfigurationReady()) {
            fail(503, 'Authentication is not configured');
        }
        if (!isAdmin()) {
            response(401, ['authenticated' => false]);
        }
        response(200, ['authenticated' => true]);
    }
    if ($path === '/auth/logout' && $method === 'POST') {
        header('Cache-Control: no-store');
        requireJson();
        clearCookieValue('cm_admin_session', 'Strict');
        response(200, ['success' => true]);
    }

    if ($path === '/customer/auth/config' && $method === 'GET') {
        header('Cache-Control: no-store');
        response(200, ['googleClientId' => setting('GOOGLE_CLIENT_ID')]);
    }
    if ($path === '/customer/auth/session' && $method === 'GET') {
        header('Cache-Control: no-store');
        $id = customerId();
        $customer = $id === null ? null : findCustomer($id);
        if ($customer === null) {
            if (cookieToken('cm_customer_session') !== '') {
                clearCookieValue('cm_customer_session', 'Lax');
            }
            response(200, ['authenticated' => false]);
        }
        response(200, ['authenticated' => true, 'user' => publicCustomer($customer)]);
    }
    if (preg_match('#^/customer/auth/(register|login|google|logout)$#', $path, $match)
        && $method === 'POST') {
        header('Cache-Control: no-store');
        $body = requireJson();
        $action = $match[1];
        if ($action === 'logout') {
            clearCookieValue('cm_customer_session', 'Lax');
            response(200, ['success' => true]);
        }
        if (!customerConfigurationReady()) {
            fail(503, 'A session secret of at least 32 characters must be configured');
        }
        $customers = readValue('cm_customers');
        $customers = is_array($customers) ? $customers : [];
        if ($action === 'register') {
            $name = trim(is_string($body['name'] ?? null) ? $body['name'] : '');
            $email = validEmail($body['email'] ?? null);
            $password = $body['password'] ?? null;
            if ($email === null) {
                fail(400, 'Enter a valid email address');
            }
            if ($name === '' || strlen($name) > 120) {
                fail(400, 'Name is required and must be 120 characters or fewer');
            }
            if (!is_string($password) || strlen($password) < 10 || strlen($password) > 128) {
                fail(400, 'Password must be between 10 and 128 characters');
            }
            foreach ($customers as $customer) {
                if (($customer['email'] ?? null) === $email) {
                    fail(409, 'An account with this email already exists');
                }
            }
            $customer = [
                'id' => randomId(), 'name' => $name, 'email' => $email,
                'passwordHash' => password_hash($password, PASSWORD_DEFAULT),
                'createdAt' => gmdate('c'),
            ];
            array_unshift($customers, $customer);
            writeValue('cm_customers', $customers);
            setCustomerCookie($customer['id']);
            notifyCustomerSignIn($customer, 'Email and password');
            response(201, ['success' => true, 'user' => publicCustomer($customer)]);
        }
        if ($action === 'login') {
            $email = validEmail($body['email'] ?? null);
            $password = $body['password'] ?? null;
            if ($email === null) {
                fail(400, 'Enter a valid email address');
            }
            $customer = null;
            foreach ($customers as $candidate) {
                if (($candidate['email'] ?? null) === $email) {
                    $customer = $candidate;
                    break;
                }
            }
            if ($customer === null || !is_string($password)
                || !is_string($customer['passwordHash'] ?? null)
                || !password_verify($password, $customer['passwordHash'])) {
                fail(401, 'Email or password is incorrect');
            }
            setCustomerCookie($customer['id']);
            notifyCustomerSignIn($customer, 'Email and password');
            response(200, ['success' => true, 'user' => publicCustomer($customer)]);
        }
        $credential = $body['credential'] ?? null;
        if (!is_string($credential) || $credential === '') {
            fail(401, 'Invalid Google sign-in credential');
        }
        $profile = sendGoogleProfile($credential);
        $customer = null;
        foreach ($customers as $index => $candidate) {
            if (($candidate['googleSub'] ?? null) === $profile['googleSub']) {
                $customer = $candidate;
                $customer['name'] = $profile['name'];
                $customers[$index] = $customer;
                break;
            }
        }
        if ($customer === null) {
            foreach ($customers as $index => $candidate) {
                if (($candidate['email'] ?? null) === $profile['email']) {
                    if (!empty($candidate['googleSub'])
                        && $candidate['googleSub'] !== $profile['googleSub']) {
                        fail(409, 'This email is linked to a different Google account');
                    }
                    $customer = $candidate;
                    $customer['googleSub'] = $profile['googleSub'];
                    $customer['name'] = $profile['name'];
                    $customers[$index] = $customer;
                    break;
                }
            }
        }
        if ($customer === null) {
            $customer = [
                'id' => randomId(), 'name' => $profile['name'], 'email' => $profile['email'],
                'googleSub' => $profile['googleSub'], 'createdAt' => gmdate('c'),
            ];
            array_unshift($customers, $customer);
        }
        writeValue('cm_customers', $customers);
        setCustomerCookie($customer['id']);
        notifyCustomerSignIn($customer, 'Google');
        response(200, ['success' => true, 'user' => publicCustomer($customer)]);
    }

    if ($path === '/checkout/sessions' && $method === 'POST') {
        header('Cache-Control: no-store');
        $body = requireJson();
        $id = customerId();
        $customer = $id === null ? null : findCustomer($id);
        if ($customer === null) {
            fail(401, 'Sign in to check out');
        }
        $ids = validateTemplateIds($body);
        $templates = readValue('cm_templates');
        $items = makeOrderItems($ids, $templates);
        $orderId = randomId();
        $baseUrl = checkoutBaseUrl();
        $parameters = [
            'mode' => 'payment',
            'success_url' => $baseUrl . '/index.html?checkout=success&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $baseUrl . '/index.html?checkout=cancel',
            'customer_email' => $customer['email'],
            'client_reference_id' => $customer['id'],
            'metadata[orderId]' => $orderId,
            'metadata[customerId]' => $customer['id'],
            'payment_method_types[0]' => 'card',
        ];
        $amount = 0;
        foreach ($items as $index => $item) {
            $parameters["line_items[{$index}][price_data][currency]"] = $item['currency'];
            $parameters["line_items[{$index}][price_data][unit_amount]"] = (string) $item['unitAmount'];
            $parameters["line_items[{$index}][price_data][product_data][name]"] = $item['title'];
            $parameters["line_items[{$index}][quantity]"] = '1';
            $amount += $item['unitAmount'];
        }
        $session = stripeRequest('checkout/sessions', $parameters);
        if (empty($session['id']) || empty($session['url'])) {
            fail(502, 'Stripe returned an invalid checkout session');
        }
        $order = [
            'id' => $orderId, 'customerId' => $customer['id'], 'customerName' => $customer['name'],
            'email' => $customer['email'], 'items' => $items, 'amount' => $amount,
            'currency' => 'usd', 'status' => 'Pending', 'createdAt' => gmdate('c'),
            'stripeSessionId' => $session['id'],
        ];
        $orders = readValue('cm_orders');
        $orders = is_array($orders) ? $orders : [];
        array_unshift($orders, $order);
        writeValue('cm_orders', $orders);
        response(201, ['id' => $session['id'], 'url' => $session['url']]);
    }
    if (preg_match('#^/checkout/sessions/([^/]+)$#', $path, $match) && $method === 'GET') {
        header('Cache-Control: no-store');
        $id = customerId();
        if ($id === null) {
            fail(401, 'Sign in to view this order');
        }
        $sessionId = $match[1];
        $orders = readValue('cm_orders');
        $order = null;
        foreach (is_array($orders) ? $orders : [] as $candidate) {
            if (($candidate['stripeSessionId'] ?? null) === $sessionId
                && ($candidate['customerId'] ?? null) === $id) {
                $order = $candidate;
                break;
            }
        }
        if ($order === null) {
            fail(404, 'Checkout order was not found');
        }
        $session = stripeRequest('checkout/sessions/' . rawurlencode($sessionId));
        if (($session['metadata']['customerId'] ?? null) !== $id) {
            fail(403, 'This checkout belongs to another customer');
        }
        if (!successfulCheckout($session)) {
            response(200, ['status' => $session['payment_status'] ?? 'pending']);
        }
        $completed = fulfillCheckout($session);
        $items = array_map(static function (array $item): array {
            return ['templateId' => $item['templateId'], 'title' => $item['title']];
        }, $completed['items']);
        response(200, ['status' => 'paid', 'order' => ['id' => $completed['id'], 'items' => $items]]);
    }
    if ($path === '/stripe/webhook' && $method === 'POST') {
        $secret = setting('STRIPE_WEBHOOK_SECRET');
        if ($secret === '') {
            fail(503, 'Stripe webhooks are not configured');
        }
        $rawBody = file_get_contents('php://input');
        $rawBody = $rawBody === false ? '' : $rawBody;
        if (!verifyStripeWebhook($rawBody, (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''), $secret)) {
            fail(400, 'Invalid Stripe webhook signature');
        }
        $event = json_decode($rawBody, true);
        if (!is_array($event)) {
            fail(400, 'Invalid Stripe webhook event');
        }
        if (in_array($event['type'] ?? '', [
            'checkout.session.completed', 'checkout.session.async_payment_succeeded',
        ], true)) {
            $session = $event['data']['object'] ?? null;
            if (is_array($session) && successfulCheckout($session)) {
                fulfillCheckout($session);
            }
        }
        response(200, ['received' => true]);
    }

    if ($path === '/data' && $method === 'GET') {
        header('Cache-Control: no-store');
        $adminRequest = ($_GET['scope'] ?? '') !== 'public' && isAdmin();
        $statement = db()->query('SELECT data_key, json_data FROM cm_app_data');
        $data = [];
        while ($row = $statement->fetch()) {
            if ($row['data_key'] === 'cm_customers') {
                continue;
            }
            if (!$adminRequest && !in_array($row['data_key'], ['cm_templates', 'cm_categories'], true)) {
                continue;
            }
            $data[$row['data_key']] = json_decode($row['json_data'], true, 512, JSON_THROW_ON_ERROR);
        }
        response(200, $adminRequest ? adminTemplateData($data) : publicTemplateData($data));
    }
    if (preg_match('#^/templates/([a-zA-Z0-9_-]{1,190})/app$#', $path, $match) && $method === 'POST') {
        if (!isAdmin()) {
            fail(401, 'Authentication required');
        }
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 120 * 1024 * 1024) {
            fail(413, 'The total upload must be 120 MB or smaller');
        }
        if (!isset($_FILES['templateZip']) || !is_array($_FILES['templateZip'])) {
            fail(400, 'Choose a ZIP file to upload');
        }
        $upload = $_FILES['templateZip'];
        $uploadError = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            if (in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                fail(413, 'The ZIP exceeds the server upload limit');
            }
            if ($uploadError === UPLOAD_ERR_NO_FILE) {
                fail(400, 'Choose a ZIP file to upload');
            }
            if ($uploadError === UPLOAD_ERR_PARTIAL) {
                fail(400, 'The ZIP upload was incomplete');
            }
            fail(500, 'The server could not receive the ZIP upload');
        }
        $temporaryFile = $upload['tmp_name'] ?? '';
        $originalName = $upload['name'] ?? '';
        if (!is_string($temporaryFile) || !is_uploaded_file($temporaryFile) ||
            !is_string($originalName) || strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'zip') {
            fail(400, 'Choose a valid ZIP file');
        }
        $uploadSize = filesize($temporaryFile);
        if ($uploadSize === false) {
            fail(400, 'Could not read the uploaded ZIP');
        }
        if ($uploadSize > 50 * 1024 * 1024) {
            fail(413, 'The ZIP must be 50 MB or smaller');
        }
        try {
            $coverImage = null;
            if (isset($_FILES['coverImage']) && is_array($_FILES['coverImage'])) {
                $coverError = (int) ($_FILES['coverImage']['error'] ?? UPLOAD_ERR_NO_FILE);
                if ($coverError !== UPLOAD_ERR_NO_FILE) {
                    $coverImage = validateUploadedTemplateImage($_FILES['coverImage']);
                }
            }

            $galleryImages = [];
            if (isset($_FILES['galleryImages']) && is_array($_FILES['galleryImages'])) {
                $galleryFiles = $_FILES['galleryImages'];
                $galleryNames = $galleryFiles['name'] ?? [];
                if (!is_array($galleryNames) || count($galleryNames) > 12) {
                    throw new TemplateUploadValidationError(413, 'Choose no more than 12 gallery images');
                }
                foreach ($galleryNames as $index => $name) {
                    $galleryFile = [
                        'name' => $name,
                        'tmp_name' => $galleryFiles['tmp_name'][$index] ?? '',
                        'error' => $galleryFiles['error'][$index] ?? UPLOAD_ERR_NO_FILE,
                    ];
                    if ((int) $galleryFile['error'] === UPLOAD_ERR_NO_FILE) {
                        continue;
                    }
                    $galleryImages[] = validateUploadedTemplateImage($galleryFile);
                }
            }

            $totalUploadSize = $uploadSize + ($coverImage['size'] ?? 0);
            foreach ($galleryImages as $galleryImage) {
                $totalUploadSize += $galleryImage['size'];
            }
            if ($totalUploadSize > 120 * 1024 * 1024) {
                throw new TemplateUploadValidationError(413, 'The total upload must be 120 MB or smaller');
            }

            $result = uploadTemplateApp($match[1], $temporaryFile);
            if ($coverImage !== null) {
                $result['coverUrl'] = saveUploadedTemplateImage($match[1], 'cover', $coverImage);
            }
            $result['galleryUrls'] = [];
            foreach ($galleryImages as $index => $galleryImage) {
                $result['galleryUrls'][] = saveUploadedTemplateImage(
                    $match[1],
                    'gallery/' . $index,
                    $galleryImage
                );
            }
            response(200, $result);
        } catch (TemplateUploadValidationError $error) {
            fail($error->statusCode, $error->getMessage());
        }
    }
    if (preg_match('#^/data/([^/]+)$#', $path, $match) && $method === 'POST') {
        if (!isAdmin()) {
            fail(401, 'Authentication required');
        }
        $body = requireJson();
        $key = $match[1];
        if (!preg_match('/^[a-zA-Z0-9_-]{1,190}$/', $key) || $key === 'cm_customers') {
            fail(400, 'Invalid data key');
        }
        if ($key === 'cm_templates') {
            $body = prepareTemplates($body);
        }
        writeValue($key, $body);
        response(200, ['success' => true]);
    }

    if (preg_match('#^/assets/([^/]+)/(image|gallery/\d+)$#', $path, $match) && $method === 'GET') {
        serveTemplateAsset($match[1], $match[2]);
    }
    if (preg_match('#^/assets/([^/]+)/app/(.+)$#', $path, $match) && $method === 'GET') {
        serveTemplateAsset($match[1], 'app/' . $match[2]);
    }

    if ($path === '/downloads' && $method === 'POST') {
        $body = requireJson();
        $templates = readValue('cm_templates');
        $template = null;
        foreach (is_array($templates) ? $templates : [] as $candidate) {
            if ((string) ($candidate['id'] ?? '') === (string) ($body['templateId'] ?? '')) {
                $template = $candidate;
                break;
            }
        }
        if (!is_array($template) || ($template['status'] ?? null) !== 'Published') {
            fail(404, 'Template not found');
        }
        $download = [
            'id' => 'download_' . randomId(), 'templateId' => (string) $template['id'],
            'templateTitle' => (string) ($template['title'] ?? 'Untitled template'),
            'createdAt' => gmdate('c'),
        ];
        $downloads = readValue('cm_downloads');
        $downloads = is_array($downloads) ? $downloads : [];
        array_unshift($downloads, $download);
        writeValue('cm_downloads', $downloads);
        response(201, ['success' => true, 'downloadId' => $download['id']]);
    }
    if ($path === '/downloads' && $method === 'GET') {
        header('Cache-Control: no-store');
        if (!isAdmin()) {
            fail(401, 'Authentication required');
        }
        $downloads = readValue('cm_downloads');
        response(200, is_array($downloads) ? $downloads : []);
    }
    if ($path === '/inquiries' && $method === 'POST') {
        $body = requireJson();
        $templates = readValue('cm_templates');
        $template = null;
        foreach (is_array($templates) ? $templates : [] as $candidate) {
            if ((string) ($candidate['id'] ?? '') === (string) ($body['templateId'] ?? '')) {
                $template = $candidate;
                break;
            }
        }
        if (!is_array($template) || ($template['status'] ?? null) !== 'Published') {
            fail(404, 'Template not found');
        }
        $name = trim(is_string($body['name'] ?? null) ? $body['name'] : '');
        $email = validEmail($body['email'] ?? null);
        $phone = trim(is_string($body['phone'] ?? null) ? $body['phone'] : '');
        $message = trim(is_string($body['message'] ?? null) ? $body['message'] : '');
        if ($name === '' || strlen($name) > 120) {
            fail(400, 'Name is required and must be 120 characters or fewer');
        }
        if ($email === null) {
            fail(400, 'Enter a valid email address');
        }
        if (strlen($phone) > 40) {
            fail(400, 'Phone number must be 40 characters or fewer');
        }
        if ($message === '' || strlen($message) > 5000) {
            fail(400, 'Message is required and must be 5000 characters or fewer');
        }
        $type = in_array($body['type'] ?? '', ['feedback', 'collaboration'], true)
            ? $body['type'] : 'inquiry';
        $inquiry = [
            'id' => 'inq_' . randomId(), 'templateId' => (string) $template['id'],
            'templateTitle' => (string) ($template['title'] ?? 'Untitled template'),
            'name' => $name, 'email' => $email, 'phone' => $phone, 'type' => $type,
            'message' => $message, 'status' => 'New', 'createdAt' => gmdate('c'),
        ];
        $inquiries = readValue('cm_inquiries');
        $inquiries = is_array($inquiries) ? $inquiries : [];
        array_unshift($inquiries, $inquiry);
        writeValue('cm_inquiries', $inquiries);
        response(201, ['success' => true, 'inquiryId' => $inquiry['id']]);
    }
    if ($path === '/inquiries' && $method === 'GET') {
        header('Cache-Control: no-store');
        if (!isAdmin()) {
            fail(401, 'Authentication required');
        }
        $inquiries = readValue('cm_inquiries');
        response(200, is_array($inquiries) ? $inquiries : []);
    }
    fail(404, 'Not found');
} catch (Throwable $error) {
    error_log('PHP API error: ' . $error->getMessage());
    fail(500, 'Internal server error');
}
