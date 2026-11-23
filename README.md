# Web File Browser API

A security-first, framework-free PHP file store: list, rename, move, and delete (to trash).
It runs on shared hosting behind a Cloudflare Worker, which signs every request; see
[`docs/architecture.md`](docs/architecture.md). Uploads and downloads return as signed URLs
in phase 3 of that design.

## Requirements

- PHP 8.2+ with `fileinfo` (`intl` and `mbstring` recommended for Unicode filename handling)
- Apache with `.htaccess` overrides and `mod_rewrite` enabled (`AllowOverride All`:
  `LimitRequestBody` in `public/.htaccess` needs it), so every request reaches
  `index.php`

## API

Every endpoint is a Worker-signed `POST` with a JSON body and returns JSON with a
`status` field (`success` or `error`).

| Path | Description |
|------|-------------|
| `/list` | List directory contents |
| `/rename` | Rename a file or directory |
| `/move` | Move a file or directory |
| `/delete` | Move a file or directory to trash |

- Spec: [`docs/openapi.yaml`](docs/openapi.yaml) (viewable in [Swagger Editor](https://editor.swagger.io/))
- Worker guide with the signing scheme and examples: [`docs/api-usage.md`](docs/api-usage.md)

## Deployment

Only the front controller is inside the document root; code, configuration, and stored
files live outside it, so no stored file is reachable by URL.

```
APP_DIR/            outside the document root
  src/              deployed from src/
  config.php        placed by hand (see Configuration)
  storage/data/     created by hand, writable by the web server
  storage/trash/    created by hand, writable by the web server
PUBLIC_DIR/         deployed from public/; the API is served at its URL
  index.php
  app-path.php      generated at deploy
  .htaccess
```

Pushing to `main` deploys via FTP (GitHub Actions) after tests pass. Required repository
secrets: `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`, `APP_DIR` and `PUBLIC_DIR` (FTP
paths, each ending in `/`), and `APP_RELATIVE_PATH` (the filesystem path from
`PUBLIC_DIR` to `APP_DIR`, e.g. `../../app`). A manual dry run is available under
**Actions → Deploy → Run workflow**.

When moving from the earlier layout (`PUBLIC_DIR/api/`, `PUBLIC_DIR/data/`,
`SRC_DIR`), do it in this order, since the old endpoints still run with their old
optional API key if anything makes them reachable:

1. Move `PUBLIC_DIR/data/` and `PUBLIC_DIR/trash/` into `APP_DIR/storage/`.
2. Delete `PUBLIC_DIR/api/` and the old `SRC_DIR`.
3. Check that `<PUBLIC_DIR URL>/api/list/` answers with this API's JSON 404.

Only then remove `src/config.local.php` if it is still on the server; nothing reads it
any more.

### Configuration

Copy `config.example.php` to `APP_DIR/config.php` on the server (it is gitignored and
never deployed):

```php
<?php

declare(strict_types=1);

return [
    'data_dir'      => __DIR__ . '/storage/data',
    'trash_dir'     => __DIR__ . '/storage/trash',
    'worker_secret' => '', // e.g. bin2hex(random_bytes(32))
    'url_secret'    => '', // a second, different value
];
```

- `data_dir`, `trash_dir`: required. If either is missing or not a directory, or the two
  are the same directory or nested, every request fails with 500.
- `worker_secret`, `url_secret`: required, at least 32 characters, and different from each
  other; until they are, every request fails with 500. The Worker holds the same values
  (`docs/api-usage.md`): `worker_secret` signs its requests, and `url_secret` will sign
  browser-facing URLs from phase 3.

## Development

```bash
php test/run-all.php                                             # Unit tests
php test-api/run-all.php                                         # API tests (starts its own server)
composer install && vendor/bin/phpstan analyse --memory-limit=512M  # PHPStan level 8
```

Individual API tests can also be run directly, e.g. `php test-api/rename.test.php`.
They load `test-api/config.php` through the `APP_CONFIG` environment variable and store
files under `test-api/storage/`, so a local `config.php` never affects them.

To run the API locally, the repository root acts as `APP_DIR`: copy `config.example.php`
to `config.php`, then `php -S localhost:8000 -t public public/index.php`.
