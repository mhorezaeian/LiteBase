# Changelog

All notable changes to this project are documented here.
Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) · Versioning: [SemVer](https://semver.org/).

## [1.3.0] — Unreleased (first public beta)

### Added
- **OTP sign-up**: users can register with only a phone number (or e-mail) and a one-time code; no e-mail or password required. Profile (password, e-mail) is completed later. Per-collection switch, `meta.isNew` in the response, spend caps against SMS pumping.
- `LITEBASE_DATA_DIR` environment variable: keep the data directory outside the web root.
- Dockerfile / docker-compose for local development, GitHub Actions CI and release workflow.

### Changed
- First password of a passwordless (OTP-created) account needs no old password and keeps the session; e-mail confirmation of such accounts needs the token only.

## [1.2.0]

### Added
- **`phone` field type**: validates and normalises Iranian numbers (`9171234567`, `09171234567`, `+989171234567`, Persian digits …) to `+989171234567`; optional `mobileOnly`.
- Filters on phone fields accept any input format; `identityField: "phone"` login.

## [1.1.0] — Security release

### Security
- Random one-time first-login admin password (no well-known default); legacy default is rotated on upgrade.
- Password-reset link poisoning via the `Host` header fixed (links use `appURL`).
- Hidden, randomly named data directory, dot-path deny rule, `chmod 600` for DB and secret.
- Superuser: old password required to change it, 24 h sessions, stronger password policy.
- Login brute-force limits per IP, constant-time unknown-user path.
- Account/e-mail enumeration through `filter`/`sort` on `email` closed.
- Upload hardening (executable extensions neutralised, active content never inline, temp-file cleanup).
- CSP / `X-Frame-Options` / `nosniff` / `Referrer-Policy` / HSTS headers.
- Per-target OTP/e-mail limits, realtime and anonymous-write flood limits.
- Real `UNIQUE` indexes for `unique` fields.
- See [docs/SECURITY-AUDIT.md](docs/SECURITY-AUDIT.md).

## [1.0.0]

### Added
- Collections (base/auth), field types, API rules and PocketBase-style filter syntax.
- Records API (list/view/create/update/delete/upsert/batch), `expand`, `fields`, `sort`, `skipTotal`.
- Authentication: password, refresh, verification, password reset, e-mail change, impersonate.
- OTP login via e-mail (Gmail/SMTP), Bale (Safir) and custom-HTTP SMS providers with priority fallback.
- Files: upload, `field+` / `field-`, protected files with short-lived tokens.
- Realtime (SSE), batch, multiple relations with cascade delete, relation-path rules.
- Folders (isolated apps with their own base URL), admin panel (RTL), in-app docs, file-based log console.
