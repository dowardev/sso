// @vitest-environment node
/**
 * The port resolution is pure configuration logic and the Vite configuration
 * is loaded with esbuild, which does not run under the jsdom environment:
 * jsdom replaces TextEncoder with an implementation whose output is not a
 * Node Uint8Array, and esbuild refuses to start when that invariant breaks.
 *
 * The Vite configuration reads the env files of the project through the
 * resolver of the env of the mode, so the tests point it at a scratch
 * directory and never read the env files of the machine that runs them.
 */
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';
import type { UserConfig, UserConfigEnv, UserConfigFn } from 'vite';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import {
  DEFAULT_BACK_PORT,
  DEFAULT_FRONT_PORT,
  backendEnvFiles,
  readEnvFileValue,
  readEnvPortValue,
  resolveBackPort,
  resolveDevPorts,
  resolveFrontPort,
} from '../../config/devPorts';

const frontRoot = resolve(__dirname, '..', '..');
const backendRoot = resolve(frontRoot, '..', 'back');

let config: UserConfigFn;

/**
 * The configuration is a function, so it is imported once and called with
 * the environment of each test. The import loads the plugins of Vite, which
 * is the slow part of the first call.
 */
beforeAll(async () => {
  const module = await import('../../vite.config');

  config = module.default;
}, 60000);

/** Builds the configuration of the Vite development server. */
async function loadConfig(params: { frontDir?: string } = {}): Promise<UserConfig> {
  const env: UserConfigEnv & { frontDir?: string } = {
    command: 'serve',
    mode: 'development',
    isSsrBuild: false,
    isPreview: false,
    ...(params.frontDir ? { frontDir: params.frontDir } : {}),
  };

  return (await config(env)) as UserConfig;
}

/** A directory with the env files of a backend. */
function backendWithEnvFile(params: { name: string; content: string }): string {
  const dir = mkdtempSync(join(tmpdir(), 'dev-ports-'));

  writeFileSync(join(dir, params.name), params.content);

  return dir;
}

/** A directory with the env files of the frontend. */
function frontWithEnvFile(params: { name: string; content: string }): string {
  const dir = mkdtempSync(join(tmpdir(), 'dev-ports-front-'));

  writeFileSync(join(dir, params.name), params.content);

  return dir;
}

afterEach(() => {
  vi.unstubAllEnvs();
});

describe('the development port resolution', () => {
  it('falls back to the Ionic and Laravel defaults when nothing says otherwise', () => {
    expect(DEFAULT_FRONT_PORT).toBe(8100);
    expect(DEFAULT_BACK_PORT).toBe(8000);
    expect(resolveDevPorts({})).toEqual({
      front: DEFAULT_FRONT_PORT,
      back: DEFAULT_BACK_PORT,
    });
  });

  it('uses the ports of the shell when they are set', () => {
    expect(resolveDevPorts({ shell: { FRONT_PORT: '8201', BACK_PORT: '8101' } })).toEqual({
      front: 8201,
      back: 8101,
    });
  });

  it('ignores a blank value and keeps the default', () => {
    expect(resolveDevPorts({ shell: { FRONT_PORT: '  ', BACK_PORT: '' } })).toEqual({
      front: DEFAULT_FRONT_PORT,
      back: DEFAULT_BACK_PORT,
    });
  });

  it('rejects a port that is not a number', () => {
    expect(() => resolveDevPorts({ shell: { FRONT_PORT: 'front' } })).toThrow(/FRONT_PORT/);
  });

  it('rejects a port outside the valid range', () => {
    expect(() => resolveDevPorts({ shell: { BACK_PORT: '70000' } })).toThrow(/BACK_PORT/);
  });
});

describe('the precedence between the shell and the env file', () => {
  it('takes the port of the env file of the frontend when the shell says nothing', () => {
    expect(resolveFrontPort({ shell: {}, file: { FRONT_PORT: '8300' } })).toBe(8300);
  });

  it('takes the port of the shell over the port of the env file of the frontend', () => {
    expect(resolveFrontPort({ shell: { FRONT_PORT: '8201' }, file: { FRONT_PORT: '8300' } })).toBe(8201);
  });

  it('falls back to the env file when the shell carries an empty value', () => {
    expect(resolveFrontPort({ shell: { FRONT_PORT: '  ' }, file: { FRONT_PORT: '8300' } })).toBe(8300);
  });

  it('takes the port of the env file of the mode of the backend when the shell says nothing', () => {
    const dir = backendWithEnvFile({ name: '.env.development', content: 'SERVER_PORT=8301\n' });

    expect(resolveBackPort({ shell: {}, backendDir: dir })).toBe(8301);

    rmSync(dir, { recursive: true, force: true });
  });

  it('ignores the generic env file of the backend, because the file of the mode is the only source', () => {
    const dir = backendWithEnvFile({ name: '.env', content: 'SERVER_PORT=8301\n' });

    expect(resolveBackPort({ shell: {}, backendDir: dir })).toBe(DEFAULT_BACK_PORT);

    rmSync(dir, { recursive: true, force: true });
  });

  it('takes the port of the shell over the port of the env file of the backend', () => {
    const dir = backendWithEnvFile({ name: '.env', content: 'SERVER_PORT=8301\n' });

    expect(resolveBackPort({ shell: { BACK_PORT: '8101' }, backendDir: dir })).toBe(8101);

    rmSync(dir, { recursive: true, force: true });
  });

  it('takes the env file of the mode of the backend when the environment names one', () => {
    const dir = backendWithEnvFile({ name: '.env.development', content: 'SERVER_PORT=8302\n' });

    expect(resolveBackPort({ shell: {}, backendDir: dir, appEnv: 'development' })).toBe(8302);

    rmSync(dir, { recursive: true, force: true });
  });

  it('takes the env file of the mode of the backend even when the environment names none', () => {
    const dir = backendWithEnvFile({ name: '.env.development', content: 'SERVER_PORT=8302\n' });

    expect(resolveBackPort({ shell: {}, backendDir: dir })).toBe(8302);

    rmSync(dir, { recursive: true, force: true });
  });

  it('takes the production env file of the backend when the environment names the production profile', () => {
    const dir = backendWithEnvFile({ name: '.env', content: 'SERVER_PORT=8301\n' });

    writeFileSync(join(dir, '.env.production'), 'SERVER_PORT=8304\n');

    expect(resolveBackPort({ shell: {}, backendDir: dir, appEnv: 'production' })).toBe(8304);

    rmSync(dir, { recursive: true, force: true });
  });

  it('ignores an APP_ENV declared inside the env file of the backend', () => {
    const dir = backendWithEnvFile({ name: '.env', content: 'APP_ENV=production\nSERVER_PORT=8301\n' });

    writeFileSync(join(dir, '.env.development'), 'SERVER_PORT=8302\n');

    // The profile comes from the environment of the process only: a file
    // never selects it, so the proxy and the backend choose the same file.
    expect(resolveBackPort({ shell: {}, backendDir: dir })).toBe(8302);

    rmSync(dir, { recursive: true, force: true });
  });

  it('takes the env file of the mode of the backend over the generic one', () => {
    const dir = backendWithEnvFile({ name: '.env', content: 'SERVER_PORT=8301\n' });

    writeFileSync(join(dir, '.env.development'), 'SERVER_PORT=8302\n');

    expect(resolveBackPort({ shell: {}, backendDir: dir })).toBe(8302);

    rmSync(dir, { recursive: true, force: true });
  });

  it('takes the exported SERVER_PORT over the env files of the backend', () => {
    const dir = backendWithEnvFile({ name: '.env.development', content: 'SERVER_PORT=8302\n' });

    expect(resolveBackPort({ shell: { SERVER_PORT: '8303' }, backendDir: dir })).toBe(8303);

    rmSync(dir, { recursive: true, force: true });
  });

  it('ignores a port of the env file of the backend that is not valid', () => {
    const dir = backendWithEnvFile({ name: '.env.development', content: 'SERVER_PORT=eight\n' });

    expect(resolveBackPort({ shell: {}, backendDir: dir })).toBe(DEFAULT_BACK_PORT);

    rmSync(dir, { recursive: true, force: true });
  });

  it('falls back to the default when no file of the backend declares a valid port', () => {
    const dir = backendWithEnvFile({ name: '.env.development', content: 'SERVER_PORT=eight\n' });

    expect(resolveBackPort({ shell: {}, backendDir: dir })).toBe(DEFAULT_BACK_PORT);

    rmSync(dir, { recursive: true, force: true });
  });

  it('reads a port that carries an inline comment, the way dotenv reads it', () => {
    const dir = backendWithEnvFile({ name: '.env.development', content: 'SERVER_PORT=8302 # the port\n' });

    expect(resolveBackPort({ shell: {}, backendDir: dir })).toBe(8302);

    rmSync(dir, { recursive: true, force: true });
  });
});

describe('the env files of the project', () => {
  it('reads the value of a key, without the quotes around it', () => {
    const dir = backendWithEnvFile({ name: '.env', content: 'APP_NAME="sso"\nSERVER_PORT=8301\n' });

    expect(readEnvFileValue({ file: join(dir, '.env'), key: 'APP_NAME' })).toBe('sso');
    expect(readEnvFileValue({ file: join(dir, '.env'), key: 'SERVER_PORT' })).toBe('8301');

    rmSync(dir, { recursive: true, force: true });
  });

  it('reads the last value of a key, which is the one a reader sees', () => {
    const dir = backendWithEnvFile({ name: '.env', content: 'SERVER_PORT=8301\nSERVER_PORT=8302\n' });

    expect(readEnvFileValue({ file: join(dir, '.env'), key: 'SERVER_PORT' })).toBe('8302');

    rmSync(dir, { recursive: true, force: true });
  });

  it('reads a value that carries the export prefix, because dotenv accepts it', () => {
    const dir = backendWithEnvFile({ name: '.env', content: 'export SERVER_PORT=8301\n' });

    expect(readEnvFileValue({ file: join(dir, '.env'), key: 'SERVER_PORT' })).toBe('8301');

    rmSync(dir, { recursive: true, force: true });
  });

  it('has no value for a key that the file does not carry', () => {
    const dir = backendWithEnvFile({ name: '.env', content: 'APP_NAME=sso\n' });

    expect(readEnvFileValue({ file: join(dir, '.env'), key: 'SERVER_PORT' })).toBeUndefined();
    expect(readEnvFileValue({ file: join(dir, 'missing'), key: 'SERVER_PORT' })).toBeUndefined();

    rmSync(dir, { recursive: true, force: true });
  });

  it('lists the env files of the backend in the order the backend reads them', () => {
    expect(backendEnvFiles({ dir: '/app/back' })).toEqual(['/app/back/.env.development']);
    expect(backendEnvFiles({ dir: '/app/back', appEnv: 'development' })).toEqual([
      '/app/back/.env.development',
    ]);
    expect(backendEnvFiles({ dir: '/app/back', appEnv: 'production' })).toEqual([
      '/app/back/.env.production',
    ]);
    expect(backendEnvFiles({ dir: '/app/back', appEnv: 'testing' })).toEqual([
      '/app/back/.env.testing',
    ]);
  });

  it('reads the last valid port of a file, and ignores the declarations that are not ports', () => {
    const dir = backendWithEnvFile({
      name: '.env.development',
      content: 'SERVER_PORT=8301\nSERVER_PORT=eight\nSERVER_PORT=8302\n',
    });

    expect(readEnvPortValue({ file: join(dir, '.env.development'), key: 'SERVER_PORT' })).toBe(8302);

    rmSync(dir, { recursive: true, force: true });
  });
});

describe('the Vite development server', () => {
  it('listens on the resolved front port and refuses to move to another one silently', async () => {
    vi.stubEnv('FRONT_PORT', '8201');

    const config = await loadConfig();

    expect(config.server?.port).toBe(8201);
    expect(config.server?.strictPort).toBe(true);
  });

  it('listens on the front port of the env file of the mode when the shell says nothing', async () => {
    const dir = frontWithEnvFile({ name: '.env.development', content: 'FRONT_PORT=8300\n' });

    const config = await loadConfig({ frontDir: dir });

    expect(config.server?.port).toBe(8300);
    expect(config.server?.strictPort).toBe(true);

    rmSync(dir, { recursive: true, force: true });
  });

  it('ignores the generic env file of the frontend, because the port has one home', async () => {
    const dir = frontWithEnvFile({ name: '.env', content: 'FRONT_PORT=8300\n' });

    const config = await loadConfig({ frontDir: dir });

    expect(config.server?.port).toBe(DEFAULT_FRONT_PORT);
    expect(config.server?.strictPort).toBe(true);

    rmSync(dir, { recursive: true, force: true });
  });

  it('ignores the local variants of the frontend, because the port has one home', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'dev-ports-front-'));

    writeFileSync(join(dir, '.env.local'), 'FRONT_PORT=8300\n');
    writeFileSync(join(dir, '.env.development.local'), 'FRONT_PORT=8301\n');

    const config = await loadConfig({ frontDir: dir });

    expect(config.server?.port).toBe(DEFAULT_FRONT_PORT);
    expect(config.server?.strictPort).toBe(true);

    rmSync(dir, { recursive: true, force: true });
  });

  it('lets the shell win over the front port of the env file', async () => {
    vi.stubEnv('FRONT_PORT', '8201');

    const dir = frontWithEnvFile({ name: '.env.development', content: 'FRONT_PORT=8300\n' });

    const config = await loadConfig({ frontDir: dir });

    expect(config.server?.port).toBe(8201);

    rmSync(dir, { recursive: true, force: true });
  });

  it('proxies the API to the resolved back port of the same run', async () => {
    vi.stubEnv('BACK_PORT', '8101');

    const config = await loadConfig();
    const proxy = config.server?.proxy as unknown as Record<string, { target: string }> | undefined;

    expect(proxy?.['/api'].target).toBe('http://localhost:8101');
  });

  it('proxies the API to the back port of the env file of the backend', async () => {
    const config = await loadConfig();
    const proxy = config.server?.proxy as unknown as Record<string, { target: string }> | undefined;
    const expected = resolveBackPort({
      shell: process.env,
      backendDir: backendRoot,
      appEnv: process.env.APP_ENV,
    });

    expect(proxy?.['/api'].target).toBe(`http://localhost:${expected}`);
  });

  it('keeps the explicit proxy target in front of the resolved back port', async () => {
    vi.stubEnv('BACK_PORT', '8101');
    vi.stubEnv('VITE_PROXY_TARGET', 'http://localhost:9999');

    const config = await loadConfig();
    const proxy = config.server?.proxy as unknown as Record<string, { target: string }> | undefined;

    expect(proxy?.['/api'].target).toBe('http://localhost:9999');
  });

  it('warns when the server is started on a port that is not the one of the project', async () => {
    vi.stubEnv('FRONT_PORT', '5173');
    vi.stubEnv('PORT', '8100');

    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined);

    await loadConfig();

    expect(warn).toHaveBeenCalledWith(expect.stringContaining('8100'));

    warn.mockRestore();
  });

  it('does not warn when the server is started on the port of the project', async () => {
    vi.stubEnv('FRONT_PORT', '5173');
    vi.stubEnv('PORT', '5173');

    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined);

    await loadConfig();

    expect(warn).not.toHaveBeenCalled();

    warn.mockRestore();
  });
});

describe('the variables that reach the application', () => {
  it('publishes the variables of the env file of the mode', async () => {
    const dir = frontWithEnvFile({
      name: '.env.development',
      content: 'VITE_API_URL=http://localhost:8000/api\n',
    });

    const config = await loadConfig({ frontDir: dir });
    const define = (config.define ?? {}) as Record<string, string>;

    expect(define['import.meta.env.VITE_API_URL']).toBe('"http://localhost:8000/api"');

    rmSync(dir, { recursive: true, force: true });
  });

  it('never publishes a variable of the generic file', async () => {
    const dir = frontWithEnvFile({
      name: '.env',
      content: 'VITE_ONLY_GENERIC=http://localhost:9999/api\n',
    });

    const config = await loadConfig({ frontDir: dir });
    const define = (config.define ?? {}) as Record<string, string>;

    expect(define['import.meta.env.VITE_ONLY_GENERIC']).toBe('undefined');

    rmSync(dir, { recursive: true, force: true });
  });

  it('never publishes a variable of a local variant', async () => {
    const dir = mkdtempSync(join(tmpdir(), 'dev-ports-front-'));

    writeFileSync(join(dir, '.env.local'), 'VITE_ONLY_LOCAL=1\n');

    const config = await loadConfig({ frontDir: dir });
    const define = (config.define ?? {}) as Record<string, string>;

    expect(define['import.meta.env.VITE_ONLY_LOCAL']).toBe('undefined');

    rmSync(dir, { recursive: true, force: true });
  });

  it('lets the shell win over the env file of the mode', async () => {
    vi.stubEnv('VITE_API_URL', 'http://localhost:9000/api');

    const dir = frontWithEnvFile({
      name: '.env.development',
      content: 'VITE_API_URL=http://localhost:8000/api\n',
    });

    const config = await loadConfig({ frontDir: dir });
    const define = (config.define ?? {}) as Record<string, string>;

    expect(define['import.meta.env.VITE_API_URL']).toBe('"http://localhost:9000/api"');

    rmSync(dir, { recursive: true, force: true });
  });

  it('reports the declarations of the ignored files at startup', async () => {
    const dir = frontWithEnvFile({ name: '.env', content: 'VITE_ONLY_GENERIC=1\n' });
    const previous = process.env.VITEST;

    delete process.env.VITEST;

    const warn = vi.spyOn(console, 'warn').mockImplementation(() => undefined);

    let lines: string[] = [];

    try {
      await loadConfig({ frontDir: dir });

      lines = warn.mock.calls.map((call) => String(call[0]));
    } finally {
      if (previous === undefined) {
        delete process.env.VITEST;
      } else {
        process.env.VITEST = previous;
      }

      warn.mockRestore();
    }

    expect(lines.join('\n')).toContain('VITE_ONLY_GENERIC');
    expect(lines.join('\n')).toContain(join(dir, '.env.development'));

    rmSync(dir, { recursive: true, force: true });
  });
});
