<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Support;

class PasskeyOrigins
{
    /**
     * The origin of the API in development: the port of Laravel.
     */
    public const DEFAULT_API_ORIGIN = 'http://localhost:8000';

    /**
     * The origin of the frontend in development: the port the Ionic CLI uses
     * by default, which is the port the frontend of this project uses too.
     */
    public const DEFAULT_FRONTEND_ORIGIN = FrontendOrigin::DEFAULT_FRONTEND_ORIGIN;

    /**
     * The origins from which a WebAuthn ceremony is allowed.
     *
     * The explicit list of the operator wins. Without it, the list is the
     * origin of the API plus the origin of the frontend of the mode, and
     * that origin is validated before it enters the list: the allowlist is a
     * security boundary, so a value that is not an http(s) origin is
     * discarded instead of being trusted verbatim.
     *
     * A frontend that declares no origin at all falls back to the default of
     * the development mode, which is the port the frontend listens on. A
     * frontend that declares a broken one declares nothing: the fallback
     * would point the allowlist at an origin nobody reviewed.
     *
     * The origin the frontend listens on is the effective one: when the shell
     * exports a port for a single run, the port of the shell replaces the
     * port of the declaration, so the allowlist names the origin the browser
     * really uses. See FrontendOrigin.
     *
     * @param  string|null  $explicit  the raw value of PASSKEY_ALLOWED_ORIGINS
     * @param  string|null  $apiUrl
     * @param  string|null  $frontendUrl
     * @return array<int, string>
     */
    public static function resolve(array $params): array
    {
        $explicit = self::split($params['explicit'] ?? null);

        if ($explicit !== []) {
            return array_values(array_unique($explicit));
        }

        $api = OriginNormalizer::normalize($params['apiUrl'] ?? null) ?? self::DEFAULT_API_ORIGIN;

        $frontend = FrontendOrigin::resolve($params['frontendUrl'] ?? null) ?? '';

        return array_values(array_unique(array_filter([$api, $frontend])));
    }

    /**
     * The explicit list of the operator, split and without empty entries.
     *
     * @return array<int, string>
     */
    private static function split(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }
}
