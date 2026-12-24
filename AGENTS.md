# AGENTS.md - SSO Server

## Project Structure

Monorepo with workspaces:
- `back/` — Laravel 12 backend (PHP 8.3+)
- `front/` — Ionic Vue 8 frontend (Node.js, pnpm)
- `packages/sso-client/` — TS library `@dowardev/sso-client` (OAuth2 PKCE + DPoP + axios)
- `packages/sso-server/` — PHP library `dowardev/sso-server` (Laravel, DPoP verification)

## Developer Commands

```bash
# Run both services (concurrently)
pnpm run dev

# Run individually
pnpm run dev:front  # Ionic CLI dev server (Vite under the hood)
pnpm run dev:back  # php artisan serve --port=8000

# Use other ports when the defaults are taken (defaults: 8100 / 8000)
# The env file of the project carries the default of each port
# (FRONT_PORT in front/.env.development, SERVER_PORT in back/.env.development) and
# the shell overrides it for a single run.
FRONT_PORT=8201 BACK_PORT=8101 pnpm run dev

# fish does not read the VAR=value command form:
env FRONT_PORT=8201 BACK_PORT=8101 pnpm run dev

# Stop the local dev servers (the backend port comes from back/.env.development)
pnpm run dev:stop

# Build frontend (typecheck + Vite build)
cd front && pnpm run build

# Build sso-client library
cd packages/sso-client && pnpm run build
```

## Setup Script

A single `./setup.sh` script at repo root handles the entire setup process:

```bash
# Interactive (recommended for first time)
./setup.sh

# Development mode (.env.development.example)
./setup.sh --dev

# Non-interactive (uses SSO_* env vars)
SSO_DB_DATABASE=myapp ./setup.sh --non-interactive

# Skip backups
./setup.sh --no-backup

# Skip frontend build
./setup.sh --skip-front-build
```

The script:
- Detects hosting type (VPS vs shared)
- Copies the template of the mode into the file of the mode
  (`back/.env.development` in development, `back/.env.production` in
  production), and reads and backs up that file
- Generates APP_KEY, JWT keys
- Runs migrations and seeders
- Configures the frontend file of its mode (`front/.env.development` /
  `front/.env.production`)
- Validates everything with healthchecks

See `.opencode/plans/2026-07-24-setup-script-design.md` for the full design spec.

## Backend Setup

```bash
cd back
composer install
cp .env.development.example .env.development
php artisan key:generate
php artisan jwt:generate-keys  # Creates back/keys/private.pem & public.pem
php artisan migrate
php artisan db:seed --class=RoleSeeder
php artisan db:seed --class=SettingSeeder
php artisan serve --port=8000
```

> **First admin:** created via the frontend setup wizard at `/setup` on first access (blocked by `EnsureSetupNotCompleted` middleware once any user exists). `AdminUserSeeder` is intentionally omitted — use it only for manual dev seeding.

## Testing

```bash
# Backend tests (PHPUnit)
cd back && composer test

# Frontend unit tests (Vitest, non-interactive, reports coverage to front/coverage)
cd front && pnpm run test:unit

# Frontend e2e (Cypress)
cd front && pnpm run test:e2e

# Frontend lint
cd front && pnpm run lint
```

The backend suite reads `back/.env.testing`, selected by `APP_ENV=testing` in
`back/phpunit.xml` (`force="true"`, so the mode of the tests always wins).
The CI prepares that file (`cp .env.testing.example .env.testing`) and runs
the artisan commands with `--env=testing`.

## Key Notes

- Backend runs on **port 8000** (the Laravel default)
- Frontend dev server runs on **port 8100** (the default of `ionic serve`); both ports are overridable with
  `FRONT_PORT` and `BACK_PORT`. The Vite server uses `strictPort`, so a run
  whose port is taken fails instead of listening somewhere else
- One file per mode decides, on both sides. The backend reads exactly one
  env file: `back/.env.development`, `back/.env.production` or
  `back/.env.testing`, and Laravel is pointed at it with
  `loadEnvironmentFrom`. The generic file `back/.env` and the local variants
  (`back/.env.local`, `back/.env.<mode>.local`) are never a source: they are
  read only to report the declarations they hold, and the report (on STDERR
  in the CLI) names the file of the mode where each one belongs. A missing
  file of the mode is the one exception: the generic file decides then, so
  a server that still carries it keeps serving. The
  frontend reads exactly one env file too: `front/.env.development` in
  development and `front/.env.production` in production. Vite loads the
  generic file and the local variants on its own, so the project publishes
  the values itself: the file of the mode decides, the shell wins over it,
  and a declaration of an ignored file never reaches the application (it is
  neutralized and reported at startup)
- The mode of the backend is resolved before any file is read
  (`back/bootstrap/env-mode.php`): the command line (`--env=<mode>`), then
  `APP_ENV` in the environment of the process, then the channel
  `SSO_ENV_MODE`, and finally the default of the package (`development` in
  the console, `production` in a web request). An `APP_ENV` written inside
  a file never selects the mode. `APP_ENV=local` is not a mode name: it is a
  valid value of the application environment inside the development file, and
  it keeps the relaxed throttles of the development mode
- The backend port is resolved before Laravel loads any env file
  (`back/bootstrap/env-port.php`): `--port` first (what `pnpm run dev:back`
  passes from `BACK_PORT`), then `SERVER_PORT` **in the environment of the
  process** (an exported variable; a shell variable that is not exported never
  reaches the child process), then `SERVER_PORT` in the env file of the mode
  (`back/.env.development`; `back/.env.production` when the command names
  it (`php artisan serve --env=production`) or when `APP_ENV=production` is
  exported), and finally the default 8000. The generic file is not in that
  chain, with the same exception as the configuration: when the file of the
  mode does not exist and the generic file does, the generic file decides the
  port too. A declaration that is not a port decides nothing and the next
  source is asked. The frontend follows the same rule, so the proxy and the
  server choose the same file. `php artisan serve` prints the port it took
  and the file it came from, when the port came from the environment or from
  a file
- A port given to the CLI is the strongest source, on both sides: the
  developer asked for that port in that run, so the env files and the shell
  decide nothing. With an explicit `--port` the backend resolver publishes
  nothing (`php artisan serve --port=5175`), and the frontend wrapper does
  not add its own `--port` next to the one of the command line
  (`ionic serve --port=5175`, `pnpm run dev -- --port=5175`): the Ionic CLI
  ignores the port when the flag appears twice and falls back to 8100
- The frontend is started by the Ionic CLI, which always passes its own
  `--port` to Vite (8100 by default). The `serve:before` hook of
  `front/ionic.config.json` (`front/scripts/ionic-serve-before.js`) gives the
  CLI the port of the project before it computes the final one, and
  `front/scripts/ionic-serve.mjs` does the same for `pnpm run dev`, so a
  direct `ionic serve` and `pnpm run dev` listen on the same port
- Each port has two places to live: the env file of the mode is its
  default (`FRONT_PORT` in `front/.env.development`, read by the Vite
  configuration; `SERVER_PORT` in `back/.env.development`, read by the
  backend before Laravel loads any env file), and the shell overrides it for
  a single run. The shell wins. The setup script writes the backend port in
  the file of the mode it configures
- The origin the backend trusts for the browser follows the port of the
  frontend: the backend derives it from `FRONTEND_URL` (the file of the mode)
  and, when the shell exports `FRONT_PORT` for a single run, the port of the
  shell replaces the port of the declaration — the same precedence the
  frontend applies to its own port. The port of the command line (`--port`)
  never leaves the frontend process, so a run that overrides the port only
  through the command line leaves the backend trusting the declared origin:
  export `FRONT_PORT` for that. The override reaches a local origin only,
  because both port variables describe a development server (in production
  the frontend is a static bundle with no port of its own). The allowlist of
  WebAuthn names the effective origin; the CORS list keeps the declared one
  next to it. The effective origin is the canonical one: the port that the
  scheme already implies is not part of it, because the browser serializes
  `http://localhost:80` as `http://localhost`
- The proxy of the frontend points at the port the backend really listens
  on: the Vite configuration resolves the port of the backend with the same
  rules (`front/config/devPorts.ts`), and the only file it reads for it is
  the file of the mode of the backend, so the proxy and the server of a
  development run always meet.
  `VITE_PROXY_TARGET` stays the explicit override and wins over everything
- The env file the frontend reads is `front/.env.development` (development)
  or `front/.env.production` (production), and it is the only one that
  decides. The `.env*.example` files next to
  them are templates and no server reads them: editing one alone changes
  nothing. The entry points of the frontend print the port and the file it
  comes from, and warn when a template declares a port that is not the one
  in use
- The frontend reads the env file of the mode: `front/.env.development` in
  development mode. The port has ONE home, that file: the generic
  `front/.env` (the base of every mode) and the local variants
  `front/.env.local` and `front/.env.development.local` do NOT decide it. A
  `FRONT_PORT` written only there has no effect, and the entry points say
  so and name the file the value belongs in
- When an env file declares the port and another one wins over it, the entry
  points say it and name the file to edit
- Both port variables describe a development server, so the setup script
  writes them only in development mode. In production the API runs behind
  nginx and the frontend is a static bundle: the env files carry the real
  URLs and no port
- Backend requires **PHP 8.3+** (`back/composer.json` pins `^8.3`); the CI pipeline runs the suite on PHP 8.4
- The frontend requires **Node 22.18 or newer**: the Ionic CLI loads the chain of the ports with Node, and Node only executes a TypeScript file when it strips the types, which it does from 22.18. `.nvmrc` holds the version a checkout uses (24, the one the CI runs) and `front/package.json` declares the minimum in `engines`
- JWT uses RS256; keys must exist in `back/keys/` before token generation
- Frontend build (`pnpm run build`) runs **vue-tsc** (typecheck) before the Vite build;
  lint is a separate script (`pnpm run lint` = oxlint + ESLint)
- Root `package.json` uses pnpm workspaces; always use `pnpm` from root
- OAuth2 clients must be registered via admin API before use
- A backend that resolves roles through `packages/sso-server` **requires** a confidential client whose `grant_types` allow `client_credentials` and its secret in `SSO_CLIENT_SECRET`: the access token the SSO mints from a DPoP-bound refresh token carries the DPoP binding (`cnf.jkt`), so it cannot be replayed from a server to ask for the roles, and the resolver has no `/me` fallback — without the credential it fails with `SsoConfigurationException`

## Architecture

- `back/app/` — Controllers, Models, Services
- `back/routes/api.php` — All API endpoints
- `front/src/` — Vue components, views, router, stores
- `packages/sso-client/src/` — OAuth2 PKCE + DPoP client library source
- `packages/sso-server/src/` — DPoP verification, JWT validation, middleware
- `/.well-known/jwks` — JWKS endpoint for JWT verification

## Code Conventions

### Frontend (TypeScript): Named Parameters Pattern

All functions must use a single `params` object instead of positional parameters. Destructure inside the function body.

```ts
// ✅ Correct
function holaMundo(params: { objeto1: string; objeto2: number }) {
  const { objeto1, objeto2 } = params
}

// ❌ Wrong
function holaMundo(objeto1: string, objeto2: number) { ... }
```

> This pattern requires TypeScript. In plain JS the inline type annotation is invalid syntax — use JSDoc `@param` instead if needed.

### Frontend (Vue Components): Controller or Composable Communication

Vue components may contain any **local** logic (props, emits, computed, watch, onMounted, reactive variables, internal functions, etc.) that is internal to the component. However, any logic that is **shared** with or reused by other parts of the application — such as API calls, store access, or cross-component business logic — must go through **controllers or composables**, depending on what best fits the case. These are the bridge between Vue components and external application layers.

```ts
// ✅ Correct — local logic in component is fine
const isOpen = ref(false)
const label = computed(() => isOpen.value ? 'Open' : 'Closed')
onMounted(() => { isOpen.value = true })

// ✅ Correct — shared logic uses a controller
import { useAuthController } from '@/controllers/authController'
const controller = useAuthController()
controller.login(params)

// ✅ Correct — shared logic uses a composable
import { useAuth } from '@/composables/useAuth'
const { login } = useAuth()
login(params)

// ❌ Wrong — component accesses store directly
import { useAuthStore } from '@/stores/auth'
const store = useAuthStore()

// ❌ Wrong — component calls API service directly
import { authApi } from '@/services/auth'
authApi.login(params)
```

### Frontend (Vue Components): Template Structure

There are two distinct template patterns depending on the file type: **Pages** (route-level views) and **Components** (reusable UI blocks). Both must follow the numbered section structure in the script.

#### Pages (`src/views/`)

Pages are route-level views. Root element is `<ion-page>` with `<ion-header>` and `<ion-content>`.
Reference: `guides/TemplatePage.vue`

```vue
<template>
  <ion-page>
    <ion-header>...</ion-header>
    <ion-content>
      <ion-grid>
        <ion-row class="ion-justify-content-center">
          <ion-col size="4"><!-- content --></ion-col>
        </ion-row>
      </ion-grid>
    </ion-content>
    <!-- popovers -->
    <!-- alerts -->
    <!-- modals -->
  </ion-page>
</template>
```

#### Components (`src/views/**/components/` or `src/components/`)

Components are reusable blocks. NO `<ion-page>`, NO `<ion-header>`, NO `<ion-content>`.
Reference: `guides/TemplateComponent.vue`

```vue
<template>
  <!-- No ion-page — this is a reusable component -->
  <ion-list class="transparent">
    <ion-card>
      <ion-item lines="full" class="transparent">...</ion-item>
    </ion-card>
  </ion-list>
</template>
```

**Script (`<script lang="ts" setup>`) — same numbered section structure for both:**

```ts
<script setup lang="ts>
// 1. Imports (ionic/vue/ionicons)
//    - Vue: ref, computed, watch, onMounted, etc.
//    - Ionicons: addOutline, chevronBackOutline, etc.
//    - Utilities: date-fns, messages, db, etc.
//    - Ionic: IonButton, IonContent, IonDatetime, etc.
//    - Local packages: @/utils/..., @/store/..., etc.
import { ref, computed, onMounted } from 'vue'
import { addOutline } from 'ionicons/icons'
import { format } from 'date-fns'
import { IonButton, IonContent, IonDatetime } from '@ionic/vue'

// 2. Controllers / Composables
//    - Import and instantiate controllers/composables
import { AuthController } from '@/controllers/authController'
const authController = new AuthController()

// 3. Components
//    - Import child Vue components
import ChildComponent from '@/components/ChildComponent.vue'

// 4. Interface and types imports
//    - ONLY types/interfaces (import type)
import type { User, EventItem } from '@/stores/userStore'
import type { ViewCalendar } from '@/store/calendarStore'

// 5. Main (props, emits, etc.)
defineProps<{ items: Item[] }>()
defineEmits<{ update: [value: string] }>()

// 6. Vars and const
const isOpen = ref(false)
const loading = ref(false)

// 7. Watch
watch(() => props.items, (val) => { /* ... */ })

// 8. Computed
const filtered = computed(() => items.value.filter(...))

// 9. OnMounted
onMounted(() => { loadData() })

// 10. Functions (named parameters pattern)
function loadData(params: { force?: boolean }) { /* ... */ }
</script>
```

**Rules:**
- Each section **must** have its numbered comment (`// 1.`, `// 2.`, etc.)
- Section 1 groups **all** value imports (no types)
- Section 4 is **exclusively** `import type`
- ⚠️ **Ionic imports go in section 1**, never in section 4

### Frontend (Vue Components): Controller vs Composable Decision

Determines when to use a **controller** vs a **composable**:

| Scenario | Use | Example |
|-----------|------|---------|
| Pure business logic (CRUD, calculations, rules) | Controller | `accountsController.getAccounts()` |
| Reactive state + logic (ref, computed, watch) | Composable | `useAccountSelection({ items, getAccountId })` |
| Pinia store access + logic | Controller or Composable | `budgetDayStore.saveBudgetData()` in controller |
| Shared logic across multiple components | Composable | `useAttachments`, `useDatePicker` |
| Operations that do NOT need Vue state | Controller | `budgetEntriesController.getEntries()` |
| Operations that DO need reactive state | Composable | `useDeleteConfirm({ onConfirm })` |

**General rule:** If you need `ref`, `computed`, `watch`, or `onMounted` → **composable**.
If you only need pure functions or data access → **controller**.

### Frontend (Vue Components): Ionic Imports

All Vue components that use Ionic components in their template **must explicitly import** those components in **section 1** (`// 1. Imports (ionic/vue/ionicons)`) of the script.

```ts
// ✅ Correct — imports what the template uses in section 1
import { IonButton, IonContent, IonDatetime, IonPopover } from '@ionic/vue'

// ❌ Incorrect — uses IonDatetime in template but does not import it
// (TypeScript cannot infer types: $el is never, methods reset/confirm/cancel do not exist)

// ❌ Incorrect — importing Ionic in section 4 (types)
```

> Ionic Vue registers components globally via `app.use(IonicVue)`, but TypeScript needs the import in **section 1** to correctly infer types (e.g. `InstanceType<typeof IonDatetime>`, access to `$el`, methods like `reset()`, `confirm()`, `cancel()`).

### Frontend (Ionic): Ionic-First Layout

Prefer Ionic layout utilities over custom CSS:

- `ion-grid` / `ion-row` / `ion-col` for responsive layout (never manual flexbox for page layout)
- Utility classes: `ion-padding-*`, `ion-margin-*`, `ion-text-*`, `ion-justify-content-*`, `ion-align-items-*`
- `ion-list` with `ion-item` for forms instead of `<div>` with CSS
- `ion-card` for cards
- Modals: `ion-modal` with `ion-header` + `ion-content`
- Popovers: `ion-popover` with `ion-content`
- Do NOT use `<div>` with manual styles when an equivalent Ionic component exists

## Release Conventions

Tags use standard semver format `vX.Y.Z` in both the monorepo and the mirror
repo `github.com/dowardev/sso-server`.

## Package Registries

| Package | Registry | Source | Status |
|---|---|---|---|
| `@dowardev/sso-client` | npm | `packages/sso-client/` (published from branch) | Published @0.4.0 (CI publishes it on a stable tag) |
| `dowardev/sso-server` | Packagist | mirror `github.com/dowardev/sso-server` (built via `git subtree split --prefix=packages/sso-server`) | Published @0.2.1 (CI publishes it on a stable tag) |

### Publishing sso-client (npm)

The `publish:npm` job of `.github/workflows/ci.yml` publishes it automatically on a
stable semver tag (`vX.Y.Z`). The manual procedure, used for a hotfix outside a
release, is:

```bash
pnpm run build:sso-client
cd packages/sso-client && npm publish --access public && cd ../..
git add packages/sso-client/package.json
git commit -m "release(sso-client): vX.Y.Z"
```

### Publishing sso-server (Packagist)

The `publish:composer` job of `.github/workflows/ci.yml` performs the split, the
push to the mirror repo and the tag on a stable semver tag (`vX.Y.Z`). The manual
procedure, used for a hotfix outside a release, is (the `sso-server-mirror`
remote must point to `git@github.com:dowardev/sso-server.git`, the repo Packagist
reads):

```bash
git subtree split --prefix=packages/sso-server -b sso-server-split
git push sso-server-mirror sso-server-split:main
git tag -a vX.Y.Z sso-server-split -m "Release vX.Y.Z"
git push sso-server-mirror vX.Y.Z
```

See `DEPLOY.md` for the full procedure with verification steps.

## Commit Policy

NEVER create git commits unless the user explicitly requests it. This overrides any skill or workflow that suggests committing as a final step.

## Ticket / Issue Policy

NEVER create or edit GitHub issues (or any external issue/ticket) without the user explicitly asking for it. Creating an issue is a mutation an agent must never do on its own initiative — even when a finding, follow-up, or proposal seems obvious. If you think an issue is warranted, propose it in the conversation and ask the user first; only create it after an explicit request. This also covers branch names derived from issues: do not branch off an issue that was not requested.

This rule exists because tickets (unlike code) are project-planning artifacts the user owns: content, priority, and even whether an item deserves a ticket are the user's decisions, not the agent's. The same applies to changelog/package edits that imply a release decision — propose, don't act.

Before creating anything, search for open duplicates first (the github-issue-create skill owns that search: host, project and auth):
  GET https://api.github.com/repos/<owner>/<repo>/issues?state=open&per_page=100
If a clear duplicate exists, do NOT create a second one: comment on the existing
issue and ask the user (comment on the existing / create anyway).


## Formato HTML / Vue / Ionic (legibilidad para review)

- Dejá UNA línea en blanco entre cada par de elementos hermanos, en TODOS los niveles de anidación (no solo primer nivel).
- No agregues línea en blanco justo después de la apertura ni justo antes del cierre, solo ENTRE hermanos.

Ejemplo correcto:

```vue
<ion-item>
  <ion-label>Título</ion-label>

  <ion-button>Guardar</ion-button>
</ion-item>
```

Ejemplo incorrecto (sin saltos):

```vue
<ion-item>
  <ion-label>Título</ion-label>
  <ion-button>Guardar</ion-button>
</ion-item>
```

