<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Dowardev\SsoServer\Auth;

use Dowardev\SsoServer\Exceptions\SsoConfigurationException;
use Dowardev\SsoServer\Http\SsoHttpClient;
use Dowardev\SsoServer\Types\SsoConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Holds the service credential of this consumer.
 *
 * The SSO issues a `client_credentials` token to a confidential client whose
 * registration allows that grant. That token carries no DPoP binding, so it
 * can call the SSO service endpoints from a server: it is the channel a
 * backend uses to resolve the roles of a user whose access token is
 * DPoP-bound and therefore unusable for a service call.
 */
class SsoServiceTokenProvider
{
    private const CACHE_PREFIX = 'sso_service_token:';

    /**
     * The token is used a few seconds before the SSO expires it, so a call
     * that starts right at the boundary does not travel with a dead token.
     */
    private const EXPIRY_SKEW_SECONDS = 60;

    public function __construct(
        private readonly SsoConfig $config,
        private readonly SsoHttpClient $httpClient,
    ) {}

    /**
     * Drop the cached service token.
     *
     * The SSO can invalidate a token that was valid when it was issued: a
     * rotated client secret, a redeploy with a new signing key, a revoked
     * grant. A token the SSO refuses must not be presented again.
     */
    public function forget(): void
    {
        Cache::forget(self::CACHE_PREFIX.$this->config->clientId);
    }

    /**
     * Fail when the service channel is not configured.
     *
     * The service channel is mandatory, so a missing credential is a
     * deployment fault and not a transient condition. The check runs before
     * the cached roles are served: a warm cache must not hide the fault.
     *
     * @throws SsoConfigurationException when no credential is configured
     */
    public function assertConfigured(): void
    {
        $secret = $this->config->clientSecret;

        if ($secret === null || trim($secret) === '') {
            throw SsoConfigurationException::missingServiceCredential($this->config->clientId);
        }
    }

    /**
     * The service token of this consumer.
     *
     * The service channel is mandatory: without a credential the consumer
     * cannot resolve roles at all, so the missing credential is reported as
     * a configuration fault instead of silently degrading.
     *
     * A null return means the SSO did not issue a token this time: the
     * exchange failed because the SSO is unreachable or refused the
     * credential. That is a transient condition and is handled by the
     * caller.
     *
     * @throws SsoConfigurationException when no credential is configured
     */
    public function token(): ?string
    {
        $this->assertConfigured();

        $secret = (string) $this->config->clientSecret;

        $cached = Cache::get(self::CACHE_PREFIX.$this->config->clientId);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $response = $this->httpClient->postForToken('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $this->config->clientId,
            'client_secret' => $secret,
        ]);

        $token = $response['token'] ?? null;

        if (! is_string($token) || $token === '') {
            Log::warning('SSO service token request failed', [
                'client_id' => $this->config->clientId,
            ]);

            return null;
        }

        $ttl = $this->ttl($response, $token);

        Cache::put(self::CACHE_PREFIX.$this->config->clientId, $token, $ttl);

        return $token;
    }

    /**
     * How long the token may be cached, in seconds.
     *
     * The `exp` claim of the token is authoritative: the `expires_in` of the
     * response can overstate the real lifetime of an issued token.
     *
     * A token that lives less than the expiry skew is cached for half of
     * its life: subtracting the whole skew would collapse its cache to a
     * second and turn every role lookup into a token exchange.
     */
    private function ttl(array $response, ?string $token): int
    {
        $expiresIn = max(1, (int) ($response['expires_in'] ?? 3600));
        $fromToken = $this->tokenLifetime($token);

        if ($fromToken !== null) {
            $expiresIn = min($expiresIn, $fromToken);
        }

        // The skew only applies to a token that outlives it comfortably;
        // a shorter one is never cached for less than half of its life, so
        // the cache has no cliff right above the skew.
        $ttl = max($expiresIn - self::EXPIRY_SKEW_SECONDS, intdiv($expiresIn, 2));

        return max(1, $ttl);
    }

    /**
     * The seconds left for the token itself, or null when it has no expiry.
     */
    private function tokenLifetime(?string $token): ?int
    {
        if ($token === null || $token === '') {
            return null;
        }

        $parts = explode('.', $token);

        if (count($parts) !== 3) {
            return null;
        }

        $payload = base64_decode(strtr($parts[1], '-_', '+/').str_repeat('=', (4 - strlen($parts[1]) % 4) % 4), true);

        if ($payload === false) {
            return null;
        }

        $claims = json_decode($payload, true);

        if (! is_array($claims) || ! isset($claims['exp'])) {
            return null;
        }

        return (int) $claims['exp'] - now()->timestamp;
    }
}
