# sso — Deployment Guide

> Deploy the SSO server (Laravel, in `back/`) and the client apps (in `front/`)
> **manually** (step by step) or **automatically** via GitHub Actions with tags
> (see [section 5](#5-github-actions)).

---

## 1. Prerequisites

On the server:

- **PHP 8.3+** with the extensions the Laravel app needs: `pdo_sqlite` (or
  `pdo_mysql`), `mbstring`, `xml`, `curl`, `zip`, `openssl`. The CI pipeline
  runs the suite on PHP 8.4.
- **Composer 2.x** — the deploy runs `composer install --no-dev
  --optimize-autoloader` on the server.
- **Node.js 20+** and **pnpm** — only needed to build the frontend. The code
  that reaches the server arrives already compiled.
- **No git** — the server receives a tarball, not a clone.

The client apps (`front/`) are a Capacitor project: they are also built for
Android and iOS from the same sources.

---

## 2. Backend Deployment (Laravel, in `back/`)

### 1. Install Dependencies

```bash
cd back
composer install --no-dev --optimize-autoloader
```

### 2. Configure the environment

```bash
cd back
cp .env.production.example .env.production
php artisan key:generate --env=production
```

The `.env.production` file holds the secrets of the deployment, and it is the
only env file the application reads on the server: the file of the mode
decides. The generic file `back/.env` and the local variants
(`back/.env.local`, `back/.env.production.local`) are never a source: they
are read only to report the declarations they hold, and the report names the
file of the mode where each one belongs. `back/.env.example` is report-only:
it names the templates of each mode, and it does not prescribe copying a
mode template into the generic file.

The `.env.production` file is **never** part of the tarball: the tarball
below excludes every env file (`--exclude='.env*'`), so a local copy never
overwrites the one on the server. A server that still carries the generic
file keeps its configuration: the deploy copies `back/.env` into
`back/.env.production` when the file of the mode is missing.

The variables that matter:

| Variable | Description |
|----------|-------------|
| `APP_KEY` | Encryption key of the application. `php artisan key:generate --show` prints a ready-to-use value. |
| `APP_URL` | Public URL of the SSO server. |
| `DB_CONNECTION` | Database driver. |
| `DB_*` | Database credentials. |

### 3. Run the migrations and the cache

```bash
cd back
php artisan migrate --force --env=production
php artisan config:cache --env=production
php artisan route:cache --env=production
```

The `storage/framework/` directories are excluded from the tarball, so create
them on the server before the first request:

```bash
mkdir -p storage/framework/views storage/framework/cache/data storage/framework/sessions
chmod -R 775 storage bootstrap/cache
```

Without them Blade fails with *"Please provide a valid cache path."*

> **Note (secret/code hashing migrations).** The migrations that hash the
> OAuth `client_secret` and the authorization `code` are **re-runnable**: the
> client-secret one skips the column when it already exists, and the
> authorization-code one skips the rows that already hold a digest. If a run
> is interrupted, run `php artisan migrate --force --env=production` again: the code migration
> verifies at the end that no row still holds a plaintext code and **fails
> loudly** (naming how many rows are still plaintext) instead of silently
> losing the in-flight codes.
>
> Their `down()` is a no-op on purpose. A hash cannot be reversed, so a
> rollback keeps the `client_secret_hash` column and its values: a client
> that was already upgraded (its plaintext removed) would otherwise lose its
> secret entirely and be silently treated as a public client.
>
> **Rolling the application back is a different matter and it is not
> automatic.** A client that already authenticated once has its plaintext
> removed by design, and the previous release reads a missing `client_secret`
> as a *public* client. If you roll the application back to a release that
> predates the hashing, re-register the client secrets before that release
> serves traffic. Rolling forward again needs nothing: the digests are still
> in place and the migrations are re-runnable.

### 4. Upload the files

```bash
# From the repository root
tar -czf /tmp/sso-backend.tar.gz \
  --exclude='.git' --exclude='node_modules' --exclude='vendor' \
  --exclude='.env*' --exclude='storage/*' --exclude='bootstrap/cache/*.php' \
  -C back .

scp -P <ssh-port> /tmp/sso-backend.tar.gz <user>@<host>:/tmp/sso-backend.tar.gz
ssh -p <ssh-port> <user>@<host> "
  mkdir -p <deploy-path>/back &&
  tar -xzf /tmp/sso-backend.tar.gz -C <deploy-path>/back &&
  cd <deploy-path>/back &&
  composer install --no-dev --optimize-autoloader &&
  php artisan migrate --force --env=production &&
  php artisan config:cache --env=production &&
  php artisan route:cache --env=production &&
  rm /tmp/sso-backend.tar.gz
"
```

The exclusion of `.env*` covers every env file of the backend, so the
configuration of the server is never overwritten: the file of the mode of
the server (`back/.env.production`) is preserved.

---

## 3. Frontend Deployment (in `front/`)

### 1. Configure the environment

The frontend reads its `VITE_*` values at build time. Copy the example and
adjust it:

```bash
cd front
cp .env.production.example .env.production
```

The file of the mode decides, and the generic file `front/.env` and the
local variants are never a source: they are ignored and reported.

### 2. Build for production

```bash
cd front
pnpm install --frozen-lockfile
pnpm run build
```

The build output lands in `front/dist/`.

### 3. Upload the files

```bash
tar -czf /tmp/sso-frontend.tar.gz -C front/dist .
scp -P <ssh-port> /tmp/sso-frontend.tar.gz <user>@<host>:/tmp/sso-frontend.tar.gz
ssh -p <ssh-port> <user>@<host> "
  mkdir -p <deploy-path>/front &&
  tar -xzf /tmp/sso-frontend.tar.gz -C <deploy-path>/front &&
  rm /tmp/sso-frontend.tar.gz
"
```

---

## 4. Local fast path (`scripts/deploy/deploy.sh`)

For trying a fix in production without waiting for the tag pipeline, there is
an auxiliary local script. **It is not the official delivery path**: whatever
is tried that way has to go through the pipeline afterwards.

```bash
# Copy the configuration and adjust it
cp scripts/deploy/deploy.conf.example scripts/deploy/deploy.conf

# Dry run first: it prints what it would do without touching anything
./scripts/deploy/deploy.sh --dry-run

# Then the real thing
./scripts/deploy/deploy.sh
```

Useful flags:

| Flag | Effect |
|------|--------|
| `--dry-run` | Prints every command without executing it. |
| `--skip-checks` | Skips the pre-flight checks (tests, lint). A feature of the fast path, not a bug. |
| `--verbose` | Prints the debug output. |

The script reads the connection values from the environment or from
`scripts/deploy/deploy.conf`. The private key can be given as its content
(`SSH_PRIVATE_KEY`) or as the path of the file that holds it
(`SSH_PRIVATE_KEY_PATH`). The key is validated before it is installed as the
SSH identity, so a malformed key fails with a clear message instead of an
opaque SSH error at connection time.

---

## 5. GitHub Actions

See `.github/workflows/ci.yml` in the project root.

> **The release workflow runs on tags.** Pull requests run the validation jobs
> only. The tag regex is
> `vX.Y.Z`, `vX.Y.Z-alpha.N`, `vX.Y.Z-beta.N`, `vX.Y.Z-rc.N`, and
> `vX.Y.Z-dryrun.N`.

### Required variables and secrets

Configure these in GitHub → **Settings → Secrets and variables → Actions**. The
exact name and type of each one is documented in
[`CI_TEMPLATE.md`](CI_TEMPLATE.md).

The frontend build reads its `VITE_*` values from the front production env
file during the `frontend_build` job, so commit that file (or a default
example) if the build needs production values.

### Trigger

```bash
git tag -a v1.0.0 -m "Release 1.0.0"
git push origin v1.0.0
```

The run appears in GitHub → **Actions**.

### Validate the pipeline without a release (dryrun)

To exercise the pipeline against the real server without releasing, push a
tag with the `-dryrun.N` suffix:

```bash
git tag -a v0.0.0-dryrun.1 -m "dryrun: validate CI changes against server"
git push origin v0.0.0-dryrun.1
# ... watch the run, verify behaviour ...
git tag -d v0.0.0-dryrun.1
git push origin :refs/tags/v0.0.0-dryrun.1
```

> ⚠️ `dryrun` tags trigger the **full pipeline including deploy**, so the
> target server receives a build. Only use this to validate CI changes.

### Publish jobs (packages)

The same workflow publishes the two packages of the monorepo, and it does so
**only for a stable semver tag** (`vX.Y.Z`). The publish jobs live in
`.github/workflows/ci.yml` as `publish_npm` and `publish_composer` (shown in
the run as `publish:npm` and `publish:composer`), and the `release_gate` job
sets `stable` only for a tag without a prerelease suffix, so a tag
(`-alpha.N`, `-beta.N`, `-rc.N`, `-dryrun.N`) exercises the pipeline but never
reaches the publish jobs and never touches a registry.

| Job | Registry | What it does | Credentials |
|-----|----------|--------------|--------------|
| `publish:npm` | npm | Publishes `@dowardev/sso-client` from the already tested `client-build` artifact. If the version is already in the registry, the job skips it. | `NPM_TOKEN` secret, or npm trusted publishing (OIDC) |
| `publish:composer` | Packagist | Pushes the `packages/sso-server` subtree split to the mirror repo `github.com/dowardev/sso-server` and tags it `vX.Y.Z`. Packagist picks the tag up automatically. | `COMPOSER_SPLIT_SSH_KEY` secret + the `COMPOSER_SPLIT_KNOWN_HOSTS` variable |

Both jobs **fail loudly** when there is something to publish and the
credential is missing: a release without credentials has to stay red instead
of silently skipping the publication.

---

## 6. Rollback

The workflow includes **manual** rollback jobs (GitHub → Actions → Run
workflow → `rollback_backend` / `rollback_frontend`). Each job:

1. Finds the previous release tag (the 2nd highest `v*` tag)
2. Checks out that tag's `back/` or `front/` sources
3. Rebuilds (frontend only) and deploys the same way as the regular jobs

> Rollback runs migrations with `--force`, so make sure the previous release
> is compatible with the current database schema.

---

## 7. Troubleshooting

| Symptom | Cause | Fix |
|---------|-------|-----|
| `Permission denied (publickey)` | The private key is not authorized on the server | Add its **public** key in the hosting panel (SSH Keys) |
| `Please provide a valid cache path.` | The `storage/framework/` directories are missing on the server | Create them and fix the permissions (see section 2) |
| `The stream or file "..." could not be opened` | A missing directory in the env file of the mode | Check that the paths of `back/.env.production` exist on the server |
| `npm ERR! pnpm-lock.yaml is not up to date` | The lockfile drifted from `package.json` | Run `pnpm install` locally and commit the lockfile |
| The deploy succeeds but the app serves the old version | The cache was not rebuilt | `php artisan config:cache --env=production && php artisan route:cache --env=production` |
