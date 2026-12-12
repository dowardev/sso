<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Dowardev\SsoServer\Auth;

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
     * The service token of this consumer, or null when it has no credential.
     *
     * A null secret means this consumer holds no `client_credentials`
     * registration: the resolver then keeps its legacy `/me` path.
     */
    public function token(): ?string
    {
        $secret = $this->config->clientSecret;

        if ($secret === null || trim($secret) === '') {
            return null;
        }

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

        $ttl = max(1, (int) ($response['expires_in'] ?? 3600) - self::EXPIRY_SKEW_SECONDS);

        Cache::put(self::CACHE_PREFIX.$this->config->clientId, $token, $ttl);

        return $token;
    }
}
