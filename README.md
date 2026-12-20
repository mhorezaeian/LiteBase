<div align="center">

# LiteBase

**A lightweight, PocketBase-compatible backend that runs on ordinary shared hosting (cPanel).**
PHP + SQLite · no daemon, no Node, no Docker required · one folder to upload.

[![License: MIT](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)
![PHP](https://img.shields.io/badge/PHP-%E2%89%A5%208.0-777bb4)
![Status](https://img.shields.io/badge/status-beta-orange)
[![CI](https://github.com/YOUR_GITHUB_USERNAME/litebase/actions/workflows/ci.yml/badge.svg)](https://github.com/YOUR_GITHUB_USERNAME/litebase/actions/workflows/ci.yml)

[فارسی](README.fa.md) · [Install](docs/INSTALL.md) · [OTP & sign-up](docs/OTP.md) · [Compatibility](docs/COMPATIBILITY.md) · [Security](SECURITY.md)

</div>

---

## Why LiteBase?

[PocketBase](https://pocketbase.io) is great, but it is a long-running Go process — you cannot run it on typical shared/cPanel hosting.
LiteBase re-implements the most used parts of the PocketBase API as plain PHP scripts with an SQLite file, so you can give a mobile or web app a real backend on a cheap host, and keep using the **official PocketBase JavaScript and Dart SDKs**.

```js
import PocketBase from 'pocketbase';
const pb = new PocketBase('https://your-host.example/litebase');
await pb.collection('posts').getList(1, 20, { filter: 'title ~ "hello"', sort: '-created' });
```

> **Status: beta.** The core flows were designed and reviewed carefully, but the project has had limited testing on real hosts.
> Try it on non-critical projects first and please [report issues](../../issues). It is **not** a drop-in replacement for PocketBase — see [compatibility](docs/COMPATIBILITY.md).

## Features

- **Collections & fields** — base/auth collections; text, number, bool, email, **phone** (Iran, normalised to `+98…`), url, date, json, select, relation (multi + cascade delete), file.
- **API rules** — PocketBase-style filter syntax (`@request.auth.*`, `?=` operators, `:isset/:length/:lower/:each`, relation paths), per-operation rules.
- **Records API** — list/view/create/update/delete/upsert, `expand` (6 levels), `fields` (incl. `:excerpt`), `sort`, `skipTotal`, **batch**.
- **Auth** — password, refresh, e-mail verification, password reset, e-mail change, impersonate.
- **OTP login & sign-up** — one-time codes by **e-mail (Gmail/SMTP)**, **Bale (Safir)** or **any SMS provider with an HTTP API** (priority list with automatic fallback). Users can register with just a phone number and complete their profile later.
- **Files** — upload (`field+` / `field-`), protected files with short-lived tokens, safe serving headers.
- **Folders (apps)** — several isolated "apps" in one install, each with its own base URL; users of one app cannot access another app's collections.
- **Realtime** — SSE with the PocketBase protocol (see limitations).
- **Admin panel** — RTL/Persian, dark mode, visual collection & rule editor, per-collection **API Preview** with JS/Dart/cURL snippets and example responses, in-app docs.
- **Observability** — file-based log console (works even if the database is broken): every request, exception, SQL error and every e-mail/Bale/SMS delivery attempt, secrets masked.
- **Security by default** — random first-login password, hidden data directory, rate limits, security headers, hardened uploads. See [docs/SECURITY-AUDIT.md](docs/SECURITY-AUDIT.md).

## Quick start (cPanel / shared hosting)

1. Download `litebase-<version>.zip` from [Releases](../../releases) and extract it into a folder such as `public_html/litebase`.
2. In **Select PHP Version** choose PHP ≥ 8.0 and enable `pdo_sqlite`, `mbstring`, `curl`, `openssl`, `fileinfo`.
3. Open `https://your-host/litebase/`. The first-login password is random: read it from `INITIAL_ADMIN.txt` inside the hidden data directory (`.lbdata-…`, enable *Show Hidden Files* in File Manager). Email: `admin@litebase.local`.
4. Log in, set a new password (≥ 10 chars, letters + digits). The file is deleted automatically.
5. Create a folder (app) and collections, set rules, then point the PocketBase SDK to `https://your-host/litebase` (or `…/litebase/f/<folder>`).

Details, troubleshooting and nginx notes: [docs/INSTALL.md](docs/INSTALL.md).

## Quick start (Docker, for development)

```bash
docker compose up --build            # http://localhost:8080
docker compose exec litebase cat /data/INITIAL_ADMIN.txt
```

## Compatibility at a glance

| Area | Status |
|---|---|
| Records CRUD, filter, sort, expand, fields, batch | ✅ |
| Password auth, refresh, verification, reset, e-mail change | ✅ |
| OTP (e-mail, Bale, custom SMS) + OTP sign-up | ✅ (LiteBase extension for Bale/SMS/sign-up) |
| Files (upload, download, protected) | ✅ — no thumbnails / S3 |
| Realtime | ⚠️ SSE reconnects every ~25 s on shared hosting |
| OAuth2, MFA, views, hooks (JS/Go), backups, cron, collection import/export | ❌ |

Full matrix: [docs/COMPATIBILITY.md](docs/COMPATIBILITY.md).

## Documentation

| | |
|---|---|
| [Install & deploy](docs/INSTALL.md) | cPanel, nginx, Cloudflare, backups, troubleshooting |
| [OTP & sign-up](docs/OTP.md) | channels, SMS provider templates, sign-up flow, limits |
| [Compatibility](docs/COMPATIBILITY.md) | what matches PocketBase and what does not |
| [Architecture](docs/ARCHITECTURE.md) | for contributors |
| [Security audit](docs/SECURITY-AUDIT.md) | findings, fixes, accepted risks (Persian) |
| In-app guide | **📖 Docs** button in the admin panel (currently Persian) |

> The in-app guide and admin UI are currently **Persian**. English translations are very welcome — see [CONTRIBUTING.md](CONTRIBUTING.md).

## Project layout

```
src/            the application — upload this folder's contents
  index.php     API + router (single file, no dependencies)
  admin.html    admin panel (single file)
  docs.html     in-app documentation (loaded on demand)
  .htaccess  .user.ini
docs/  tests/  scripts/  .github/
```

## Limitations (please read)

SQLite allows one writer at a time and every request is a fresh PHP execution, so LiteBase suits small-to-medium apps, prototypes and projects on shared hosting. For high traffic or rock-solid realtime, run PocketBase itself on a VPS.

## Contributing

Issues and pull requests are welcome — see [CONTRIBUTING.md](CONTRIBUTING.md). Security problems: [SECURITY.md](SECURITY.md).

## License

[MIT](LICENSE). LiteBase is an independent project and is **not affiliated with or endorsed by PocketBase**; "PocketBase" is the name of its respective project. API shapes and error messages follow PocketBase's public documentation.

<div align="center">made with 💙 by <a href="https://bamamad.ir/">ba mamad</a></div>
