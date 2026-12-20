# Contributing to LiteBase

Thanks for helping! Bug reports, docs, translations and code are all welcome.

## Ground rules
- **Security problems:** do not open a public issue — see [SECURITY.md](SECURITY.md).
- Be kind: [Code of Conduct](CODE_OF_CONDUCT.md).
- One topic per pull request; describe *why*, not only *what*.

## Development setup
```bash
git clone https://github.com/YOUR_GITHUB_USERNAME/litebase.git && cd litebase
docker compose up --build              # http://localhost:8080  (sources are mounted read-only; edit src/ and refresh)
docker compose exec litebase cat /data/INITIAL_ADMIN.txt
```
Without Docker: any Apache + PHP 8.0+ with `pdo_sqlite` and `.htaccess` enabled, pointing at `src/`.

## Checks before you open a PR
```bash
php -l src/index.php          # syntax (run with the lowest PHP you can: 8.0)
node scripts/check-js.js      # admin.html script syntax
python3 scripts/check-docs.py # docs.html structure
bash tests/smoke.sh http://localhost:8080
```
CI runs the same on PHP 8.0–8.3.

## Code conventions
- No dependencies, no build step, **PHP 8.0 syntax only** (no enums, `readonly`, `array_is_list` …).
- Every SQL **value** is a bound parameter; every SQL **identifier** is validated and quoted via `q()`.
- In the admin panel escape every dynamic string with `esc()`.
- Never log secrets — extend `logSanitize()` when adding sensitive keys.
- Keep PocketBase compatibility: same endpoints, same JSON shapes, same error `message`/`code` where PocketBase has them. Extensions are documented as such.
- Update `CHANGELOG.md`, the in-app `docs.html` and the relevant file in `docs/`. For a new field type follow [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md#adding-a-field-type).

## Translations
The admin panel and `src/docs.html` are Persian. English (or any language) translations are welcome: open an issue first so work is not duplicated.

## Releasing (maintainers)
1. Bump `VERSION` in `src/index.php` and `CHANGELOG.md`.
2. `git tag v1.3.0 && git push --tags` — the *Release* workflow builds `litebase-v1.3.0.zip` and publishes it (tags with a `-` suffix, e.g. `v1.3.0-beta.1`, are marked pre-release).
