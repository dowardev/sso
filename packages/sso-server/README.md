# dowardev/sso-server

Server-side library for SSO authentication in Laravel with **DPoP** (Demonstrating Proof-of-Possession) verification and JWT validation via JWKS.

Designed to integrate with the central SSO server and expose authentication and role middleware (`SsoAuthMiddleware`, `SsoRoleMiddleware`), user resolvers, and an HTTP client (`SsoServerClient`) to consume the SSO server's API. The roles of a user are read over the `client_credentials` service channel, described below.

## Requirements

- PHP **8.3+**
- Laravel **11.x / 12.x / 13.x**
- `lcobucci/jwt ^5.x`
- Outbound connection to the SSO server (for `/.well-known/jwks`)

## Installation

```bash
composer require dowardev/sso-server
```

## Publishing and configuration

```bash
php artisan vendor:publish --provider="Dowardev\SsoServer\SsoServerServiceProvider"
```

The published config file defines the SSO server URL, JWKS endpoint, and role mappings. Middleware is registered via alias:

```php
// app/Http/Kernel.php (or bootstrap/app.php in Laravel 11+)
protected $routeMiddleware = [
    'sso.auth' => \Dowardev\SsoServer\Middleware\SsoAuthMiddleware::class,
    'sso.role' => \Dowardev\SsoServer\Middleware\SsoRoleMiddleware::class,
];
```

## Role resolution over a service channel

The SSO binds the access token it mints from a DPoP-bound refresh token to the
client's DPoP key (`cnf.jkt`), so such a token can only be replayed by the browser
that obtained it. A backend that receives one cannot use it to ask the SSO for the
user's roles: the DPoP private key lives in the browser, and the proof's `htu` has
to match the SSO's `/me` URI.

Give the consumer its own client registration and the role lookup runs over a
service channel instead:

```bash
SSO_CLIENT_ID=my-backend
SSO_CLIENT_SECRET=the-secret-of-the-confidential-client
```

The secret belongs to a confidential client whose `grant_types` allow
`client_credentials`. With it configured, the resolver asks the SSO for a
`client_credentials` token — cached until shortly before it expires — and reads
the roles from `GET /api/users/{sub}/roles`. The user's own token never leaves
the backend.

Without `SSO_CLIENT_SECRET` the resolver cannot resolve roles at all: it throws
`SsoConfigurationException` naming the missing credential. There is no fallback
that forwards the user's token to `GET /api/me`, because that call is exactly
the one that fails for a DPoP-bound token. A consumer that resolves roles must
register a confidential client with the `client_credentials` grant and
configure its secret before it serves traffic.

## Basic usage

```php
use Dowardev\SsoServer\Facades\SsoAuth;

Route::middleware('sso.auth')->get('/profile', function () {
    return response()->json(SsoAuth::user());
});

Route::middleware(['sso.auth', 'sso.role:admin'])->get('/admin', function () {
    // ...
});
```

## License and Commercial Model

This project is available under a **Dual Licensing** scheme:

- **AGPLv3 (Open Source):** Free for personal use, development, and projects that share their source code under AGPLv3. If you run or modify this service in the cloud (SaaS), you are required to release the source code of your modifications.
- **Commercial Private License:** If you wish to use this server in a closed enterprise environment, integrate it into proprietary products without releasing code, or require service-level agreements (SLA), you must acquire a Commercial License.

For commercial licensing inquiries: `contacto@dowardev.com`

The full text of the AGPLv3 license is in the [LICENSE](./LICENSE) file.

## Related Clients / SDKs

- [`@dowardev/sso-client`](https://www.npmjs.com/package/@dowardev/sso-client) — TypeScript SDK for the browser (MIT license, permissive).
