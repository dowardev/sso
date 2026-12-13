<?php

namespace Dowardev\SsoServer\Tests;

use Carbon\Carbon;
use Dowardev\SsoServer\Auth\SsoServiceTokenProvider;
use Dowardev\SsoServer\Http\SsoHttpClient;
use Dowardev\SsoServer\Types\SsoConfig;
use ReflectionMethod;

/**
 * The cached lifetime of the service token.
 *
 * Two rules hold for every lifetime: the cache never outlives the token
 * itself, and it never drops below half of the real lifetime of the token.
 */
class SsoServiceTokenTtlTest extends TestCase
{
    public function test_the_cached_lifetime_never_exceeds_the_token_and_keeps_half_of_it(): void
    {
        Carbon::setTestNow('2026-01-01 00:00:00');

        $provider = new SsoServiceTokenProvider(
            new SsoConfig(clientId: 'probe', clientSecret: 'secret'),
            new SsoHttpClient(new SsoConfig(clientId: 'probe', clientSecret: 'secret')),
        );

        $ttl = new ReflectionMethod(SsoServiceTokenProvider::class, 'ttl');

        foreach ([1, 30, 60, 61, 90, 119, 120, 121, 3600] as $lifetime) {
            $token = $this->jwtWithExpiry($lifetime);

            foreach ([3600, $lifetime, $lifetime * 10] as $expiresIn) {
                $cached = (int) $ttl->invoke($provider, ['expires_in' => $expiresIn], $token);

                $this->assertLessThanOrEqual(
                    $lifetime,
                    $cached,
                    "the cached token must not outlive the real lifetime (lifetime {$lifetime}s, expires_in {$expiresIn}s)",
                );

                $this->assertGreaterThanOrEqual(
                    intdiv($lifetime, 2),
                    $cached,
                    "the cached token must keep half of its real lifetime (lifetime {$lifetime}s, expires_in {$expiresIn}s)",
                );

                $this->assertGreaterThanOrEqual(1, $cached);
            }
        }

        Carbon::setTestNow();
    }

    private function jwtWithExpiry(int $lifetime): string
    {
        $encode = fn (string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');

        $claims = json_encode(['exp' => now()->addSeconds($lifetime)->timestamp], JSON_THROW_ON_ERROR);

        return $encode('{"alg":"none"}').'.'.$encode($claims).'.signature';
    }
}
