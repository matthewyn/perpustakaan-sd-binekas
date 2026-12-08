# Deploy the QA application on your VPS

This runbook adds a separate QA checkout, hostname, configuration and writable
directory on the VPS, connected to your existing QA Supabase project. Commands
target Ubuntu/Debian with the `www-data` web account. Hostname/IP/PHP-handler
placeholders must be replaced with your actual values. No VPS changes have been
executed by this runbook.

Your QA site is already hosted at `https://perpus-qa.sekolahbinekas.sch.id`.
For the actual SSH host `148.135.137.184`, account `perpus`, and application
directory `/var/www/perpustakaan-sd-binekas-qa`, use the
[release packaging and automatic QA deployment guide](QA_RELEASE_CD.md) to
convert the existing checkout. This older runbook remains a reference for
initial manual hosting; after conversion, `current/public` is the web root and
the Actions release pipeline replaces manual Git checkout deployment.

The production Nginx/PHP wiring is not yet confirmed. Choose the Apache or
PHP-FPM branch in step 7 after inspecting the current site. Keep production's
existing site files, checkout, ports and database settings in place.

## 1. Choose the QA hostname and connect to the VPS

In your DNS provider, add an **A record** for `qa.example.com` pointing to the VPS
IPv4 address. Replace `qa.example.com` throughout this guide. If an AAAA record
exists, it must also point to the VPS serving this site.

From your Mac Terminal:

```sh
ssh DEPLOY_USER@YOUR_VPS_IP
```

Use your existing non-root deployment account with sudo access. All subsequent
shell commands are run on the VPS unless marked otherwise.

## 2. Inspect the current runtime and routing

```sh
cat /etc/os-release
php -v
php -m
composer --version
sudo nginx -T
sudo ss -ltnp
```

Find the production `server_name` block in `nginx -T`:

| Existing directive | QA configuration branch |
| --- | --- |
| `proxy_pass http://127.0.0.1:...` pointing to Apache | Step 7A: Nginx → Apache → PHP |
| `fastcgi_pass unix:/run/php/...` | Step 7B: Nginx → PHP-FPM |

If Apache is involved, also inspect:

```sh
sudo apache2ctl -S
sudo apache2ctl -M
```

The CLI and web server can use different PHP versions. Match QA's web PHP
version/handler to production. CI currently uses PHP 8.4; align those versions
before treating deployed QA results as production-parity evidence. PHP needs
`intl`, `mbstring`, `curl`, `fileinfo` and OpenSSL for this app; Composer checks
the locked dependencies below. Use the existing PHP installation where suitable.

## 3. Clone the application into its own directory

```sh
QA_DEPLOY_USER="$(id -un)"
umask 022
sudo install -d -m 0755 -o "$QA_DEPLOY_USER" -g www-data /var/www/perpustakaan-qa
git clone https://github.com/matthewyn/perpustakaan-sd-binekas.git /var/www/perpustakaan-qa
cd /var/www/perpustakaan-qa
git fetch origin
git checkout --detach YOUR_TESTED_COMMIT_SHA
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
git rev-parse HEAD
```

Use a commit from a successful CI push run on the intended deployment branch.
Record the full SHA as the deployed QA revision. The commands assume the QA
directory is new/empty; use the redeployment section for an existing checkout.
Dependency installation happens before creating the secret configuration.

## 4. Create the server's QA configuration

```sh
cd /var/www/perpustakaan-qa
umask 077
nano .env
```

Enter this configuration, replacing the QA Supabase placeholders:

```dotenv
CI_ENVIRONMENT=production
APP_ENV=qa
CI_BASE_URL=https://qa.example.com/

SUPABASE_URL=https://YOUR_QA_PROJECT_REF.supabase.co
SUPABASE_SERVICE_ROLE_KEY=YOUR_QA_SERVICE_ROLE_KEY
SUPABASE_API_KEY=YOUR_QA_SERVICE_ROLE_KEY

app.indexPage=''
app.forceGlobalSecureRequests=false
session.cookieName=qa_library_session
cookie.domain=''
cookie.secure=true
cookie.httponly=true
cookie.samesite=Lax
```

`CI_ENVIRONMENT=production` selects CodeIgniter's deployed runtime mode;
`APP_ENV=qa` labels this deployment. This project's `App.php` specifically reads
`CI_BASE_URL`. The trailing slash matters.

The server reads `.env` with standard `SUPABASE_*` names. The local `.env.qa`
file and its `QA_*` names configure Playwright. Keep the QA cookie host-only and
use the distinct cookie name above. The separate checkout provides separate
cache, log, upload and session directories.

`app.forceGlobalSecureRequests` starts false while the HTTP virtual host and
certificate are being configured. Login should be tested after HTTPS is ready.
If your existing PHP service injects Supabase variables globally, configure
QA-specific values in its vhost/pool so production values do not override this
file. Verify the backend identity in step 9 before application writes.

Protect the configuration and grant the web account access to runtime files:

```sh
sudo chgrp www-data /var/www/perpustakaan-qa/.env
chmod 640 /var/www/perpustakaan-qa/.env
umask 022
sudo chown -R www-data:www-data /var/www/perpustakaan-qa/writable
sudo chmod -R ug+rwX,o-rwx /var/www/perpustakaan-qa/writable
```

Source remains owned by the deployment account. The web account only needs
write access to `writable/` and `public/uploads/` for this deployment.

## 5. Verify the existing QA database prerequisite

Reuse the QA Supabase project already created for the tests, including its
synthetic administrator and seed books. The library transaction migration was
already applied to that project. If using a different QA project, first apply
`supabase/migrations/20261204000100_atomic_library_loans.sql` in that project's
SQL Editor, following [the migration runbook](LIBRARY_TRANSACTION_FIXES.md).

## 6. Set the web document root

The public web directory for this checkout is:

```text
/var/www/perpustakaan-qa/public
```

The application root contains `.env`, `app/` and `vendor/`; requests should enter
through `public/index.php`. CodeIgniter also needs its `writable/` directory
accessible to the PHP worker. [CodeIgniter hosting documentation](https://codeigniter.com/user_guide/installation/running.html).

## 7A. If production uses Nginx proxying to Apache

The following uses a new Apache loopback listener on **8091**. First confirm
that port is unused in the `ss -ltnp` output from step 2. If occupied, choose a
free port and replace **every** `8091` below.

Create the listener:

```sh
sudo nano /etc/apache2/conf-available/perpustakaan-qa-listen.conf
```

```apache
Listen 127.0.0.1:8091
```

Create the QA Apache virtual host:

```sh
sudo nano /etc/apache2/sites-available/perpustakaan-qa.conf
```

```apache
<VirtualHost 127.0.0.1:8091>
    ServerName qa.example.com
    DocumentRoot /var/www/perpustakaan-qa/public
    DirectoryIndex index.php

    <Directory /var/www/perpustakaan-qa/public>
        Options +FollowSymLinks -Indexes
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/perpustakaan-qa-error.log
    CustomLog ${APACHE_LOG_DIR}/perpustakaan-qa-access.log combined
</VirtualHost>
```

Use the PHP handler already configured for your Apache installation. If
production defines a PHP-FPM `FilesMatch`/`SetHandler` block inside its virtual
host, add the corresponding handler to this QA vhost, selecting the matching
PHP version (or a separate QA pool). If mod_php or a global FPM handler already
handles all vhosts, no per-vhost handler block is needed.

```sh
sudo a2enmod rewrite
sudo a2enconf perpustakaan-qa-listen
sudo a2ensite perpustakaan-qa.conf
sudo apache2ctl configtest
```

Only after `Syntax OK`:

```sh
sudo systemctl reload apache2
```

Create the QA Nginx site:

```sh
sudo nano /etc/nginx/sites-available/perpustakaan-qa
```

```nginx
server {
    listen 80;
    server_name qa.example.com;

    access_log /var/log/nginx/perpustakaan-qa-access.log;
    error_log /var/log/nginx/perpustakaan-qa-error.log;

    location / {
        proxy_pass http://127.0.0.1:8091;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $remote_addr;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header X-Forwarded-Port $server_port;
    }
}
```

The backend is bound to loopback. Nginx preserves the requested hostname and
sets the forwarded scheme, which this app uses to detect HTTPS. This example
assumes Nginx receives requests directly; keep your existing trusted upstream
proxy/CDN configuration if one sits in front of it.
[Nginx proxy headers](https://nginx.org/en/docs/http/ngx_http_proxy_module.html#proxy_set_header),
[Apache virtual hosts](https://httpd.apache.org/docs/2.4/vhosts/name-based.html).

Continue at step 8.

## 7B. If production uses Nginx directly with PHP-FPM

Use this branch instead of 7A. Inspect the installed socket and pool configuration:

```sh
ls -l /run/php/
```

Create `/etc/nginx/sites-available/perpustakaan-qa`:

```nginx
server {
    listen 80;
    server_name qa.example.com;
    root /var/www/perpustakaan-qa/public;
    index index.php;

    access_log /var/log/nginx/perpustakaan-qa-access.log;
    error_log /var/log/nginx/perpustakaan-qa-error.log;

    location / {
        try_files $uri $uri/ /index.php$is_args$args;
    }

    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_param HTTP_PROXY "";
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }

    location ~ \.php(?:/|$) {
        return 404;
    }

    location ~ /\.(?!well-known(?:/|$)) {
        deny all;
    }
}
```

Replace `php8.4-fpm.sock` with the actual socket for the intended PHP version or
QA pool. The Nginx account needs permission to connect to it. If the existing
pool injects production-specific environment variables, use a QA-specific pool
with its own socket and QA configuration before serving requests.

## 8. Enable Nginx and configure HTTPS

For either branch:

```sh
sudo ln -s /etc/nginx/sites-available/perpustakaan-qa /etc/nginx/sites-enabled/perpustakaan-qa
sudo nginx -t
```

Only after the configuration test succeeds:

```sh
sudo systemctl reload nginx
curl -I -H 'Host: qa.example.com' http://127.0.0.1/login
```

Use the server's existing Certbot installation for the new hostname:

```sh
sudo certbot --nginx -d qa.example.com --redirect
sudo nginx -t
```

The hostname must resolve to this server, with ports 80/443 reachable. If
Certbot is not installed, follow the instructions for your actual Linux
distribution and Nginx at [Certbot](https://certbot.eff.org/instructions).

After HTTPS works, edit the QA `.env` and set:

```dotenv
app.forceGlobalSecureRequests=true
```

For Apache proxying, retain the forwarded scheme headers in the TLS server
block. For direct FPM, the standard `fastcgi_params` must provide
`HTTPS $https if_not_empty`; verify your distribution's include contains that
setting. CodeIgniter must recognize the HTTPS connection to avoid redirect loops.

## 9. Verify the deployed QA application

From your Mac or the VPS:

```sh
curl -I https://qa.example.com/login
curl -I https://qa.example.com/.env
```

Expect a successful login-page response and HTTP 403/404 for `.env`. In a browser:

1. Open `https://qa.example.com/login` and log in with the synthetic QA admin.
2. Find a QA-only seed book and compare its ID with the QA Supabase project,
   confirming this web deployment uses the intended backend before writing.
3. Borrow and return a QA seed/test book; verify history and restored availability.
4. Log out, then check that the production hostname still works normally.

For failures, inspect the QA Nginx logs, Apache QA error log when applicable,
the matching PHP-FPM service logs when applicable, and
`/var/www/perpustakaan-qa/writable/logs/`.

## 10. Redeploy QA manually

These instructions apply only to the legacy checkout. Once the managed release
layout is initialized, deploy with [the QA release pipeline](QA_RELEASE_CD.md)
and use its conditional rollback. Do not modify an active release with Git.

From a clean QA checkout, record the current release, then select the next
CI-passed commit:

```sh
cd /var/www/perpustakaan-qa
git status --short
git rev-parse HEAD
git fetch origin
git checkout --detach NEXT_TESTED_COMMIT_SHA
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
```

Apply any new reviewed QA database migrations before the code that requires
them. Preserve the server's ignored `.env` and existing `writable/` directory.
If installed, reload the PHP handler actually serving the site: Apache for
mod_php, or the matching PHP-FPM service for FPM. Test any changed server
configuration before reloading it. Nginx needs a reload when its configuration
changes. Confirm the QA login and lifecycle again after the release.

A previous compatible commit can be selected in the same way for application
rollback. Application rollback does not reverse database changes.

## 11. Connect this to CD afterward

The original CI workflow still tests temporary runner applications. The exact
hosted QA origin is now allowed: `https://perpus-qa.sekolahbinekas.sch.id`.
Run `npm run test:qa:hosted` to validate that deployment, or use the manual
**QA hosted validation** workflow. See [the hosted validation steps](HOSTED_QA_VALIDATION.md)
for credentials, test selection, reports and the current release-evidence limits.

Release packaging and automatic QA deployment are now implemented in `QA CI`,
with the VPS/GitHub enablement steps in [QA release CD](QA_RELEASE_CD.md).
Production promotion and approval remain future work.
