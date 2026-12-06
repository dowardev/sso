// SPDX-License-Identifier: MIT

/**
 * Regression guard for the rate limit on POST /api/refresh-token.
 *
 * The backend answers 429 on the refresh endpoint with the app error
 * contract (`code: auth.too_many_attempts`). The SPA used to treat every
 * non-OK refresh as an expired session: it logged the user out and pushed
 * them to /login, throwing away a session that was still valid.
 *
 * These tests pin the two halves of the fix:
 *   - a rate-limited refresh keeps the session and does not redirect,
 *   - a refresh that really failed still logs out and redirects.
 */
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';

const { logout, push } = vi.hoisted(() => ({
  logout: vi.fn(),
  push: vi.fn(),
}));

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ logout }),
}));

vi.mock('@/router', () => ({
  default: { push },
}));

const REFRESH_URL = '/refresh-token';

const jsonResponse = (status: number, body: unknown): Response =>
  ({
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
  }) as Response;

/**
 * The first call answers 401 (the protected endpoint), the second one is the
 * refresh attempt.
 */
const stubFetch = (refreshStatus: number, refreshBody: unknown): void => {
  const fetchMock = vi.fn(async (url: string) => {
    if (url.endsWith(REFRESH_URL)) {
      return jsonResponse(refreshStatus, refreshBody);
    }
    return jsonResponse(401, { code: 'auth.token_missing', message: 'Unauthenticated' });
  });

  vi.stubGlobal('fetch', fetchMock);
};

describe('api refresh rate limit', () => {
  beforeEach(() => {
    logout.mockClear();
    push.mockClear();
    localStorage.clear();
    localStorage.setItem('token', 'stored-token');
  });

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('keeps the session and does not redirect when the refresh is rate limited', async () => {
    stubFetch(429, {
      code: 'auth.too_many_attempts',
      message: 'Too many requests to the refresh endpoint. Please try again later.',
      retry_after: 42,
    });

    const { api } = await import('@/services/api');

    const error = await api
      .get({ endpoint: '/me' })
      .then(() => null)
      .catch((thrown: unknown) => thrown as Error & { code?: string; status?: number });

    expect(error).toBeInstanceOf(Error);
    expect(error?.code).toBe('auth.too_many_attempts');
    expect(error?.status).toBe(429);

    // The session survives a rate limit.
    expect(logout).not.toHaveBeenCalled();
    expect(push).not.toHaveBeenCalled();
    expect(localStorage.getItem('token')).toBe('stored-token');
  });

  it('logs out and redirects when the refresh really failed', async () => {
    stubFetch(401, { code: 'auth.token_missing', message: 'Unauthenticated' });

    const { api } = await import('@/services/api');

    const error = await api
      .get({ endpoint: '/profile' })
      .then(() => null)
      .catch((thrown: unknown) => thrown as Error);

    expect(error).toBeInstanceOf(Error);
    expect(error?.message).toBe('Sesión expirada');

    expect(logout).toHaveBeenCalledTimes(1);
    expect(push).toHaveBeenCalledWith('/login');
  });
});
