# Architecture

Status: implemented (phases 1–3). This document records the design and the reasoning
behind it; `docs/openapi.yaml` is the endpoint contract. Backward compatibility with the
earlier endpoints was not a goal.

## Context

This API is the file store behind one feature of a separate app. That app runs on
Cloudflare Workers and handles user sign-in (LINE Login) and all authorization: it
decides who may use the feature. This API runs on shared rental hosting (Apache, PHP,
FTP deploy) and trusts nothing but requests and URLs signed with secrets it shares with
the Worker. All users of the feature share one file space.

```
Browser ──LINE Login──▶ Cloudflare Worker (who may do what)
   │                         │ signed server-to-server requests
   │                         ▼
   └── signed URLs ──▶ This API on rental hosting (verify signature, execute)
```

Why this split:

- The browser never holds a credential for this API, so XSS in the app cannot leak one,
  and there is no login, session, or rate-limit state to run here.
- File bytes go directly between browser and rental server through short-lived signed
  URLs, so the Worker carries no large bodies (Workers on the Free/Pro plans cap request
  bodies at 100 MB) and does no streaming.
- Worker egress IPs are not fixed, so IP allowlisting is impossible; the signature is
  the only gate, and it fails closed.

## Server layout

```
APP_DIR/                  outside the document root
  src/
  config.php              secrets and storage paths (not in git, not deployed)
  storage/
    data/                 user files
    trash/                soft-deleted files
    nonces/               used upload nonces
PUBLIC_DIR/               document root (or a subdirectory of it)
  index.php               the only PHP entry point; loads APP_DIR and routes
  app-path.php            generated at deploy: returns APP_DIR relative to index.php
  .htaccess               routes every request to index.php
```

- Nothing a user uploads is reachable by URL; every byte is served by PHP after a
  signature check. This removes the need for `.htaccess` rules that stop uploads from
  executing, and for denying `src/` over HTTP.
- Storage paths come from `config.php`. The API never searches the filesystem for them
  and never creates them; a missing directory is a configuration error (HTTP 500).
- Deploy uploads `src/` to `APP_DIR/src/` and `public/` to `PUBLIC_DIR`, and writes
  `app-path.php` from a repository secret. `config.php` and `storage/` are placed on the
  server by hand once.

### `config.php`

```php
<?php

declare(strict_types=1);

return [
    'data_dir'        => __DIR__ . '/storage/data',
    'trash_dir'       => __DIR__ . '/storage/trash',
    'nonce_dir'       => __DIR__ . '/storage/nonces',
    'worker_secret'   => '...', // signs Worker -> API requests
    'url_secret'      => '...', // signs browser-facing URLs
    'upload_origin'   => 'https://app.example.com', // CORS origin for /upload
];
```

Each secret is at least 32 random bytes, encoded as a string, and the two are distinct
so that a leaked URL key cannot forge management requests. If either secret is missing
or shorter than 32 characters, every request fails with 500 and nothing is executed.

## Endpoints

| Endpoint | Caller | Auth | Purpose |
|---|---|---|---|
| `POST /list` | Worker | request signature | list a directory (or `trash/…`) |
| `POST /rename` | Worker | request signature | rename in place; conflict is an error |
| `POST /move` | Worker | request signature | move; conflicts get a `_N` suffix |
| `POST /delete` | Worker | request signature | move to trash; conflicts get a `_N` suffix |
| `GET /file` | browser | signed URL | download or display one file |
| `POST /upload` | browser | signed URL | upload one file |

Management endpoints take a JSON body (`Content-Type: application/json`) and return JSON.
They send no CORS headers, so a browser cannot read their responses even with a valid
signature.

There is one upload endpoint: a batch is several signed URLs, one per file, uploaded in
parallel. The MIME allowlist covers images (HEIC/HEIF included), PDF, video, audio, and
zip; the Worker narrows it per URL if it needs to (see `types` below).

## Request signing (Worker → API)

Headers:

- `X-Timestamp`: Unix time in seconds.
- `X-Signature`: lowercase hex `HMAC-SHA256(worker_secret, canonical)`.

```
canonical = METHOD + "\n" + PATH + "\n" + TIMESTAMP + "\n" + hex(SHA-256(body))
```

`PATH` is `/` plus the endpoint name, without a trailing slash or query string (e.g.
`/rename`), whether or not the request URL ends in a slash. `body` is the exact bytes
sent, at most 64 KiB: larger bodies get 413 before the signature is checked, and
`public/.htaccess` (`LimitRequestBody`) refuses them before PHP reads them.

The API rejects with 401, without saying which check failed, when the timestamp is more
than 300 seconds from server time or the signature doesn't match (`hash_equals`).

Replay inside that window is accepted, and it can do harm: replaying a rename after it
was undone renames again, and replaying a move or delete acts on a new file that took
the old name. It is accepted because a replay needs a signed request, which only
travels inside TLS between the Worker and the host. That holds only if:

- the Worker calls `https://` and refuses redirects, so nothing is ever sent in
  cleartext (`.htaccess` would redirect an `http://` request, after the body has
  already gone out);
- every deployment (production, staging) has its own `worker_secret`, because the
  signature does not cover the host.

If either can't be guaranteed, add a nonce store like the upload one.

## Signed URLs (browser → API)

`sig` is lowercase hex `HMAC-SHA256(url_secret, canonical)`, and every other parameter
is part of the canonical string, so none can be changed. `path` is compared in its
decoded UTF-8 form. A signed value containing a control character is rejected (401)
before verification, since canonical lines are joined with `\n`. DEL (0x7F) is not a
control character for this check, because filenames may contain it.

**Download** — `GET /file?path=<path>&exp=<unix>&sig=<hex>`

```
canonical = "GET\n/file\n" + path + "\n" + exp
```

- `exp` must be in the future and at most 24 hours ahead; the Worker typically issues
  1 hour, long enough to play a video through. Both this limit and the upload one are
  checked against the API host's clock with no allowance for skew, so the Worker issues
  lifetimes at least a minute under them.
- `path` may start with `trash/`, as in `/list`.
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

**Upload** — `POST /upload?path=<dir>&exp=<unix>&nonce=<hex>&max=<bytes>&types=<list>&sig=<hex>`

```
canonical = "POST\n/upload\n" + path + "\n" + exp + "\n" + nonce + "\n" + max + "\n" + types
```

- `path` is the target directory. The body is `multipart/form-data` with one `file`
  field, so the browser sends it as a simple request without a preflight.
- A valid signature over a malformed `nonce`, `max`, or `types` (or one outside the
  server's limits) is a Worker bug and gets 400; a reused nonce gets 401. A request
  with no `file` field (wrong name, or a body PHP dropped) gets 400 without using the
  nonce, so the URL can be retried; any request with that field uses it.
- `exp` is at most 15 minutes ahead. `nonce` is at least 16 random bytes in hex.
  PHP runs only after the whole body has arrived, so `exp` is checked when the transfer
  ends, not when it starts: the lifetime must cover the transfer, and a slow connection
  can't send a 100 MiB file within 15 minutes (about 1 Mbps is the floor).
- `max` caps the size at or below the server limit (100 MiB); `types` is a comma-separated
  subset of the allowlist, or empty for the whole allowlist.
- The nonce is single-use: the API claims it by creating
  `nonce_dir/<sha256(nonce)>` with exclusive create before accepting the file, writes
  the URL's `exp` into it, and deletes claims whose `exp` has passed by PHP's clock as
  it goes. A claim with no readable `exp` (still being written) is judged by its mtime
  and kept for twice the longest upload lifetime. A claim created after its URL's `exp`
  is refused, since cleanup may have just removed the original.
- The target directory is resolved with `realpath()` and must stay inside the data
  directory, so a symlink cannot redirect an upload.
- `public/.htaccess` raises its 64 KiB body limit to about 101 MiB only for a
  `POST /upload` whose query has `exp`, `nonce`, and `sig` in their exact formats,
  matched on the original request line because the rewrite to `index.php` has already
  changed the URI when the body is read. PHP's `upload_max_filesize` and
  `post_max_size` must allow as much.
- Accepted risk: PHP writes a multipart body to its temp directory before any PHP code
  runs, so a request shaped like an upload URL, even with a forged signature, can make
  the server receive up to 101 MiB before the 401. Apache cannot check an HMAC, and the
  design has no rate limiting; the shape check only stops casual abuse.
- Responses carry `Access-Control-Allow-Origin: <upload_origin>` and `Vary: Origin` so
  the app can read the stored filename.

## Responses and errors

Every response sets `X-Content-Type-Options: nosniff`; JSON responses also set
`Cache-Control: no-store` and `Content-Security-Policy: default-src 'none';
frame-ancestors 'none'`. Status codes: 200/206 success, 400 invalid input, 401 bad or
expired signature, 404 unknown path or file not found, 405 wrong method, 413 body or
file too large, 416 Range outside the file, 500 configuration or unexpected error. Error messages never contain filesystem
paths.

## Worker-side example

```js
const enc = new TextEncoder();
const hex = (buf) =>
  [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, "0")).join("");

async function hmacHex(secret, message) {
  const key = await crypto.subtle.importKey(
    "raw", enc.encode(secret), { name: "HMAC", hash: "SHA-256" }, false, ["sign"],
  );
  return hex(await crypto.subtle.sign("HMAC", key, enc.encode(message)));
}

// Worker -> API
async function callApi(env, path, payload) {
  const body = JSON.stringify(payload);
  const ts = Math.floor(Date.now() / 1000).toString();
  const bodyHash = hex(await crypto.subtle.digest("SHA-256", enc.encode(body)));
  const sig = await hmacHex(env.WORKER_SECRET, `POST\n${path}\n${ts}\n${bodyHash}`);
  const res = await fetch(env.API_BASE + path, {
    method: "POST",
    headers: { "Content-Type": "application/json", "X-Timestamp": ts, "X-Signature": sig },
    body,
    redirect: "error",
  });
  return res.json();
}

// URL handed to the browser for <img>/<video>
async function fileUrl(env, path, ttlSeconds = 3600) {
  const exp = Math.floor(Date.now() / 1000) + ttlSeconds;
  const sig = await hmacHex(env.URL_SECRET, `GET\n/file\n${path}\n${exp}`);
  const q = new URLSearchParams({ path, exp: String(exp), sig });
  return `${env.API_BASE}/file?${q}`;
}
```

## Implementation phases

Each phase updates `docs/openapi.yaml`, `docs/api-usage.md`, `README.md`, and the
Security Guidelines in `CLAUDE.md` as it changes them, and ships with tests.

1. **Layout**: front controller, `app-path.php`, explicit storage paths from
   `config.php`, deploy workflow, and a router for the test server.
2. **Request signing**: management endpoints on JSON bodies behind the Worker signature;
   remove the API key and the general CORS headers; fail closed on missing secrets.
3. **Signed URLs**: `GET /file` with Range, and `POST /upload` with single-use nonces,
   bringing uploads back, with a higher body limit for `/upload` in `public/.htaccess`.
   The built-in test server ignores `.htaccess`, so changes there need a check on
   Apache.
