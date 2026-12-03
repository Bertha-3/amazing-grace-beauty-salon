# Amazing Grace Beauty Salon

A PHP 8 / MySQL salon website and management dashboard. It connects to the existing MySQL database named `salon management` by default; it does not create a database.

## Run locally with XAMPP

1. Start Apache and MySQL in the XAMPP Control Panel.
2. The application defaults to `127.0.0.1`, database `salon management`, user `root`, and an empty password. Override these with `SALON_DB_HOST`, `SALON_DB_PORT`, `SALON_DB_NAME`, `SALON_DB_USER`, and `SALON_DB_PASS` environment variables when needed.
3. Visit `/salon%20management/setup.php` once, enter the first administrator's name, email and a password of at least 10 characters, then initialize the tables and sample salon listings in the existing database.
4. Sign in at `/salon%20management/index.php?page=admin-login`. Customers can register from the website.

The database setup is repeatable and uses `CREATE TABLE IF NOT EXISTS` plus idempotent sample inserts. `schema.sql` can also be run manually against the existing database. Neither setup method contains `CREATE DATABASE`.

## Features

- Customer registration, sign-in, profile and password change; one-time password reset links for customer and administrator accounts.
- Searchable, category-filtered hairstyle and product catalogues, services, reviews, and a contact form.
- Appointment requests with Tuesday–Saturday time slots, live availability refresh, server-side validation, and a unique active-slot constraint to prevent concurrent double bookings.
- Session shopping cart, transactional checkout, stock decrement, order history, and stock restoration on administrator order cancellation.
- Admin dashboard, audit log, hairstyle/service/product/category management and image upload, customer and contact-message views, appointment/order status management, review approval, salon settings, date-filtered reports, CSV/copy/print exports, expense-based operating results, and rule-based risk indicators.
- Premium appointment requests with customer availability and price acknowledgement, private reference-photo uploads, delivery contact/location details, and configurable outside-Greater-Accra shipping.
- Paystack-hosted test checkout for shop orders, with server-side transaction verification, signed webhook handling, idempotent stock updates, and cash-on-delivery retained as an option.
- Admin-reviewed trend suggestions linked to public Google Trends or Pinterest research; the tool does not claim to scan live trends automatically.
- Responsive black, warm white, beige and gold design. Sample hairstyle photos are Pexels images depicting natural cornrows, Bantu knots, an afro and a short relaxed style; salon-uploaded images replace them.

## Operational notes

- PHP requires PDO MySQL and Fileinfo. The `uploads` directory must be writable by Apache. Uploads are limited to JPG, PNG and WebP files up to 5 MB.
- Password reset, appointment-request and appointment-status emails use Gmail SMTP when configured. If Gmail is not configured, the app falls back to PHP's `mail()` transport.
- Change the default database credentials through environment variables in production, serve the site over HTTPS, and use an administrator password that is unique to this salon.
- To enable Paystack sandbox payments, add your Paystack **test secret key** as the server environment variable `PAYSTACK_SECRET_KEY`. The app accepts only keys beginning with `sk_test_`; never put keys in source code, SQL, screenshots, or chat. On Railway, add it under the web service's Variables, then set the Paystack dashboard's test webhook URL to `https://<your-domain>/paystack-webhook.php`. Deploy over HTTPS and test with Paystack's documented test payment details. Do not use a live key for this integration.
- The database setup page only creates the first administrator; subsequent administrators should be provisioned by a trusted operator.
- For an already initialized deployment, deploy the update, temporarily set `SALON_SETUP_TOKEN`, and choose the database upgrade option at `/setup.php`. This applies additive tables and missing columns without importing customer records; default salon settings are inserted only when absent. Remove `SALON_SETUP_TOKEN` immediately after the upgrade. Do not use the migration/import endpoint unless you intentionally want to transfer private database data.
- The database upgrade adds the nullable, unique `customers.google_sub` column required for Google account linking without changing existing customer credentials.
- Sample hairstyle images: [cornrows (Pexels 11728787)](https://www.pexels.com/photo/a-woman-with-a-cornrow-wearing-a-black-shirt-11728787/), [Bantu knots (Pexels 31952853)](https://www.pexels.com/photo/portrait-of-a-woman-with-natural-hairstyle-outdoors-31952853/), and [natural afro (Pexels 18039499)](https://www.pexels.com/photo/portrait-of-smiling-young-woman-with-afro-hair-18039499/).
- Relaxed-hair reference image: [short-hair portrait (Pexels 9486659)](https://www.pexels.com/photo/a-cheerful-woman-in-a-black-tank-top-and-shorts-9486659/).

## Transactional email and Google sign-in

The app supports Brevo's transactional email API over HTTPS for password-reset links and appointment request/status notifications. The Docker image includes PHP cURL. Create a Brevo API key, register a verified sender in Brevo, and set these server environment variables:

```text
BREVO_API_KEY=<brevo-api-key>
BREVO_SENDER_EMAIL=<verified-sender-address>
```

When both Brevo variables are configured, the app uses Brevo ahead of the legacy Gmail SMTP fallback. Keep the API key private and out of Git, SQL exports, screenshots, and chat. If Brevo is not configured, Gmail SMTP can still be used on hosts that permit outbound SMTP; if neither provider is configured, the site falls back to PHP `mail()`.

The app also uses Google's maintained `google/auth` library to verify Google identity tokens. Docker installs the locked Composer dependencies during the image build. For local XAMPP, install Composer and run `composer install` from the repository root.

To enable customer Google sign-in:

1. In Google Cloud Console, create a Web application OAuth client and configure the OAuth consent screen. Add the salon's Google account as a test user while the consent screen is in testing.
2. Set the following server variables, using the exact same HTTPS callback URL in the Google Cloud client's Authorized redirect URIs:

   ```text
   GOOGLE_CLIENT_ID=<oauth-client-id>
   GOOGLE_CLIENT_SECRET=<oauth-client-secret>
   GOOGLE_REDIRECT_URI=https://<your-domain>/google-callback.php
   ```

3. Deploy the app, then run the token-protected database upgrade at `/setup.php` so the existing customer table gains `google_sub`. Remove `SALON_SETUP_TOKEN` after the upgrade.
4. Customers can sign in or register with Google. Existing customers must first sign in with their password and explicitly connect Google from their account page; the app never links accounts based only on matching email addresses. Google sign-in is for customers only; administrators continue to use password sign-in.

Never put OAuth credentials or Gmail App Passwords in source code or commit them to GitHub. Set them in Railway's web service Variables (or the equivalent private environment configuration for your host).

## Deploy to Railway (free/trial)

The root `Dockerfile` builds the PHP/Apache service. Railway detects it when you deploy this GitHub repository. Railway currently documents a $1 monthly Free-plan usage credit and a one-time $5, 30-day trial for new accounts, with no card required. Check Railway's current [free-plan limits](https://docs.railway.com/pricing/free-plan) before deploying, and do not upgrade to a paid plan if you want to avoid charges.

The database can use Railway's MySQL service. Keep the database on its persistent volume. On the Free plan, the PHP app's `uploads` directory has no separate persistent volume, so uploaded photos can be lost when the service is redeployed or restarted. The bundled sample photos are retained because they are part of the repository. Treat a Free/trial deployment as a demo, not as the live system for customer or order data; services can sleep or stop when included usage runs out.

1. Sign in to Railway, connect the GitHub account that owns this repository, and create a project from `Bertha-3/amazing-grace-beauty-salon`. Deploy the web service from the repository root.
2. Add a MySQL database service to the same Railway project. Wait until it is healthy before configuring the web service. Keep the database's persistent volume and do not enable paid features.
3. In the web service's Variables tab, add these references, replacing `mysql` if you named the database service differently:

   ```text
   SALON_DB_HOST=${{mysql.MYSQLHOST}}
   SALON_DB_PORT=${{mysql.MYSQLPORT}}
   SALON_DB_NAME=${{mysql.MYSQLDATABASE}}
   SALON_DB_USER=${{mysql.MYSQLUSER}}
   SALON_DB_PASS=${{mysql.MYSQLPASSWORD}}
   SALON_SETUP_TOKEN=<a-long-random-secret>
   SALON_MIGRATION_TOKEN=<a-different-long-random-secret>
   ```

   Keep both tokens private and set them in Railway, not in GitHub or this repository.
4. Generate a Railway public domain for the web service and set `SALON_BASE_URL` to `https://<your-domain>`. Set the service health-check path to `/health.php`; Railway supplies the web server's `PORT`.
5. To transfer the existing XAMPP data, export the `salon management` database to a `.sql` file outside the repository. After MySQL and the web service are healthy, upload that file at `https://<your-domain>/migrate.php` using `SALON_MIGRATION_TOKEN`. The import replaces matching tables in the Railway database. Remove `SALON_MIGRATION_TOKEN` from Railway immediately after import.
6. Visit `https://<your-domain>/setup.php`, enter `SALON_SETUP_TOKEN`, and create the administrator. Remove `SALON_SETUP_TOKEN` from Railway after setup. If your export already contains an administrator, use that account instead; setup will not create a second one.

The SQL export contains customer and business data: keep it private, upload it only to your own Railway service, and delete the temporary local copy after verifying the migration. Never commit it to this public repository.

## Deploy to Render (previous option)

The repository includes a Dockerfile and `render.yaml` Blueprint for a PHP/Apache web service and a private, self-managed MySQL 8 service. Render does not provide managed MySQL, and a Render service cannot reach your XAMPP computer's `127.0.0.1`. The Blueprint provisions a paid 0.5 CPU / 512 MB instance for each service, a 1 GB uploads disk, and a 10 GB MySQL disk. Review Render's current prices before confirming; the database service also needs ongoing backup and maintenance.

1. Sign up for Render, connect the GitHub account that owns this repository, and create a Blueprint from `Bertha-3/amazing-grace-beauty-salon`. Confirm the two paid services and disks.
2. Set the prompted `SALON_SETUP_TOKEN` and `SALON_MIGRATION_TOKEN` to different, long random values. Do not put either token or a database export in GitHub.
3. If you want to migrate the XAMPP data, export it locally to a file outside the repository. For XAMPP on Windows, a command like this writes the SQL dump to a private temporary directory:

   ```powershell
   $dumpPath = Join-Path $env:TEMP 'salon-management.sql'
   & 'C:\xampp\mysql\bin\mysqldump.exe' --host=127.0.0.1 --user=root --skip-password --single-transaction --skip-lock-tables --add-drop-table --default-character-set=utf8mb4 "--result-file=$dumpPath" 'salon management'
   ```

   After both Render services are live, visit `https://<your-render-host>/migrate.php`, enter `SALON_MIGRATION_TOKEN`, and upload the SQL dump. It replaces matching tables in the hosted database. On success, remove `SALON_MIGRATION_TOKEN` in Render immediately; the endpoint also records a one-time completion marker.
4. Open `/setup.php`, enter `SALON_SETUP_TOKEN`, and create the first administrator. Remove `SALON_SETUP_TOKEN` from the Render environment after setup. The setup page refuses to create another administrator once one exists.
5. Uploaded images persist on the disk mounted at `/var/www/html/uploads`; bundled sample photos live in `assets/images` so the disk mount does not hide them. Render sets `RENDER_EXTERNAL_URL`, which the app uses for password-reset links and HTTPS session cookies.

The SQL export contains customer and business data: keep it private, upload it only to your own Render service, and delete the temporary local copy when you have verified the migration. Never commit it to this public repository. Render's MySQL guide recommends regular `mysqldump` backups; do not rely on disk snapshots alone for database recovery. Password-reset emails also require a working mail transport; configure one before relying on resets in production.
