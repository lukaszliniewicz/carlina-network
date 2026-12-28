# The socket relay

This directory is the tracked Socket.IO relay used by Carlina Network. Production
and development must run isolated copies with independent secrets, Redis
channels, status hashes, ports, and PM2 process names.

The relay:

- accepts only short-lived HS256 tokens issued by the WordPress plugin;
- disconnects a socket when its token expires;
- empties the status hash when it starts, and keeps its short expiry renewed only while
  members are connected to it, so a member who was online before a restart is not listed;
- leaves a member who turned off "Show when I am online" out of the online list for
  everybody, while keeping the member in the status hash that the mail check reads;
- asks WordPress for each connected member's listing and read receipts when the member
  connects, and applies a change event at once; when a question fails, the answer already
  known is kept, and with none known the member is left out;
- passes a read to the other members of a thread only when both the reader and they send
  read receipts; the reader's own other devices always receive it;
- asks WordPress to authorize every requested chat thread using a signed,
  replay-protected service request;
- permits read events only while a short authorization lease remains valid, and
  rechecks leases at most every 30 seconds;
- immediately invalidates local authorization state when it receives a signed
  user, thread, or policy revocation event;
- verifies a signed, versioned, schema-constrained envelope for every Redis
  event before dispatch;
- sends message bodies, and deletion and edit notices, only to explicit recipients; and
- exposes `/healthz` for a Redis-backed readiness check.

Copy `.env.example` to a host-protected `.env` with mode `0600`. The JWT secret
must equal WordPress `IARF_SOCKET_JWT_SECRET`; the service secret and key ID
must match `IARF_SOCKET_SERVICE_SECRET` and
`IARF_SOCKET_SERVICE_SECRET_KEY_ID`; the event secret and key ID must match
`IARF_SOCKET_EVENT_SECRET` and `IARF_SOCKET_EVENT_SECRET_KEY_ID`. Never reuse
any value for another integration or environment.

Required variables:

- `SOCKET_JWT_SECRET` (at least 32 bytes)
- `SOCKET_SERVICE_SECRET` (at least 32 bytes)
- `SOCKET_SERVICE_KEY_ID` (the current WordPress authorization key identifier)
- `SOCKET_EVENT_SECRET` (at least 32 bytes)
- `SOCKET_EVENT_KEY_ID` (the current event-signing key identifier)
- `SOCKET_EVENT_NEXT_SECRET` and `SOCKET_EVENT_NEXT_KEY_ID` (optional rotation
  slot; both must be configured together)
- `WORDPRESS_AUTH_URL` (exact WordPress authorization endpoint)
- `CORS_ORIGIN` (comma-separated allowlist)

Isolation and runtime variables:

- `PORT` (production `3000`; development `3001`)
- `HOST` (loopback only; defaults to `127.0.0.1`)
- `REDIS_URL` (required; must contain a dedicated Redis ACL username/password,
  and must use `rediss://` for a non-loopback host)
- `REDIS_CHANNEL` (production defaults to `iarf_php_events`)
- `STATUS_HASH_KEY` (production defaults to `iarf:user_statuses`)

The relay needs `HGET`, `HGETALL`, `HSET`, `HDEL` and `EXPIRE` on its status hash, `SUBSCRIBE` on its channel,
and `PING` and `INFO`. It uses no other command, so its ACL can stay this narrow.

Use separate Redis ACL identities for the WordPress publisher and the socket
relay. The publisher should only be able to publish to the configured channel;
the relay should only be able to subscribe to that channel and maintain its
namespaced status hash. A different logical Redis database is not a security
boundary.

Install and validate with:

```sh
npm ci
npm run check
npm test
npm audit --omit=dev
```

Run a development copy as a separate process from a directory of its own.
