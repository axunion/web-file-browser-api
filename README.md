# Web File Browser API

A security-first, framework-free PHP file store: list, rename, move, delete (to trash),
upload, and download. Any backend you run (a Cloudflare Worker, a Node or PHP server, a
script) calls it with an API key and hands browsers short-lived signed URLs it issues;
see [`docs/architecture.md`](docs/architecture.md).

## Requirements

- PHP 8.2+ with `fileinfo` (`intl` and `mbstring` recommended for Unicode filename handling),
  and `upload_max_filesize` and `post_max_size` of at least 101M so 100 MiB uploads fit
  (and a `max_input_time` long enough to receive them over a slow connection)
- Apache with `.htaccess` overrides and `mod_rewrite` enabled (`AllowOverride All`:
  `LimitRequestBody` in `public/.htaccess` needs it), so every request reaches
  `index.php`
- A host that lets the document root point at `APP_DIR/public/`, with `APP_DIR` outside
  every document root on the host (no other domain or alias may serve it)

## API

Management endpoints are `POST`s with a JSON body and `Authorization: Bearer <api_key>`,
called by your backend; `/file` and `/upload` are called by browsers through URLs that
`/url` issues. Responses are JSON with a `status` field (`success` or `error`), except a
successful `/file`, which is the file itself.

| Path | Caller | Description |
|------|--------|-------------|
| `/list` | Backend | List directory contents |
| `/rename` | Backend | Rename a file or directory |
| `/move` | Backend | Move a file or directory |
| `/delete` | Backend | Move a file or directory to trash |
| `/url` | Backend | Issue a signed URL for `/file` or `/upload` |
| `/file` | Browser | Download or display one file (Range supported) |
| `/upload` | Browser | Upload one file |

- Spec: [`docs/openapi.yaml`](docs/openapi.yaml) (viewable in [Swagger Editor](https://editor.swagger.io/))
- Integration guide with examples: [`docs/api-usage.md`](docs/api-usage.md)

## Deployment

The document root is `APP_DIR/public/`; code, configuration, and stored files sit beside
it, so no stored file is reachable by URL.

```
APP_DIR/
  src/              deployed from src/
  public/           deployed from public/; point the document root here
  config.php        placed by hand (see Configuration)
  storage/          created on first request, writable by the web server
```

Pushing to `main` deploys via FTP (GitHub Actions) after tests pass. Required repository
secrets: `FTP_SERVER`, `FTP_USERNAME`, `FTP_PASSWORD`, and `APP_DIR` (FTP path, ending
in `/`). A manual dry run is available under **Actions → Deploy → Run workflow**.

When moving from the earlier layout (`PUBLIC_DIR/api/`, `PUBLIC_DIR/data/`,
`SRC_DIR`), use a new `APP_DIR` outside the old `PUBLIC_DIR` and do it in this order,
since the old endpoints still run with their old optional API key while reachable:

1. Deploy to the new `APP_DIR` and place `config.php`. Nothing serves it yet, so no
   request creates `storage/`.
2. Create `APP_DIR/storage/` and move `PUBLIC_DIR/data/` and `PUBLIC_DIR/trash/` into
   it, so that it holds `data/` and `trash/` directly.
3. Point the document root at `APP_DIR/public/`.
4. Delete `PUBLIC_DIR/api/`, the old `SRC_DIR`, and `src/config.local.php`.

The trash is now addressed as `.trash/` instead of `trash/`. Before deploying, update
every backend that builds or authorizes paths, as `docs/api-usage.md` ("Signed URLs")
describes: a check that only blocks `trash/` would let users reach the trash.

### Configuration

Copy `config.example.php` to `APP_DIR/config.php` on the server (it is gitignored and
never deployed by the workflow; use SFTP or the host's file manager if you can, since
plain FTP sends the key in cleartext):

```php
<?php

declare(strict_types=1);

return [
    'api_key'       => '', // e.g. bin2hex(random_bytes(32))
    'upload_origin' => 'https://app.example.com',
];
```

- `api_key`: required, at least 32 printable ASCII characters without spaces; until it
  is, every request fails with 500. Callers send it as
  `Authorization: Bearer <api_key>`. It also derives the key that signs URLs, so
  changing it revokes every issued URL.
- `upload_origin`: optional; the browser origin (`https://host[:port]`, no path) allowed
  to read `/upload` responses. Without it, uploads still work but the browser can't read
  the stored filename.

Files are stored in `storage/data/` and `storage/trash/` beside `config.php`, created on
the first request with owner-only permissions, together with a `storage/.htaccess` that
denies direct access. If they can't be, or `config.php` or storage is inside the
document root, every request fails with 500.

## Development

```bash
php test/run-all.php                                             # Unit tests
php test-api/run-all.php                                         # API tests (starts its own server)
composer install && vendor/bin/phpstan analyse --memory-limit=512M  # PHPStan level 8
```

Individual API tests can also be run directly, e.g. `php test-api/rename.test.php`.
They load `test-api/config.php` through the `APP_CONFIG` environment variable and store
files under `test-api/storage/` beside it, so a local `config.php` never affects them.

To run the API locally, the repository root acts as `APP_DIR`: copy `config.example.php`
to `config.php`, then `php -S localhost:8000 -t public public/index.php`.
