# Configure PHP 8.4 for QA on this VPS

The prerequisite results show Ubuntu 22.04, Apache with `php_module`, PHP 8.4
CLI already installed, no PHP 8.4-FPM, and no `setfacl`. The QA vhosts currently
use `/var/www/perpustakaan-sd-binekas-qa/public` with no explicit FPM handler.

Use a dedicated PHP 8.4-FPM pool for QA and keep the existing Apache PHP module
for the other vhosts. The deployment helper now uses `/usr/bin/php8.4` explicitly;
the server-wide `/usr/bin/php` default can remain PHP 8.2. Apache supports routing
PHP requests to a Unix socket through a vhost handler. See the
[Apache handler example](https://httpd.apache.org/docs/2.4/mod/mod_proxy_fcgi.html#examples).

All commands below run on the **VPS**, logged in as `perpus`. Keep
`QA_CD_ENABLED` disabled. Complete this before step 3 of
[the release deployment guide](QA_RELEASE_CD.md).

## 1. Install ACL and PHP 8.4-FPM dependencies

Your APT output already shows the configured PHP repository provides these
packages; adding another repository is unnecessary.

```sh
sudo apt-get update
sudo apt-get --simulate install --no-install-recommends acl php8.4-cli php8.4-fpm php8.4-intl php8.4-mbstring php8.4-curl php8.4-xml php8.4-zip
```

Review the proposed packages. If APT proposes removing Apache or PHP versions
used by other sites, stop and review that output before installing. Otherwise:

```sh
sudo apt-get install --no-install-recommends acl php8.4-cli php8.4-fpm php8.4-intl php8.4-mbstring php8.4-curl php8.4-xml php8.4-zip
command -v setfacl
/usr/bin/php8.4 -v
/usr/bin/php8.4 -r 'foreach (["intl","mbstring","curl","fileinfo","openssl"] as $e) { echo $e,": ",extension_loaded($e) ? "yes" : "NO",PHP_EOL; }'
```

Expect a `setfacl` path, PHP 8.4.x, and `yes` for every extension. Install specific
CLI/FPM packages as above; keep the existing Apache PHP module and global CLI
alternative. Do not enable the packaged `php8.4-fpm` Apache configuration globally.
The explicit QA vhost handler below provides the routing.

## 2. Create the QA FPM pool

```sh
sudo nano /etc/php/8.4/fpm/pool.d/perpus-qa.conf
```

If that file already exists, review it before replacing it. For a new file, paste:

```ini
[perpus-qa]
user = www-data
group = www-data
listen = /run/php/perpus-qa-php84.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 4
pm.process_idle_timeout = 10s
pm.max_requests = 500
clear_env = yes
security.limit_extensions = .php
catch_workers_output = yes
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[date.timezone] = Asia/Jakarta
php_admin_flag[opcache.enable] = off
php_admin_value[realpath_cache_size] = 0
```

This matches the versioned [pool template](../scripts/cd/config/perpus-qa-fpm.conf).
The small `ondemand` pool starts workers as needed; tune its limit later if QA
load requires it. Per-pool PHP settings are supported by
[PHP-FPM](https://www.php.net/manual/en/install.fpm.configuration.php).

The two cache settings are deliberate for QA: switching the release symlink must
be observed immediately by FPM workers even though CD restarts only Apache.
OPcache is disabled in this pool and its realpath cache size is zero. These trade
performance for predictable QA release changes. A PHP realpath cache can retain
an old symlink target across requests; see the
[PHP cache documentation](https://www.php.net/manual/en/ini.core.php#ini.realpath-cache-size)
and [OPcache settings](https://www.php.net/manual/en/opcache.configuration.php#ini.opcache.enable).
Do not remove these overrides without adding an equivalent FPM refresh strategy.

Validate and start the FPM service:

```sh
sudo /usr/sbin/php-fpm8.4 -t
sudo systemctl enable --now php8.4-fpm
sudo systemctl restart php8.4-fpm
sudo systemctl status php8.4-fpm --no-pager
sudo ls -l /run/php/perpus-qa-php84.sock
```

Continue only if validation succeeds, the service is active, and the QA socket
exists. The socket should belong to `www-data:www-data` with mode `srw-rw----`.
No existing PHP 8.4-FPM service was installed in your reported output; this starts
the new service and pool. Future FPM configuration changes need an FPM restart.

## 3. Back up the two QA vhosts

Record the backup path printed below; it is also used in the recovery commands.
Copying with `-L` saves the enabled symlink's actual configuration contents.

```sh
qa_vhost_backup=$(sudo mktemp -d /root/perpus-qa-before-php84-XXXXXXXX)
sudo cp -L -p /etc/apache2/sites-enabled/perpustakaan-sd-binekas-qa.conf "$qa_vhost_backup/qa-http.conf"
sudo cp -L -p /etc/apache2/sites-enabled/perpustakaan-sd-binekas-qa-le-ssl.conf "$qa_vhost_backup/qa-https.conf"
printf 'QA vhost backup: %s\n' "$qa_vhost_backup"
```

## 4. Route only the QA virtual hosts to the new pool

Before enabling the proxy module, inspect enabled global configuration for any
existing FastCGI PHP mapping that would also become active:

```sh
sudo grep -R -nE 'proxy_fcgi|fcgi://|ProxyPassMatch' /etc/apache2/conf-enabled
```

No matches is an acceptable result. If this shows an enabled global PHP-FPM
handler, review it before proceeding so enabling the module does not reroute
other sites. Keep this new QA handler scoped to the two QA vhosts.

Enable Apache's FastCGI proxy module:

```sh
sudo a2enmod proxy_fcgi
sudo nano /etc/apache2/perpus-qa-php84.conf
```

Paste the following into the new include file, matching the versioned
[Apache template](../scripts/cd/config/perpus-qa-apache-php84.conf):

```apache
<FilesMatch "\.php$">
    SetHandler "proxy:unix:/run/php/perpus-qa-php84.sock|fcgi://localhost/"
</FilesMatch>
```

Edit the two **QA** vhosts:

```sh
sudo nano /etc/apache2/sites-enabled/perpustakaan-sd-binekas-qa.conf
sudo nano /etc/apache2/sites-enabled/perpustakaan-sd-binekas-qa-le-ssl.conf
```

Inside each QA `<VirtualHost ...>` block, add this line before `</VirtualHost>`:

```apache
Include /etc/apache2/perpus-qa-php84.conf
```

Keep the current document roots, directory rules, redirects and TLS settings at
this stage. In particular, preserve the Let's Encrypt include in the HTTPS file.
The change to `current/public` comes later, after bootstrapping the release layout.
Only these two QA vhosts should include the new PHP handler.

Test the Apache configuration:

```sh
sudo apache2ctl configtest
```

Only after it reports `Syntax OK`, apply it using your supplied service command:

```sh
sudo systemctl restart apache2
```

This restart briefly affects the other Apache-hosted sites. Their vhost PHP
configuration remains unchanged. Keep the existing `php_module` enabled.

## 5. Verify the actual QA web PHP runtime

Create a temporary probe in the **current legacy QA document root**. It exposes
only version, SAPI, required-extension availability and the two cache settings.
It does not display environment values, credentials or `phpinfo()`.

```sh
qa_php_probe=$(mktemp --suffix=.php /var/www/perpustakaan-sd-binekas-qa/public/qa-runtime-XXXXXXXX)
cat > "$qa_php_probe" <<'PHP'
<?php
header('Content-Type: application/json');
header('Cache-Control: no-store');
$extensions = [];
foreach (['intl', 'mbstring', 'curl', 'fileinfo', 'openssl'] as $name) {
    $extensions[$name] = extension_loaded($name);
}
echo json_encode(['php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
    'sapi' => PHP_SAPI, 'extensions' => $extensions,
    'opcacheEnabled' => (bool) ini_get('opcache.enable'),
    'realpathCacheSize' => ini_get('realpath_cache_size')], JSON_PRETTY_PRINT);
PHP
chmod 644 "$qa_php_probe"
curl --fail --silent --show-error "https://perpus-qa.sekolahbinekas.sch.id/$(basename "$qa_php_probe")"
rm "$qa_php_probe"
```

Run the removal command even if the HTTP check fails. Expected response:

```json
{
    "php": "8.4",
    "sapi": "fpm-fcgi",
    "extensions": {
        "intl": true,
        "mbstring": true,
        "curl": true,
        "fileinfo": true,
        "openssl": true
    },
    "opcacheEnabled": false,
    "realpathCacheSize": "0"
}
```

Also open QA's login page and an existing uploaded image, and check that the
production login page still works. If the probe returns 503, check the FPM
service/socket and QA Apache error log. If it still reports another PHP version
or SAPI, inspect the include placement and any more-specific PHP handler rules.

## 6. Continue the release deployment setup

The repository change selecting `/usr/bin/php8.4` must be committed/pushed and
included in the reviewed checkout used for step 3 of the release guide. Once the
probe and prerequisite checks pass, continue with **step 3: bootstrap the release
layout**, then **step 4: change both QA roots to `current/public`**. Preserve the
new PHP handler includes when changing those roots. Leave CD disabled until all
SSH/server/GitHub setup in that guide is complete.

If bootstrap has already installed an older helper, update its reviewed copy as
administrator after fetching the new code in the legacy checkout:

```sh
cd /var/www/perpustakaan-sd-binekas-qa
sudo install -o root -g root -m 644 scripts/cd/qa_deploy.py /usr/local/lib/perpus-qa/qa_deploy.py
```

For a fresh bootstrap, the updated helper is installed automatically. No new
FPM sudoers permission is needed for this cache-disabled QA pool: CD retains
the original narrow Apache restart permission.

## Recovery before proceeding

If QA fails after the handler change, restore the two saved QA vhost contents.
Use the backup path recorded in step 3; set `qa_vhost_backup` again if this is a
new SSH session:

```sh
sudo cp -p "$qa_vhost_backup/qa-http.conf" /etc/apache2/sites-enabled/perpustakaan-sd-binekas-qa.conf
sudo cp -p "$qa_vhost_backup/qa-https.conf" /etc/apache2/sites-enabled/perpustakaan-sd-binekas-qa-le-ssl.conf
sudo apache2ctl configtest
```

If syntax validation succeeds, restart Apache and verify the original QA login:

```sh
sudo systemctl restart apache2
```

The unused FPM pool/include can remain for troubleshooting; no global PHP module
switch or CLI alternative change is required for recovery.

The deployment helper's explicit CLI selection and version rejection passed all
15 Python deployment tests. The pool syntax also passed local PHP-FPM validation
with macOS account names substituted for Linux's `www-data`. The actual VPS pool,
Apache configuration and HTTP runtime still require the checks above; no server
configuration has been executed by this local implementation work.
