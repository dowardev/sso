/**
 * The `serve:before` hook of the Ionic CLI.
 *
 * The CLI computes the port of the development server before it starts it,
 * and that port is the one it hands to Vite: 8100 by default, its
 * `DEFAULT_SERVER_PORT`, with no way to read it from the project. This hook
 * runs before that computation, inside the process of the CLI, so it can
 * give the CLI the port of this project: the shell, then the env file of the
 * frontend, then the default of Vite.
 *
 * The hook is registered in `ionic.config.json`, so it also covers a direct
 * `ionic serve`, which never goes through the scripts of this repository.
 *
 * A `--port` on the command line always wins: the developer asked for that
 * port in that run, and the CLI already resolved it. The hook input of the
 * CLI carries only the name of the hook and the options of the server
 * (`{ name, serve }`), so the command line is read from the process of the
 * CLI, which is the only place where an explicit port appears.
 */
/* global process */
import {
  assertPortAvailable,
  describeIonicPort,
  formatIgnoredWarning,
  formatPortReport,
  formatShadowWarning,
  formatTemplateWarning,
  resolveIonicPort,
} from './ionic-port.mjs';

/**
 * Whether the port was given in the command line.
 */
export function hasExplicitPort(argv = []) {
  return argv.some(
    (arg) => arg === '-p' || arg === '--port' || arg.startsWith('--port=') || arg.startsWith('-p='),
  );
}

/**
 * The port that the hook gives to the Ionic CLI.
 */
export function resolveHookPort(params = {}) {
  return resolveIonicPort(params);
}

export default async function serveBefore(input, params = {}) {
  const serve = input?.serve;

  if (!serve) {
    return;
  }

  const argv = params.argv ?? process.argv;

  if (hasExplicitPort(argv)) {
    return;
  }

  const { port, origin, templates, shadowed, ignored, mode, modeFile, modeFileDisplay } =
    describeIonicPort(params);

  await assertPortAvailable({ port });

  console.log(formatPortReport({ port, origin }));

  for (const entry of ignored) {
    console.warn(
      formatIgnoredWarning({
        ignored: entry,
        origin,
        mode,
        modeFile: modeFileDisplay ?? modeFile,
      }),
    );
  }

  for (const entry of shadowed) {
    console.warn(formatShadowWarning({ shadowed: entry, origin }));
  }

  for (const template of templates) {
    console.warn(formatTemplateWarning({ template, origin }));
  }

  serve.port = port;
}
