/**
 * The port of the frontend, for the entry points that start the Ionic CLI.
 *
 * The Ionic CLI does not read the env files of the project: it always hands
 * its own `--port` to Vite (8100 by default, its `DEFAULT_SERVER_PORT`), so a
 * run started with `ionic serve` would ignore `FRONT_PORT` and would land on
 * a port that the backend of this project does not know about.
 *
 * The port is resolved with the same rules as the Vite configuration - the
 * shell, then the env file of the frontend, then the default of Vite - so
 * every entry point of the frontend agrees on the port.
 */
/* global process */
import { createServer } from 'node:net';
import { fileURLToPath } from 'node:url';

import { loadEnv } from 'vite';

import { resolveFrontPort } from '../config/devPorts.ts';

export const FRONT_DIR = fileURLToPath(new URL('..', import.meta.url));

/**
 * The port of the frontend: the shell, then the env file of the frontend,
 * then the default of Vite.
 */
export function resolveIonicPort(params = {}) {
  const { shell = process.env, dir = FRONT_DIR, mode = 'development' } = params;
  const file = loadEnv(mode, dir, '');

  return resolveFrontPort({ shell, file });
}

/**
 * Whether the port can be bound right now.
 */
export function isPortAvailable(port) {
  return new Promise((resolve) => {
    const server = createServer();

    server.once('error', () => resolve(false));
    server.once('listening', () => {
      server.close(() => resolve(true));
    });

    server.listen(port);
  });
}

/**
 * The port has to be free, because this project does not start a second
 * server on another port when the one of the project is taken: a silent move
 * to another port leaves the backend proxying a port that nobody declared.
 */
export async function assertPortAvailable(params) {
  const { port, name = 'FRONT_PORT' } = params;

  if (await isPortAvailable(port)) {
    return port;
  }

  throw new Error(
    `the port ${port} of the frontend is already in use. ` +
      `Stop the server that holds it (pnpm run dev:stop) or start this one on another port ` +
      `with ${name}=<port>.`,
  );
}
