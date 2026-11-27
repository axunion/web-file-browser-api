# Architecture

The reasoning behind the design and the risks it accepts. Setup is in
[`README.md`](../README.md), integration in [`api-usage.md`](api-usage.md), and the
endpoint contract in [`openapi.yaml`](openapi.yaml).

## Trust model

This API is a file store for applications that have their own backend. The backend
signs users in and decides who may do what; this API trusts only that backend, which
proves itself with an API key, and the short-lived URLs the API issues to it. All users
of one deployment share one file space. It runs on ordinary shared hosting (Apache and
PHP) and uses no third-party runtime library.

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
  backend carries no large bodies (serverless platforms often cap them) and does no
  streaming.
- The API both issues and verifies signed URLs, so their format is internal and their
  key never leaves the server.
- Management endpoints send no CORS headers, so a browser cannot read their responses.

## Server layout

- Only `public/` is served. As long as `APP_DIR` lies outside every document root,
  nothing a user uploads is reachable by URL: every byte is served by PHP after a
  signature check.
- Storage is always `storage/` beside `config.php`, so no path is configurable. Missing
  directories are created owner-only (0700), since other accounts on a shared host may
  read anything wider; if they can't be, aren't writable, or one is reachable through
  the other, every request fails with 500.
- Anything under a document root could be served directly by Apache: `config.php`,
  stored files, and an uploaded `x.php`, which would run. The API can see only the
  document root of the virtual host serving it (`DOCUMENT_ROOT`; a missing or empty one
  counts as containing everything): if `config.php` or storage resolves inside it,
  every request fails with 500. Another virtual host or an `Alias` that maps `APP_DIR`
  is beyond what the API can check. There, only as defense in depth, `src/.htaccess`
  and the `storage/.htaccess` the API writes deny `src/` and `storage/`, where that host
  allows them (`AllowOverride AuthConfig`); nothing covers `config.php`, which leaks `api_key` wherever it is
  served as text.
- `config.php` is placed on the server by hand, so the key never goes through the
  repository or a deploy pipeline. Every configuration check fails closed with 500.

## Responses

Every response sets `X-Content-Type-Options: nosniff`. JSON responses also set
`Cache-Control: no-store`, so signed URLs and listings stay out of caches, and
`Content-Security-Policy: default-src 'none'; frame-ancestors 'none'`. No error message
contains a filesystem path.

## API key (backend → API)

The API compares the Bearer token with `hash_equals` and rejects anything else with
401, without saying why. The key is checked before the API reads the body.

A Bearer token is valid on every request that carries it, so it is only as safe as the
channel:

- the backend calls `https://` and refuses redirects (`.htaccess` would redirect an
  `http://` request, after the key has already gone out);
- every deployment has its own `api_key`.

## Signed URLs (browser → API)

`sig` is lowercase hex `HMAC-SHA256(url_key, canonical)`, where `url_key` is
`HMAC-SHA256(api_key, "signed-url")`. Deriving it keeps configuration to one secret,
and changing `api_key` revokes every issued URL. Every other parameter is part of the
canonical string, so none can be changed. `path` is compared in its decoded UTF-8 form.
A signed value containing a control character is rejected (401) before verification,
since canonical lines are joined with `\n`. DEL (0x7F) is not a control character for
this check, because filenames may contain it.

```
GET  /file?path=<path>&exp=<unix>&sig=<hex>
     canonical = "GET\n/file\n" + path + "\n" + exp
POST /upload?path=<dir>&exp=<unix>&max=<bytes>&types=<list>&sig=<hex>
     canonical = "POST\n/upload\n" + path + "\n" + exp + "\n" + max + "\n" + types
```

`url` is returned relative to the API base URL, so it stays right behind a proxy or
under a subdirectory. Path traversal is refused when the URL is issued; the target is
checked when it is used, resolved with `realpath()` so a symlink cannot lead outside
storage (or, for uploads, outside the data directory).

Downloads:

- A download URL lives up to 24 hours (default 1 hour, long enough to play a video
  through).
- Dot-names (such as the `.seq_lock` files) are never served.
- Every file is served with `nosniff` and a sandbox CSP, so nothing in it can run, and
  with `Cross-Origin-Resource-Policy: cross-origin`, since the app embeds files from
  another origin. It is cached privately until `exp`.

Uploads:

- The body is `multipart/form-data` with one `file` field, so the browser sends it as a
  simple request without a preflight. A batch is several URLs, one per file.
- An upload URL lives up to 15 minutes. PHP runs only after the whole body has arrived,
  so `exp` is checked when the transfer ends: the lifetime must cover the transfer, and
  a 100 MiB file needs about 1 Mbps.
- `max` and `types` can only narrow the server's limits; both are validated when issued
  and again on upload.
- A URL can be used any number of times until `exp`, as with object-store presigned
  URLs; each use stores a new file (a conflict gets a `_N` suffix, never an overwrite).
  Single use would need a server-side nonce store.

## Accepted risks

- The backend can't cap how much one upload URL stores. Its holder can upload files of
  up to `max` bytes again and again until `exp`, bounded only by bandwidth times
  lifetime, into the one file space every user shares. Backends limit this with a short
  `expires_in` and a narrow `max_size`, and by issuing URLs only to users they trust
  with that much storage.
- PHP receives a whole request body (writing a multipart one to its temp directory)
  before any PHP code runs, so any request, even unauthenticated, can make the server
  receive up to the `LimitRequestBody` of about 101 MiB before the 401. Apache cannot
  check a signature, and the design has no rate limiting.
