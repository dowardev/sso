<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Http\Middleware;

use App\Support\ApiError;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Routing\Middleware\ThrottleRequests as BaseThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces rate limiting in every environment except local development.
 *
 * Only `local` passes straight through, so development is not interrupted by
 * "Too Many Attempts". Testing and staging enforce the limit exactly like
 * production, which is what makes the rate limiting verifiable by the test
 * suite instead of being silently inert everywhere but production.
 *
 * The 429 it answers with follows the app error contract: the framework
 * would answer with `{"message":"Too Many Attempts."}`, which carries no
 * `code`, so the SPA could not resolve its own copy for the limit (see
 * `front/src/utils/apiErrorCodes.ts`). Every other 429 of this API already
 * answers with the contract, the dedicated token and refresh limiters
 * included.
 */
class ThrottleRequests extends BaseThrottleRequests
{
    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = '')
    {
        if (app()->environment('local')) {
            return $next($request);
        }

        try {
            return parent::handle($request, $next, $maxAttempts, $decayMinutes, $prefix);
        } catch (ThrottleRequestsException $exception) {
            return $this->tooManyRequests($exception);
        }
    }

    /**
     * The limit answer of this API: the stable code the SPA resolves, the
     * machine-readable retry hint, and the rate limit headers the framework
     * already computed.
     */
    private function tooManyRequests(ThrottleRequestsException $exception): Response
    {
        $headers = $exception->getHeaders();
        $retryAfter = (int) ($headers['Retry-After'] ?? 60);

        return response()->json([
            'message' => 'Too many requests. Please try again later.',
            'retry_after' => $retryAfter,
            'code' => ApiError::AUTH_TOO_MANY_ATTEMPTS,
        ], 429, $headers);
    }
}
