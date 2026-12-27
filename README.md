# personal-hub-shares

Public links to private files of [personal-hub](https://github.com/tkotosz/personal-hub): the
owner, or a service of the platform, makes a link to a file of the files service; anyone with
the link (`https://share.<domain>/<token>`) can download the file, or see it as a page, until the
link expires or is revoked. The owner sees and revokes every link in the admin app.

- GraphQL (admin subgraph `shares`): `createShare(input: { fileId, expiresInDays, asPage })` (default 30
  days, null for never), `updateShare(id, fileId)`, `revokeShare(id)`, `shares(first, after, fileId, activeOnly)`,
  `share(id)`. `Share.file` is a reference to the files service's `File`.
- A service may share only a file it may read itself; the owner any file. A service sees and
  revokes only its own links.
- A link can open an HTML file as a page (`asPage`): only the owner decides that, link by link. The
  page runs its own styles and scripts and shows pictures and embedded maps, but can't send anything
  anywhere (its Content-Security-Policy, in `ShareController`). Without `asPage`, HTML downloads, as
  SVG and XML always do. `updateShare` puts a new version behind the same address.
- The public route streams the file from the files service with `Range` passed on (a video plays
  from any point); views are counted from requests that start at the beginning of the file.

See `AGENTS.md` for testing and releases.

## The image

`tkotosz/personal-hub-shares:X.Y.Z`, published by the release `vX.Y.Z`. HTTP on port 8080: `/graphql/admin`, `/mcp-tools/admin.graphql`, the public `/<token>`, `/health`, `/metrics`.

| Setting | What it is |
|---|---|
| `DATABASE_URL` | PostgreSQL, `postgresql://user:password@host:5432/database` |
| `MESSAGE_BROKER_DSN` | RabbitMQ, naming the events exchange: `amqp://user:password@host:5672/%2f/events` |
| `SERVICE_TOKEN_SECRET` | What the callers' identity tokens are checked with |
| `MESSAGE_BROKER_HOST` | The broker's host name |
| `APP_SECRET` | Symfony's secret |
| `FILES_URL` | The hub's files service, `http://files:8080` |
| `SHARE_BASE_URL` | The public base of the links, `https://share.<domain>` |

| Command | When |
|---|---|
| (the image's own) | The HTTP server |
| `bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration` | Once before each new version starts, with `messenger:setup-transports events` |
| `bin/console messenger:consume outbox scheduler_default` | Always running: sends the events, runs the scheduled jobs |

It keeps nothing outside its database.
