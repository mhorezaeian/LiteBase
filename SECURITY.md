# Security Policy

## Supported versions
Only the latest release receives security fixes while the project is in beta.

## Reporting a vulnerability
**Please do not open a public issue for security problems.**

Use GitHub's private reporting: **Security → Report a vulnerability** on this repository.
Include the version (`/api/health` shows it), PHP/hosting details, reproduction steps and the expected impact.

You can expect an acknowledgement within a few days. Please give us a reasonable time to fix the issue before disclosing it.

## Scope
In scope: authentication/authorisation bypass, injection, file-handling flaws, data exposure, rate-limit bypass, cross-app (folder) isolation bypass, anything in `src/`.
Out of scope: vulnerabilities of your hosting/PHP, missing best practices that are documented as accepted risks in [docs/SECURITY-AUDIT.md](docs/SECURITY-AUDIT.md), social engineering, denial of service by raw traffic volume.

## Hardening checklist for operators
1. Change the first-login password immediately (it is random and stored in `INITIAL_ADMIN.txt` inside the data directory).
2. Prefer a data directory **outside** the web root (`LITEBASE_DATA_DIR`).
3. Restrict `CORS_ORIGIN` in `src/index.php` to your app's origin; use HTTPS only.
4. Review every collection's API rules; "public" means anonymous users too.
5. Behind Cloudflare/a proxy set `TRUSTED_IP_HEADER`, otherwise rate limits see one IP.
6. Back up the data directory and keep `.secret` private.
