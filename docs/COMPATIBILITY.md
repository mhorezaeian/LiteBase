# Compatibility with PocketBase

Legend: ✅ supported · ⚠️ partial / behaves differently · ❌ not supported · ➕ LiteBase extension.
Reference: PocketBase documentation (v0.2x/0.3x era). Error messages follow the public docs; a few validation messages were written from memory and may differ slightly — rely on `code` rather than `message`.

| Area | Status | Notes |
|---|---|---|
| Records list / view / create / update / delete | ✅ | `perPage` max 1000 (200 with `expand`) |
| Upsert (`PUT`) and `POST /api/batch` | ✅ | batch is off by default (like PocketBase); records only, no files |
| `filter` syntax | ✅ | `?` operators, `//` comments, `@now…`, `@request.*`, `:isset :length :lower :each`, single-relation paths (≤ 6) |
| `@collection.*`, multi-relation path (`tags.name`) | ❌ | |
| `expand` (≤ 6 levels), `fields` (`*`, nested, `:excerpt`), `sort` (`@random`, `@rowid`), `skipTotal` | ✅ | |
| Field types text/number/bool/email/url/date/json/select/relation/file | ✅ | no `autodate`, `editor`, `geoPoint`, `password` types |
| ➕ `phone` field (Iran) | ➕ | normalised to `+98…` |
| API rules (null / "" / expression) | ✅ | locked-rule behaviour matches PocketBase |
| Collections: base, auth | ✅ | **no view collections**, no indexes UI, no collection import/export |
| Collections API / settings API JSON shape | ⚠️ | similar, not identical; PocketBase dashboards/SDK admin helpers won't work |
| Password auth, refresh, verification, reset, e-mail change, impersonate | ✅ | single superuser account; no `username` login |
| OTP (e-mail) | ✅ | 6-digit default |
| ➕ OTP via Bale / SMS providers, OTP sign-up | ➕ | see [OTP.md](OTP.md) |
| OAuth2, MFA | ❌ | |
| Files: upload, `field+/-`, protected + file token | ✅ | no thumbnails (`?thumb` ignored), no S3, no Range requests |
| Realtime (SSE, `PB_CONNECT`, subscribe) | ⚠️ | connection ~25 s on shared hosting; may miss 1–3 s of events on reconnect |
| ➕ Folders (isolated apps, `/f/<slug>` base URL) | ➕ | |
| Hooks (JS/Go), custom routes, cron, backups API, SQL migrations | ❌ | |
| Logs | ⚠️ | file-based console instead of the SQLite logs UI |
| Admin UI | ⚠️ | different UI; RTL/Persian |

## Performance & scale
Every request is a new PHP process; SQLite has a single writer. Good for hundreds of users and modest traffic, not for heavy write loads or thousands of concurrent realtime clients.
