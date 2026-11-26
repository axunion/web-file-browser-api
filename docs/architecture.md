# Architecture

This document records the design and the reasoning behind it; `docs/openapi.yaml` is
the endpoint contract.

## Context

This API is a file store for applications that have their own backend. The backend
signs users in and decides who may do what; this API trusts only that backend, which
proves itself with an API key, and the short-lived URLs the API issues to it. All users
of one deployment share one file space. It runs on ordinary shared hosting (Apache,
PHP, FTP deploy) and uses no third-party runtime library.

```
Browser ──sign-in──▶ Your backend (who may do what)
   │                     │ Authorization: Bearer <api_key>
   │                     ▼
   └── signed URLs ──▶ This API (check key or signature, execute)
```

The shape is the one object stores use (an access key plus presigned URLs), so any
backend can integrate with an HTTP client and no signing code:

- The browser never holds a credential for this API, so XSS in the app cannot leak one,
  and there is no login, session, or rate-limit state to run here.
- File bytes go directly between browser and this server through signed URLs, so the
  backend carries no large bodies (a Cloudflare Worker, for one, caps request bodies)
  and does no streaming.
- The API both issues and verifies signed URLs, so their format is internal and their
  key never leaves the server.

## Server layout

```
APP_DIR/
  src/
  public/                 document root
    index.php             the only PHP entry point; loads ../src and routes
    .htaccess             routes every request to index.php
  config.php              api_key and options (not in git, not deployed)
  storage/                beside config.php, created on first request
    data/                 user files
    trash/                soft-deleted files
```

- As long as `APP_DIR` lies outside every document root (below), nothing a user
  uploads is reachable by URL: every byte is served by PHP after a signature check.
- Storage is always `storage/` beside `config.php`, so no path is configurable. Missing
  directories are created owner-only (0700); if they can't be, aren't writable, or one
  is reachable through the other, every request fails with 500.
- `APP_DIR` must lie outside every document root on the host: anything under one would
  let Apache serve `config.php` and stored files directly, and run an uploaded `x.php`.
  The API can see only the document root of the virtual host serving it
  (`DOCUMENT_ROOT`; a missing or empty one counts as containing everything): if
  `config.php` resolves inside it, every request fails with 500 before storage is
  created, and if storage resolves inside it, every request fails with 500. Another
  virtual host or an `Alias` that maps `APP_DIR` is beyond what the API can check.
  There, only as defense in depth, `src/.htaccess` and the `storage/.htaccess` the API
  writes deny `src/` and `storage/` (`Require all denied`), and only where that host
  honors `.htaccess` (`AllowOverride AuthConfig`); nothing covers `config.php`, which
  leaks `api_key` wherever it is served as text.
- Deploy uploads `src/` and `public/` to `APP_DIR` over FTP. `config.php` is placed on
  the server by hand once, so the key never goes through GitHub or the deploy workflow
  (place it over SFTP or the host's file manager where possible, not plain FTP).

### `config.php`

```php
<?php

declare(strict_types=1);

return [
    'api_key'       => '...', // required
    'upload_origin' => 'https://app.example.com', // optional: CORS origin for /upload
];
```

`api_key` is at least 32 printable ASCII characters without spaces
(`bin2hex(random_bytes(32))`, for one). If it is missing or invalid, or `upload_origin`
is a string that isn't an origin, every request fails with 500 and nothing is executed.
An `upload_origin` that isn't a non-empty string counts as unset.

## Endpoints

| Endpoint | Caller | Auth | Purpose |
|---|---|---|---|
| `POST /list` | backend | API key | list a directory (or `.trash/…`) |
| `POST /rename` | backend | API key | rename in place; conflict is an error |
| `POST /move` | backend | API key | move; conflicts get a `_N` suffix |
| `POST /delete` | backend | API key | move to trash; conflicts get a `_N` suffix |
| `POST /url` | backend | API key | issue a signed URL for `/file` or `/upload` |
| `GET /file` | browser | signed URL | download or display one file |
| `POST /upload` | browser | signed URL | upload one file |

Management endpoints take a JSON body (`Content-Type: application/json`) and return JSON.
They send no CORS headers, so a browser cannot read their responses.

There is one upload endpoint: a batch is several signed URLs, one per file, uploaded in
parallel. The MIME allowlist covers images (HEIC/HEIF included), PDF, video, audio, and
zip; the backend narrows it per URL if it needs to (`types` below).

## API key (backend → API)

Every management request sends `Authorization: Bearer <api_key>` (scheme
case-insensitive). The API compares the token with `hash_equals` and rejects anything
else with 401, without saying why. The key is checked before the API reads the body; a
body over 64 KiB then gets 413.

A Bearer token is valid on every request that carries it, so it is only as safe as the
channel:

- the backend calls `https://` and refuses redirects (`.htaccess` would redirect an
  `http://` request, after the key has already gone out);
- every deployment (production, staging) has its own `api_key`.

Under CGI/FastCGI, Apache doesn't pass `Authorization` to PHP; `public/.htaccess` copies
it into the environment, where PHP sees it as `REDIRECT_HTTP_AUTHORIZATION`.

## Signed URLs (browser → API)

`POST /url` takes `endpoint` (`file` or `upload`), `path`, an optional `expires_in`
(seconds), and for uploads optional `max_size` and `types`. It returns `method`, `url`
(relative to the API base URL, so it stays right behind a proxy or under a
subdirectory), and `expires_at`. Path traversal and control characters are refused when
the URL is issued; the target itself is checked when the URL is used.

`sig` is lowercase hex `HMAC-SHA256(url_key, canonical)`, where `url_key` is
`HMAC-SHA256(api_key, "signed-url")`. Deriving it keeps configuration to one secret,
and changing `api_key` revokes every issued URL. Every other parameter is part of the
canonical string, so none can be changed. `path` is compared in its decoded UTF-8 form.
A signed value containing a control character is rejected (401) before verification,
since canonical lines are joined with `\n`. DEL (0x7F) is not a control character for
this check, because filenames may contain it.

**Download** — `GET /file?path=<path>&exp=<unix>&sig=<hex>`

```
canonical = "GET\n/file\n" + path + "\n" + exp
```

- `exp` must be in the future and at most 24 hours ahead (default 1 hour, long enough
  to play a video through).
- `path` may start with `.trash/`, as in `/list`.
- Supports a single `bytes=` `Range` (206) for media seeking; a malformed or
  multi-range header gets the whole file, and a range outside it gets 416. HEAD is not
  supported.
- Dot-names (such as the `.seq_lock` files) are never served, and the final path is
  resolved with `realpath()` so a symlink cannot lead outside storage.
- Response headers: `Content-Type` from `finfo`, `X-Content-Type-Options: nosniff`,
  `Content-Security-Policy: sandbox; default-src 'none'`,
  `Cross-Origin-Resource-Policy: cross-origin` (the app embeds files from another
  origin), `Cache-Control: private, max-age=<seconds until exp>`, and `Content-Disposition`
  `inline` for image, video, audio, and PDF, `attachment` for everything else.

**Upload** — `POST /upload?path=<dir>&exp=<unix>&max=<bytes>&types=<list>&sig=<hex>`

```
canonical = "POST\n/upload\n" + path + "\n" + exp + "\n" + max + "\n" + types
```

- `path` is the target directory. The body is `multipart/form-data` with one `file`
  field, so the browser sends it as a simple request without a preflight.
- `exp` is at most 15 minutes ahead (the default). PHP runs only after the whole body
  has arrived, so `exp` is checked when the transfer ends, not when it starts: the
  lifetime must cover the transfer, and a slow connection can't send a 100 MiB file
  within 15 minutes (about 1 Mbps is the floor).
- `max` caps the size at or below the server limit (100 MiB); `types` is a comma-separated
  subset of the allowlist, or empty for the whole allowlist. Both are validated when
  issued and again on upload.
- A URL can be used any number of times until `exp`, as with object-store presigned
  URLs; each use stores a new file (a conflict gets a `_N` suffix, never an overwrite).
  Single use would need a server-side nonce store.
- Accepted risk: the backend can't cap how much one URL stores. Its holder can upload
  files of up to `max` bytes again and again until `exp`, bounded only by bandwidth
  times lifetime, into the one file space every user shares. Backends limit this with
  a short `expires_in` and a narrow `max_size`, and by issuing URLs only to users they
  trust with that much storage.
- The target directory is resolved with `realpath()` and must stay inside the data
  directory, so a symlink cannot redirect an upload.
- `public/.htaccess` sets one `LimitRequestBody` of about 101 MiB for every request,
  and PHP's `upload_max_filesize` and `post_max_size` must allow as much. A management
  body over 64 KiB is refused with 413, but only after PHP has received it.
- Accepted risk: PHP receives a whole request body (writing a multipart one to its temp
  directory) before any PHP code runs, so any request, even unauthenticated, can make
  the server receive up to 101 MiB before the 401. Apache cannot check a signature, and
  the design has no rate limiting.
- When `upload_origin` is set, responses carry `Access-Control-Allow-Origin:
  <upload_origin>` and `Vary: Origin` so the app can read the stored filename.

## Responses and errors

Every response sets `X-Content-Type-Options: nosniff`; JSON responses also set
`Cache-Control: no-store` and `Content-Security-Policy: default-src 'none';
frame-ancestors 'none'`. Status codes: 200/206 success, 400 invalid input, 401 missing
or wrong API key or a bad or expired signed URL, 404 unknown path or file not found, 405
wrong method, 413 body or file too large, 416 Range outside the file, 500 configuration
or unexpected error. Error messages never contain filesystem paths.
