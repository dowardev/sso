// @vitest-environment node
/**
 * The port resolution is pure configuration logic and the Vite configuration
 * is loaded with esbuild, which does not run under the jsdom environment:
 * jsdom replaces TextEncoder with an implementation whose output is not a
 * Node Uint8Array, and esbuild refuses to start when that invariant breaks.
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
  DEFAULT_BACK_PORT,
  DEFAULT_FRONT_PORT,
  resolveDevPorts,
} from '../../config/devPorts';

describe('the development port resolution', () => {
  it('falls back to the Vite and Laravel defaults when the environment says nothing', () => {
    expect(DEFAULT_FRONT_PORT).toBe(5173);
    expect(DEFAULT_BACK_PORT).toBe(8000);
    expect(resolveDevPorts({ env: {} })).toEqual({
      front: DEFAULT_FRONT_PORT,
      back: DEFAULT_BACK_PORT,
    });
  });

  it('uses the ports of the environment when they are set', () => {
    expect(resolveDevPorts({ env: { FRONT_PORT: '8201', BACK_PORT: '8101' } })).toEqual({
      front: 8201,
      back: 8101,
    });
  });

  it('ignores a blank value and keeps the default', () => {
    expect(resolveDevPorts({ env: { FRONT_PORT: '  ', BACK_PORT: '' } })).toEqual({
      front: DEFAULT_FRONT_PORT,
      back: DEFAULT_BACK_PORT,
    });
  });

  it('rejects a port that is not a number', () => {
    expect(() => resolveDevPorts({ env: { FRONT_PORT: 'front' } })).toThrow(/FRONT_PORT/);
  });

  it('rejects a port outside the valid range', () => {
    expect(() => resolveDevPorts({ env: { BACK_PORT: '70000' } })).toThrow(/BACK_PORT/);
  });
});

describe('the Vite development server', () => {
  afterEach(() => {
    vi.unstubAllEnvs();
    vi.resetModules();
  });

  it('listens on the resolved front port and refuses to move to another one silently', async () => {
    vi.stubEnv('FRONT_PORT', '8201');
    vi.resetModules();

    const { default: config } = await import('../../vite.config');

    expect(config.server?.port).toBe(8201);
    expect(config.server?.strictPort).toBe(true);
  });

  it('proxies the API to the resolved back port of the same run', async () => {
    vi.stubEnv('BACK_PORT', '8101');
    vi.resetModules();

    const { default: config } = await import('../../vite.config');
    const proxy = config.server?.proxy as unknown as Record<string, { target: string }> | undefined;

    expect(proxy?.['/api'].target).toBe('http://localhost:8101');
  });
});
