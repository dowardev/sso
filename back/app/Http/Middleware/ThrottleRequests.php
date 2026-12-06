<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Http\Middleware;

use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests as BaseThrottleRequests;

/**
 * Enforces rate limiting in every environment except local development.
 *
 * Only `local` passes straight through, so development is not interrupted by
 * "Too Many Attempts". Testing and staging enforce the limit exactly like
 * production, which is what makes the rate limiting verifiable by the test
 * suite instead of being silently inert everywhere but production.
 */
class ThrottleRequests extends BaseThrottleRequests
{
    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = '')
    {
        if (app()->environment('local')) {
            return $next($request);
        }

        return parent::handle($request, $next, $maxAttempts, $decayMinutes, $prefix);
    }
}
