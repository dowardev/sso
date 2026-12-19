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
 *
 * The `serve:before` hook of `ionic.config.json` does the same for a direct
 * `ionic serve`, which never goes through this script. Both paths resolve
 * the same port, and both refuse to start when that port is taken.
 */
/* global process */
import { spawn } from 'node:child_process';
import { pathToFileURL } from 'node:url';

import {
  assertPortAvailable,
  describeIonicPort,
  formatIgnoredWarning,
  formatPortReport,
  formatShadowWarning,
  formatTemplateWarning,
  FRONT_DIR,
  resolveIonicPort,
} from './ionic-port.mjs';

export { resolveIonicPort };

/**
 * The arguments of the Ionic CLI, with the resolved port.
 */
export function buildServeArgs(params) {
  const { port, extra = [] } = params;

  return ['serve', '--port', String(port), ...extra];
}

async function main() {
  const { port, origin, templates, shadowed, ignored, mode, modeFile, modeFileDisplay } =
    describeIonicPort();
  const args = buildServeArgs({ port, extra: process.argv.slice(2) });

  await assertPortAvailable({ port });

  console.log(`ionic-serve: ${formatPortReport({ port, origin })}`);

  for (const entry of ignored) {
    console.warn(
      `ionic-serve: ${formatIgnoredWarning({
        ignored: entry,
        origin,
        mode,
        modeFile: modeFileDisplay ?? modeFile,
      })}`,
    );
  }

  for (const entry of shadowed) {
    console.warn(`ionic-serve: ${formatShadowWarning({ shadowed: entry, origin })}`);
  }

  for (const template of templates) {
    console.warn(`ionic-serve: ${formatTemplateWarning({ template, origin })}`);
  }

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
  main().catch((error) => {
    console.error(`ionic-serve: ${error.message}`);
    process.exit(1);
  });
}
