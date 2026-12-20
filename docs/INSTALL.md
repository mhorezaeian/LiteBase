# Installation & deployment

## Requirements
- PHP **8.0+** with `pdo_sqlite`, `mbstring`, `curl`, `openssl`, `fileinfo` (SQLite built with JSON1 — default in current builds)
- Apache with `mod_rewrite` and `.htaccess` enabled (cPanel default). nginx: see below.
- HTTPS (strongly recommended)

## cPanel step by step
1. **PHP version:** *Select PHP Version* → PHP 8.0+ → *Extensions*: tick `pdo_sqlite`, `mbstring`, `curl`, `openssl`, `fileinfo`.
2. **Upload:** extract the release zip into a folder, e.g. `public_html/litebase` (it contains `index.php`, `admin.html`, `docs.html`, `.htaccess`, `.user.ini`). Make sure hidden files were uploaded.
3. **First run:** open `https://your-host/litebase/`. LiteBase creates a hidden data directory `.lbdata-<random>` next to `index.php` and an admin account `admin@litebase.local` with a **random password**.
4. **Get the password:** File Manager → *Settings* → *Show Hidden Files* → open `.lbdata-…/INITIAL_ADMIN.txt`.
5. **Log in** and choose a new password (≥ 10 characters, letters and digits). The file is removed automatically and the admin session lasts 24 h.
6. **Settings → OTP:** configure e-mail (Gmail app password or any SMTP), Bale and/or SMS providers (optional). `appURL` is captured on first admin login; correct it if you use a proxy/CDN.

## Data directory (recommended: outside the web root)
Everything mutable lives in one directory: `app.db`, `.secret` (JWT signing key), `logs/`, `storage/` (uploads), `INITIAL_ADMIN.txt`.

| Option | How |
|---|---|
| Default | hidden random folder `.lbdata-…` next to `index.php` (blocked by `.htaccess`) |
| **Best** | create `/home/USER/litebase-data` and add to `.htaccess`: `SetEnv LITEBASE_DATA_DIR /home/USER/litebase-data` |
| Docker | `LITEBASE_DATA_DIR=/data` + a volume |

Back up this directory. Never delete `.secret` unless you want to log everyone out.

## Updating
Replace `index.php`, `admin.html`, `docs.html`, `.htaccess`, `.user.ini`. **Do not touch the data directory.** The schema migrates automatically (`PRAGMA user_version`). Check `/api/health` → `data.version`.

## Behind Cloudflare / a reverse proxy
Rate limits use the client IP. Set `TRUSTED_IP_HEADER` at the top of `index.php` (e.g. `'HTTP_CF_CONNECTING_IP'`), otherwise every visitor looks like the proxy. Only trust a header that your proxy sets and clients cannot spoof.

## CORS
`CORS_ORIGIN` (top of `index.php`) is `'*'` by default. Set it to your app's origin in production.

## nginx (untested sample)
`.htaccess` is ignored by nginx, so deny hidden paths yourself:
```nginx
location /litebase/ { try_files $uri /litebase/index.php?$query_string; }
location ~ /\.(?!well-known) { deny all; }
location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_param HTTP_AUTHORIZATION $http_authorization;
    fastcgi_pass unix:/run/php/php8.3-fpm.sock;
}
```
With nginx, keep the data directory **outside** the web root (`LITEBASE_DATA_DIR`).

## Troubleshooting
| Symptom | Fix |
|---|---|
| `PDOException: could not find driver` | enable `pdo_sqlite` (or ask your host) |
| HTTP 500 with no details | open `/api/health?diag=1` (works until the first password change) and the **Log console** |
| Cannot find the first password | `.lbdata-…/INITIAL_ADMIN.txt` — show hidden files; with `LITEBASE_DATA_DIR` it is inside that directory |
| Token not recognised | the host strips `Authorization`; keep the `.htaccess` rewrite rule that passes it |
| Multi-file uploads keep only one file | host ignored `.user.ini`; send fields as `files[]` or raise PHP limits in the hosting panel |
| E-mail goes to spam / not sent | configure SMTP (Gmail app password); check **Logs → Delivery events** |
| Realtime lags | shared hosting buffers output; expected (see compatibility) |

## Uninstall
Delete the application folder and the data directory.
