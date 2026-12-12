<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Dowardev\SsoServer\Auth;

use Dowardev\SsoServer\Exceptions\SsoUserResolveException;
use Dowardev\SsoServer\Http\SsoHttpClient;
use Dowardev\SsoServer\Types\SsoConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class SsoUserResolver
{
    private readonly SsoServiceTokenProvider $serviceTokenProvider;

    /**
     * The service token provider is optional so a consumer that builds this
     * resolver by hand keeps working: without a provider the resolver has no
     * service credential and stays on the legacy `/me` path.
     */
    public function __construct(
        private readonly SsoConfig $config,
        private readonly SsoHttpClient $httpClient,
        ?SsoServiceTokenProvider $serviceTokenProvider = null,
    ) {
        $this->serviceTokenProvider = $serviceTokenProvider ?? new SsoServiceTokenProvider($config, $httpClient);
    }

    public function resolve(string $userId, string $token): array
    {
        $cached = $this->getCachedRoles($userId);
        if ($cached !== null) {
            return $cached;
        }

        try {
            $roles = $this->fetchRoles($userId, $token);

            if ($roles !== null) {
                $this->cacheRoles($userId, $roles);

                return $roles;
            }
        } catch (SsoUserResolveException $e) {
            Log::warning('SSO user resolution failed: '.$e->getMessage());
            throw $e;
        } catch (\Exception $e) {
            Log::warning('Failed to fetch user roles from SSO: '.$e->getMessage());
        }

        $stale = $this->getStaleRoles($userId);
        if ($stale !== null) {
            Log::warning("Using stale roles cache for user {$userId}");

            return $stale;
        }

        throw SsoUserResolveException::noRolesAvailable($userId);
    }

    /**
     * Read the roles of a user over the channel this consumer can use.
     *
     * The service channel comes first: the user's own access token can be
     * DPoP-bound, and a DPoP-bound token can never be replayed against the
     * SSO from a server, because the proof needs the browser-held key. The
     * `/me` call stays as the fallback for a consumer without a service
     * credential, and for a service channel that is temporarily unavailable.
     */
    private function fetchRoles(string $userId, string $token): ?array
    {
        $serviceToken = $this->serviceTokenProvider->token();

        if ($serviceToken !== null) {
            $path = '/users/'.rawurlencode($userId).'/roles';
            $data = $this->httpClient->get($path, $serviceToken);

            if ($this->hasRoles($data)) {
                return $data['roles'];
            }

            if (in_array($this->httpClient->lastStatus(), [401, 403], true)) {
                // The SSO refused the cached token: it can be invalidated
                // after it was issued, so drop it and exchange a fresh one
                // before giving the request up.
                $this->serviceTokenProvider->forget();

                $freshToken = $this->serviceTokenProvider->token();

                if ($freshToken !== null) {
                    $data = $this->httpClient->get($path, $freshToken);

                    if ($this->hasRoles($data)) {
                        return $data['roles'];
                    }

                    if (in_array($this->httpClient->lastStatus(), [401, 403], true)) {
                        $this->serviceTokenProvider->forget();
                    }
                }
            }

            Log::warning("SSO service role lookup failed for user {$userId}, falling back to the user channel");
        }

        $userData = $this->httpClient->get('/me', $token);

        if ($this->hasRoles($userData)) {
            return $userData['roles'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    private function hasRoles(?array $data): bool
    {
        return $data !== null && isset($data['roles']) && is_array($data['roles']);
    }

    private function cacheRoles(string $userId, array $roles): void
    {
        Cache::put('sso_user_roles:'.$userId, $roles, $this->config->rolesCacheTtl);
        Cache::put(
            'sso_user_roles_stale:'.$userId,
            $roles,
            $this->config->rolesCacheTtl * 6,
        );
    }

    private function getCachedRoles(string $userId): ?array
    {
        return Cache::get('sso_user_roles:'.$userId);
    }

    private function getStaleRoles(string $userId): ?array
    {
        return Cache::get('sso_user_roles_stale:'.$userId);
    }
}
