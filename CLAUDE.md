# CLAUDE.md

## Project

Security-first, framework-free PHP (>=8.2) file-management API. Look things up rather
than relying on this file: `docs/architecture.md` (design, reasoning, accepted risks),
`README.md` (server layout, `config.php`, test commands), `docs/openapi.yaml` (endpoint
contract), `src/bootstrap.php` (config loading, request helpers, exception-to-status
mapping), `src/router.php` (routes), and any `src/endpoints/*.php` (endpoint pattern).

## Security Guidelines

- All user-provided paths go through `resolvePath()` or `resolvePathWithTrash()`
- Validate filenames with `PathSecurity::validateFileName()` before any create/rename
- Verify MIME types via `finfo` (content analysis) — never trust file extensions
- Verify uploads with `is_uploaded_file()` before moving
- Read request parameters only through `jsonInput()`/`jsonBody()` (management bodies)
  or `queryInput()` (signed URLs), never `$_GET`/`$_POST`; pass `$_FILES` entries to
  `UploadValidator`, checking only their shape in the endpoint
- Never expose internal filesystem paths in responses or error messages
- Nothing but `public/` is served: the document root is `APP_DIR/public/`, and code,
  `config.php`, and stored files sit beside it; storage is always `storage/` beside
  `config.php`, never a configurable path
- Every request is authenticated before an endpoint runs, by the route's entry in
  `ROUTES` in `src/router.php`: the Bearer API key for management requests and `/url`, a
  signed URL issued by `/url` for `/file` and `/upload`; every secret and configuration
  check fails closed

## Conventions

- New endpoint: `src/endpoints/{name}.php`, mirroring an existing one, plus its name in
  `ROUTES` in `src/router.php`. Update `docs/openapi.yaml` in the same commit whenever
  an endpoint's parameters, responses, errors, or constraints change, and
  `docs/api-usage.md` when authentication, request patterns, limits, or collision
  handling change.
- Every PHP file: `declare(strict_types=1)`, explicit parameter/return types, PSR-12.
  Validate inputs early and throw for invalid states.

## Testing

Run everything (unit, API, PHPStan level 8) with the `test` skill, which also detects the
PHP runtime. Unit tests go in `test/{ClassName}.test.php`, API tests in
`test-api/{endpoint-name}.test.php`; cover success, error, and path-traversal cases. In
API tests, require `TestSetup.php` before `ApiTestHelpers.php` and send requests with
`ApiTestHelpers::apiPost()` (management) or a signed URL, from `/url` or built with
`signedUrl()`, with `request()` or `postFile()` (`/file`, `/upload`).
Check `public/.htaccess` changes on Apache: the built-in test server ignores it. Don't
persist a throwaway check written only to confirm one change; keep a regression test
only for a flow with evidence it can break.

## Subagents

`.claude/agents/` defines `reviewer` (conventions and correctness), `security-reviewer`
(attacker's perspective, against the Security Guidelines and `docs/architecture.md`),
and `tester` (runs the `test` skill; edits test files only). All are read-only or
test-only. Use the built-in `Explore` for codebase lookup;
there is no `researcher`, since the project uses no third-party runtime library.
Nearly every real change touches the risk areas — `src/` and `public/`.

- **Trivial** (typos, one-liners, doc/config tweaks): implement directly, no agents.
- **Contained** (self-contained change in one area): optionally run `Explore` first to
  confirm a convention, implement directly, then run `reviewer` and `tester` in
  parallel without asking — plus `security-reviewer` when `src/`, `public/`, or
  `.github/workflows/` is touched.
- **Large, ambiguous, or high-risk**: propose `/goal` to the user instead of starting,
  with a condition naming the agents, e.g. "implement X; done when reviewer and
  security-reviewer report no findings and tester passes" — the evaluator only checks
  the condition text, so omitting them ends the loop right after implementation. Once
  set, each turn runs `Explore`, implements here, then runs the review agents and
  `tester` in parallel, until the condition holds.

The main conversation always writes the code; there is no implementer agent. Planning,
implementation, and fixing review findings share context that a subagent would lose at
each handoff, and the agents' value is judging work they didn't write.
