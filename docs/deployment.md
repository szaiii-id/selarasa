# Deployment Guide & Rollback Runbook

This document is the single source of truth for how SelaRasa is built and
deployed. It covers the backend (Laravel + FrankenPHP), the two frontends
(POS and Back Office, Vue 3 + Vite) and the rollback procedure.

## Current state (inventory, 2026-12-19)

The repository currently only ships a **development** stack:

| Piece | Today | Gap |
|---|---|---|
| `docker-compose.yml` | Local dev: bind mounts, `restart: 'no'`, Postgres 16 + pgbouncer + Redis, backend on `:8000`, Vite dev servers on `:5173` / `:5174` | Not a production topology; no healthchecks on the app services |
| `frontend-*/dockerfile` | Single stage `node:20-alpine`, `npm install`, `npm run dev` | Serves the Vite dev server; Node 20 is below the `engines` requirement (`^22.18 \|\| >=24.12`) |
| `backend/dockerfile` | Single stage `dunglas/frankenphp:php8.4`, `composer install` with dev dependencies | No healthcheck, no production composer flags |
| `backend/docker/entrypoint.sh` | Clears cache, `migrate --force`, seeds demo users, starts FrankenPHP | Seeding with well-known passwords runs on every boot; `cache:clear` would wipe a production cache |
| `.github/workflows/*` | Backend CI and both frontend CIs run tests/lint/build; k6 is manual | No image build/push and no deploy job |
| Rollback | None | No image versioning, no documented procedure |

The pieces that already exist and are kept: migrations run **before** the
server starts, and Laravel exposes a health endpoint at `/up`
(`backend/bootstrap/app.php`).

## Target: production images

### Frontends (POS and Back Office)

Each `frontend-*/dockerfile` is multi-stage:

- `dev` - Vite dev server, used by `docker-compose.yml` (`target: dev`).
- `build` - `npm ci` + `npm run build`.
- `prod` - **default/final stage**: `nginx:alpine` serving `dist/` with
  `frontend-*/nginx.conf` (SPA fallback `try_files $uri $uri/ /index.html`,
  gzip, immutable caching for fingerprinted `/assets/`, `no-cache` for
  `index.html`).

`VITE_*` variables are inlined by Vite at build time, so they are Docker
build args (`.env` files are excluded from the build context):

```bash
GIT_SHA=$(git rev-parse --short HEAD)

docker build -t selarasa-pos:${GIT_SHA} --target prod \
  --build-context frontend-shared=./frontend-shared \
  --build-arg VITE_API_BASE_URL=https://api.example.com/api/v1 \
  --build-arg VITE_APP_NAME="SelaRasa POS" \
  ./frontend-pos

docker build -t selarasa-backoffice:${GIT_SHA} --target prod \
  --build-context frontend-shared=./frontend-shared \
  --build-arg VITE_API_BASE_URL=https://api.example.com/api/v1 \
  ./frontend-back-office

docker run -d -p 8080:80 --name pos selarasa-pos:${GIT_SHA}
docker run -d -p 8081:80 --name backoffice selarasa-backoffice:${GIT_SHA}
```

Notes:

- One image per environment: changing the API URL requires a rebuild.
- The SPA assumes it is served from the domain root. Serving under a subpath
  additionally needs Vite `base` and an nginx `alias`.

### Backend

```bash
GIT_SHA=$(git rev-parse --short HEAD)

docker build -t selarasa-backend:${GIT_SHA} \
  --build-arg COMPOSER_FLAGS="--no-interaction --prefer-dist --optimize-autoloader --no-dev" \
  ./backend
```

Runtime configuration comes from the environment (see
`backend/.env.example`), never from the image. Minimum for production:

- `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`, `APP_URL`
- `DB_CONNECTION=pgsql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- `SESSION_SECURE_COOKIE=true`, `SANCTUM_STATEFUL_DOMAINS`, `FRONTEND_POS_URL`, `FRONTEND_BCK_URL`
  - `SANCTUM_STATEFUL_DOMAINS` must list every SPA origin that calls the API:
    `localhost:5173` (POS) and `localhost:5174` (Back Office) in development,
    plus the production domain (e.g. `app.selarasa.id`).
- `REDIS_*` / `CACHE_STORE` as provisioned
- Payment gateway placeholders (fill manually, never commit): `PAYMENT_SANDBOX_DEFAULT_WEBHOOK_PROFILE`, `PAYMENT_SANDBOX_SERVER_KEY`, `PAYMENT_SANDBOX_CLIENT_KEY`, `PAYMENT_SANDBOX_WEBHOOK_SECRET`, `PAYMENT_MIDTRANS_DEFAULT_WEBHOOK_PROFILE`, `PAYMENT_MIDTRANS_BASE_URL`, `PAYMENT_MIDTRANS_IS_PRODUCTION`, `PAYMENT_MIDTRANS_SERVER_KEY`, `PAYMENT_MIDTRANS_CLIENT_KEY`, `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY`, `PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK`, `PAYMENT_MIDTRANS_ACQUIRER`, `PAYMENT_REFUND_PROCESSING_SLA_HOURS`
  - Since Midtrans's 28 Oct 2026 Access Keys change, webhook verification uses **Signature Secret Key** (`PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY`), which can differ from the API Server Key. Keep `PAYMENT_MIDTRANS_ALLOW_SERVER_KEY_SIGNATURE_FALLBACK=false` in steady state; set it `true` only temporarily during rotation (a `Log::warning` is emitted when a server-key-signed webhook is accepted). When `PAYMENT_MIDTRANS_SIGNATURE_SECRET_KEY` is empty, the server key is used as a legacy fallback (also logged).
  - Register the Midtrans Payment Notification URL with the explicit credential profile when `PAYMENT_MIDTRANS_DEFAULT_WEBHOOK_PROFILE` is empty (the default): `https://<api-host>/api/v1/webhooks/payments/midtrans/{profile}` (e.g. `.../midtrans/midtrans_default`), not the profile-less URL, otherwise Midtrans retries fail with `401`.

Container start flow (`backend/docker/entrypoint.sh`):

1. `APP_ENV=production` → `php artisan config:cache` (otherwise the old
   `config:clear` + `cache:clear` dev behaviour).
2. `php artisan migrate --force` - schema is up to date before traffic.
3. Demo user seeding only when `RUN_SEEDERS=true` (docker-compose sets it for
   local dev; **never** in production).
4. `frankenphp run` serving on `:8000`.

Health and operations:

- The image defines a `HEALTHCHECK` against `http://127.0.0.1:8000/up`; an
  orchestrator should gate traffic/readiness on the same endpoint.
- **Migrations with multiple replicas:** `migrate --force` inside every
  replica races. Run it once as a one-off job (`docker run --rm ... php artisan migrate --force`)
  before rolling out, and keep migrations backward compatible (expand/contract).
- **Queue worker:** `QUEUE_CONNECTION=database` is configured but there are no
  queued jobs yet, so no worker is required today. When jobs are added, run
  `php artisan queue:work --tries=3` as a separate service/process from the
  same image.
- **Payment gateway scheduler (required):** run Laravel's scheduler every minute
  (`* * * * * php artisan schedule:run` via cron or a scheduler sidecar) so
  `payment:intents:expire`, `payment:intents:retry-settlement`, and
  `payment:refunds:sync` keep recovering pending intents and processing refunds
  safely (refund sync checks provider status before any retry).
- **Persistent storage:** uploaded files live under `storage/app`; mount a
  volume. Sessions and cache default to the database, so they survive restarts.
- **TLS:** terminate HTTPS in front of the app (reverse proxy/ingress);
  FrankenPHP itself listens on plain `:8000` here.

## Rollback runbook

Principles: frontend rollback is risk-free, backend code rollback is safe only
when the migration is backward compatible, and database rollback is the last
resort.

### 1. Frontend (static)

The image contains only static assets and nginx config - no state.

1. Redeploy the previous image tag (`selarasa-pos:<previous-sha>`).
2. Verify the login page and one authenticated route.
3. `index.html` is `no-cache` and assets are fingerprinted, so clients pick
   up the old version on the next request; no cache purge needed.

### 2. Backend (image)

1. Keep the current container running until the previous image is ready.
2. Redeploy the previous tag (`selarasa-backend:<previous-sha>`).
3. Check `/up` and the logs (`X-Request-Id` is in the log context).
4. **Migration caveat:** rolling back the image does **not** roll back the
   schema. Code must therefore be backward compatible with the schema of the
   previous release (expand/contract). If the new release dropped or renamed
   a column, the old image will break.
5. If a migration must be undone:
   - Take a database backup first.
   - Prefer a new forward migration that restores compatibility.
   - Only then `php artisan migrate:rollback --step=1 --force`, understanding
     that `down()` may drop data. Never roll back blindly in production.

### 3. Verification after any rollback

- `curl -fsS https://api.example.com/up`
- Log in with a real account and hit one read endpoint.
- Watch backend logs for request IDs of failing calls.

## Local development (unchanged)

```bash
docker compose up -d
```

`docker-compose.yml` still builds the frontend `dev` targets and mounts the
source, so hot reload keeps working. `backend` seeds demo users because
`RUN_SEEDERS=true` is set there.

## Follow-ups (not done in this task)

- CI release workflow that builds and pushes tagged images (the workflows are
  out of scope for this change).
- A production compose file or orchestrator manifests, plus secret
  management.
- `route:cache` is currently impossible because `routes/web.php` contains a
  closure route; `config:cache` is used instead.
- Staging environment and automated smoke tests after deploy.
