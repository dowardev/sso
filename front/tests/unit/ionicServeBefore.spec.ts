// @vitest-environment node
import { createServer } from 'node:net';

import { describe, expect, it, vi } from 'vitest';

import serveBefore, {
  hasExplicitPort,
  resolveHookPort,
} from '../../scripts/ionic-serve-before.js';

/**
 * A port that the operating system hands out and that is free right now.
 */
async function freePort(): Promise<number> {
  return new Promise((resolve, reject) => {
    const server = createServer();

    server.once('error', reject);
    server.listen(0, () => {
      const address = server.address();
      const port = typeof address === 'object' && address !== null ? address.port : 0;

      server.close(() => resolve(port));
    });
  });
}

/**
 * The `serve:before` hook of the Ionic CLI is what makes a direct
 * `ionic serve` land on the port of this project: the CLI computes the port
 * of the development server before it starts it, and the hook gives it the
 * port of the project in that moment. These tests pin that contract.
 */
describe('the serve:before hook of the Ionic CLI', () => {
  it('detects a port given in the command line', () => {
    expect(hasExplicitPort(['ionic', 'serve', '--port', '5173'])).toBe(true);
    expect(hasExplicitPort(['ionic', 'serve', '--port=5173'])).toBe(true);
    expect(hasExplicitPort(['ionic', 'serve', '-p', '5173'])).toBe(true);
    expect(hasExplicitPort(['ionic', 'serve', '-p=5173'])).toBe(true);
  });

  it('does not mistake another flag for a port', () => {
    expect(hasExplicitPort(['ionic', 'serve', '--no-open'])).toBe(false);
    expect(hasExplicitPort(['ionic', 'serve', '--portless'])).toBe(false);
    expect(hasExplicitPort([])).toBe(false);
  });

  it('resolves the port of the shell', () => {
    expect(resolveHookPort({ shell: { FRONT_PORT: '5301' }, dir: '/nonexistent' })).toBe(5301);
  });

  it('resolves the default of Ionic when nothing names a port', () => {
    expect(resolveHookPort({ shell: {}, dir: '/nonexistent' })).toBe(8100);
  });

  it('gives the port of the project to the CLI', async () => {
    const port = await freePort();
    const serve = { port: 8100 };

    await serveBefore({ serve }, { argv: ['ionic', 'serve'], shell: { FRONT_PORT: String(port) } });

    expect(serve.port).toBe(port);
  });

  it('keeps a port that the developer gave in the command line', async () => {
    const serve = { port: 3000 };

    await serveBefore({ serve }, {
      argv: ['ionic', 'serve', '--port', '3000'],
      shell: { FRONT_PORT: '5301' },
    });

    expect(serve.port).toBe(3000);
  });

  it('reports the port that the command line names', async () => {
    const lines: string[] = [];
    const spy = vi.spyOn(console, 'log').mockImplementation((message?: unknown) => {
      lines.push(String(message));
    });
    const serve = { port: 3000 };

    try {
      await serveBefore({ serve }, {
        argv: ['ionic', 'serve', '--port=5175'],
        shell: { FRONT_PORT: '5301' },
      });
    } finally {
      spy.mockRestore();
    }

    expect(serve.port).toBe(3000);
    expect(lines.join('\n')).toContain('the frontend port is 5175 (from the command line)');
  });

  it('reads the command line of the CLI when the input does not carry it', async () => {
    const serve = { port: 3000 };
    const argv = process.argv;

    process.argv = ['node', 'ionic', 'serve', '--port=3000'];

    try {
      await serveBefore({ serve }, { shell: { FRONT_PORT: '5301' } });
    } finally {
      process.argv = argv;
    }

    expect(serve.port).toBe(3000);
  });

  it('refuses to start when the port of the project is taken', async () => {
    const server = createServer();

    await new Promise<void>((resolve) => {
      server.listen(0, resolve);
    });

    const address = server.address();
    const port = typeof address === 'object' && address !== null ? address.port : 0;
    const serve = { port: 8100 };

    await expect(
      serveBefore({ serve }, { argv: ['ionic', 'serve'], shell: { FRONT_PORT: String(port) } }),
    ).rejects.toThrow(/already in use/);

    server.close();
  });

  it('does nothing when the CLI has no serve options', async () => {
    await expect(serveBefore({}, { shell: { FRONT_PORT: '5301' } })).resolves.toBeUndefined();
  });
});
