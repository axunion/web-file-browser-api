# Web File Browser API

A security-first, framework-free PHP file store: list, rename, move, delete (to trash),
upload, and download. It runs on shared hosting behind a Cloudflare Worker, which signs
every management request and every browser-facing URL; see
[`docs/architecture.md`](docs/architecture.md).

## Requirements

- PHP 8.2+ with `fileinfo` (`intl` and `mbstring` recommended for Unicode filename handling),
  and `upload_max_filesize` and `post_max_size` of at least 101M so 100 MiB uploads fit
  (and a `max_input_time` long enough to receive them over a slow connection)
- Apache with `.htaccess` overrides and `mod_rewrite` enabled (`AllowOverride All`:
  `LimitRequestBody` in `public/.htaccess` needs it), so every request reaches
  `index.php`

## API

Management endpoints are Worker-signed `POST`s with a JSON body; `/file` and `/upload` are
called by browsers through URLs the Worker signs. Responses are JSON with a `status` field
(`success` or `error`), except a successful `/file`, which is the file itself.

| Path | Caller | Description |
|------|--------|-------------|
| `/list` | Worker | List directory contents |
| `/rename` | Worker | Rename a file or directory |
| `/move` | Worker | Move a file or directory |
| `/delete` | Worker | Move a file or directory to trash |
| `/file` | Browser | Download or display one file (Range supported) |
| `/upload` | Browser | Upload one file; each URL works once |

- Spec: [`docs/openapi.yaml`](docs/openapi.yaml) (viewable in [Swagger Editor](https://editor.swagger.io/))
- Worker guide with the signing schemes and examples: [`docs/api-usage.md`](docs/api-usage.md)

## Deployment

Only the front controller is inside the document root; code, configuration, and stored
files live outside it, so no stored file is reachable by URL.

```
APP_DIR/            outside the document root
  src/              deployed from src/
  config.php        placed by hand (see Configuration)
  storage/data/     created by hand, writable by the web server
  storage/trash/    created by hand, writable by the web server
  storage/nonces/   created by hand, writable by the web server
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
    'nonce_dir'     => __DIR__ . '/storage/nonces',
    'upload_origin' => 'https://app.example.com',
    'worker_secret' => '', // e.g. bin2hex(random_bytes(32))
    'url_secret'    => '', // a second, different value
];
```

- `data_dir`, `trash_dir`, `nonce_dir`: required, writable by the web server. If any is
  missing or not a directory, or two are the same directory or nested, every request
  fails with 500. `nonce_dir` holds claims for used upload URLs and cleans itself up.
- `upload_origin`: required; the app's origin (`https://host[:port]`, no path), the only
  one allowed to read `/upload` responses.
- `worker_secret`, `url_secret`: required, at least 32 characters, and different from each
  other; until they are, every request fails with 500. The Worker holds the same values
  (`docs/api-usage.md`): `worker_secret` signs its requests, and `url_secret` signs
  browser-facing URLs.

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
