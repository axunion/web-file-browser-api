# Web File Browser API

A security-first, framework-free PHP API for managing files: list, upload, rename, move, and delete (to trash).

## Requirements

- PHP 8.2+ with `fileinfo` (`intl` and `mbstring` recommended for Unicode filename handling)
- Apache with `.htaccess` overrides and `mod_rewrite` enabled (`AllowOverride All`),
  so every request reaches `index.php`

## API

All endpoints return JSON with a `status` field (`success` or `error`).

| Method | Path | Description |
|--------|------|-------------|
| GET | `/list` | List directory contents |
| POST | `/upload` | Upload a single file |
| POST | `/upload-images` | Upload a batch of images |
| POST | `/rename` | Rename a file or directory |
| POST | `/move` | Move a file or directory |
| POST | `/delete` | Move a file or directory to trash |

- Spec: [`docs/openapi.yaml`](docs/openapi.yaml) (viewable in [Swagger Editor](https://editor.swagger.io/))
- Frontend guide with `fetch()` examples, limits, and allowed types: [`docs/api-usage.md`](docs/api-usage.md)

## Deployment

Only the front controller is inside the document root; code, configuration, and stored
files live outside it, so nothing uploaded is reachable by URL.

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
`SRC_DIR`), move `data/` and `trash/` into `APP_DIR/storage/`, and carry `api_key` and
`cors_allowed_origin` over from `src/config.local.php` into `config.php`. The old
`config.local.php` is no longer read, so a key left only there turns authentication
off. Files left under `PUBLIC_DIR` are no longer used by the API and are only kept
unreachable by `public/.htaccess`.

### Configuration

Copy `config.example.php` to `APP_DIR/config.php` on the server (it is gitignored and
never deployed):

```php
<?php

declare(strict_types=1);

return [
    'data_dir'            => __DIR__ . '/storage/data',
    'trash_dir'           => __DIR__ . '/storage/trash',
    // 'api_key'          => '', // set a long random value, e.g. bin2hex(random_bytes(32))
    'cors_allowed_origin' => 'https://example.com', // default: '*'
];
```

- `data_dir`, `trash_dir`: required. If either is missing or not a directory, or the two
  are the same directory or nested, every request fails with 500.
- `api_key`: when set, every request must send it in the `X-Api-Key` header (CORS
  preflight is exempt), or the API returns 401. The `API_KEY` environment variable takes
  precedence. With no key, authentication is disabled.
- `cors_allowed_origin`: value of `Access-Control-Allow-Origin`.

## Development

```bash
php test/run-all.php                                             # Unit tests
php test-api/run-all.php                                         # API tests (starts its own server)
composer install && vendor/bin/phpstan analyse --memory-limit=512M  # PHPStan level 8
```

Individual API tests can also be run directly, e.g. `php test-api/upload.test.php`.
They load `test-api/config.php` through the `APP_CONFIG` environment variable and store
files under `test-api/storage/`, so a local `config.php` never affects them.

To run the API locally, the repository root acts as `APP_DIR`: copy `config.example.php`
to `config.php`, then `php -S localhost:8000 -t public public/index.php`.
