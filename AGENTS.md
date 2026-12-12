# AGENTS.md

shares is a platform service of personal-hub (`tkotosz/personal-hub`): public links to private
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
- `make up` (personal-hub running beside it, `../personal-hub` or `PLATFORM_DIR`) — creates
  `.env` (app secret; database, broker user, `SERVICE_TOKEN` and `SERVICE_TOKEN_SECRET` through
  personal-hub's `bin/add-service shares <env> --checks-tokens`), builds, starts shares on the
  platform's network, composes the gateways' schemas. `make down` stops it.
- `make deploy` — deploys the latest `main` commit to the server once GitHub Actions has pushed
  its image (needs personal-hub's `.env.production` and the deploy key). Not done yet: the
  repository has no remote.

The shares screens are in personal-hub's admin app; the tools for Claude in personal-hub's
`platform/gateways/mcp/tools/shares.graphql` (`shares_create` marked destructive).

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
- `compose.yaml`: the labels for the subgraph, metrics, the files grant and the public route
  (only paths of 22-character tokens reach the service from outside).

## Rules that are easy to break

- No login code: the gateways send the owner's identity token; services send their own.
- The public route only reads, and answers the same 404 for unknown, expired and revoked links.
- Files of active types (HTML, SVG, XML) are sent as downloads, never shown; every answer has
  `X-Robots-Tag: noindex`, a sandboxing Content-Security-Policy and no referrer.
- Every change others may care about is an event dispatched to the `outbox` transport, in the
  same transaction (`shares.share.created`, `.revoked`, `.purged`).
- The broker user may only use the `events` exchange and names starting with `shares.`.
- Configuration comes from environment variables only; secrets never go into git.
