import { execFile } from 'node:child_process';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { promisify } from 'node:util';

import { describe, expect, it } from 'vitest';

const execFileAsync = promisify(execFile);

// The suite runs from the root of the frontend.
const FRONT_DIR = process.cwd();

/**
 * The hook of the Ionic CLI is loaded by Node itself, not by Vite: the CLI
 * imports `scripts/ionic-serve-before.js` with the resolver of Node, and
 * that script imports `scripts/ionic-port.mjs`, which imports
 * `config/devPorts.ts`. Node resolves a relative specifier of a TypeScript
 * file only when it carries the extension, so an import without it breaks the
 * hook and the development server never starts.
 *
 * These tests load that chain with the Node of the machine, the same way the
 * CLI loads it, so the failure is observed here instead of in the terminal of
 * the developer.
 */
describe('the entry points that Node loads', () => {
  it('loads the config of the ports with Node, the way the hook of the CLI loads it', async () => {
    const entry = pathToFileURL(join(FRONT_DIR, 'config', 'devPorts.ts')).href;

    const { stdout } = await execFileAsync(
      'node',
      ['--input-type=module', '-e', `const m = await import(${JSON.stringify(entry)}); process.stdout.write(String(m.DEFAULT_FRONT_PORT));`],
      { cwd: FRONT_DIR },
    );

    expect(stdout).toBe('8100');
  });

  it('loads the hook of the CLI with Node, the way the CLI loads it', async () => {
    const entry = pathToFileURL(join(FRONT_DIR, 'scripts', 'ionic-serve-before.js')).href;

    const { stdout } = await execFileAsync(
      'node',
      ['--input-type=module', '-e', `const m = await import(${JSON.stringify(entry)}); process.stdout.write(typeof m.default);`],
      { cwd: FRONT_DIR },
    );

    expect(stdout).toBe('function');
  });
});
