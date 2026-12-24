import { execFile } from 'node:child_process';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { promisify } from 'node:util';

import { describe, expect, it } from 'vitest';

const execFileAsync = promisify(execFile);

// The suite runs from the root of the frontend.
const FRONT_DIR = process.cwd();

// The runtime the chain of the CLI needs: Node strips the types of a
// TypeScript file by default from 22.18 (and from 23.6).
const MINIMUM_NODE = { major: 22, minor: 18 };

/**
 * The version of the Node that is going to load the chain.
 */
async function nodeVersion(): Promise<string> {
  const { stdout } = await execFileAsync('node', ['-e', 'process.stdout.write(process.version)']);

  return stdout.trim();
}

/**
 * Whether the version is the one the frontend declares in `engines`.
 */
function isSupportedVersion(version: string): boolean {
  const match = /^v(\d+)\.(\d+)\.(\d+)/.exec(version);

  if (!match) {
    return false;
  }

  const major = Number(match[1]);
  const minor = Number(match[2]);

  return major > MINIMUM_NODE.major || (major === MINIMUM_NODE.major && minor >= MINIMUM_NODE.minor);
}

/**
 * The capability of the Node that is going to load the chain: Node only
 * executes a TypeScript file when it strips the types, and it reports that
 * capability in `process.features.typescript` since 22.18 (and 23.6).
 *
 * The capability is asked to the very binary that runs the chain, so the
 * check describes the runtime of the machine and not the runtime of the
 * process that runs the tests.
 */
async function typeStrippingSupport(): Promise<string> {
  const { stdout } = await execFileAsync('node', [
    '-e',
    'process.stdout.write(String(process.features.typescript ?? ""))',
  ]);

  return stdout.trim();
}

/**
 * The chain of the CLI cannot be loaded without that capability, so the
 * tests that load it say what is missing instead of failing with the
 * resolver error of a file that was never read.
 */
async function requireTypeStripping(): Promise<void> {
  const support = await typeStrippingSupport();

  if (support === '') {
    throw new Error(
      'The Node of this machine does not strip the types of TypeScript, so it cannot load the chain of the CLI. Node 22.18 or newer is required, and the frontend declares it in engines.',
    );
  }
}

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
  it('runs on a Node that strips the types of TypeScript', async () => {
    const version = await nodeVersion();

    expect(
      isSupportedVersion(version),
      `the Node of this machine (${version}) has to be 22.18 or newer to load the chain of the CLI`,
    ).toBe(true);

    const support = await typeStrippingSupport();

    expect(
      support,
      `the Node of this machine (${version}) has to strip the types of TypeScript to load the chain of the CLI (Node 22.18 or newer)`,
    ).not.toBe('');
  });

  it('loads the config of the ports with Node, the way the hook of the CLI loads it', async () => {
    await requireTypeStripping();

    const entry = pathToFileURL(join(FRONT_DIR, 'config', 'devPorts.ts')).href;

    const { stdout } = await execFileAsync(
      'node',
      ['--input-type=module', '-e', `const m = await import(${JSON.stringify(entry)}); process.stdout.write(String(m.DEFAULT_FRONT_PORT));`],
      { cwd: FRONT_DIR },
    );

    expect(stdout).toBe('8100');
  });

  it('loads the hook of the CLI with Node, the way the CLI loads it', async () => {
    await requireTypeStripping();

    const entry = pathToFileURL(join(FRONT_DIR, 'scripts', 'ionic-serve-before.js')).href;

    const { stdout } = await execFileAsync(
      'node',
      ['--input-type=module', '-e', `const m = await import(${JSON.stringify(entry)}); process.stdout.write(typeof m.default);`],
      { cwd: FRONT_DIR },
    );

    expect(stdout).toBe('function');
  });
});
