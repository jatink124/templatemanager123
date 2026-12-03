# PHP shared-hosting deployment

The static storefront in `frontend/` can be served by Apache, and
`frontend/api/index.php` replaces the Node API with a PHP 8.0+ API backed by
MySQL/MariaDB. The PHP cURL extension is needed for Google sign-in and Stripe;
the ZipArchive extension is needed to upload template ZIP files.
No Node.js process or Composer dependency is needed on the web host.

## Deploy

1. Create a MySQL/MariaDB database and database user in the hosting control
   panel, then grant the user access to the database.
2. Upload the **contents** of `frontend/` to the site's document root
   (commonly `public_html`). Include hidden files such as `.htaccess` and retain
   the `api/` and `public/` directories, including all files under
   `public/assets/static/templates/`.
3. Copy `api/config.php.example` to `api/config.php`. Fill in the database
   credentials, admin username, a unique admin password of at least 12
   characters, and random session secrets of at least 32 characters. Keep this
   configuration private; do not commit it. The API creates its `cm_app_data`
   table automatically when it first connects.
   Set `PUBLIC_APP_URL` to the site's HTTPS origin. Set
   `frontend/config.js`'s `CODEMARKET_API_URL` to that site's `/api` URL so the
   storefront uses the online API and its template assets.
   For local storefront testing, set `CORS_ALLOWED_ORIGINS` to the exact local
   origin (for example, `http://localhost:5500`) to permit public catalog reads.
   This does not enable cross-origin admin sessions.
4. Make `public/assets/static/templates/` writable by the PHP process if you
   will add templates with uploaded ZIP files, embedded images, or app files
   from the dashboard.
   Use the narrowest permissions supported by the host; do not make the whole
   site writable.
5. In the hosting panel, select PHP 8.0 or newer, enable PDO MySQL, cURL, and
   ZipArchive, and enable Apache `mod_rewrite`/`.htaccess` overrides. Set
   `upload_max_filesize` to at least `50M` and `post_max_size` to at least
   `125M`. Template ZIPs may be up to 50 MB; each cover/gallery image may be up
   to 5 MB (JPG, PNG, GIF, or WebP), with a 120 MB total request limit. Visit
   `/health` to verify that PHP routing responds.

If `.htaccess` rewrites are not enabled, the API can still be tested directly
at `/api/index.php`, but the frontend's `/api/...` URLs and dashboard protection
require the supplied rewrite rules. Configure HTTPS before using customer
sessions or payments; production cookies are marked `Secure` automatically
when PHP detects HTTPS. The supplied `.htaccess` also sets
`Cross-Origin-Opener-Policy: same-origin-allow-popups` for Google sign-in.

Uploaded template previews load the files in the ZIP as a normal website. Include
the template's CSS, fonts, scripts, and images in the ZIP using working paths.
If the HTML depends on external CDNs (for example, Tailwind's CDN), visitors'
browsers must be able to reach those domains; bundling the required CSS and
assets in the ZIP is more reliable. ZIP uploads prefer a root `index.html`,
then a nested `index.html`, before falling back to another HTML file.

## Import existing data

Run the import once with PHP CLI from the repository root, pointing at the
existing `backend/db.json`:

```text
php -d memory_limit=1024M frontend/api/index.php --import-json backend/db.json
```

The importer creates the MySQL table and copies the JSON collections. It also
moves embedded template images and interactive app files into
`frontend/public/assets/static/templates/` and stores only their static URLs
and template metadata in MySQL. Upload the resulting `frontend/` contents to
the host after import, or run the same import command on the host if the CLI and
source JSON are available there. Keep a backup of `backend/db.json` and the
static assets until the deployed storefront and seller dashboard have been
verified. The import updates matching collection keys but does not delete
unrelated MySQL data.

Existing Node customer password hashes use scrypt and cannot be verified by
standard PHP password functions. Customer accounts created on the PHP version
use PHP's password hashing; users from a Node/Mongo deployment must create new
accounts unless their passwords are migrated separately. The current checked-in
`backend/db.json` does not contain customer accounts.

## Optional integrations

- **Google sign-in:** set `GOOGLE_CLIENT_ID` in `api/config.php` and allow your
  site's HTTPS origin in the Google OAuth client's authorized JavaScript
  origins.
- **Customer sign-in email alerts:** after a successful Google or
  email/password sign-in, the API emails the customer's name and email to the
  seller email in dashboard Settings. To use a different recipient, set
  `CUSTOMER_SIGNIN_NOTIFY_EMAIL` in `api/config.php`. Set
  `CUSTOMER_SIGNIN_FROM_EMAIL` to an email mailbox created for your domain in
  BigRock cPanel (for example, `notifications@your-domain.example`). Configure
  `SMTP_HOST`, `SMTP_PORT`, `SMTP_ENCRYPTION`, `SMTP_USERNAME`, and
  `SMTP_PASSWORD` for that mailbox. For BigRock cPanel, the documented SMTP
  host is `mail.your-domain.example` on SSL port `465`. Keep the mailbox
  password only in the private `api/config.php` on the server. Check the PHP
  error log if alerts are not arriving.
- **Stripe:** set `STRIPE_SECRET_KEY`, `STRIPE_WEBHOOK_SECRET`, and
  `PUBLIC_APP_URL` (the site's HTTPS origin). Register
  `https://your-domain.example/api/stripe/webhook` for
  `checkout.session.completed` and
  `checkout.session.async_payment_succeeded`.

Keep all keys in `api/config.php` or hosting environment settings; never put
server secrets in frontend JavaScript.
