# SSO Server - Deployment Guide

<!-- markdownlint-disable MD013 MD060 -->

> This file is both the deployment guide and the deploy log. Newest deploy entries are appended to the **Deploy Log** section below. Everything else is the guide.

## Deploy Log

### v0.40.0 — 2026-12-31

- **Environment**: production
- **Source tag**: `v0.40.0`
- **Status**: shipped
- **Per-package versions**:
  - root: 0.39.0 → **0.40.0**
  - `front`: 0.29.0 → **0.30.0**
  - `back`: no `version` field (`composer.json` has none; the git tag is the source of truth)
  - `@dowardev/sso-client`: 0.4.0 → **0.4.1** (published to npm)
  - `dowardev/sso-server`: 0.3.0 (unchanged — the split tag `v0.3.0` already exists, so the publish job skips it)
- **Migration notes**: none — this release carries no schema change, so the backend deploy's `php artisan migrate --force --env=production` finds nothing pending.
- **Rollback notes**: rolling the application back to v0.39.0 leaves `@dowardev/sso-client@0.4.1` on npm, because npm versions are immutable: an application that resolves `^0.4.1` keeps the new client after the rollback. The difference is the bundled `@scure/bip39` version and nothing else, and the backend of both v0.39.0 and v0.40.0 accepts the ES256 DPoP proofs the client produces. The CI change rolls back with it: the pipeline goes back to a `client_lint` that only typechecks the package. No data impact and no schema change.

### v0.39.0 — 2026-12-30

- **Environment**: production
- **Source tag**: `v0.39.0`
- **Status**: shipped
- **Per-package versions**:
  - root: 0.38.0 → **0.39.0**
  - `front`: 0.28.0 → **0.29.0**
  - `back`: no `version` field (`composer.json` has none; the git tag is the source of truth)
  - `@dowardev/sso-client`: 0.4.0 (unchanged — the npm publish is skipped because that version is already on the registry)
  - `dowardev/sso-server`: 0.2.1 → **0.3.0** (published to Packagist through the subtree split)
- **Migration notes**: this release carries two schema and data migrations, and the backend deploy runs `php artisan migrate --force --env=production`:
  - `2026_11_18_000000_add_client_secret_hash_to_sso_clients_table` — adds the `client_secret_hash` column to `sso_clients` and populates it from the secrets already stored. The plaintext is removed lazily, the first time each client authenticates successfully.
  - `2026_11_18_000001_hash_oauth_auth_codes_table` — converts the OAuth authorization codes already stored into SHA-256 digests. It is re-runnable and verifies at the end that no row keeps a plaintext code.
  - The release also carries the dependency drain of the npm and Composer trees and the scheduled `dependency_audit` workflow that reports it.
- **Rollback notes**: rolling the application back to v0.38.0 keeps the `client_secret_hash` column and the hashed authorization codes: both migrations roll back as a no-op on purpose. A client that has already authenticated once has no plaintext secret left by design, so rolling the application back requires re-registering the client secrets. No other data impact and no schema change beyond the two migrations above.

### v0.38.0 — 2026-11-23

- **Environment**: production
- **Source tag**: `v0.38.0`
- **Status**: shipped
- **Per-package versions**:
  - root: 0.37.4 → **0.38.0**
  - `front`: 0.27.3 → **0.28.0**
  - `back`: 0.3.3 → **0.4.0** (`composer.json` has no `version` field; git tag is the source of truth)
  - `@dowardev/sso-client`: 0.4.0 (unchanged)
  - `dowardev/sso-server`: 0.2.1 (unchanged)
- **Migration notes**: none — this release adds no schema change. It carries the stable error/success code contract (`ApiError` catalogue, `error_details` on validation failures) and the single-language API: the backend now answers in English and the frontend owns the ES/EN copy. Clients that parsed the Spanish prose of an error or success message must read the `code` instead.
- **Rollback notes**: rolling back to v0.37.4 restores the Spanish prose and removes the `code` / `error_details` fields from the responses; the frontend of the rolled-back build expects them, so the backend and the frontend must be rolled back together (the pipeline offers `workflow_dispatch` with a rollback target for both). No data impact and no schema change.

### v0.37.4 — 2026-11-04

- **Environment**: production
- **Source tag**: `v0.37.4`
- **Status**: shipped
- **Per-package versions**:
  - root: 0.37.3 → **0.37.4**
  - `front`: 0.27.3 (unchanged) — no frontend change in this release
  - `back`: 0.3.2 → **0.3.3** (`composer.json` has no `version` field; git tag is the source of truth)
  - `@dowardev/sso-client`: 0.4.0 (unchanged)
  - `dowardev/sso-server`: 0.2.0 (unchanged; its `0.2.1` changelog entry documents the P-256 coordinate fix that already shipped in v0.37.2)
- **Migration notes**: none — this release adds no schema change. It carries the ES256 DPoP coordinate normalization that unblocked the `v0.37.3` release pipeline.
- **Rollback notes**: rolling back to v0.37.3 restores the strict coordinate check, which rejects ES256 DPoP proofs whose JWK omits a coordinate's leading zero byte (about 1 key in 256) with a `401`; no data impact and no API change.

### v0.37.3 — 2026-11-04

- **Environment**: production
- **Source tag**: `v0.37.3`
- **Status**: shipped
- **Per-package versions**:
  - root: 0.37.2 → **0.37.3**
  - `front`: 0.27.2 → **0.27.3**
  - `back`: 0.3.2 (unchanged) (`composer.json` has no `version` field; git tag is the source of truth)
  - `@dowardev/sso-client`: 0.4.0 (unchanged)
  - `dowardev/sso-server`: 0.2.0 (unchanged; its `0.2.1` changelog entry documents the P-256 coordinate fix that already shipped in v0.37.2)
- **Migration notes**: none — this release adds no schema change. It carries the frontend layout and branding fixes plus the CI work: the merge-request gate, the node toolchain resolved through mise and the protected deploy variables.
- **Rollback notes**: rolling back to v0.37.2 brings back the email-verification card inside the half-width grid column and the duplicated branding header on the OAuth consent screen; no data impact and no API change. The CI changes roll back with it: the pipeline goes back to `node:24.4-alpine` and the deploy variables lose their protected flag.

### v0.37.2 — 2026-10-25

- **Environment**: production
- **Source tag**: `v0.37.2`
- **Status**: shipped
- **Per-package versions**:
  - root: 0.37.0 → **0.37.2**
  - `front`: 0.27.0 → **0.27.2**
  - `back`: 0.3.0 → **0.3.2** (`composer.json` has no `version` field; git tag is the source of truth)
  - `@dowardev/sso-client`: 0.4.0 (unchanged)
  - `dowardev/sso-server`: 0.2.0 (unchanged)
- **Migration notes**: none — this release adds no schema change. The passkey second factor needs no migration, and the CI-unblocking fixes (portable DPoP replay insert, testing APP_URL, Pint formatting) touch no runtime behaviour in MySQL.
- **Rollback notes**: rolling back to v0.37.0 removes the `PASSKEY_REQUIRED` challenge (accounts with a passkey and no authenticator app go back to password-only login); no data impact; the `passkey_pending` cache entries expire on their own after 5 minutes.

### v0.37.0 — 2026-10-25

- **Environment**: production
- **Source tag**: `v0.37.0`
- **Status**: shipped
- **Per-package versions**:
  - root: 0.36.0 → **0.37.0**
  - `front`: 0.26.0 → **0.27.0**
  - `back`: 0.2.0 → **0.3.0** (`composer.json` has no `version` field; git tag is the source of truth)
  - `@dowardev/sso-client`: 0.4.0 → **0.4.0** (no pending `[Unreleased]` entries)
  - `dowardev/sso-server`: 0.2.0 → **0.2.0** (no pending `[Unreleased]` entries)
- **Migration notes**:
  - **Migrations to run on the next `php artisan migrate`** (LBDS-303 OIDC IdP):
    - `2026_10_12_000000_add_scope_to_oauth_auth_codes_and_sso_clients.php` — adds `scope` on `oauth_auth_codes`, `allowed_scopes` on `sso_clients`
    - `2026_10_12_000001_add_nonce_to_oauth_auth_codes.php` — adds `nonce` on `oauth_auth_codes`
    - `2026_10_12_000002_add_claim_overrides_to_sso_clients.php` — adds `claim_overrides` JSON on `sso_clients`
    - `2026_10_12_000003_add_scope_and_client_id_to_user_refresh_tokens.php` — adds `scope` + `client_id` on `user_refresh_tokens`
  - **TOTP enrollment is opt-in** (LBDS-8, from v0.36.0) — existing users are not affected until they enroll via Perfil → Seguridad.
  - **LBDS-304 is frontend-only** — no migrations required; the passkey-first 2FA flow change lives entirely in `front/`.
- **Rollback notes**:
  - The LBDS-303 migrations are additive (new columns / new JSON columns on existing tables) and forward-compatible. Rolling back to v0.36.0 is data-safe: only the four OIDC columns are dropped, no user data is destroyed.
  - On rollback, the OIDC endpoints (`/.well-known/openid-configuration`, `/oauth/userinfo`, `/oauth/logout`) will disappear; external RPs configured against this IdP will fail discovery and token validation.
  - LBDS-304 is frontend-only; rolling back the frontend restores the previous 2FA chooser behavior.
  - The `dowardev/sso-server` and `@dowardev/sso-client` packages are unchanged in this release; no rollback action needed for them.

### v0.36.0 — 2026-10-11

- **Environment**: production
- **Source tag**: `v0.36.0`
- **Status**: shipped
- **Per-package versions**:
  - root: 0.34.4 → **0.36.0**
  - `front`: 0.24.4 → **0.26.0**
  - `back`: first versioned → **0.2.0** (`composer.json` has no `version` field; git tag is the source of truth)
  - `@dowardev/sso-client`: 0.3.0 → **0.4.0**
  - `dowardev/sso-server`: 0.1.2 → **0.2.0**
- **Migration notes**:
  - **TOTP enrollment is opt-in** — existing users are not affected until they enroll via Perfil → Seguridad. New TOTP endpoints require no migration; tables `totp_credentials` and `totp_backup_codes` are created by the new migrations.
  - **DPoP refresh binding is enforced** for new sessions; existing OAuth sessions must log in once to re-bind.
  - **`SESSION_SAME_SITE` template bumped from `lax` → `strict`** in `back/.env.production.example`. If your production env explicitly set `SESSION_SAME_SITE=lax`, update it to `strict` (or leave it; the runtime will treat blank/non-value as the safe default).
  - **`SESSION_SECURE_COOKIE=true`** is still required for the `Secure` flag to apply; verify the prod env is not blank.
  - **JWT `kid` header** is now stamped on every issued JWT. Consumers that don't read `kid` keep working; consumers that do must call `/.well-known/jwks` and resolve by `kid` (the package's `JwksFetcher::getPublicKeyPemByKid` does this for sso-server embeddings).
  - **DPoP allowlist now configurable at runtime** via `DPOP_ALLOWED_ALGS=ES256` (sso-server) / `DPOP_ALLOWED_ALGS=ES256` (Laravel). Default is still `['ES256','RS256']`. Sanity check the env value after the deploy — a typo is sanitised and logged as a `Log::warning` at boot.
  - **Migrations to run on the next `php artisan migrate`**: `2026_10_08_000000_create_totp_credentials_table`, `2026_10_08_000001_create_totp_backup_codes_table`, `2026_10_09_000000_add_composite_index_to_totp_backup_codes_table`, `2026_09_19_000000_add_dpop_jkt_to_user_refresh_tokens_table`.
- **Rollback notes**:
  - The release is a MINOR bump; the migrations are additive and forward-compatible (new tables, nullable column on `user_refresh_tokens`). Rolling back to v0.34.4 is safe data-wise: only the TOTP tables and the `dpop_jkt` column are dropped, no data is destroyed. The DPoP `dpopenforced` semantic (LBDS-253) reverts — already-bound refresh tokens will fail to refresh until re-bound.
  - The v0.35.0 retrospective sections in the changelogs are documentation-only; they describe features that were already in v0.35.0, so rolling back v0.36.0 does not change behavior of those features.
  - **TOTP encryption key dependency**: if you have rotated `APP_KEY` since v0.35.0, the encrypted TOTP secrets (post-2026-10-08) will not decrypt under the old key. The `back/CHANGELOG.md` entry on LBDS-8 calls this out as an operational risk; do not rotate `APP_KEY` without re-encrypting the `totp_credentials.secret` column first.

---

Centralized authentication server for distributed applications. Provides OAuth2 authorization code flow, JWT token issuance, and user management.

## Demo

Access the production application at: [SSO Server](https://sso.example.com)

---

## System Architecture

```text
┌─────────────────────────────────────────────────────────────────┐
│                        SSO FRONTEND                             │
│                   localhost:8000                                 │
│                              │                                  │
│   1. User enters credentials                                    │
│   2. Sends credentials to SSO Backend                           │
│   3. Receives session cookie                                     │
│   4. Redirects to client app with authorization code             │
│                              │                                  │
└──────────────────────────────┼──────────────────────────────────┘
                               ▼
┌─────────────────────────────────────────────────────────────────┐
│                        SSO BACKEND                              │
│                   localhost:8000                                │
│                              │                                  │
│   1. Validates user credentials                                 │
│   2. Creates user session                                       │
│   3. Issues JWT tokens (RS256)                                  │
│   4. Provides JWKS at /.well-known/jwks                        │
│   5. Handles OAuth2 authorization code flow                     │
│                              │                                  │
└──────────────────────────────┬──────────────────────────────────┘
                               ▼
┌─────────────────────────────────────────────────────────────────┐
│                        DATABASE                                 │
│                     MySQL/SQLite                               │
│                              │                                  │
│   - Users table                                                │
│   - Clients table (OAuth2 clients)                              │
│   - Sessions table                                             │
│   - Personal Access Tokens                                      │
└─────────────────────────────────────────────────────────────────┘
```

---

## Tech Stack

### Backend

- Laravel 12
- Laravel Sanctum (OAuth2 tokens)
- lcobucci/jwt (JWT generation & validation)
- MySQL (production) / SQLite (development)

### Frontend

- Vue.js 3
- Ionic Vue 8
- Capacitor
- TypeScript
- Vite
- Pinia (state management)

### External

- OpenSSL (RSA key generation)

---

## Prerequisites

- PHP 8.3+
- Composer
- Node.js 18+
- MySQL (production) / SQLite (development)
- OpenSSL (for RSA key generation)

---

## Project Structure

```text
sso/
├── back/           # Laravel API
├── front/          # Ionic/Vue 8 SPA
├── packages/       # Shared libraries (sso-client, sso-server)
├── DEPLOY.md       # This file
└── README.md       # Main documentation
```

---

## Installation

### 1. Backend

```bash
cd back

# Install dependencies
composer install

# Configure environment (the file of the mode decides)
cp .env.production.example .env.production
php artisan key:generate --env=production

# Generate RSA keys for JWT (auto-creates keys/ if needed)
php artisan jwt:generate-keys --env=production

# Configure .env.production (see Deployment Configuration section)

# Run migrations
php artisan migrate --env=production

# Seed database (roles and settings only — first admin via setup wizard)
php artisan db:seed --class=RoleSeeder --env=production
php artisan db:seed --class=SettingSeeder --env=production

# Start server
php artisan serve --port=8000 --env=production
```

### 2. Frontend

```bash
cd front

# Install dependencies
pnpm install

# Configure environment (development)
cp .env.development.example .env.development

# Start development server
pnpm run dev
```

---

## Deployment Configuration

### Backend (`back/.env.production`)

The backend reads exactly ONE env file: the file of the mode. In production
that is `back/.env.production`, and the generic file `back/.env` and the
local variants (`back/.env.local`, `back/.env.production.local`) are never a
source: they are read only to report the declarations they hold, and the
report names the file of the mode where each one belongs. `back/.env.example`
is report-only too: it names the templates of each mode and it does not
prescribe copying a mode template into the generic file.

| Variable                   | Description                      | Example                           |
| -------------------------- | -------------------------------- | --------------------------------- |
| `APP_NAME`                 | Application name                 | `SSO Server`                      |
| `APP_ENV`                  | Environment                      | `production` _(default: `local`)_ |
| `APP_DEBUG`                | Debug mode                       | `false`                           |
| `APP_URL`                  | Backend URL                      | `https://sso.example.com`         |
| `FRONTEND_URL`             | Frontend/panel URL (for CORS)    | `https://panel.sso.example.com`   |
| `BROADCAST_CONNECTION`     | Broadcasting driver              | `log`                             |
| `VITE_APP_NAME`            | Vite app name (frontend)         | `"${APP_NAME}"`                   |
| `APP_LOCALE`               | Application locale               | `es`                              |
| `APP_FALLBACK_LOCALE`      | Fallback locale                  | `es`                              |
| `APP_FAKER_LOCALE`         | Faker locale                     | `es_ES`                           |
| `DB_CONNECTION`            | Database driver                  | `mysql`                           |
| `DB_HOST`                  | MySQL host                       | `[mysql_host]`                    |
| `DB_PORT`                  | MySQL port                       | `3306`                            |
| `DB_DATABASE`              | Database name                    | `[database_name]`                 |
| `DB_USERNAME`              | Database user                    | `[database_user]`                 |
| `DB_PASSWORD`              | Database password                | `[database_password]`             |
| `SESSION_DRIVER`           | Session driver                   | `database`                        |
| `SESSION_LIFETIME`         | Session lifetime (minutes)       | `120`                             |
| `SESSION_ENCRYPT`          | Encrypt session data             | `false`                           |
| `SESSION_SECURE_COOKIE`    | Secure cookie flag               | `true`                            |
| `SESSION_PATH`             | Session cookie path              | `/`                               |
| `SESSION_SAME_SITE`        | SameSite policy                  | `lax`                             |
| `CACHE_STORE`              | Cache driver                     | `database`                        |
| `CACHE_PREFIX`             | Cache key prefix                 | `sso_`                            |
| `JWT_PRIVATE_KEY_PATH`     | RSA private key path             | `keys/private.pem`                |
| `JWT_PUBLIC_KEY_PATH`      | RSA public key path              | `keys/public.pem`                 |
| `JWT_TOKEN_EXPIRATION`     | Token lifetime (seconds)         | `3600`                            |
| `JWT_REFRESH_EXPIRATION`   | Refresh token lifetime (seconds) | `2592000`                         |
| `JWT_REFRESH_INACTIVITY`   | Max inactivity (seconds)         | `604800`                          |
| `JWT_ISSUER`               | JWT issuer identifier            | `https://sso.example.com`         |
| `BCRYPT_ROUNDS`            | Bcrypt hashing rounds            | `12`                              |
| `QUEUE_CONNECTION`         | Queue driver                     | `database`                        |
| `FILESYSTEM_DISK`          | Filesystem disk                  | `local`                           |
| `LOG_CHANNEL`              | Log channel                      | `stack`                           |
| `LOG_STACK`                | Log stack driver                 | `single`                          |
| `LOG_DEPRECATIONS_CHANNEL` | Deprecations log channel         | `null`                            |
| `LOG_LEVEL`                | Minimum log level                | `error`                           |
| `MAIL_MAILER`              | Mail driver                      | `smtp`                            |
| `MAIL_HOST`                | SMTP host                        | `smtp.gmail.com`                  |
| `MAIL_PORT`                | SMTP port                        | `587`                             |
| `MAIL_USERNAME`            | SMTP username                    | `[your_email@example.com]`        |
| `MAIL_PASSWORD`            | SMTP password                    | `[your_password]`                 |
| `MAIL_ENCRYPTION`          | Encryption (tls/ssl)             | `tls`                             |
| `MAIL_FROM_ADDRESS`        | Sender email                     | `noreply@example.com`             |
| `MAIL_FROM_NAME`           | Sender name                      | `SSO Server`                      |

> **Note:** `SANCTUM_STATEFUL_DOMAINS` and `SESSION_DOMAIN` are **not** automatically derived. You must set `SANCTUM_STATEFUL_DOMAINS` to your frontend's host (comma-separated):

### Frontend (`front/.env.<mode>`)

The frontend reads exactly ONE env file: the file of the mode. Vite loads the
generic file and the local variants on its own, so the project publishes the
values itself: the file of the mode decides, the shell wins over it, and a
declaration of an ignored file never reaches the application (it is
neutralized and reported at startup).

| File                           | Mode                      | Purpose                                                   |
| ------------------------------ | ------------------------- | --------------------------------------------------------- |
| `front/.env.development`       | Development (`vite dev`)  | **Actual** local development variables — gitignored, copy the template |
| `front/.env.development.example` | Development (`vite dev`) | Template for local development setup                      |
| `front/.env.production`        | Production (`vite build`) | **Actual** production variables — **do NOT commit**       |
| `front/.env.production.example` | Production (`vite build`) | Template for production deployment                        |

**Development:**

```bash
# Copy and customize environment
cp front/.env.development.example front/.env.development
# Edit .env.development with your local settings

pnpm run dev
```

**Production deployment:**

```bash
# 1. Copy the example file
cp front/.env.production.example front/.env.production

# 2. Edit with your real production URL
# VITE_API_URL=https://sso.example.com/api

# 3. Build
cd front && pnpm run build
```

> **Important:** `front/.env.production` is gitignored. Make sure to configure it on your server before running the build.

**Frontend variables:**

| Variable       | Description          | Example                       |
| -------------- | -------------------- | ----------------------------- |
| `VITE_API_URL` | Backend API base URL | `https://sso.example.com/api` |

---

## Web Server Configuration

The frontend is an SPA — configure the **frontend** web server (where the built `dist/` is served) to redirect all requests to `index.html`.

### Apache (.htaccess)

Place this in your frontend's public directory (where `index.html` is located):

```apache
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . /index.html [L]
```

> **Backend:** The Laravel backend (served separately) handles routes, including the `/.well-known/jwks` endpoint, natively — no extra rewrite rules needed.
>
> If deploying backend and frontend on the same domain, configure the backend on a subpath (e.g., `/api`) or use separate subdomains.

---

## SSL Configuration

Enable HTTPS through your hosting panel (most providers offer free Let's Encrypt certificates) or configure your SSL certificate manually.

After enabling SSL, update the env file of the mode of each side
(`back/.env.production` and `front/.env.production`) to use `https://`:

- `APP_URL=https://sso.example.com`
- `VITE_API_URL=https://sso.example.com`

---

## Deployment Checklist

- [ ] Backend files uploaded to hosting
- [ ] RSA keys generated and uploaded (`back/keys/`)
- [ ] Frontend files compiled and uploaded to public directory
- [ ] Database configured and migrations executed
- [ ] Seeders executed
- [ ] Access setup wizard at `/setup` and create first admin
- [ ] Environment variables configured for production
- [ ] **Backend:** `cp back/.env.production.example back/.env.production` and set the production values
- [ ] **Frontend:** `cp front/.env.production.example front/.env.production` and set `VITE_API_URL`
- [ ] Config cache cleared after the env file of the mode changes (`php artisan config:clear --env=production`)
- [ ] APP_KEY generated (`php artisan key:generate --env=production`)
- [ ] SSL/HTTPS enabled
- [ ] Rewrite rules working (no 404 on refresh)
- [ ] JWKS endpoint accessible (`GET /.well-known/jwks`)
- [ ] Test direct login (`POST /api/login`)
- [ ] Test OAuth2 authorization code flow
- [ ] Access admin panel
- [ ] Cron configured for `schedule:run` (`* * * * * cd /path/to/back && php artisan schedule:run --env=production >> /dev/null 2>&1`)
- [ ] Review application logs for errors

> **Required:** The `schedule:run` cron purges expired JWT refresh tokens, DPoP nonces, and stale login attempts. Without it, the database grows unbounded. Add to crontab:
>
> ```bash
> * * * * * cd /path/to/back && php artisan schedule:run --env=production >> /dev/null 2>&1
> ```

---

## First Run / Setup Wizard

On first deployment, the SSO server guides you through creating the initial admin:

1. Open your browser at `https://your-domain.com`
2. The frontend checks `GET /api/setup/status`
3. If no users exist, it redirects to `/setup`
4. Fill in: name, username, email, password, confirm
5. Submit — creates first admin via `POST /api/setup/admin`
6. Redirects to login

> Protected by `EnsureSetupNotCompleted` middleware — the wizard cannot run again once users exist.

---

## Troubleshooting

### 404 on page refresh (SPA)

Ensure rewrite rules are correctly configured in your `.htaccess` or server configuration.

### Database connection error

Verify your database credentials in `back/.env.production`. Contact your hosting provider for the correct database host.

### Assets not loading

Verify frontend files are in the correct public directory and paths in `index.html` are correct.

### "Unable to create signed JWT" or token issues

Verify that:

1. RSA keys exist at `back/keys/private.pem` and `back/keys/public.pem`
2. File permissions allow the web server to read them
3. Paths in `JWT_PRIVATE_KEY_PATH` and `JWT_PUBLIC_KEY_PATH` are correct

### CORS errors in frontend

When frontend and backend are on different subdomains (e.g., `panel.sso.example.com` vs `sso.example.com`), the browser treats them as cross-origin and requires proper CORS headers.

The SSO server uses dynamic CORS via `HandleDynamicCors` middleware that reads allowed origins from:

1. **Registered SSO clients** — each client's `allowed_origins` field (array of origins in DB)
2. **`config('app.frontend_url')`** — configured via `FRONTEND_URL` env var (fallback for admin panel)

**Backend (`back/.env.production`) — REQUIRED when using separate subdomains:**

```env
APP_URL=https://sso.example.com       # Backend domain
FRONTEND_URL=https://panel.sso.example.com  # Frontend domain (panel)
```

This populates `app.frontend_url` which is included in the allowed origins list.

**For third-party client apps**, ensure the OAuth client's `allowed_origins` field in `SsoClient` DB entry includes their frontend origin.

**Frontend (`front/.env.production`):**

```env
VITE_API_URL=https://sso.example.com/api
```

After changing `back/.env.production`, run:

```bash
php artisan config:clear --env=production
```

The CORS origin list is cached with key `sso_cors_origins_{clientId}` and refreshes every 30 seconds.

### OAuth2 redirect_uri mismatch

When registering an SSO client, ensure the `redirect_url` exactly matches your application's callback URI (including protocol, domain, and port).

### Native/mobile clients: the WebView origin is `https://localhost`

A Capacitor app does not load its bundle from a server: the WebView serves the app from inside the installed package, using the `https` scheme on `localhost` (the Capacitor default). Every request it makes therefore identifies itself as `Origin: https://localhost` — in development and **in production alike**, because this depends on the WebView, not on where the backend lives.

Consequences when registering a native client:

* The client's `allowed_origins` **must** include `https://localhost`; otherwise the authorization-code exchange is rejected by CORS. The user-visible symptom is a generic "could not sign in" screen, and nothing appears in the server logs because the request never reaches the API.
* Production should contain **only** the origins it actually serves: the published web app origin plus `https://localhost` for the native build. Development origins (`http://localhost:8100`, `http://localhost`, anything plain HTTP) do not belong in a production client.
* Register the native app as its **own client**: `redirect_url` is validated by exact match and a client holds a single value, so a custom scheme such as `com.example.app://auth/callback` cannot share the row with the web callback URI.

Verify the registered values with:

```sql
SELECT client_id, redirect_url, allowed_origins FROM sso_clients;
```

> **The `client_id` is baked into the app at build time.** A build shipped with the *web* client id cannot complete a native login: the authorize request carries the custom scheme against a client whose `redirect_url` is the https callback, and it is rejected as a redirect_uri mismatch. The web and native builds of the same app therefore need different `VITE_SSO_CLIENT_ID` values — check it before producing a release build, because nothing in the UI surfaces the mistake.

> Trade-off, stated explicitly: allowlisting `https://localhost` means any local process on a user's machine could claim that origin. It is accepted because the Capacitor default also owns the app's offline storage (IndexedDB/localStorage), so changing the WebView hostname would relocate that storage and wipe local data on existing installs. The refresh cookie is `HttpOnly` + `SameSite=Lax`, so it is not sent on these cross-site requests.

When developing a native client against a **local HTTP backend**, Android additionally requires cleartext traffic. Keep it in a debug-only manifest overlay (`android/app/src/debug/AndroidManifest.xml` with `android:usesCleartextTraffic="true"`) so release builds keep the platform default.

### Passkey registration fails with `'rp.id' cannot be used with the current origin`

The WebAuthn `rp.id` must equal (or be a parent suffix of) the host of the page driving the ceremony — i.e. the **frontend** host, not the API host. On split-domain deploys the `APP_URL` fallback gets this wrong. Fix in `back/.env.production`:

```env
PASSKEY_RP_ID=<frontend-host>                        # e.g. panel.sso.example.com
PASSKEY_ALLOWED_ORIGINS=https://<frontend-host>      # must include the frontend origin
```

Then `php artisan config:clear --env=production && php artisan config:cache --env=production`, and confirm the live values with `php artisan tinker --env=production --execute="echo config('passkey.rp_id').PHP_EOL;"`. `setup.sh` derives both from `FRONTEND_URL` on fresh installs (existing values are kept). Warning: changing `rp.id` invalidates credentials registered under the old one — check `PasskeyCredential::count()` first.

---

## Domain Summary

| Service            | Development             | Production                      |
| ------------------ | ----------------------- | ------------------------------- |
| SSO Backend API    | `http://localhost:8000` | `https://sso.example.com`       |
| SSO Frontend       | `http://localhost:8100` | `https://panel.sso.example.com` |
| Portfolio Backend  | `http://localhost:8000` | `https://api.sso.example.com`   |
| Portfolio Frontend | `http://localhost:5174` | `https://example.com`           |

---

## CI/CD Validation Deploys (dryrun)

> **Note:** sso's release flow is more complex than other projects in the org
> (subtree split to mirror repo, npm publish for `@dowardev/sso-client`,
> Packagist publish for `dowardev/sso-server`). The full release procedure
> lives in `AGENTS.md` under "Release Conventions". This section only covers
> the `dryrun` tag suffix for pipeline validation.

To exercise the GitHub Actions pipeline end-to-end against the real server without
polluting the release history, push a tag with the `-dryrun.N` suffix:

```bash
git tag -a v0.0.0-dryrun.1 -m "dryrun: validate CI changes against server"
git push origin v0.0.0-dryrun.1
# ... watch pipeline, verify behaviour ...
git tag -d v0.0.0-dryrun.1
git push origin :refs/tags/v0.0.0-dryrun.1
```

The pipeline accepts `vX.Y.Z`, `vX.Y.Z-alpha.N`, `vX.Y.Z-beta.N`,
`vX.Y.Z-rc.N`, and `vX.Y.Z-dryrun.N`. Anything else is ignored.

⚠️ **Important:** `dryrun` tags trigger the full pipeline including deploy,
but they never publish: the publish jobs (`publish:npm` and `publish:composer`)
only run for a stable `vX.Y.Z` tag.

---

## GitHub Actions deployment (post-GitLab migration)

Since the repository moved from GitLab CI to GitHub Actions, the release
pipeline runs on **GitHub Actions** (`.github/workflows/ci.yml`). The deploy
is triggered by pushing a `vX.Y.Z` tag; the `main` branch never deploys.

Two protections sit between the tag and the server. Both of them have to be
in place, and neither of them exists in GitLab:

### 1. The `production` environment must allow the tag

The `backend_deploy` and `frontend_deploy` jobs declare
`environment: production`. GitHub applies the environment's protection rules
to the **ref that triggered the workflow**, and for a release that ref is the
**tag**, not `main`. An environment whose deployment branch policy only lists
the `main` branch rejects every tag with:

```
X Tag "v0.38.0" is not allowed to deploy to production due to environment protection rules.
```

The environment needs **both** policies:

| Policy | Type | Why |
| --- | --- | --- |
| `main` | branch | branch-triggered runs (the `Release` workflows of the sibling repos) |
| `v*` | tag | release deploys — the tag is what carries the version |

Check and fix them with:

```bash
gh api repos/dowardev/sso/environments/production/deployment-branch-policies \
  --jq '.branch_policies[] | "\(.name)\t\(.type)"'

# add the missing tag policy (idempotent: only add when absent)
gh api repos/dowardev/sso/environments/production/deployment-branch-policies \
  -X POST -f name='v*' -f type='tag'
```

The environment used to list `dowardev` as a **required reviewer**, so the two
deploy jobs sat in `waiting` until that reviewer approved the deployment
(from the run page, or via the REST API `pending_deployments` endpoint). That
protection was removed on 2026-12-31 by an explicit decision of the repository
owner, who accepted the risk of an unattended deploy: a stable tag now starts
the deploy on its own, with no human step between the tag and the server. The
rest of the gate is unchanged — the tag is what triggers the pipeline, `main`
never deploys, and the environment still decides which refs may deploy.

### 2. The deploy SSH key must be in the server's `authorized_keys`

The runner authenticates with the `SSH_PRIVATE_KEY` secret. If that public
key is not in `~/.ssh/authorized_keys` of `SSH_USER` on the server, the job
dies at the `scp` step with:

```
u902881280@195.179.236.189: Permission denied (publickey,password).
scp: Connection closed
```

The key pair is a **dedicated** one for CI (comment `github-actions-deploy`),
not the owner's personal key. The private half lives in the GitHub secret
`SSH_PRIVATE_KEY`; the public half lives in the server's `authorized_keys`.
A local copy of the private half is kept at `~/.ssh/github-actions-ci`
(mode `600`) — **never commit it**.

Two independent reasons to keep it separate from the owner's personal key
(`~/.ssh/id_ed25519`):

- The personal key authenticates against **GitHub** as the owner account
  (`ssh -T git@github.com` → `Hi dowardev!`). If the deploy used it, the
  private half of the owner's GitHub account key would have to be stored as a
  secret in every repository, and a leak of any of those secrets would give
  away the whole GitHub account, not just a deploy.
- Rotating or revoking CI access must not require rotating the owner's
  access to GitHub and to the other servers.

The name must not be one of the identities `ssh` offers on its own
(`id_rsa`, `id_ecdsa`, `id_ed25519`, …), otherwise the owner's manual
deploys would start offering the CI key to the server.

### The hosting panel owns `authorized_keys`

This is the part that is easy to get wrong. The hosting panel **regenerates
`~/.ssh/authorized_keys` on the server from its own key list** (`ak.tmp` is
its staging file). A key installed with `ssh-copy-id` but **not registered
in the panel** is therefore removed the next time somebody edits the panel's
SSH key list — with no error at install time and no warning.

So installing the public half with `ssh-copy-id` is **not enough**: the key
must be registered in the panel (*Advanced → SSH Access → SSH Keys → Add*),
otherwise the next panel edit deletes it and the next release fails with
`Permission denied (publickey)`.

The failure is silent in the worst way: the deploy runs every build, every
test, and only dies at the `scp` step at the very end.

### Rotating the deploy key

Also the repair path when the deploy fails with `Permission denied (publickey)`:

```bash
# 1. generate a dedicated key pair
ssh-keygen -t ed25519 -f ~/.ssh/github-actions-ci -N '' \
  -C 'github-actions-deploy'

# 2. register the public half in the hosting panel
#    (Advanced -> SSH Access -> SSH Keys -> Add), then confirm it is listed
#    under the name 'github-actions-ci' (not 'Default-N')

# 3. publish the private half as the GitHub secret (never in the command line)
gh secret set SSH_PRIVATE_KEY -R dowardev/sso \
  < ~/.ssh/github-actions-ci

# 4. verify the key is accepted by the server
ssh -i ~/.ssh/github-actions-ci -p "$SSH_PORT" \
  -o BatchMode=yes -o IdentitiesOnly=yes "$SSH_USER@$SSH_HOST" 'echo OK'
```

Step 2 is the one that is easy to forget: the secret and the panel list must
move together. The key breaks again whenever one side is changed without the
other: the secret is rotated without reinstalling the public half, the panel
list is edited without updating the secret, or the server's
`authorized_keys` is regenerated (hosting migration, restore from backup,
account plan change). The symptom is always the same `Permission denied
(publickey)` on both deploy jobs.

The `ssh_preflight` job (see the `ci.yml` workflow) checks this
authorization before any build runs, so a missing key fails in seconds with a
message that says what to do instead of failing at the end of the deploy.

### 3. `HEALTHCHECK_URL_*` are defined but unused

`HEALTHCHECK_URL_BACKEND` (`https://auth.dowar.xyz`) and
`HEALTHCHECK_URL_FRONTEND` (`https://auth-panel.dowar.xyz`) are inherited
from the GitLab CI variables, where they were equally unused. No job in
`.github/workflows/ci.yml` consumes them and `scripts/deploy/deploy.sh` has
no health-check hook (`scripts/hooks/health-check.sh` does not exist).

The consequence: a deploy can be **green** while the application is not
serving. Use them manually after a release:

```bash
curl -fsS -o /dev/null -w '%{http_code}\n' "$HEALTHCHECK_URL_BACKEND"
curl -fsS -o /dev/null -w '%{http_code}\n' "$HEALTHCHECK_URL_BACKEND/api/.well-known/jwks"
curl -fsS -o /dev/null -w '%{http_code}\n' "$HEALTHCHECK_URL_FRONTEND"
```

Wiring them into the pipeline (a `curl -fsS` step after each deploy job) is
still open work.

### 4. The frontend directory keeps the assets of every previous release

`frontend_deploy` extracts the tarball over the existing directory without
deleting it, so the hashed assets of past releases accumulate
(`front/assets` on the server grows by ~1 MB per release). Harmless — the
old hashes are simply never referenced again — but it is worth pruning
periodically.

---

## Useful Commands

```bash
# Backend (from back/)
php artisan serve --port=8000  # Start server on port 8000
php artisan route:list          # List registered routes
php artisan config:clear       # Clear configuration cache
php artisan migrate            # Run migrations
php artisan db:seed            # Seed database

# Frontend (from front/)
pnpm run dev                   # Development server (port 8100)
pnpm run build                 # Production build (vue-tsc typecheck + Vite)

# Root monorepo
pnpm run dev                   # Start frontend + backend concurrently
pnpm run dev:stop              # Stop the local dev servers
```

The development ports default to the ones the tools use out of the box,
**8100** (frontend) and **8000** (backend). Each port lives in the env file
of the mode, which the setup script writes: `FRONT_PORT` in
`front/.env.development` and `SERVER_PORT` in `back/.env.development`. The
generic file is not in that chain: it is never a source of a port, with the
same exception as the configuration (when the file of the mode does not exist
and the generic file does, the generic file decides the port too). The
shell overrides that value for a single run, for the case where another
project already holds the port:

```bash
FRONT_PORT=8201 BACK_PORT=8101 pnpm run dev
```

`fish` does not read the `VAR=value command` form, so there the same run is
`env FRONT_PORT=8201 BACK_PORT=8101 pnpm run dev`.

The env file the frontend reads is `front/.env.development` in development
mode and `front/.env.production` in production mode. The `.env*.example`
files next to them are templates, and no server reads them: a port changed
only in a template changes nothing. The entry points of the frontend print
the port in use and the file it comes from, and warn when a template
declares a port that is not the one in use.

The frontend is served by the Ionic CLI, which always passes its own
`--port` to Vite (8100 by default). The `serve:before` hook of
`front/ionic.config.json` (`front/scripts/ionic-serve-before.js`) gives the
CLI the port of the project before it computes the final one, and
`front/scripts/ionic-serve.mjs` does the same for `pnpm run dev`, so a
direct `ionic serve` and `pnpm run dev` listen on the same port. The stop
script resolves the ports the same way, so a run started with an override is
stopped with the same override (`FRONT_PORT=8201 pnpm run dev:stop`). The
stop script resolves the backend port from the file of the mode
(`back/.env.development`), the same file the server reads.

Both variables describe a development server, so the setup script only
writes them in development mode. In production the API runs behind nginx and
the frontend is served as a static bundle, so the env files of production
carry the real URLs and no port.

The frontend refuses to start when its port is occupied, so a second run
cannot end up serving a new UI against the backend of the first one. The
proxy of the frontend points at the port the backend really listens on, so
the two halves of a development run always meet. When the
frontend port changes, `FRONTEND_URL` and `SANCTUM_STATEFUL_DOMAINS` in
`back/.env.development` have to follow it.

## License

This project uses **dual licensing**:
- **Server** (`back/`, `dowardev/sso-server`): AGPL-3.0-only
- **SDKs and client packages** (`packages/sso-client/`, `front/`): MIT

See `LICENSE-COMMERCIAL.md` for commercial licensing options.

---

## Publishing sso-client to npm

The `@dowardev/sso-client` package lives in `packages/sso-client/` of this monorepo.
Unlike sso-server, npm accepts the package directly from the subdirectory — no
mirror repo is required.

> **The pipeline publishes it.** The `publish:npm` job of
> `.github/workflows/ci.yml` publishes the package automatically when the release
> tag is a stable semver tag (`vX.Y.Z`). The procedure below is the manual
> fallback for a hotfix outside a release.

### One-time setup

- Create an npm account and organization `dowardev` at npmjs.com.
- Run `npm login` once locally (auth persisted in ~/.npmrc).

### Publishing a new release

```bash
# 1. Bump version in packages/sso-client/package.json
#    (e.g. "version": "0.0.2")

# 2. Build the library (Vite produces dist/)
pnpm run build:sso-client

# 3. Publish (scoped packages require --access public the first time)
cd packages/sso-client
npm publish --access public
cd ../..

# 4. Commit the version bump and push
git add packages/sso-client/package.json
git commit -m "release(sso-client): vX.Y.Z"
git push origin <branch>
```

### Notes

- Publish directly from the working branch — no merge to `main` required.
- No tag needed for sso-client (npm is the registry of record, not git tags).
- Files included in the published package are controlled by the `files` field
  in `packages/sso-client/package.json` (currently only `dist`).

---

## Publishing sso-server to Packagist (manual subtree split)

The `dowardev/sso-server` Composer package lives in `packages/sso-server/` of this
monorepo. Packagist requires `composer.json` at the repository root, so we maintain a
mirror repo at `github.com/dowardev/sso-server` via `git subtree split`.

> **The pipeline publishes it.** The `publish:composer` job of
> `.github/workflows/ci.yml` performs the split, pushes it to the mirror repo and
> tags it, and it runs only for a stable semver tag (`vX.Y.Z`). The procedure
> below is the manual fallback for a hotfix outside a release.

### One-time setup

1. Create a blank repo `github.com/dowardev/sso-server` (public, no README/LICENSE).
2. From the monorepo root:
   ```bash
   git subtree split --prefix=packages/sso-server -b sso-server-split
   git checkout sso-server-split
   composer install
   vendor/bin/phpunit     # verify the test suite passes
   git checkout <original-branch>
   ```
3. Add the mirror remote and push:
   ```bash
   git remote add sso-server-mirror git@github.com:dowardev/sso-server.git
   git push sso-server-mirror sso-server-split:main
   ```
4. Tag the first release and push:
   ```bash
   git tag -a v0.1.0 sso-server-split -m "Initial release"
   git push sso-server-mirror v0.1.0
   ```
5. Register at `packagist.org/packages/submit` with URL
   `https://github.com/dowardev/sso-server.git` (the mirror, NOT the monorepo).

### Updating for a new release

The `sso-server-mirror` remote must point to the mirror that Packagist reads
(`git@github.com:dowardev/sso-server.git`). Older clones still have it pointing
to the legacy GitLab mirror; check it with `git remote -v` before pushing.

```bash
cd /home/dowardev/Documentos/programacion/sso
git subtree split --prefix=packages/sso-server -b sso-server-split
git push sso-server-mirror sso-server-split:main
git tag -a vX.Y.Z sso-server-split -m "Release vX.Y.Z"
git push sso-server-mirror vX.Y.Z
```

Packagist updates automatically when the new tag is pushed.

### Notes
- The mirror repo should NOT have CI/CD pipelines configured; the publication is
  driven by the monorepo workflow.
- Tags use standard semver `vX.Y.Z`.
- The monorepo itself (`github.com/dowardev/sso`) does not need tags for sso-server
  releases — all release metadata lives in the mirror.
