<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Support;

/**
 * The effective origin of the frontend.
 *
 * The frontend resolves its own port with a precedence of its own: the port of
 * the command line, then the port the shell exports (FRONT_PORT), then the
 * port of the env file of the mode, then the default. The backend has to
 * trust the same origin the browser uses, and the port of the command line
 * never leaves the frontend process: the only channel between the two is the
 * environment of the process, so the exported FRONT_PORT is what the backend
 * can see.
 *
 * The rule is the one the project already applies to both ports (the file of
 * the mode is the default, the shell wins for a single run), extended from the
 * port to the origin: the scheme and the host of the declared origin decide,
 * and the port of the shell replaces the port of the declaration.
 *
 * The override applies to a local origin only: both port variables describe a
 * development server, and in production the frontend is a static bundle
 * behind a web server, with no port of its own.
 */
class FrontendOrigin
{
    /**
     * The origin of the frontend in development: the port the frontend of this
     * project listens on by default.
     */
    public const DEFAULT_FRONTEND_ORIGIN = 'http://localhost:8100';

    /**
     * The effective origin of the frontend.
     *
     * A declaration that carries no origin at all falls back to the default of
     * the development mode. A declaration that carries a broken origin
     * resolves to null: the caller decides what a broken declaration means,
     * and the allowlist of WebAuthn discards it instead of trusting an origin
     * nobody reviewed.
     */
    public static function resolve(?string $declared): ?string
    {
        if ($declared === null || trim($declared) === '') {
            return self::applyPortOverride(self::DEFAULT_FRONTEND_ORIGIN);
        }

        return self::applyPortOverride($declared);
    }

    /**
     * The origin with the port of the shell, when the shell exports one.
     *
     * The origin is normalized first, so the result is always the canonical
     * form of an origin. An origin that is not http(s) resolves to null.
     */
    public static function applyPortOverride(?string $origin): ?string
    {
        $normalized = OriginNormalizer::normalize($origin);

        if ($normalized === null) {
            return null;
        }

        $port = self::exportedPort();

        if ($port === null || ! self::isLocal($normalized)) {
            return $normalized;
        }

        return self::withPort($normalized, $port);
    }

    /**
     * The port the shell exports for the frontend, when it exports a valid one.
     *
     * A variable that is not exported is invisible here: `set FRONT_PORT 8101`
     * in fish creates a shell-local variable that never reaches the child
     * process, and this method cannot see it. A declaration that is not a port
     * decides nothing.
     */
    private static function exportedPort(): ?string
    {
        $value = function_exists('sso_env_port_value')
            ? sso_env_port_value('FRONT_PORT')
            : (getenv('FRONT_PORT') ?: null);

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (function_exists('sso_env_port_is_valid')) {
            return sso_env_port_is_valid($value) ? $value : null;
        }

        if (! ctype_digit($value)) {
            return null;
        }

        $port = (int) $value;

        return ($port >= 1 && $port <= 65535) ? $value : null;
    }

    /**
     * Whether the origin is a local one: the only origin whose port the shell
     * of the developer overrides.
     */
    private static function isLocal(string $origin): bool
    {
        $host = parse_url($origin, PHP_URL_HOST);

        if (! is_string($host)) {
            return false;
        }

        return in_array(strtolower($host), ['localhost', '127.0.0.1', '::1', '[::1]'], true);
    }

    /**
     * The origin with its port replaced.
     *
     * The result is the canonical form of the origin: the browser serializes
     * the port that the scheme already implies as no port at all, so an
     * origin that keeps it would name a different origin than the one the
     * browser sends.
     */
    private static function withPort(string $origin, string $port): string
    {
        $parts = parse_url($origin);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return $origin;
        }

        return OriginNormalizer::normalize($parts['scheme'].'://'.$parts['host'].':'.$port) ?? $origin;
    }
}
