# Changelog

All notable changes to `dowardev/sso-server` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.3.0] - 2026-12-25

### Changed

- **BREAKING: the package now requires PHP 8.3**: the development dependency `laravel/pint` is pinned to `^1.32.2`, the release line that resolves its own security advisory (`GHSA-x3fj-vxgr-g763`), and every release of that line requires PHP `^8.3.0`. The advisory itself does not force the floor: `1.30.7` also resolves it and still supports PHP `^8.2.0`, so the floor follows the pinned development line rather than the advisory. The package therefore raises its platform floor from PHP `^8.2` to PHP `^8.3`, which is the floor the rest of the monorepo (`back/`) already declares (CI itself runs PHP 8.4), and the `config.platform.php` entry in `composer.json` pins the lockfile to that floor so the resolved tree can never demand a newer runtime than the manifest declares. The published Laravel constraint is unchanged (`^11.0 || ^12.0 || ^13.0`).
    - `composer.json` — the `php` requirement moves to `^8.3` and the lockfile platform requirement follows it.
    - `README.md` — the requirements list states PHP 8.3+.
- **BREAKING: role resolution runs over the service channel only**: a consumer that resolves roles needs a confidential client whose `grant_types` allow `client_credentials`, and its secret in `SSO_CLIENT_SECRET`. The fallback that forwarded the user's own access token to `GET /api/me` is removed: that call is exactly the one that fails for a DPoP-bound token, so keeping it only made the failure silent. A consumer without a credential now gets `SsoConfigurationException`, naming the missing secret, instead of a lookup that cannot succeed.
    - `src/Exceptions/SsoConfigurationException.php` (new) — reports the missing service credential as a deployment fault, not as a transient outage, so it is never answered with a stale cache.
    - `src/Auth/SsoServiceTokenProvider.php` — `token()` throws that exception when no credential is configured; a failed exchange still returns `null`, which is a transient condition the resolver handles with the stale cache.
    - `src/Auth/SsoUserResolver.php` — the `/me` fallback is gone; `resolve()` keeps its signature, so existing call sites keep working, but the user token it receives is ignored.

### Security

- **The Composer advisories affecting the resolved tree are cleared**: `egulias/email-validator` moves from `4.0.5` to `4.0.7`, `league/commonmark` moves from `2.11.4` to `2.12.0` and `nette/utils` moves from `v4.1.6` to `v4.1.7`. `composer audit --locked` reports no known advisories.

### Fixed

- **A short-lived service token is not reissued on every lookup**: the cached service token was kept until 60 seconds before its expiry, so a token that lived 60 seconds or less was cached for a single second and every role lookup asked the SSO for a new token. The cached lifetime is now never less than half of the real lifetime of the token, so no token is left with a cache of seconds.
    - `src/Auth/SsoServiceTokenProvider.php` — `ttl()` keeps half of the token lifetime as the floor of the cache, on top of the expiry skew.
    - `tests/SsoUserResolverTest.php` — `test_it_keeps_a_short_lived_service_token_cached()` and `test_it_keeps_a_service_token_cached_around_the_expiry_skew()` pin the behaviour.
- **The `client_secret` configuration comment no longer promises a legacy fallback**: the comment in `config/sso.php` still told operators that an empty secret keeps the legacy `/me` behaviour, which the mandatory service channel removed. It now states that the channel is mandatory and that a missing secret fails every role resolution.
    - `config/sso.php`
- **Roles can be resolved when the user's access token is DPoP-bound**: the resolver forwarded the user's token to the SSO's `/me`, but the SSO binds the access token it mints from a DPoP-bound refresh token to the client's DPoP key (`cnf.jkt`) and refuses a request that carries no proof — and the DPoP private key only exists in the browser that obtained the token. Every backend that vendored this package answered `500 sso_resolve_failed` for authenticated requests. With a client secret configured, the resolver now asks the SSO for a `client_credentials` token and reads the roles from the SSO's service endpoint with it, so the user's token never leaves the backend. Without a secret the lookup fails with a configuration error, and the DPoP verification of the incoming user request is untouched.
    - `src/Auth/SsoServiceTokenProvider.php` (new) — exchanges the configured secret for a service token and caches it until shortly before it expires; the lifetime follows the `exp` claim of the token itself, and a token the SSO refuses is dropped and exchanged again.
    - `src/Auth/SsoUserResolver.php` — the service channel comes first; a refused service token is replaced before the lookup is given up.
    - `src/Http/SsoHttpClient.php` — `postForToken()` posts without an `Authorization` header: the token exchange is the request that obtains a bearer token. The status of the last request is exposed so a refused credential can be told apart from a request that found nothing.
    - `src/Types/SsoConfig.php`, `config/sso.php` — the `client_secret` configuration, read from `SSO_CLIENT_SECRET`.
    - `tests/SsoUserResolverTest.php` (new) — covers the service call, the token exchange, the missing credential, the refusals and the stale cache.

## [0.2.1] - 2026-10-25

### Fixed

- **P-256 EC coordinates with a stripped leading zero byte are accepted again**: a JWK whose `x` or `y` coordinate decoded to 31 bytes (the leading `0x00` was missing, which happens for roughly 1 in every 256 P-256 keys) was rejected with `EC coordinates for P-256 must be exactly 32 bytes`. The coordinate is now left-padded with `0x00` back to 32 bytes before use, so those keys verify instead of failing. A coordinate of any other length is still rejected.

## [0.2.0] - 2026-10-11

### Added

- **DPoP verifier accepts ECDSA P-256 / ES256 alongside RS256 (LBDS-258)**: `DpopVerifier::verify()` now allows `ES256` in `SUPPORTED_ALGS`. The signer is selected from the proof's protected header (`Lcobucci\JWT\Signer\Ecdsa\Sha256` vs `Rsa\Sha256`) inside `JwtValidator::validateDpopProofSignature()`, so the library dispatches the right algorithm per request. `JwkToPemConverter` adds a dedicated EC P-256 path: the SubjectPublicKeyInfo is built by hand per RFC 5480 §2.1.1 with the `id-ecPublicKey` OID (`1.2.840.10045.2.1`) and the `prime256v1` curve OID (`1.2.840.10045.3.1.7`). The curve allowlist is intentionally narrow: P-384 / P-521 are rejected before the bytes reach the signer. `JwkThumbprint` adds the EC branch of RFC 7638 §3.2 (`{ crv, kty, x, y }`) and is now strict about it — a partial EC JWK throws `InvalidArgumentException` instead of silently hashing empty fields.
- **Defense-in-depth checks around the dual-alg dispatch (LBDS-258 review)**: `DpopVerifier::extractAndValidateJwk()` now takes the `alg` header and rejects a proof whose `alg` does not match the JWK's `kty` (for example `alg: ES256` with an RSA JWK) with a clear error before the signature stage. The same cross-check runs in the Laravel middleware (`back/app/Http/Middleware/VerifyDpopProof.php`). `JwkToPemConverter::convertEc()` validates that the decoded `x` / `y` coordinates are exactly 32 bytes before assembling the PEM, so a malformed JWK fails fast with a clear message instead of getting a generic OpenSSL error at import time.
- **Documentation: hardening snapshot at `v0.35.0` (LBDS-249)**: new `docs/architecture/security.md` documents the security posture of the stack — authentication, transport hardening, token binding (DPoP), JWT hardening, rate limits, validation, observability — with explicit deferral decisions for LBDS-258 (DPoP ECDSA P-256), LBDS-257 (Ed25519 Passkeys), and LBDS-259 (mTLS, regulatory-only). Internal tracking notes for LBDS-249 are not part of this repository.
- **DPoP cutover is operator-driven via a config flag (LBDS-290)**: `SsoConfig::$dpopAllowedAlgs` defaults to `SsoConfig::DEFAULT_DPOP_ALLOWED_ALGS = ['ES256', 'RS256']` and reads from `config('sso.dpop_allowed_algs')` / `SSO_DPOP_ALLOWED_ALGS` at runtime via `SsoServerServiceProvider::resolveDpopAllowedAlgsConfig()`. Setting `SSO_DPOP_ALLOWED_ALGS=ES256` tightens the allowlist without a redeploy and survives `config:cache` (the env read happens on every request). The verifier rejects any `alg` outside the allowlist with a clear `Algoritmo DPoP no soportado` exception. A typo (e.g. `SSO_DPOP_ALLOWED_ALGS=HS256`) is sanitised against the supported set and logged as a `Log::warning` at boot.
- **DPoP proof-verified metric emitted per request (LBDS-290)**: `DpopVerifier` now logs a single structured line `event=dpop_proof_verified alg=<RS256|ES256> result=<accepted|rejected>` on every verification path. The line goes through the configured Laravel log channel with a triple-fallback chain (primary → `single` → `error_log`) so a broken log pipeline never silently drops the cutover counter. The captured `alg` is the real header value on every rejection path (allowlist miss, signature, thumbprint mismatch, claims, replay). The line is best-effort: a logging failure does NOT turn a valid proof into an invalid one.

## [0.1.2] - 2026-09-27

### Security

- **DPoP replay protection is now atomic across instances (LBDS-255)**: `ReplayProtection::checkAndStore()` used a non-atomic `Cache::has` + `Cache::put` pair against a per-instance Cache. Any embedding application running more than one pod (k8s, load balancer) could accept the same DPoP `jti` twice — once per pod. The implementation now uses a single `Cache::add('dpop_jti:'.$jti, true, $ttl)` call, which dispatches to the atomic primitive of the configured cache driver: `SET NX EX` on Redis, `INSERT IGNORE` on the `database` cache store, Memcached `add`, or in-process for `array`. The `file` driver is not atomic across processes; `SsoServerServiceProvider::boot()` now emits a `Log::warning` when `cache.default` is `file` or `array` so multi-instance deployments never silently lose replay protection. Tests cover the atomicity contract via two `Repository` instances backed by the same `ArrayStore`, plus driver parity for `array` and `database` (the two drivers available without external services in the test environment). Operator config knob is unchanged: `CACHE_STORE=redis|database|memcached` is safe across pods; `CACHE_STORE=file` is not.

## [0.1.1] - 2026-07-24

### Added

- Full AGPL-3.0 license text (`LICENSE`).
- Package `README.md` with installation, configuration, and usage.

### Changed

- Unified commercial contact email across package metadata.

## [0.1.0] - 2026-07-23

### Changed

- Renamed `TuOrg` namespace to `Dowardev` across all classes, config, and provider.
- License changed from MIT to AGPL-3.0-only.

### Added

- Initial public release of the package (consolidated into the monorepo): DPoP verification (`DpopVerifier`, `JwkThumbprint`, `ReplayProtection`), JWT validation (`JwtValidator`, `JwksFetcher`, `JwkToPemConverter`), auth middleware (`SsoAuthMiddleware`, `SsoRoleMiddleware`), `SsoServerClient`, `SsoAuth` facade, config, and exceptions.
