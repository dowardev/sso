// @vitest-environment node
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

import { afterEach, describe, expect, it } from 'vitest';

import { explicitPortFromArgv } from '../../scripts/ionic-port.mjs';
import { buildServeArgs, resolveIonicPort } from '../../scripts/ionic-serve.mjs';

/**
 * The Ionic CLI does not read the env files of the project, so the wrapper
 * resolves the port and hands it to the CLI. These tests pin that contract:
 * the shell, then the env file of the frontend, then the default of Ionic.
 */
describe('the Ionic development server', () => {
  const scratchDirs: string[] = [];
  const originalFrontPort = process.env.FRONT_PORT;

  afterEach(() => {
    for (const dir of scratchDirs.splice(0)) {
      rmSync(dir, { recursive: true, force: true });
    }

    if (originalFrontPort === undefined) {
      delete process.env.FRONT_PORT;
    } else {
      process.env.FRONT_PORT = originalFrontPort;
    }
  });

  function scratchDir(): string {
    const dir = mkdtempSync(join(tmpdir(), 'ionic-serve-'));

    scratchDirs.push(dir);

    return dir;
  }

  it('starts on the port of the shell', () => {
    delete process.env.FRONT_PORT;

    expect(resolveIonicPort({ shell: { FRONT_PORT: '5301' }, dir: scratchDir() })).toBe(5301);
  });

  it('starts on the port of the env file when the shell does not name one', () => {
    delete process.env.FRONT_PORT;

    const dir = scratchDir();

    writeFileSync(join(dir, '.env.development'), 'FRONT_PORT=5302\n');

    expect(resolveIonicPort({ shell: {}, dir })).toBe(5302);
  });

  it('prefers the shell over the env file', () => {
    delete process.env.FRONT_PORT;

    const dir = scratchDir();

    writeFileSync(join(dir, '.env.development'), 'FRONT_PORT=5302\n');

    expect(resolveIonicPort({ shell: { FRONT_PORT: '5301' }, dir })).toBe(5301);
  });

  it('starts on the default of Ionic when nothing names a port', () => {
    delete process.env.FRONT_PORT;

    expect(resolveIonicPort({ shell: {}, dir: scratchDir() })).toBe(8100);
  });

  it('ignores an exported but empty shell value', () => {
    delete process.env.FRONT_PORT;

    const dir = scratchDir();

    writeFileSync(join(dir, '.env.development'), 'FRONT_PORT=5302\n');

    expect(resolveIonicPort({ shell: { FRONT_PORT: '' }, dir })).toBe(5302);
  });

  it('accepts the export prefix in the env file', () => {
    delete process.env.FRONT_PORT;

    const dir = scratchDir();

    writeFileSync(join(dir, '.env.development'), 'export FRONT_PORT=5303\n');

    expect(resolveIonicPort({ shell: {}, dir })).toBe(5303);
  });

  it('refuses a port that is not a valid one', () => {
    delete process.env.FRONT_PORT;

    expect(() => resolveIonicPort({ shell: { FRONT_PORT: 'abc' }, dir: scratchDir() })).toThrow(
      /FRONT_PORT/,
    );
  });

  it('gives the resolved port to the Ionic CLI', () => {
    expect(buildServeArgs({ port: 5173 })).toEqual(['serve', '--port', '5173']);
  });

  it('keeps the arguments that the developer adds', () => {
    expect(buildServeArgs({ port: 5301, extra: ['--host', '0.0.0.0'] })).toEqual([
      'serve',
      '--port',
      '5301',
      '--host',
      '0.0.0.0',
    ]);
  });

  /**
   * A port in the command line is the strongest source: the developer asked
   * for that port in that run. The env files of the frontend only decide the
   * port when the command line does not name one.
   */
  it('does not add its own port when the command line names one', () => {
    expect(buildServeArgs({ port: 5301, extra: ['--port=5175'] })).toEqual([
      'serve',
      '--port=5175',
    ]);
    expect(buildServeArgs({ port: 5301, extra: ['--port', '5175'] })).toEqual([
      'serve',
      '--port',
      '5175',
    ]);
    expect(buildServeArgs({ port: 5301, extra: ['-p=5175'] })).toEqual(['serve', '-p=5175']);
  });

  it('reads the port that the command line names', () => {
    expect(explicitPortFromArgv(['serve', '--port=5175'])).toBe(5175);
    expect(explicitPortFromArgv(['serve', '--port', '5175'])).toBe(5175);
    expect(explicitPortFromArgv(['serve', '-p', '5175'])).toBe(5175);
    expect(explicitPortFromArgv(['serve', '-p=5175'])).toBe(5175);
  });

  it('finds no port when the command line names none', () => {
    expect(explicitPortFromArgv(['serve'])).toBeUndefined();
    expect(explicitPortFromArgv(['serve', '--host', '0.0.0.0'])).toBeUndefined();
    expect(explicitPortFromArgv(['serve', '--portless'])).toBeUndefined();
  });

  it('refuses a port of the command line that is not a valid one', () => {
    expect(() => explicitPortFromArgv(['serve', '--port=abc'])).toThrow(/port/);
    expect(() => explicitPortFromArgv(['serve', '--port=70000'])).toThrow(/port/);
    expect(() => explicitPortFromArgv(['serve', '--port'])).toThrow(/port/);
  });
});
