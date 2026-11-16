const path = require('node:path');

const IMAGE_EXTENSIONS = {
    'image/avif': '.avif',
    'image/bmp': '.bmp',
    'image/gif': '.gif',
    'image/jpeg': '.jpg',
    'image/png': '.png',
    'image/svg+xml': '.svg',
    'image/tiff': '.tif',
    'image/vnd.microsoft.icon': '.ico',
    'image/webp': '.webp',
    'image/x-icon': '.ico'
};

function templateAssetKey(templateId) {
    return Buffer.from(String(templateId), 'utf8').toString('hex');
}

function staticAssetUrl(assetKey, assetPath) {
    const encodedPath = assetPath
        .split('/')
        .map((segment) => encodeURIComponent(segment))
        .join('/');
    return `/api/assets/static/templates/${assetKey}/${encodedPath}`;
}

function staticImageDataUriUrl(assetKey, assetPathPrefix, value) {
    const match = typeof value === 'string'
        ? value.match(/^data:([^;,]+)(?:;[^,]*)?,/i)
        : null;
    if (!match || !match[1].toLowerCase().startsWith('image/')) return value;
    return staticAssetUrl(assetKey, `${assetPathPrefix}${imageExtension(match[1])}`);
}

function normalizeAppAssetPath(storedPath) {
    let decodedPath = storedPath;
    try {
        decodedPath = decodeURIComponent(storedPath);
    } catch (error) {
        if (!(error instanceof URIError)) throw error;
    }

    const normalizedPath = decodedPath.replace(/\\/g, '/');
    const segments = normalizedPath.split('/');
    if (!normalizedPath || normalizedPath.startsWith('/') ||
        /^[A-Za-z]:/.test(normalizedPath) ||
        segments.some((segment) => !segment || segment === '.' || segment === '..')) {
        throw new Error(`Unsafe template asset path: ${storedPath}`);
    }
    return segments.join('/');
}

function imageExtension(contentType) {
    const mimeType = String(contentType).split(';')[0].trim().toLowerCase();
    const extension = IMAGE_EXTENSIONS[mimeType];
    if (!extension) {
        throw new Error(`Unsupported image content type: ${contentType}`);
    }
    return extension;
}

function safeStaticFilePath(root, assetKey, assetPath) {
    const segments = assetPath.replace(/\\/g, '/').split('/');
    if (!/^[a-f0-9]+$/i.test(assetKey) ||
        segments.some((segment) => !segment || segment === '.' || segment === '..')) {
        throw new Error('Invalid template asset path');
    }

    const destination = path.resolve(root, assetKey, ...segments);
    const rootPath = path.resolve(root) + path.sep;
    if (!destination.startsWith(rootPath)) {
        throw new Error('Template asset path escapes the static assets directory');
    }
    return destination;
}

module.exports = {
    imageExtension,
    normalizeAppAssetPath,
    safeStaticFilePath,
    staticAssetUrl,
    staticImageDataUriUrl,
    templateAssetKey
};
