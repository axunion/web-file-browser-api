# API Usage Guide (Cloudflare Worker)

Only the Worker calls this API; browsers never do, and responses carry no CORS headers.
The trust model is in [`architecture.md`](architecture.md); the full endpoint reference
is [`openapi.yaml`](openapi.yaml) (viewable in [Swagger Editor](https://editor.swagger.io/)).

Uploads and downloads are not available yet. They return as browser-facing signed URLs
(`GET /file`, `POST /upload`) in phase 3 of `architecture.md`.

## Base URL and secrets

The base URL is the URL of the server's `PUBLIC_DIR`; endpoints sit directly under it,
with or without a trailing slash. For example, if `PUBLIC_DIR` is
`/home/user/public_html/files/`, the base URL is `https://example.com/files` and listing
is `https://example.com/files/list`. Any other path returns 404.

Store these as Worker secrets (`wrangler secret put`), never in code:

- `API_BASE`: the base URL above. It must be `https://`: a signed request sent over
  `http://` goes out in cleartext and can be replayed for 300 seconds.
- `WORKER_SECRET`: the same value as `worker_secret` in the server's `config.php`.
- `URL_SECRET`: the same value as `url_secret` (used from phase 3).

Give every deployment (production, staging, local) its own pair of secrets: the
signature doesn't cover the host, so a shared secret lets a request captured on one be
replayed on another.

## Signing requests

Every endpoint is a `POST` with a JSON object body of at most 64 KiB. The Worker signs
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

## Response format

```js
// Success
{ "status": "success", ...additionalFields }

// Error
{ "status": "error", "message": "Human-readable description" }
```

HTTP status codes: `200` success, `400` invalid input, `401` bad signature, `404` unknown
path, `405` not POST, `413` body over 64 KiB, `500` server misconfiguration or error. A
`413` usually comes from Apache, before PHP runs, with an HTML body instead of JSON.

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
| `/move` | Auto-renames with sequential suffix (`file_1.txt`) |
| `/delete` | Auto-renames with sequential suffix (in trash) |
| `/rename` | Returns **400 error** — you must choose a different name |

### Extensions are lowercased on store

Whenever a file is stored at a new location (`/move`, `/delete`), its extension is
normalized to lowercase: `Photo.JPG` is saved as `Photo.jpg`. Use the `filename` field of
the response to get the actual stored name.
