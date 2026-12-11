<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Http\Middleware;

use App\Support\ApiError;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dedicated rate limit for POST /api/refresh-token.
 *
 * Why a dedicated middleware instead of the generic `throttle:N,M`:
 *
 * - Laravel's generic limiter keys its bucket on `sha1(route domain|IP)`,
 *   which is the SAME bucket for every throttled route of the API. A burst
 *   on /login or /register therefore consumes the refresh allowance and
 *   vice versa. This middleware owns its bucket (prefix + IP), so the
 *   refresh allowance is only consumed by refresh requests.
 * - The generic limiter answers 429 with the framework body
 *   `{"message":"Too Many Attempts."}`, which carries no `code` and no
 *   `retry_after`. Every other 429 of this API answers with the app error
 *   contract (see ThrottleTokenEndpoint and ThrottleLoginAttempts), and the
 *   SPA needs the machine-readable `code` to tell a rate limit apart from
 *   an expired session. This middleware answers with the same shape.
 *
 * The limit stays at 10 requests per minute per IP, the same ceiling the
 * generic `throttle:10,1` enforced on this route, and the response keeps
 * carrying the `X-RateLimit-*` headers the generic limiter used to add.
 *
 * `local` is exempt, exactly like the generic limiter (S1: rate limiting
 * applies in testing, staging and production only, so development is not
 * interrupted).
 *
 * The bucket is checked and counted in ONE atomic step: a lock serializes
 * the bucket and `RateLimiter::increment()` returns the new count. A
 * check-then-act sequence (read the counter, then increment it) leaves a
 * window in which concurrent requests observe the same count and ALL pass
 * the limit. When the lock cannot be taken in time the request fails closed
 * with 429 instead of going through uncounted.
 */
class ThrottleRefreshToken
{
    private const DEFAULT_LIMIT = 10;

    private const DEFAULT_WINDOW_SECONDS = 60;

    private const KEY_PREFIX = 'refresh_token_throttle';

    private const LOCK_PREFIX = 'refresh_token_throttle_lock:';

    private const LOCK_SECONDS = 5;

    private const LOCK_WAIT_SECONDS = 2;

    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('local')) {
            return $next($request);
        }

        $maxAttempts = self::DEFAULT_LIMIT;
        $windowSeconds = self::DEFAULT_WINDOW_SECONDS;
        $key = $this->key($request);

        // The check and the count must be one operation: reading the counter
        // and incrementing it afterwards lets concurrent requests observe
        // the same count and all pass the limit. The lock serializes the
        // bucket and `increment` returns the new count, so no request slips
        // through unchecked.
        $lock = Cache::lock(self::LOCK_PREFIX.$key, self::LOCK_SECONDS);

        try {
            return $lock->block(self::LOCK_WAIT_SECONDS, function () use ($request, $next, $key, $maxAttempts, $windowSeconds) {
                $attempts = RateLimiter::increment($key, $windowSeconds);

                if ($attempts > $maxAttempts) {
                    return $this->tooManyRequests($maxAttempts, max(1, RateLimiter::availableIn($key)));
                }

                $response = $next($request);

                $response->headers->set('X-RateLimit-Limit', (string) $maxAttempts);
                $response->headers->set('X-RateLimit-Remaining', (string) max(0, $maxAttempts - $attempts));

                return $response;
            });
        } catch (LockTimeoutException) {
            // Another request holds this bucket: fail closed instead of
            // letting this one through without being counted.
            return $this->tooManyRequests($maxAttempts, max(1, RateLimiter::availableIn($key)));
        }
    }

    /**
     * Bucket of this limiter: its own namespace plus the client IP.
     *
     * Deliberately NOT the generic limiter's `sha1(domain|IP)` key, which is
     * shared by every throttled route.
     */
    private function key(Request $request): string
    {
        $ip = (string) ($request->ip() ?? '0.0.0.0');

        return self::KEY_PREFIX.':'.sha1($ip);
    }

    private function tooManyRequests(int $limit, int $retryAfter): Response
    {
        return response()->json([
            'message' => 'Too many requests to the refresh endpoint. Please try again later.',
            'retry_after' => $retryAfter,
            'code' => ApiError::AUTH_TOO_MANY_ATTEMPTS,
        ], 429, [
            'Retry-After' => (string) $retryAfter,
            'X-RateLimit-Limit' => (string) $limit,
            'X-RateLimit-Remaining' => '0',
        ]);
    }
}
