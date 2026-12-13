# personal-hub-shares

Public links to private files of [personal-hub](https://github.com/tkotosz/personal-hub): the
owner, or a service of the platform, makes a link to a file of the files service; anyone with
the link (`https://share.<domain>/<token>`) can download the file until the link expires or is
revoked. The owner sees and revokes every link in the admin app.

- GraphQL (admin subgraph `shares`): `createShare(input: { fileId, expiresInDays })` (default 30
  days, null for never), `revokeShare(id)`, `shares(first, after, fileId, activeOnly)`,
  `share(id)`. `Share.file` is a reference to the files service's `File`.
- A service may share only a file it may read itself; the owner any file. A service sees and
  revokes only its own links.
- The public route streams the file from the files service with `Range` passed on (a video plays
  from any point); views are counted from requests that start at the beginning of the file.

A platform service: personal-hub runs it from a pinned image of this repository (no deploy of
its own). See `AGENTS.md` for building, testing, `make dev` and releases.
