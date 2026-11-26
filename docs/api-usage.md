# API Usage Guide

Your backend (a Cloudflare Worker, a Node, PHP, or other server, or a script) calls the
management endpoints (`/list`, `/rename`, `/move`, `/delete`, `/url`) with the API key;
their responses carry no CORS headers, so browsers can't use them. For file bytes the
backend asks `/url` for a short-lived signed URL and hands it to the browser, so
downloads and uploads go straight to this server. The trust model is in
[`architecture.md`](architecture.md); the full endpoint reference is
[`openapi.yaml`](openapi.yaml) (viewable in [Swagger Editor](https://editor.swagger.io/)).

## Base URL and API key

The base URL is the URL the document root (`APP_DIR/public/`) is served at, without a
trailing slash; endpoints sit directly under it, with or without a trailing slash of
their own. For example, with the base URL `https://files.example.com`, listing is
`https://files.example.com/list`. Any other path, including one with a doubled slash,
returns 404.

Keep these in your backend's secret store, never in code or in the browser:

- `API_BASE`: the base URL above. It must be `https://`: the key goes out with every
  request, and over `http://` it would travel in cleartext.
- `API_KEY`: the same value as `api_key` in the server's `config.php`.

Give every deployment (production, staging, local) its own key.

## Calling management endpoints

Every management endpoint is a `POST` with a JSON object body of at most 64 KiB and the
header `Authorization: Bearer <API_KEY>`.

```js
async function callApi(env, name, payload) {
  const res = await fetch(`${env.API_BASE}/${name}`, {
    method: "POST",
    headers: { "Content-Type": "application/json", Authorization: `Bearer ${env.API_KEY}` },
    body: JSON.stringify(payload),
    redirect: "error", // never resend the key to wherever a redirect points
  });
  // Errors raised by the web server itself are HTML, not JSON.
  const data = await res.json().catch(() => null);
  if (data === null || data.status === "error") {
    throw new Error(`${res.status}: ${data?.message ?? "non-JSON response"}`);
  }
  return data;
}
```

A 401 means the key didn't match; the message never says why.

## Signed URLs for downloads and uploads

Your backend decides whether the signed-in user may see or upload a file, then asks
`/url` for a URL and gives it to the browser. Normalize and validate the path before
authorizing it: no leading or doubled slash, no `.` or `..` segment. The server trims
leading and trailing slashes, so `/.trash/x` reaches the trash too. Decide on the
normalized first segment, and refuse any first segment that begins with a dot unless
the user may see the trash, so a prefix you don't recognize fails closed. The trash
prefix was once `trash/`: a backend that still blocks only that prefix lets `.trash/`
through, and `trash/` is now an ordinary data path.

The returned `url` is relative to the base URL: join it as `${API_BASE}/${url}`.

```js
// For <img src>, <video src>, or a download link. expires_in: 1 to 86400 seconds
// (default 3600).
async function fileUrl(env, path, expiresIn = 3600) {
  const { url } = await callApi(env, "url", { endpoint: "file", path, expires_in: expiresIn });
  return `${env.API_BASE}/${url}`;
}

// One URL per file. expires_in: 1 to 900 seconds (default 900), checked once the
// whole body has arrived, so the lifetime must also cover the transfer.
// max_size (bytes) and types (MIME types) can only narrow the server's limits.
async function uploadUrl(env, dir, { maxSize, types } = {}) {
  const { url } = await callApi(env, "url", { endpoint: "upload", path: dir, max_size: maxSize, types });
  return `${env.API_BASE}/${url}`;
}
```

In the browser:

```js
// Display or download: just use the URL.
img.src = await getFileUrlFromBackend("photos/cat.jpg");

// Upload: FormData with one "file" field. Don't set Content-Type yourself; the
// browser adds the multipart boundary. No custom headers, so there is no preflight.
const file = fileInput.files[0];
const form = new FormData();
form.append("file", file);
// Check the size first: a body over the web server's limit is refused by Apache
// without CORS headers, so fetch() rejects with a TypeError and no status.
const maxBytes = 104857600; // or the max_size your backend asked for
if (file.size > maxBytes) throw new Error("File too large");
const res = await fetch(await getUploadUrlFromBackend("photos"), { method: "POST", body: form });
const data = await res.json();
// data.filename: the stored name (extension lowercased, _N suffix on conflict)
```

- Anyone holding a URL can use it until it expires: a download URL fetches that one
  file, and an upload URL stores any number of files in its directory (never
  overwriting), so one URL can fill the disk. Keep lifetimes short, ask for a
  `max_size` near the expected file size, and don't log full URLs.
- Changing `api_key` revokes every issued URL.
- An upload's expiry is checked after the whole body has arrived: a transfer that ends
  after it gets 401 and is wasted. At the 15-minute limit, a 100 MiB file needs about
  1 Mbps; for slower clients, set a lower `max_size`.
- If a body exceeds PHP's `post_max_size`, PHP drops it and the response is 400
  ("Exactly one file is required"), not 413.
- Uploads are limited to 100 MiB and to the allowed MIME types, detected from the file
  content. `/upload` responses are readable only from the server's configured
  `upload_origin`; without one, the browser can't read them.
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
wrong API key or a bad or expired signed URL, `404` unknown path or no such file, `405`
wrong method, `413` body over 64 KiB or upload over `max_size`, `416` Range outside the
file, `500` server misconfiguration or error. A `413` for a body over the web server's
limit comes from Apache, before PHP runs, with an HTML body instead of JSON.

Every parameter is a JSON string, except `expires_in` and `max_size` (integers) and
`types` (a list of strings) for `/url`; any other type is a 400.

---

## Endpoints

### List directory contents

```js
const data = await callApi(env, "list", { path: "documents" }); // "" lists the root
// data.list: Array<{ type: "file" | "directory", name: string }>
// Sorted: directories first, then files (natural order)

const trash = await callApi(env, "list", { path: ".trash/" });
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
removed. The API has no restore endpoint; the trash can only be listed and its files
downloaded (`.trash/` paths).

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
