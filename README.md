# SSO Server

Centralized authentication server providing JWT-based Single Sign-On (SSO) for multiple applications. Supports OAuth2 Authorization Code flow with PKCE, DPoP (Demonstrating Proof of Possession), JWKS public key discovery and RBAC (Role-Based Access Control).

## Demo

Access the production frontend at: [SSO Frontend](https://sso.example.com)

## System Architecture

```
┌─────────────────────────────────────────────────────────────────┐
│                    CLIENT APPLICATIONS                           │
│         Web App              │        Mobile App                 │
└─────────────────────────────────────────────────────────────────┘
                                │
                                ▼
┌─────────────────────────────────────────────────────────────────┐
│                      SSO FRONTEND                                │
│              localhost:8100 (Ionic/Vue 8)                     │
│                    ├─ Admin Panel                                │
│                    ├─ Login/Register                             │
│                    └─ OAuth Pages                               │
└─────────────────────────────────────────────────────────────────┘
                                │
                                ▼
┌─────────────────────────────────────────────────────────────────┐
│                       SSO BACKEND                                │
│              localhost:8000 (Laravel 12)                       │
│                    ├─ JWT Auth (RS256)                           │
│                    ├─ OAuth2 + PKCE                              │
│                    ├─ DPoP Proof Verification                    │
│                    ├─ JWKS Key Distribution                      │
│                    └─ Admin API (Users, Sessions, Clients,       │
│                       Roles)                                    │
└─────────────────────────────────────────────────────────────────┘
```

---

## Quick Setup

The easiest way to get started is running the setup script from the repo root:

```bash
# Development setup (writes back/.env.development from .env.development.example)
./setup.sh --dev

# Production setup (interactive prompts for all values)
./setup.sh
```

The script handles the entire setup: dependencies, the env file of the mode it
configures, JWT keys, database migrations, seeders, and frontend
configuration. See `./setup.sh --help` for all options.

An installation that still carries the generic file keeps its configuration:
when the file of the mode does not exist and the generic file does, the setup
makes the generic file the file of the mode, so the `APP_KEY` and the
database credentials of that installation survive the setup.

---

## Tech Stack

### Backend

- Laravel 12
- lcobucci/jwt (RS256 signed JWT)
- lcobucci/clock (JWT validation clock)
- Laravel Sanctum (optional session cookies)

### Frontend

- Vue.js 3
- Ionic Vue 8
- TypeScript
- Vite
- Capacitor

---

## Prerequisites

- Node.js LTS
- pnpm
- PHP 8.3+ (the CI pipeline runs the suite on PHP 8.4)
- Composer
- OpenSSL
- MySQL

---

## Project Structure

```
sso/
├── back/                    # Laravel 12 backend
│   ├── app/                 # Controllers, Models, Services
│   ├── config/              # JWT configuration
│   ├── database/            # Migrations & Seeders
│   ├── keys/                # RSA key pair (private.pem, public.pem)
│   └── routes/             # API & Web routes
├── front/                   # Ionic/Vue 8 frontend
│   ├── src/                # Services, Views, Router
│   └── dist/               # Production build output
├── packages/                # Shared libraries
│   ├── sso-client/         # @dowardev/sso-client (OAuth2 PKCE + DPoP + axios)
│   └── sso-server/         # dowardev/sso-server (DPoP verification, Laravel middleware)
├── AGENTS.md               # Developer reference
├── DEPLOY.md               # Deployment guide
├── README.md               # This file
└── package.json            # Workspace orchestrator
```

---

## Installation

### Backend

```bash
cd back

# Install PHP dependencies
composer install

# Generate RSA keys for JWT (auto-creates back/keys/ if needed)
php artisan jwt:generate-keys

# Configure environment (copy full development template into the file of the mode)
cp .env.development.example .env.development
php artisan key:generate

# Run migrations
php artisan migrate

# Seed database (roles and settings only — first admin created via setup wizard)
php artisan db:seed --class=RoleSeeder
php artisan db:seed --class=SettingSeeder

# Start server
php artisan serve --port=8000
```

> **Note:** The first admin user is created via the setup wizard on first access (see [Initial Setup](#initial-setup-first-run)). `AdminUserSeeder` is omitted intentionally — use it only for manual dev seeding.

### Frontend

```bash
cd front

# Install dependencies
pnpm i

# Configure environment
cp .env.development.example .env.development

# Start development server
pnpm run dev
```

### Both (from root)

```bash
pnpm install
pnpm run dev       # Start both frontend and backend
```

### Overriding the development ports

The defaults are the ports Ionic and Laravel use out of the box: **8100** for
the frontend and **8000** for the backend.

The frontend is served by the Ionic CLI (`ionic serve`), the way an Ionic
app is served. The CLI always hands its own `--port` to Vite (8100 by
default), so the project resolves the port before the server starts: the
`serve:before` hook of `front/ionic.config.json` gives the CLI the port of
the project, and `front/scripts/ionic-serve.mjs` does the same for
`pnpm run dev`. A direct `ionic serve` and `pnpm run dev` therefore listen
on the same port: the default of the project, which is also the default of
the CLI (8100).

Each port has its own place to live, and the value that wins is the one
read first:

1. The command line, when it names a port. A port given to the CLI is what
   the developer asked for in that run, so nothing else decides anything:

```bash
ionic serve --port=5175        # a direct run of the CLI
pnpm run dev -- --port=5175    # the run of the project
```

   The env files and the shell only decide the port when the command does
   not name one. With an explicit port the run reports where the port came
   from:

```text
ionic-serve: the frontend port is 5175 (from the command line)
```

2. The shell, for a single run. `FRONT_PORT` and `BACK_PORT` override
   everything else, which is what a developer needs when the port of the
   project is already taken by another project on the same machine:

```bash
FRONT_PORT=8201 BACK_PORT=8101 pnpm run dev
```

`fish` does not read the `VAR=value command` form, so there the same run is
`env FRONT_PORT=8201 BACK_PORT=8101 pnpm run dev`.

The ports in these examples are example ports, not the ports of the project:
they show ONE run for a developer whose defaults (8100 and 8000) are already
taken by another project. The project itself keeps the defaults of the
tools, and the file of the mode decides them.

3. The env file of the mode, which is the default of the project. The
   setup script writes the port there, so the value survives every run:
   `FRONT_PORT` in `front/.env.development` (read by the Vite configuration)
   and `SERVER_PORT` in `back/.env.development` (read by the backend before
   Laravel loads any env file). Both sides have ONE file per mode, and it is
   the only one that decides: the generic file (`back/.env`, `front/.env`)
   and the local variants are never a source, they are read only to report
   the declarations they hold.
4. The default of the tool, **8100** for the frontend and **8000** for the
   backend, when neither the command line nor the shell nor the env file
   names a port.

The backend resolves its port in four steps, and the first one needs no
explanation:

1. `--port`, when the command carries it. `pnpm run dev:back` passes
   `--port=$BACK_PORT` to `artisan serve`, so the supported entry point does
   not depend on how the shell exports a variable:

```bash
BACK_PORT=8101 pnpm run dev:back
```

   A port in the command line beats every variable and every file: with an
   explicit `--port` the resolver publishes nothing, so `SERVER_PORT` and the
   file of the mode do not move the server. The env files of the backend
   decide the port only when the command runs without one.

2. `SERVER_PORT` in the environment of the process. Laravel takes it as the
   default of the option (`Env::get('SERVER_PORT')` in `ServeCommand`), so an
   exported `SERVER_PORT=8101` moves the server. A variable that is not
   exported is invisible to the child process: `SERVER_PORT=8101` on its own
   in bash or zsh, and `set SERVER_PORT 8101` in fish, leave the application
   reading its env file and listening on 8000. To reach the process, export
   the variable (`export SERVER_PORT=8101`, or `set -x SERVER_PORT 8101` in
   fish) or name the port in the command (`php artisan serve --port=8101`).
3. The env file of the mode: `back/.env.development` in development and
   `back/.env.production` in production. The mode is resolved BEFORE any
   file is read (`back/bootstrap/env-mode.php`): the command line names it
   (`php artisan serve --env=production`), then `APP_ENV` in the environment
   of the process, then the channel `SSO_ENV_MODE`, and finally the default
   of the package (`development` in the console, `production` in a web
   request). An `APP_ENV` written inside a file never selects the mode: the
   resolution happens before any file is read. That file of the mode is the
   only file the application reads, so the port it declares decides; the
   generic `back/.env` and the local variants are read only to report the
   declarations they hold, and the report names the file of the mode where
   each one belongs. The frontend follows the same rule, so the proxy and the
   server always choose the same file. When the backend runs with
   `--env=production`, tell the frontend the same way
   (`APP_ENV=production pnpm run dev`), or name the port (`BACK_PORT` /
   `VITE_PROXY_TARGET`). A declaration that is not a port (an empty value, a
   word, a port out of range) decides nothing: the backend ignores it and
   asks the next source, the same way dotenv ignores it.
4. The default of the tool, **8000**.

`php artisan serve` says which port it took and where it came from, when the
port came from the environment or from a file:

    backend-port: the backend port is 8000 (from .../back/.env.development)

When nothing declares a port, the server keeps the default of Laravel (8000)
and the line is not printed: there is no origin to report. An explicit
`--port` is reported by Laravel itself, and the resolver stays quiet.

The proxy of the frontend points at the port the backend really listens on:
the Vite configuration resolves the port of the backend with the same rules
(`front/config/devPorts.ts`), and the only file it reads for it is the file
of the mode of the backend (`back/.env.development`), so the proxy of a
development run and the server of that run always meet.
`VITE_PROXY_TARGET` remains the explicit override, and it wins over
everything.

The env file that the frontend reads is `front/.env.development` in
development mode, and `front/.env.production` in production mode. It is the
only file that decides: the generic file `front/.env` and the local variants
(`front/.env.local`, `front/.env.<mode>.local`) are read only to report the
declarations they hold, and a declaration of one of them never reaches the
application. The `.env*.example` files next to them are templates: they are
the seed of a real env file and no server ever reads them, so a change made
only to a template changes nothing. The entry points of the frontend say where the
port in use comes from, so the file that is really in charge is never a
guess:

```text
ionic-serve: the frontend port is 8100 (from front/.env.development)
```

When a template declares a port that is not the one in use, the same entry
point warns about it and names the file the frontend reads.

The port of the frontend has ONE home: the env file of the mode. The other
variants do not decide it: the generic file `front/.env` (the base of every
mode) and the local ones `front/.env.local` and `front/.env.development.local`.
A `FRONT_PORT` written in any of them does not decide anything, and the entry
points say so and name the file the value belongs in:

```text
ionic-serve: front/.env declares FRONT_PORT=8201, but the port of the frontend does not come from that file: the port in use comes from front/.env.development. Move FRONT_PORT to front/.env.development, or delete front/.env.
```

Every extra variant would be another guess for the developer, so there is
only one: the file of the mode decides, and the shell decides over it.

To keep a different port for good, change `FRONT_PORT` in
`front/.env.development` (the setup script writes that file from the
`FRONTEND_URL` of the backend, so the two entries below have to follow) or
start a single run with `FRONT_PORT=8201 pnpm run dev`.

Both variables describe a development server, so the setup script only
writes them in development mode. In production the API runs behind nginx and
the frontend is served as a static bundle: no port is part of that contract,
and the env files of production carry the real URLs instead.

The frontend refuses to start when its port is occupied instead of moving to
the next free port: a second instance that silently listens somewhere else
would serve a new UI against the backend of the first one.

Two things follow when the frontend port changes:

- `FRONTEND_URL` in `back/.env.development` must point to the new port,
  otherwise the backend keeps generating links to the old one.
- `SANCTUM_STATEFUL_DOMAINS` in `back/.env.development` must list the new
  port, otherwise the API answers the browser without the stateful session
  cookie.

To stop a run that is still holding the ports:

```bash
pnpm run dev:stop
```

The stop script resolves the ports the same way — the backend port comes
from `back/.env.development`, the file of the mode — so it stops the servers
that were actually started. A run started with an override is stopped with
the same override:

```bash
FRONT_PORT=8201 pnpm run dev:stop
```

---

## Initial Setup (First Run)

On first access, the SSO server runs a setup wizard:

1. **Status check** — Backend polls `GET /api/setup/status`
2. If no users exist → frontend redirects to `/setup`
3. **Form** — Name, username, email, password, confirm
4. **Submit** — `POST /api/setup/admin` creates the first admin
5. **Done** — `setup_completed` saved in localStorage, redirects to login

> Protected by `EnsureSetupNotCompleted` middleware — cannot run twice.

---

## Environment Configuration

### Backend (`back/.env.<mode>`)

The backend reads exactly ONE env file: the file of the mode.

| File                            | Mode                         | Purpose                             |
| ------------------------------- | ---------------------------- | ----------------------------------- |
| `back/.env.development`         | Development                  | **Actual** development variables    |
| `back/.env.production`          | Production                   | **Actual** production variables     |
| `back/.env.testing`             | Test suite (`composer test`) | **Actual** variables of the tests  |
| `back/.env.development.example` | Development                  | Template                            |
| `back/.env.production.example`  | Production                   | Template                            |
| `back/.env.testing.example`     | Test suite                   | Template                            |
| `back/.env.example`             | —                            | Report-only: names the mode templates |

The generic file `back/.env` and the local variants (`back/.env.local`,
`back/.env.<mode>.local`) are never a source: they are read only to report
the declarations they hold, and the report names the file of the mode where
each one belongs. The one exception is a missing file of the mode: when it
does not exist and the generic file does, the generic file decides so a
server that still carries it keeps serving, and the report names the
fallback. The port follows the same exception: when the file of the mode does
not exist, the generic file decides the port too, so an installation that
still carries it keeps the port it declares.

The mode is resolved before any file is read: the command line
(`--env=<mode>`), then `APP_ENV` in the environment of the process, then the
channel `SSO_ENV_MODE`, and finally the default of the package
(`development` in the console, `production` in a web request). An `APP_ENV`
written inside a file never selects the mode. `APP_ENV=local` is not a mode
name: it is a valid value of the application environment inside the
development file, and it keeps the relaxed throttles of the development mode.

| Variable                 | Description            | Example                 |
| ------------------------ | ---------------------- | ----------------------- |
| `APP_URL`                | Application URL        | `http://localhost:8000` |
| `DB_CONNECTION`          | Database driver        | `mysql`                 |
| `CACHE_STORE`            | Cache driver           | `database`              |
| `JWT_ISSUER`             | JWT issuer             | `http://localhost:8000` |
| `JWT_TOKEN_EXPIRATION`   | Token lifetime (sec)   | `3600`                  |
| `JWT_REFRESH_EXPIRATION` | Refresh lifetime (sec) | `2592000`               |
| `JWT_REFRESH_INACTIVITY` | Max inactivity (sec)   | `604800`                |

> **Note:** For development, use the full template `back/.env.development.example`. For production, use `back/.env.production.example` (see [DEPLOY.md](./DEPLOY.md) for the complete variable reference).

### Frontend (`front/.env.<mode>`)

The frontend reads exactly ONE env file: the file of the mode. Vite loads the
generic file and the local variants on its own, so the project publishes the
values itself: the file of the mode decides, the shell wins over it, and a
declaration of an ignored file never reaches the application (it is
neutralized and reported at startup).

| File                             | Command          | Purpose                         |
| -------------------------------- | ---------------- | ------------------------------- |
| `front/.env.development`         | `pnpm run dev`   | Local development               |
| `front/.env.development.example` | —                | Template for local setup        |
| `front/.env.production`          | `pnpm run build` | **Actual** production variables |
| `front/.env.production.example`  | —                | Template for deployment         |

> **Note:** every env file of the frontend is gitignored; only the `.example` templates are tracked. For production, copy `front/.env.production.example` and configure with your real URLs.

---

## Authentication Flows

### 1. Direct Login (API)

```bash
curl -X POST http://localhost:8000/api/login \
  -H "Content-Type: application/json" \
  -d '{
    "email": "user@example.com",
    "password": "password123",
    "client_id": "main-app"
  }'
```

**Response:**

```json
{
  "user": { "id": 1, "name": "John Doe", "email": "user@example.com" },
  "token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiJ9...",
  "token_type": "Bearer",
  "expires_in": 3600
}
```

### 2. OAuth2 Authorization Code + PKCE

**Step 1 - Authorization Request (authenticated):**

```bash
curl -X POST http://localhost:8000/api/oauth/authorize \
  -H "Authorization: Bearer {user_jwt}" \
  -H "Content-Type: application/json" \
  -d '{
    "client_id": "main-app",
    "redirect_uri": "https://miapp.com/callback",
    "code_challenge": "base64url_encoded_challenge",
    "code_challenge_method": "S256",
    "state": "random_state"
  }'
```

**Step 2 - Token Exchange (public):**

```bash
curl -X POST http://localhost:8000/api/oauth/token \
  -H "Content-Type: application/json" \
  -d '{
    "code": "authorization_code",
    "client_id": "main-app",
    "redirect_uri": "https://miapp.com/callback",
    "code_verifier": "original_verifier"
  }'
```

### 3. JWKS Public Key Discovery

The `/.well-known/jwks` endpoint exposes the server's RSA public key, allowing client applications to verify JWT tokens.

When a client app receives a JWT from SSO, it:

1. Queries `/.well-known/jwks`
2. Gets the RSA public key
3. Verifies the JWT signature

This is an OAuth2/OpenID Connect standard enabling trusted token verification across applications.

### 4. DPoP (Demonstrating Proof of Possession)

DPoP binds tokens to a specific RSA key pair for additional security:

1. **Frontend** generates RSA key pair in browser (stored in IndexedDB)
2. **Login/Register** includes `dpop_public_key` (JWK) in request
3. **Backend** embeds `cnf.jkt` (JWK thumbprint) claim in JWT
4. **Subsequent requests** include DPoP proof JWT signed with private key
5. **Backend** verifies DPoP proof matches `cnf.jkt` claim

---

## SSO Client Library

The `@dowardev/sso-client` package provides a typed OAuth2 client with PKCE and DPoP support. Source code is at `packages/sso-client/`.

```bash
# Build the library
pnpm run build:sso-client
```

To integrate into a TypeScript application:

```ts
import { SSOClient } from "@dowardev/sso-client";

const client = new SSOClient({
  clientId: "my-app",
  serverUrl: "https://sso.example.com",
  redirectUri: "https://myapp.com/callback",
});

await client.login({ email: "user@example.com", password: "..." });
```

### Published packages

| Package | Registry | Install |
|---------|----------|---------|
| `@dowardev/sso-client` | npm | `npm install @dowardev/sso-client` |
| `dowardev/sso-server` | Packagist | `composer require dowardev/sso-server` |

See [DEPLOY.md](./DEPLOY.md) for publishing and release procedures.

---

## SSO Client Registration

Every application using this SSO must register as an **SSO Client** with a unique `client_id`.

### Create Client (Admin Only)

```bash
curl -X POST http://localhost:8000/api/admin/clients \
  -H "Authorization: Bearer {admin_token}" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "My Application",
    "client_id": "main-app",
    "client_secret": "optional-secret",
    "redirect_url": "https://miapp.com/callback",
    "active": true
  }'
```

**Fields:**

- `name` — Display name for the application
- `client_id` — Unique identifier (required for all auth flows)
- `client_secret` — Optional secret for confidential clients
- `redirect_url` — Callback URI whitelist (validated during OAuth2)
- `active` — Enable/disable the client

---

## Admin Panel

The frontend admin panel (`/admin`) provides a web interface to manage:

- **Dashboard** — System status summary
- **Users** — CRUD operations, toggle admin status, view sessions
- **Sessions** — View and revoke active sessions globally or per user
- **SSO Clients** — Register and manage applications using the SSO
- **Roles** — Manage RBAC roles (admin, moderator, standard)
- **User Roles** — Assign roles to users with client scope
- **Config** — Runtime settings
- **Security** — CSP headers and allowlist
- **Design** — Theme and UI customization
- **Health** — System metrics (usage, errors, cache stats)

**Access:** Login with an admin account at `/login`, then navigate to `/admin`.

---

## Useful Commands

```bash
# Backend
php artisan serve --port=8000       # Start server
php artisan route:list               # List routes
php artisan db:seed                  # Seed database
php artisan migrate                  # Run migrations
php artisan config:clear             # Clear config cache

# Frontend
pnpm run dev                        # Development server (port 8100)
pnpm run build                      # Production build (vue-tsc typecheck + Vite)
pnpm run lint                       # Lint (oxlint + ESLint)

# Root monorepo
pnpm run dev:stop                   # Stop the local dev servers (same ports the run used)
```

---

## Licencia y Modelo Comercial

Este monorepo contiene componentes con licencias distintas:

| Componente | Licencia | Descripción |
|------------|----------|-------------|
| **Servidor Core (`back/`)** | **AGPLv3** (Dual: AGPLv3 + Comercial) | Servidor SSO principal. Uso SaaS requiere liberar código o licencia comercial. |
| **SDKs / Clientes (`packages/`, `front/`)** | **MIT** | Libre uso en cualquier proyecto (comercial u open source). |

### Dual Licensing (Servidor Core)

- **AGPLv3:** Libre uso si compartes tus modificaciones bajo AGPLv3. Aplicable si operas el servidor como servicio (SaaS).
- **Licencia Comercial:** Para uso cerrado/empresarial sin liberar código. Contacto: `contacto@dowardev.com`

Ver `LICENSE` (AGPLv3) y `LICENSE-COMMERCIAL.md` en la raíz.
Ver `back/LICENSE` para el servidor.
Ver `packages/*/LICENSE`, `front/LICENSE` para SDKs (MIT).

[![Built with Gentle-AI](https://raw.githubusercontent.com/Gentleman-Programming/gentle-ai/main/docs/assets/brand/built-with-gentle-ai.png)](https://github.com/Gentleman-Programming/gentle-ai)
