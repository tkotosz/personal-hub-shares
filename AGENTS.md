# AGENTS.md

shares is a platform service of personal-hub (`tkotosz/personal-hub`; its
`docs/architecture.md`, "Platform services"): public links to private
files of the files service. A headless GraphQL subgraph (Symfony on FrankenPHP, built from the
hello template) with an outbox for its events, and the one public route to private files,
`share.<domain>/<token>`. personal-hub's `docs/architecture.md` and `contract/files.md` are the
source of truth for the service contract, identity tokens and the files service's API.

## Commands

- `make test` — PHPUnit on its own (`compose.test.yaml`, project `personal-hub-shares-test`): a
  PostgreSQL and a stand-in for the files service (`tests/Fake/files-service.php`, started by
  `tests/bootstrap.php` inside the test container on port 58300). No platform needed. Tests run
  in transactions that are rolled back.
- `make lint` — PHPStan.

**This repository builds a Docker image and knows nothing of where or how it runs.** What the image accepts is
in the README ("The image"): keep it in step with the code. Which version runs, with which settings,
containers, labels and volumes, is decided in personal-hub (`services/shares.yaml`), and so is running this
checkout on the local hub (there: `make dev service=shares`).

**A release** is a GitHub release `vX.Y.Z` on `main` (`gh release create v1.2.3 --generate-notes`): it runs the
checks and publishes `tkotosz/personal-hub-shares:X.Y.Z`, once; the tag is the only version. Its notes say
when a release needs a new setting, container or event label, which then changes in personal-hub with the version.

The shares screens are in the admin app (`personal-hub-admin`); its tools for Claude are
`mcp-tools/admin.graphql` (`GET /mcp-tools/admin.graphql`; `shares_create` is marked
`confirm: "always"`, `shares_revoke` is destructive by its name).

## Layout

- `src/Access/`: identity tokens (`<caller>.<HMAC>`, the same code as the files service) and the
  caller: `owner` through the gateways, or a service by name.
- `src/Files/FilesClient.php`: the files service's internal API. Shares reads files as itself
  (`personal-hub.files.read=*`); whether a caller may share a file is asked with the caller's
  token (`HEAD /ids/<id>`), so a service shares only what it may read itself.
- `src/Share/`: write side (`Shares`), read side (`ShareQueries`), the subgraph
  (`ShareSchemas`, `schema/admin.graphql`), and the purger (links revoked or expired 30 days
  ago).
- `src/Http/ShareController.php`: the public route; `GraphQLController.php`: the admin
  subgraph; `OperationsController.php`: health and metrics.
- `mcp-tools/admin.graphql`: its tools for Claude (`McpToolsController` serves it).
- `compose.test.yaml`: the standalone checks.
- The public route is narrow on purpose: only paths of 22-character tokens reach the service from
  outside (its labels, in personal-hub's `services/shares.yaml`).

## Rules that are easy to break

- No login code: the gateways send the owner's identity token; services send their own.
- The public route only reads, and answers the same 404 for unknown, expired and revoked links.
- Files of active types (HTML, SVG, XML) are sent as downloads, never shown, with one exception: an
  HTML file behind a link the owner made a page (`asPage`; no service can, and the tools in
  `mcp-tools/` can't either). A page gets `PAGE_POLICY`: its own styles and scripts, pictures and
  embedded pages, no requests or forms. Never `sandbox` there: it also holds for what is embedded,
  and embedded maps stay blank.
- Every other answer has
  `X-Robots-Tag: noindex`, a sandboxing Content-Security-Policy and no referrer. Video and
  audio alone get `default-src 'none'; media-src 'self'` without `sandbox`: the browser's own
  player page loads the file again as media, and Safari's player shows only a small frame
  without controls in a sandboxed page.
- Every change others may care about is an event dispatched to the `outbox` transport, in the
  same transaction (`shares.share.created`, `.updated`, `.revoked`, `.purged`).
- The broker user may only use the `events` exchange and names starting with `shares.`.
- Configuration comes from environment variables only; secrets never go into git.
