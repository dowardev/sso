<?php

// SPDX-License-Identifier: AGPL-3.0-only

namespace Dowardev\SsoServer\Http;

use Dowardev\SsoServer\Types\SsoConfig;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SsoHttpClient
{
    private const CLIENT_ID_ROUTES = ['/me', '/check-session'];

    /**
     * The status of the last request, so a caller can tell a refused
     * credential apart from a request that simply found nothing.
     */
    private ?int $lastStatus = null;

    public function __construct(
        private readonly SsoConfig $config,
    ) {}

    public function lastStatus(): ?int
    {
        return $this->lastStatus;
    }

    public function get(string $path, string $bearerToken): ?array
    {
        return $this->request('get', $path, $bearerToken);
    }

    public function post(string $path, string $bearerToken, array $data = []): ?array
    {
        return $this->request('post', $path, $bearerToken, $data);
    }

    /**
     * Post without an `Authorization` header.
     *
     * The token exchange is the one request that carries the credential in
     * its body, so it cannot carry a bearer token: it is the request that
     * obtains one.
     */
    public function postForToken(string $path, array $data = []): ?array
    {
        return $this->request('post', $path, null, $data);
    }

    private function request(string $method, string $path, ?string $bearerToken, array $data = []): ?array
    {
        try {
            $url = $this->config->ssoUrl.'/'.ltrim($path, '/');

            if (in_array($path, self::CLIENT_ID_ROUTES, true)) {
                $separator = str_contains($url, '?') ? '&' : '?';
                $url .= $separator.'client_id='.urlencode($this->config->clientId);
            }

            $headers = ['Accept' => 'application/json'];

            if ($bearerToken !== null && $bearerToken !== '') {
                $headers['Authorization'] = 'Bearer '.$bearerToken;
            }

            $request = Http::withHeaders($headers)->timeout(5)->retry(2, 100);

            $response = $method === 'post'
                ? $request->post($url, $data)
                : $request->get($url);

            $this->lastStatus = $response->status();

            if ($response->successful()) {
                return $response->json();
            }

            Log::warning("SSO HTTP request failed: {$method} {$path}", [
                'status' => $response->status(),
            ]);

            return null;
        } catch (\Exception $e) {
            // A failed response is thrown as a RequestException when the
            // request is retried, so the status is only known here.
            $this->lastStatus = $e instanceof RequestException
                ? $e->response->status()
                : null;

            Log::warning("SSO HTTP request error: {$method} {$path}: ".$e->getMessage());

            return null;
        }
    }
}
