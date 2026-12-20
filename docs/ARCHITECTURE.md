# Architecture (for contributors)

LiteBase is deliberately tiny: **no Composer, no framework, no build step.**

```
src/index.php   routing, API, auth, rules compiler, files, OTP, settings, realtime, logging
src/admin.html  admin panel (vanilla JS, inline CSS, RTL)
src/docs.html   in-app documentation fragment, fetched on demand by the panel
src/.htaccess   rewrites everything that is not a file to index.php, passes Authorization, blocks dot-paths
src/.user.ini   enable_post_data_reading=Off (+ larger limits) so multipart bodies are parsed by LiteBase
```

## Request flow
`index.php` → `lbDataDir()` (finds/creates the data dir) → security headers → path parsing (optional `/f/<folder>` prefix → `$GLOBALS['FOLDER']`) → non-`/api` paths serve `admin.html` → `installLogging()` (error handler + shutdown logger) → `reqBody()` (JSON / urlencoded / manual multipart) → `route()`.

## Data directory
`app.db` (SQLite), `.secret` (HMAC key for JWTs), `logs/app-YYYY-MM-DD.log` (NDJSON), `storage/<collectionId>/<recordId>/…`, `.htaccess` (deny), `INITIAL_ADMIN.txt` (until the first password change).

## Tables
`_collections` (schema as JSON + rules + `folder` + `options`), `_superusers`, `_folders`, `_settings` (one JSON row), `_otps`, `_clients` + `_events` (realtime), `_throttle` (rate limits), `_logs` (legacy, unused). Each collection is a real table (`<folder>__<name>` inside a folder). Migrations run in `dbInit()` guarded by `PRAGMA user_version`.

## Key functions
| Function | Purpose |
|---|---|
| `compile()` | translates a PocketBase filter/rule into parameterised SQLite SQL (never string-concatenates values) |
| `rule()` / `scopedAuth()` | evaluates API rules; users of one folder are guests in every other folder |
| `validate()` | per-field validation + normalisation; returns PocketBase-style error objects |
| `fmt()` / `applyFields()` | record output, `expand`, `fields` |
| `authFromToken()` | JWT verification, token-key revocation, restricted "must change password" state |
| `otpRequest()` / `otpAuth()` | OTP flows incl. sign-up (`otpCreateUser()`) |
| `smsSend()` / `baleSend()` / `sendMail()` | delivery with logging and provider fallback |
| `logEvent()` | file logger (works without the database) |

## Adding a field type
1. Add it to `FTYPES` and (if it has options) normalise them in `saveCollection()`.
2. Add a `case` in `validate()`.
3. Map the SQL type in `syncTable()` if it is not TEXT.
4. Admin panel: `TY` map, field-row extras in `colEditor()`, input in `recForm()`.
5. API Preview (`apiDocs()`): sample value + type label. Document it in `docs.html` and `docs/`.

## Conventions
PHP 8.0 syntax only; every SQL value is a bound parameter; every identifier is validated and quoted with `q()`; user-controlled strings are escaped with `esc()` in the panel; never log secrets (extend `logSanitize()`).
