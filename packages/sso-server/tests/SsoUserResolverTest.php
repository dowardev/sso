<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Dowardev\SsoServer\Tests;

use Carbon\Carbon;
use Dowardev\SsoServer\Auth\SsoServiceTokenProvider;
use Dowardev\SsoServer\Auth\SsoUserResolver;
use Dowardev\SsoServer\Exceptions\SsoConfigurationException;
use Dowardev\SsoServer\Exceptions\SsoUserResolveException;
use Dowardev\SsoServer\Http\SsoHttpClient;
use Dowardev\SsoServer\Types\SsoConfig;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Issue #50, S2 and S3: a backend that holds a client registration resolves
 * the roles of an authenticated user over a service-to-service channel.
 *
 * The user's access token is DPoP-bound, so the resolver cannot forward it to
 * `/me`: the DPoP private key only exists in the browser that obtained it.
 * With a client credential configured, the resolver asks the SSO for a
 * `client_credentials` token and reads the roles from the service endpoint
 * with that token; the user's own token never leaves the backend.
 *
 * The service channel is the only channel: there is no legacy `/me` path to
 * fall back to. A consumer without a service credential cannot resolve roles
 * and gets a configuration error instead of a silent fallback.
 */
class SsoUserResolverTest extends TestCase
{
    private const SSO_URL = 'http://localhost:8001/api';

    private function configure(string $clientId, ?string $clientSecret): void
    {
        config([
            'sso.client_id' => $clientId,
            'sso.client_secret' => $clientSecret,
        ]);

        foreach ([SsoConfig::class, SsoHttpClient::class, SsoServiceTokenProvider::class, SsoUserResolver::class] as $abstract) {
            app()->forgetInstance($abstract);
        }
    }

    private function resolver(): SsoUserResolver
    {
        return app(SsoUserResolver::class);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function adminRoles(): array
    {
        return [[
            'id' => 1,
            'name' => 'Admin',
            'slug' => 'admin',
            'description' => 'Full access',
            'is_protected' => true,
        ]];
    }

    public function test_it_resolves_roles_through_the_service_endpoint_when_a_credential_is_configured(): void
    {
        $this->configure('machine-app', 'service-secret');

        Http::fake([
            self::SSO_URL.'/oauth/token' => Http::response(['token' => 'service-token', 'expires_in' => 3600], 200),
            self::SSO_URL.'/users/42/roles' => Http::response(['roles' => $this->adminRoles()], 200),
        ]);

        $roles = $this->resolver()->resolve('42', 'user-token');

        $this->assertSame('admin', $roles[0]['slug']);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/users/42/roles')
                && $request->hasHeader('Authorization', 'Bearer service-token');
        });
    }

    public function test_it_exchanges_the_client_credential_for_a_service_token(): void
    {
        $this->configure('machine-app', 'service-secret');

        Http::fake([
            self::SSO_URL.'/oauth/token' => Http::response(['token' => 'service-token', 'expires_in' => 3600], 200),
            self::SSO_URL.'/users/42/roles' => Http::response(['roles' => $this->adminRoles()], 200),
        ]);

        $this->resolver()->resolve('42', 'user-token');

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/oauth/token')
                && $request['grant_type'] === 'client_credentials'
                && $request['client_id'] === 'machine-app'
                && $request['client_secret'] === 'service-secret'
                && ! $request->hasHeader('Authorization');
        });
    }

    public function test_it_never_forwards_the_user_token_when_the_service_channel_answers(): void
    {
        $this->configure('machine-app', 'service-secret');

        Http::fake([
            self::SSO_URL.'/oauth/token' => Http::response(['token' => 'service-token', 'expires_in' => 3600], 200),
            self::SSO_URL.'/users/42/roles' => Http::response(['roles' => $this->adminRoles()], 200),
        ]);

        $this->resolver()->resolve('42', 'user-token');

        Http::assertNotSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer user-token'));
    }

    public function test_it_reuses_the_service_token_between_calls(): void
    {
        $this->configure('machine-app', 'service-secret');

        Http::fake([
            self::SSO_URL.'/oauth/token' => Http::response(['token' => 'service-token', 'expires_in' => 3600], 200),
            self::SSO_URL.'/users/42/roles' => Http::response(['roles' => $this->adminRoles()], 200),
        ]);

        $this->resolver()->resolve('42', 'user-token');

        Cache::forget('sso_user_roles:42');

        $this->resolver()->resolve('42', 'user-token');

        $tokenCalls = Http::recorded()
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/oauth/token'));

        $this->assertCount(1, $tokenCalls);
    }

    public function test_it_refuses_to_resolve_roles_without_a_service_credential(): void
    {
        $this->configure('machine-app', null);

        Http::fake([
            self::SSO_URL.'/me*' => Http::response(['roles' => [['slug' => 'editor']]], 200),
        ]);

        $exception = null;

        try {
            $this->resolver()->resolve('42', 'user-token');
        } catch (\Throwable $e) {
            $exception = $e;
        }

        $this->assertInstanceOf(SsoConfigurationException::class, $exception);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/me'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/oauth/token'));
    }

    public function test_it_reports_a_missing_credential_even_when_the_roles_are_cached(): void
    {
        $this->configure('machine-app', null);

        // A warm cache must not hide a deployment fault: the credential is
        // gone, so the resolver has to say so instead of serving roles it
        // can no longer refresh.
        Cache::put('sso_user_roles:42', [['slug' => 'editor']], 600);
        Cache::put('sso_user_roles_stale:42', [['slug' => 'editor']], 3600);

        $this->expectException(SsoConfigurationException::class);

        $this->resolver()->resolve('42', 'user-token');
    }

    public function test_it_never_falls_back_to_the_me_endpoint_when_the_service_channel_fails(): void
    {
        $this->configure('machine-app', 'service-secret');

        Http::fake([
            self::SSO_URL.'/oauth/token' => Http::response(['error' => 'invalid_client'], 401),
            self::SSO_URL.'/me*' => Http::response(['roles' => [['slug' => 'editor']]], 200),
        ]);

        $exception = null;

        try {
            $this->resolver()->resolve('42', 'user-token');
        } catch (\Throwable $e) {
            $exception = $e;
        }

        $this->assertInstanceOf(SsoUserResolveException::class, $exception);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/me'));
    }

    public function test_it_throws_when_no_channel_can_resolve_the_roles(): void
    {
        $this->configure('machine-app', 'service-secret');

        Http::fake([
            self::SSO_URL.'/oauth/token' => Http::response(['error' => 'invalid_client'], 401),
            self::SSO_URL.'/users/42/roles' => Http::response(['error' => 'unauthorized'], 401),
            self::SSO_URL.'/me*' => Http::response(['error' => 'unauthorized'], 401),
        ]);

        $this->expectException(SsoUserResolveException::class);

        $this->resolver()->resolve('42', 'user-token');
    }

    public function test_it_uses_the_stale_cache_when_the_sso_cannot_answer(): void
    {
        $this->configure('machine-app', 'service-secret');

        Cache::put('sso_user_roles_stale:42', [['slug' => 'editor']], 600);

        Http::fake([
            self::SSO_URL.'/oauth/token' => Http::response(['error' => 'invalid_client'], 401),
            self::SSO_URL.'/users/42/roles' => Http::response(['error' => 'unauthorized'], 401),
        ]);

        $roles = $this->resolver()->resolve('42', 'user-token');

        $this->assertSame('editor', $roles[0]['slug']);
    }

    public function test_a_manually_built_resolver_keeps_working(): void
    {
        $this->configure('machine-app', 'service-secret');

        Http::fake([
            self::SSO_URL.'/oauth/token' => Http::response(['token' => 'service-token', 'expires_in' => 3600], 200),
            self::SSO_URL.'/users/42/roles' => Http::response(['roles' => $this->adminRoles()], 200),
        ]);

        // A consumer that builds the resolver by hand (before the service
        // channel existed) must keep working without the new argument.
        $resolver = new SsoUserResolver(
            new SsoConfig(ssoUrl: self::SSO_URL, clientId: 'machine-app', clientSecret: 'service-secret'),
            app(SsoHttpClient::class),
        );

        $roles = $resolver->resolve('42', 'user-token');

        $this->assertSame('admin', $roles[0]['slug']);
    }

    public function test_the_service_credential_is_read_from_the_configuration(): void
    {
        config(['sso.client_id' => 'machine-app', 'sso.client_secret' => 'service-secret']);

        $this->assertSame('service-secret', SsoConfig::fromConfig()->clientSecret);
    }

    public function test_it_replaces_a_service_token_the_sso_refuses(): void
    {
        $this->configure('machine-app', 'service-secret');

        $issued = 0;

        Http::fake(function (Request $request) use (&$issued) {
            if (str_contains($request->url(), '/oauth/token')) {
                $issued++;

                return Http::response([
                    'token' => $issued === 1 ? 'dead-token' : 'fresh-token',
                    'expires_in' => 3600,
                ], 200);
            }

            if ($request->hasHeader('Authorization', 'Bearer fresh-token')) {
                return Http::response(['roles' => $this->adminRoles()], 200);
            }

            return Http::response(['error' => 'unauthorized'], 401);
        });

        $roles = $this->resolver()->resolve('42', 'user-token');

        $this->assertSame('admin', $roles[0]['slug']);
        $this->assertSame(2, $issued);
    }

    public function test_it_caches_the_service_token_only_until_the_token_itself_expires(): void
    {
        $this->configure('machine-app', 'service-secret');

        Carbon::setTestNow('2026-01-01 00:00:00');

        Http::fake([
            self::SSO_URL.'/oauth/token' => Http::response([
                'token' => $this->jwtWithExpiry(now()->addSeconds(120)->timestamp),
                'expires_in' => 3600,
            ], 200),
            self::SSO_URL.'/users/42/roles' => Http::response(['roles' => $this->adminRoles()], 200),
        ]);

        $this->resolver()->resolve('42', 'user-token');

        Cache::forget('sso_user_roles:42');

        // The token lives 120 seconds, so the cached copy cannot outlive it
        // even though the response claims an hour.
        Carbon::setTestNow(now()->addSeconds(90));

        $this->resolver()->resolve('42', 'user-token');

        $tokenCalls = Http::recorded()
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/oauth/token'));

        $this->assertCount(2, $tokenCalls);

        Carbon::setTestNow();
    }

    public function test_it_keeps_a_short_lived_service_token_cached(): void
    {
        $this->configure('machine-app', 'service-secret');

        Carbon::setTestNow('2026-01-01 00:00:00');

        Http::fake([
            self::SSO_URL.'/oauth/token' => Http::response([
                'token' => $this->jwtWithExpiry(now()->addSeconds(30)->timestamp),
                'expires_in' => 3600,
            ], 200),
            self::SSO_URL.'/users/42/roles' => Http::response(['roles' => $this->adminRoles()], 200),
        ]);

        $this->resolver()->resolve('42', 'user-token');

        Cache::forget('sso_user_roles:42');

        Carbon::setTestNow(now()->addSeconds(2));

        $this->resolver()->resolve('42', 'user-token');

        $tokenCalls = Http::recorded()
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/oauth/token'));

        // A token that lives 30 seconds must not be reissued on every
        // lookup: the expiry skew cannot collapse its cache to a second.
        $this->assertCount(1, $tokenCalls);

        Carbon::setTestNow();
    }

    public function test_it_keeps_a_service_token_cached_around_the_expiry_skew(): void
    {
        $this->configure('machine-app', 'service-secret');

        Carbon::setTestNow('2026-01-01 00:00:00');

        Http::fake([
            self::SSO_URL.'/oauth/token' => Http::response([
                'token' => $this->jwtWithExpiry(now()->addSeconds(90)->timestamp),
                'expires_in' => 3600,
            ], 200),
            self::SSO_URL.'/users/42/roles' => Http::response(['roles' => $this->adminRoles()], 200),
        ]);

        $this->resolver()->resolve('42', 'user-token');

        Cache::forget('sso_user_roles:42');

        Carbon::setTestNow(now()->addSeconds(40));

        $this->resolver()->resolve('42', 'user-token');

        $tokenCalls = Http::recorded()
            ->filter(fn (array $pair) => str_contains($pair[0]->url(), '/oauth/token'));

        // A token that lives 90 seconds is cached for a good part of its
        // life: the expiry skew cannot leave it with a cache of seconds.
        $this->assertCount(1, $tokenCalls);

        Carbon::setTestNow();
    }

    private function jwtWithExpiry(int $exp): string
    {
        $encode = fn (string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

        return $encode('{"alg":"none"}').'.'.$encode(json_encode(['exp' => $exp], JSON_THROW_ON_ERROR)).'.signature';
    }
}
