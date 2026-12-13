# AGENTS.md

shares is a platform service of personal-hub (`tkotosz/personal-hub`; its
`docs/architecture.md`, "Platform services": the platform runs it from a pinned image of this
repository, no deploy of its own): public links to private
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
- `make image` — builds the release image locally, `tkotosz/personal-hub-shares:<VERSION>` (the
  Makefile's `VERSION`), as the image workflow publishes it; personal-hub's `compose.yaml` pins
  that tag.
- `make dev` — with personal-hub running beside this repository (`../personal-hub` or
  `PLATFORM_DIR`): runs this checkout's build in the platform instead of the pinned image
  (`compose.platform-dev.yaml`), then composes the schemas; `make dev-stop` goes back.
- **A release:** bump `VERSION`, commit, tag `v<VERSION>`, push (the image workflow publishes
  it), then bump the pin in personal-hub's `compose.yaml`. How the platform runs shares
  (environment, labels with the public route, its settings in
  `var/platform-services/shares.env`) is in personal-hub.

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
- `compose.test.yaml`: the standalone checks; `compose.platform-dev.yaml`: `make dev`'s image
  swap. The platform's definition (labels for the subgraph, metrics, the files grant and the
  public route: only paths of 22-character tokens reach the service from outside) is in
  personal-hub's `compose.yaml`.

## Rules that are easy to break

- No login code: the gateways send the owner's identity token; services send their own.
- The public route only reads, and answers the same 404 for unknown, expired and revoked links.
- Files of active types (HTML, SVG, XML) are sent as downloads, never shown; every answer has
  `X-Robots-Tag: noindex`, a sandboxing Content-Security-Policy and no referrer. Video and
  audio alone get `default-src 'none'; media-src 'self'` without `sandbox`: the browser's own
  player page loads the file again as media, and Safari's player shows only a small frame
  without controls in a sandboxed page.
- Every change others may care about is an event dispatched to the `outbox` transport, in the
  same transaction (`shares.share.created`, `.revoked`, `.purged`).
- The broker user may only use the `events` exchange and names starting with `shares.`.
- Configuration comes from environment variables only; secrets never go into git.
