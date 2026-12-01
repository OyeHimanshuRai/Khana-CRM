# Scaling RestroOne: what is ready in code, what needs the server

Nothing here is switched on by merging. Each server step changes the live machine or database, so it is done on
purpose, one at a time, with a backup and a dry run first (see DEPLOYMENT.md).

## Done on the live server

| Item | State |
|---|---|
| Redis for cache and queue | Already on (CACHE_STORE and QUEUE_CONNECTION are `redis`). |
| Redis for sessions | Deliberately NOT done: Redis has no append-only file, so a Redis restart would sign everybody out, and 260 sessions in the database cost nothing. |
| Reverb (live kitchen board) | **On** since 2026-12-01: service `restroone-reverb` on 127.0.0.1:8080, and a `/app/*` + `/apps/*` websocket route in `/etc/caddy/sites/restroone.caddy` (this site's own file only). `BROADCAST_CONNECTION=reverb`. Screens fall back to polling by themselves if the socket is down. |

Rolling Reverb back: copy `docs/ops/reverb-setup.workflow.yml` to `.github/workflows/`, push it to main, run it with `mode=rollback`
(restores the Caddy file and `.env` from the backups it took, removes the service, recaches config). Or by hand:
`sudo systemctl disable --now restroone-reverb`, restore `/etc/caddy/backups/restroone.caddy.<time>` over
`/etc/caddy/sites/restroone.caddy`, `sudo systemctl reload caddy`, set `BROADCAST_CONNECTION=null`, `php artisan config:cache`.

The server is shared with other apps (one Redis, one Caddy, 1 CPU, 4 GB): keep changes to this site's own files.

## Already in the code (safe to deploy)

| Item | What it gives |
|---|---|
| `routes/web.php` split into `routes/web/*.php` | One file per area of the back office; same 751 routes, same order (guarded by `RouteFilesTest`). |
| `MEDIA_URL` | Set it and every uploaded photo is served from a CDN. Empty = served from the site as today. |
| `CACHE_STORE`, `QUEUE_CONNECTION`, `SESSION_DRIVER` | Already read from `.env`; the Redis connection settings are in `config/database.php`. |
| Kitchen poll slows to a heartbeat when a WebSocket is live | `public/assets/js/realtime.js` + Reverb (`BROADCAST_CONNECTION=reverb`). |

## Needs the server (do not do blindly)

1. **Redis for cache, queue and sessions.** Install Redis on the VPS; set `CACHE_STORE=redis`,
   `QUEUE_CONNECTION=redis`, `SESSION_DRIVER=redis`; restart the queue worker. Sessions move, so everyone is
   signed out once. Roll back by setting the three values back to `database`.
2. **Reverb (live kitchen board without polling).** Run `php artisan reverb:start` under Supervisor behind an
   Nginx websocket proxy; set the `REVERB_*` and `BROADCAST_CONNECTION` values. The screens fall back to polling
   by themselves if the socket is down, so a failure here is slower, never broken.
3. **CDN for photos.** Point a CDN at `/storage`, then set `MEDIA_URL`.
4. **Read replica for reports.** Add a `read` host to the database connection; reports only. Needs a replica first.

## Needs a database change (a migration, so a backup first)

- **Per-restaurant settings.** `settings` is one table for the whole platform today. A `tenant_id` column (null =
  platform) lets each restaurant keep its own Razorpay keys, GST number and receipt text. This is the step the
  "each restaurant gets its own Razorpay account" decision depends on.
- **Restaurant-level roles.** Roles are platform-wide and editable only by the platform. A `tenant_id` on roles
  lets an owner define "Tandoor cook" for their own business.
- **Observability.** `/up` exists for uptime checks. Error tracking (Sentry or similar) and a slow-query log are
  server-side additions.
