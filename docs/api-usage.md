# API Usage Guide (Cloudflare Worker)

The Worker calls the management endpoints (`/list`, `/rename`, `/move`, `/delete`), whose
responses carry no CORS headers. For file bytes it hands the browser short-lived signed
URLs for `/file` and `/upload`, so downloads and uploads go straight to the server. The
trust model is in [`architecture.md`](architecture.md); the full endpoint reference is
[`openapi.yaml`](openapi.yaml) (viewable in [Swagger Editor](https://editor.swagger.io/)).

## Base URL and secrets

The base URL is the URL of the server's `PUBLIC_DIR`; endpoints sit directly under it,
with or without a trailing slash. For example, if `PUBLIC_DIR` is
`/home/user/public_html/files/`, the base URL is `https://example.com/files` and listing
is `https://example.com/files/list`. Any other path returns 404.

Store these as Worker secrets (`wrangler secret put`), never in code:

- `API_BASE`: the base URL above. It must be `https://`: a signed request sent over
  `http://` goes out in cleartext and can be replayed for 300 seconds.
- `WORKER_SECRET`: the same value as `worker_secret` in the server's `config.php`.
- `URL_SECRET`: the same value as `url_secret`; it signs `/file` and `/upload` URLs.

Give every deployment (production, staging, local) its own pair of secrets: the
signature doesn't cover the host, so a shared secret lets a request captured on one be
replayed on another.

## Signing management requests

Every management endpoint is a `POST` with a JSON object body of at most 64 KiB. The Worker signs
each request:

```
canonical = "POST\n" + PATH + "\n" + TIMESTAMP + "\n" + hex(SHA-256(body))
X-Timestamp: TIMESTAMP           (Unix seconds)
X-Signature: hex(HMAC-SHA256(WORKER_SECRET, canonical))   (lowercase)
```

`PATH` is `/` plus the endpoint name (`/list`, `/rename`, `/move`, `/delete`), without a
trailing slash or query string. Sign the exact string you send as the body: re-encoding
the JSON after signing breaks the signature.

```js
const enc = new TextEncoder();
const hex = (buf) =>
  [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, "0")).join("");

async function callApi(env, name, payload) {
  const body = JSON.stringify(payload);
  const ts = Math.floor(Date.now() / 1000).toString();
  const bodyHash = hex(await crypto.subtle.digest("SHA-256", enc.encode(body)));
  const key = await crypto.subtle.importKey(
    "raw", enc.encode(env.WORKER_SECRET), { name: "HMAC", hash: "SHA-256" }, false, ["sign"],
  );
  const sig = hex(await crypto.subtle.sign("HMAC", key, enc.encode(`POST\n/${name}\n${ts}\n${bodyHash}`)));

  const res = await fetch(`${env.API_BASE}/${name}`, {
    method: "POST",
    headers: { "Content-Type": "application/json", "X-Timestamp": ts, "X-Signature": sig },
    body,
    redirect: "error", // never follow a redirect with a signed request
  });
  // Errors raised by the web server itself (e.g. 413 from LimitRequestBody) are HTML.
  const data = await res.json().catch(() => null);
  if (data === null || data.status === "error") {
    throw new Error(`${res.status}: ${data?.message ?? "non-JSON response"}`);
  }
  return data;
}
```

A 401 means the signature didn't verify; the message never says why. Check, in order: the
secret matches the server's, the body sent is byte-for-byte the one hashed, `PATH` has no
trailing slash, and the Worker clock is within 300 seconds of the server's.

## Signed URLs for downloads and uploads

The Worker decides whether the signed-in user may see or upload a file, then signs a URL
with `URL_SECRET` and gives it to the browser. Normalize and validate the path before
authorizing and signing it: no leading or doubled slash, no `.` or `..` segment, no
control characters (the server rejects those with 401). The server trims leading and
trailing slashes, so `/trash/x` reaches the trash too; a check like
`path.startsWith("trash/")` is only sound on a normalized path.

`sig` is the lowercase hex HMAC-SHA256 of the method, the endpoint path, and each other
query value in the order below, joined with `\n`. Sign the same strings you put in the
query.

```js
// enc and hex as in callApi() above.
async function hmacHex(secret, message) {
  const key = await crypto.subtle.importKey(
    "raw", enc.encode(secret), { name: "HMAC", hash: "SHA-256" }, false, ["sign"],
  );
  return hex(await crypto.subtle.sign("HMAC", key, enc.encode(message)));
}

// For <img src>, <video src>, or a download link. exp: at most 24 hours ahead.
async function fileUrl(env, path, ttlSeconds = 3600) {
  const exp = String(Math.floor(Date.now() / 1000) + ttlSeconds);
  const sig = await hmacHex(env.URL_SECRET, `GET\n/file\n${path}\n${exp}`);
  return `${env.API_BASE}/file?${new URLSearchParams({ path, exp, sig })}`;
}

// One URL per file, usable once. exp: at most 15 minutes ahead, and checked once
// the whole body has arrived, so the lifetime must also cover the transfer.
// types: comma-separated subset of the allowed MIME types, or "" for all.
async function uploadUrl(env, dir, { maxBytes = 104857600, types = "" } = {}) {
  const exp = String(Math.floor(Date.now() / 1000) + 840); // a minute under the limit
  const nonce = hex(crypto.getRandomValues(new Uint8Array(16)));
  const max = String(maxBytes);
  const sig = await hmacHex(
    env.URL_SECRET, `POST\n/upload\n${dir}\n${exp}\n${nonce}\n${max}\n${types}`,
  );
  return `${env.API_BASE}/upload?${new URLSearchParams({ path: dir, exp, nonce, max, types, sig })}`;
}
```

In the browser:

```js
// Display or download: just use the URL.
img.src = await getFileUrlFromWorker("photos/cat.jpg");

// Upload: FormData with one "file" field. Don't set Content-Type yourself; the
// browser adds the multipart boundary. No custom headers, so there is no preflight.
const file = fileInput.files[0];
const form = new FormData();
form.append("file", file);
// Check the size first: a body over the web server's limit is refused by Apache
// without CORS headers, so fetch() rejects with a TypeError and no status.
const maxBytes = 104857600; // the max the Worker signed into the URL
if (file.size > maxBytes) throw new Error("File too large");
const res = await fetch(await getUploadUrlFromWorker("photos"), { method: "POST", body: form });
const data = await res.json();
// data.filename: the stored name (extension lowercased, _N suffix on conflict)
```

- A download URL can be shared for its lifetime: anyone holding it can fetch that one file
  until `exp`. Keep lifetimes short and don't log full URLs.
- An upload URL works exactly once; a second POST gets 401. Issue a new one to retry,
  except after a 400 "Exactly one file is required": that request had no `file` field
  and left the URL unused.
- `exp` limits are checked against the API host's clock with no allowance for skew, so
  issue lifetimes at least a minute under 24 hours (`/file`) and 15 minutes (`/upload`).
- An upload's `exp` is checked after the whole body has arrived: a transfer that ends
  after `exp` gets 401 and is wasted. At the 15-minute limit, a 100 MiB file needs about
  1 Mbps; for slower clients, set a lower `max`.
- Keep the query parameter names exactly as above: the web server accepts bodies over
  64 KiB only on a `POST /upload` whose query has well-formed `exp`, `nonce`, and `sig`.
- If a body exceeds PHP's `post_max_size`, PHP drops it and the response is 400
  ("Exactly one file is required"), not 413; the URL stays unused.
- Uploads are limited to 100 MiB and to the allowed MIME types, detected from the file
  content; `max` and `types` can only narrow them. `/upload` responses are readable only
  from the server's configured `upload_origin`.
- Media (`image/*`, `video/*`, `audio/*`, PDF) is served inline and everything else as a
  download, always sandboxed so nothing in a file can run. A single `Range` is supported
  for seeking in video and audio.

## Response format

```js
// Success
{ "status": "success", ...additionalFields }

// Error
{ "status": "error", "message": "Human-readable description" }
```

HTTP status codes: `200` success (`206` for a `/file` Range), `400` invalid input, `401`
bad or expired signature or a reused upload URL, `404` unknown path or no such file,
`405` wrong method, `413` body over 64 KiB or upload over `max`, `416` Range outside the
file, `500` server misconfiguration or error. A `413` for a body over the web server's
limit comes from Apache, before PHP runs, with an HTML body instead of JSON.

Every parameter is a JSON string; any other type is a 400.

---

## Endpoints

### List directory contents

```js
const data = await callApi(env, "list", { path: "documents" }); // "" lists the root
// data.list: Array<{ type: "file" | "directory", name: string }>
// Sorted: directories first, then files (natural order)

const trash = await callApi(env, "list", { path: "trash/" });
```

### Rename a file or directory

```js
// Conflicts are NOT auto-resolved — returns 400 if newName already exists.
const data = await callApi(env, "rename", {
  path: "documents",  // directory containing the item ("" for root)
  name: "old-name.txt",
  newName: "new-name.txt",
});
// data.path: string, data.filename: string
```

### Delete a file or directory (move to trash)

This is a **soft delete** — items are moved to the trash directory, not permanently
removed. The API has no restore endpoint; trash can only be listed.

```js
const data = await callApi(env, "delete", { path: "documents", name: "old-report.pdf" });
// data.path: string, data.filename: string (name in trash, may differ if collision)
```

### Move a file or directory

```js
// Filename conflicts are auto-resolved with sequential naming (e.g. "file_1.txt").
const data = await callApi(env, "move", {
  path: "inbox",                    // source directory ("" for root)
  name: "report.pdf",
  destinationPath: "archive/2024",  // must be non-empty
});
// data.path: string (destination), data.filename: string
```

---

## Key Notes

### Collision handling differences

| Endpoint | On filename conflict |
|----------|---------------------|
| `/upload` | Auto-renames with sequential suffix (`photo_1.jpg`) |
| `/move` | Auto-renames with sequential suffix (`file_1.txt`) |
| `/delete` | Auto-renames with sequential suffix (in trash) |
| `/rename` | Returns **400 error** — you must choose a different name |

### Extensions are lowercased on store

Whenever a file is stored at a new location (`/upload`, `/move`, `/delete`), its extension is
normalized to lowercase: `Photo.JPG` is saved as `Photo.jpg`. Use the `filename` field of
the response to get the actual stored name.
