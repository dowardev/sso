<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Dowardev\SsoServer\Auth;

use Dowardev\SsoServer\Exceptions\SsoConfigurationException;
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
     * resolver by hand keeps working: without a provider the resolver builds
     * one from its own configuration.
     */
    public function __construct(
        private readonly SsoConfig $config,
        private readonly SsoHttpClient $httpClient,
        ?SsoServiceTokenProvider $serviceTokenProvider = null,
    ) {
        $this->serviceTokenProvider = $serviceTokenProvider ?? new SsoServiceTokenProvider($config, $httpClient);
    }

    /**
     * Resolve the roles of a user over the service channel.
     *
     * The user's access token is not used: it can be DPoP-bound, and a
     * DPoP-bound token can never be replayed against the SSO from a server,
     * because the proof needs the browser-held key. The argument stays in
     * the signature so existing call sites keep working, but it is ignored.
     */
    public function resolve(string $userId, string $token): array
    {
        // The service channel is mandatory, so a missing credential is
        // reported before anything else: a warm cache must not hide the
        // deployment fault.
        $this->serviceTokenProvider->assertConfigured();

        $cached = $this->getCachedRoles($userId);
        if ($cached !== null) {
            return $cached;
        }

        try {
            $roles = $this->fetchRoles($userId);

            if ($roles !== null) {
                $this->cacheRoles($userId, $roles);

                return $roles;
            }
        } catch (SsoConfigurationException $e) {
            // A missing service credential is a deployment fault, not a
            // transient outage: it must not be answered with a stale cache.
            throw $e;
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
     * Read the roles of a user over the service channel.
     *
     * The service channel is the only channel: the user's own access token
     * cannot be used for this lookup, so there is nothing to fall back to.
     * A refused service token is replaced once before the lookup is given
     * up, and the caller decides what to do with the failure.
     */
    private function fetchRoles(string $userId): ?array
    {
        $path = '/users/'.rawurlencode($userId).'/roles';

        $serviceToken = $this->serviceTokenProvider->token();

        if ($serviceToken === null) {
            Log::warning("SSO service token is unavailable for user {$userId}");

            return null;
        }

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

        Log::warning("SSO service role lookup failed for user {$userId}");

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
