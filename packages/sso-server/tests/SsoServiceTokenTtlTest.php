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

        // Every lifetime from one second to one hour, so the two rules are
        // checked on the whole range and not on a few hand-picked cases.
        for ($lifetime = 1; $lifetime <= 3600; $lifetime++) {
            $token = $this->jwtWithExpiry($lifetime);

            foreach ([3600, $lifetime, $lifetime * 10] as $expiresIn) {
                $cached = (int) $ttl->invoke($provider, ['expires_in' => $expiresIn], $token);

                $this->assertTrue(
                    $cached <= $lifetime
                        && $cached >= intdiv($lifetime, 2)
                        && $cached >= 1,
                    "the cached lifetime must stay between half and all of the real lifetime of the token (lifetime {$lifetime}s, expires_in {$expiresIn}s, cached {$cached}s)",
                );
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
