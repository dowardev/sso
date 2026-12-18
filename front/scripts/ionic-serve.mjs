/**
 * The Ionic CLI development server, on the port this project resolves.
 *
 * The Ionic CLI does not read the env files of the project: it always hands
 * its own `--port` to Vite (8100 by default, its `DEFAULT_SERVER_PORT`), so a
 * run started with `ionic serve` would ignore `FRONT_PORT` and would land on
 * a port that the backend of this project does not know about. This wrapper
 * resolves the port with the same rules as the Vite configuration - the
 * shell, then the env file of the frontend, then the default of Vite - and
 * gives that port to the CLI.
 */
/* global process */
import { spawn } from 'node:child_process';
import { fileURLToPath, pathToFileURL } from 'node:url';

import { loadEnv } from 'vite';

import { resolveFrontPort } from '../config/devPorts.ts';

export const FRONT_DIR = fileURLToPath(new URL('..', import.meta.url));

/**
 * The arguments of the Ionic CLI, with the resolved port.
 */
export function buildServeArgs(params) {
  const { port, extra = [] } = params;

  return ['serve', '--port', String(port), ...extra];
}

/**
 * The port of the frontend: the shell, then the env file of the frontend,
 * then the default of Vite.
 */
export function resolveIonicPort(params = {}) {
  const { shell = process.env, dir = FRONT_DIR, mode = 'development' } = params;
  const file = loadEnv(mode, dir, '');

  return resolveFrontPort({ shell, file });
}

function main() {
  const port = resolveIonicPort();
  const args = buildServeArgs({ port, extra: process.argv.slice(2) });

  console.log(`ionic-serve: the Ionic development server starts on port ${port}`);

  const child = spawn('ionic', args, { cwd: FRONT_DIR, stdio: 'inherit' });

  child.on('error', (error) => {
    if (error && error.code === 'ENOENT') {
      console.error(
        'ionic-serve: the `ionic` command is not installed. Install the Ionic CLI (npm install -g @ionic/cli) or use `pnpm run dev:vite`.',
      );
      process.exit(1);
    }

    throw error;
  });

  // Ctrl+C has to reach the CLI and the server it started.
  for (const signal of ['SIGINT', 'SIGTERM']) {
    process.on(signal, () => {
      child.kill(signal);
    });
  }

  child.on('exit', (code, signal) => {
    if (signal) {
      process.kill(process.pid, signal);
      return;
    }

    process.exit(code ?? 1);
  });
}

if (process.argv[1] && pathToFileURL(process.argv[1]).href === import.meta.url) {
  main();
}
