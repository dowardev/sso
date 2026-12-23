/**
 * The port of the frontend, for the entry points that start the Ionic CLI.
 *
 * The Ionic CLI does not read the env files of the project: it always hands
 * its own `--port` to Vite (8100 by default, its `DEFAULT_SERVER_PORT`), so a
 * run started with `ionic serve` would ignore `FRONT_PORT` and would land on
 * a port that the backend of this project does not know about.
 *
 * The port is resolved with the same rules as the Vite configuration - the
 * shell, then the env file of the mode of the frontend, then the default of
 * Vite - so every entry point of the frontend agrees on the port.
 */
/* global process */
import { createServer } from 'node:net';
import { join, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

import {
  frontEnvFiles,
  frontEnvTemplates,
  frontIgnoredEnvFiles,
  frontPortEnv,
  readEnvFileValue,
  resolveFrontPort,
  resolveFrontPortOrigin,
} from '../config/devPorts.ts';

export const FRONT_DIR = fileURLToPath(new URL('..', import.meta.url));

/**
 * The port of the frontend: the shell, then the env file of the mode of the
 * frontend, then the default of Ionic.
 */
export function resolveIonicPort(params = {}) {
  const { shell = process.env, dir = FRONT_DIR, mode = 'development' } = params;
  const file = frontPortEnv({ dir, mode });

  return resolveFrontPort({ shell, file });
}

/**
 * The value of the port that the command line names, when it names one.
 *
 * Both forms are read: `--port=5175` and `--port 5175`, with the short flag
 * as well (`-p`). The value comes back as it was written, so the caller
 * decides what to do with a value that is not a port.
 */
export function portArgumentValue(argv = []) {
  for (let index = 0; index < argv.length; index += 1) {
    const argument = argv[index];

    if (argument === '--port' || argument === '-p') {
      return argv[index + 1] ?? '';
    }

    if (argument.startsWith('--port=') || argument.startsWith('-p=')) {
      return argument.slice(argument.indexOf('=') + 1);
    }
  }

  return undefined;
}

/**
 * The port that the command line names.
 *
 * A port in the command line is the strongest source: the developer asked
 * for that port in that run. The env files of the frontend only decide the
 * port when the command line does not name one.
 */
export function explicitPortFromArgv(argv = []) {
  const value = portArgumentValue(argv);

  if (value === undefined) {
    return undefined;
  }

  const port = Number(String(value).trim());

  if (!Number.isInteger(port) || port < 1 || port > 65535) {
    throw new Error(
      `the port "${value}" of the command line is not a valid port: use a number between 1 and 65535.`,
    );
  }

  return port;
}

/**
 * The path of a file as the developer knows it: relative to the frontend of
 * the repository, so the line names the file the developer has to edit.
 *
 * @param {{ file: string | undefined }} params
 * @returns {string | undefined}
 */
function displayPath(params) {
  const { file } = params;

  if (!file) {
    return file;
  }

  const inside = relative(FRONT_DIR, file);

  return inside && !inside.startsWith('..') ? join('front', inside) : file;
}

/**
 * The port of the frontend and where it comes from.
 *
 * The origin is what a developer needs when the port is not the one they
 * expected: the name of the file that carries the value the server used,
 * the shell when it overrides the file, or the default of Ionic when no file
 * declares it. The templates are the env files the frontend never reads,
 * with the port they declare when that port is not the one in use: a
 * template edited by mistake looks exactly like a working configuration
 * until a server refuses to start on the expected port.
 */
export function describeIonicPort(params = {}) {
  const { shell = process.env, dir = FRONT_DIR, mode = 'development' } = params;

  const file = frontPortEnv({ dir, mode });
  const port = resolveFrontPort({ shell, file });

  const files = frontEnvFiles({ dir, mode });
  const ignoredFiles = frontIgnoredEnvFiles({ dir, mode });
  const origin = resolveFrontPortOrigin({ shell, files, ignoredFiles });
  // When the shell carries the port, the file the shell overrides is still
  // the file a developer has to edit to keep that port.
  const fileOrigin = resolveFrontPortOrigin({ shell: {}, files, ignoredFiles });
  const originFile = origin.source === 'shell' ? fileOrigin.file : origin.file;

  const templates = frontEnvTemplates({ dir })
    .map((template) => ({
      file: template,
      value: readEnvFileValue({ file: template, key: 'FRONT_PORT' }),
    }))
    .filter((template) => {
      const value = template.value?.trim();

      if (!value || value === String(port)) {
        return false;
      }

      // The template of the file that carries the port is the seed of that
      // file, not another candidate: a local port that differs from the
      // template is a deliberate choice, not a mistake.
      return origin.source !== 'file' || template.file !== `${origin.file}.example`;
    })
    .map((template) => ({ ...template, display: displayPath({ file: template.file }) }));

  return {
    port,
    origin: { ...origin, file: originFile, display: displayPath({ file: originFile }) },
    templates,
    shadowed: (origin.shadowed ?? [])
      // A file that declares the port in use agrees with the port that runs:
      // there is nothing to warn about, the files simply say the same thing.
      .filter((entry) => entry.value !== String(port))
      .map((entry) => ({
        ...entry,
        display: displayPath({ file: entry.file }),
      })),
    // The files that do not decide the port: the generic file and the
    // local variants. A port written there never decides anything, and the
    // developer who wrote it expects it to.
    // A value that agrees with the port in use is not a conflict: the
    // files simply say the same thing, and there is nothing to warn about.
    ignored: (origin.ignored ?? [])
      .filter((entry) => entry.value !== String(port))
      .map((entry) => ({
        ...entry,
        display: displayPath({ file: entry.file }),
      })),
    mode,
    modeFile: join(dir, `.env.${mode}`),
    modeFileDisplay: displayPath({ file: join(dir, `.env.${mode}`) }),
  };
}

/**
 * The origin of the port, in a sentence a developer can act on.
 */
export function formatPortOrigin(params = {}) {
  const { origin = { source: 'default' } } = params;

  if (origin.source === 'command') {
    return 'the command line';
  }

  if (origin.source === 'shell') {
    return 'the shell (FRONT_PORT)';
  }

  if (origin.source === 'file') {
    return origin.display ?? origin.file ?? 'the env file of the frontend';
  }

  return 'the default of Ionic';
}

/**
 * The line the entry points of the frontend print before they start the
 * server, so the port in use and its origin are always visible.
 */
export function formatPortReport(params = {}) {
  const { port, origin } = params;

  return `the frontend port is ${port} (from ${formatPortOrigin({ origin })})`;
}

/**
 * The warning about the templates that the frontend does not read.
 */
export function formatTemplateWarning(params = {}) {
  const { template, origin } = params;

  let source;
  let advice;

  if (origin?.source === 'file') {
    const file = origin.display ?? origin.file;

    source = `it reads ${file}`;
    advice = `Edit ${file}, or start this one with FRONT_PORT=${template.value}.`;
  } else if (origin?.source === 'shell') {
    const file = origin.display ?? origin.file;

    source = `the shell overrides it with FRONT_PORT=${origin.value}`;
    advice = file
      ? `Write FRONT_PORT=${origin.value} in ${file} to keep that port without the shell.`
      : `Write FRONT_PORT=${origin.value} in the env file of the frontend to keep that port without the shell.`;
  } else {
    source = 'no env file of the frontend declares FRONT_PORT';
    advice = `Start this one with FRONT_PORT=${template.value}, or write it in the env file of the frontend.`;
  }

  return (
    `${template.display ?? template.file} declares FRONT_PORT=${template.value}, but the frontend ` +
    `does not read that file in development mode: ${source}. ${advice}`
  );
}

/**
 * The warning about an env file that declares the port but does not decide
 * it.
 *
 * The port has one home, the env file of the mode, and the shell decides
 * over it. So the file the developer edited is real (not a template) and
 * still inert: the entry points have to say that the file is shadowed, and
 * which file to edit instead.
 */
export function formatShadowWarning(params = {}) {
  const { shadowed, origin } = params;
  const file = shadowed.display ?? shadowed.file;

  let winner;
  let advice;

  if (origin?.source === 'file') {
    const winnerFile = origin.display ?? origin.file;

    winner = `${winnerFile} declares FRONT_PORT=${origin.value} and it wins`;
    advice = `Edit ${winnerFile}, or delete ${file}.`;
  } else if (origin?.source === 'shell') {
    winner = `the shell overrides it with FRONT_PORT=${origin.value}`;
    advice = origin.file
      ? `Write FRONT_PORT=${origin.value} in ${origin.display ?? origin.file} to make that file agree with the port in use.`
      : `Write FRONT_PORT=${origin.value} in the env file of the frontend to make it agree with the port in use.`;
  } else {
    winner = 'no env file of the frontend declares FRONT_PORT, so the default of Ionic wins';
    advice = `Delete ${file}, or write FRONT_PORT there.`;
  }

  return `${file} declares FRONT_PORT=${shadowed.value}, but ${winner}. ${advice}`;
}

/**
 * The warning about an env file that does not decide the port.
 *
 * The frontend reads several env files, but the port has one home: the env
 * file of the mode. A port written in the generic file or in one of the
 * local variants is therefore inert: the server starts on another port, and
 * the file that was edited looks like a working configuration. The entry
 * points of the frontend say that the port does not come from that file,
 * and which file it belongs in.
 */
export function formatIgnoredWarning(params = {}) {
  const { ignored, origin, mode = 'development', modeFile } = params;
  const file = ignored.display ?? ignored.file;
  const target = modeFile ?? `the env file of the ${mode} mode`;

  let source;
  let advice;

  if (origin?.source === 'file') {
    const winnerFile = origin.display ?? origin.file;

    source = `the port in use comes from ${winnerFile}`;
    advice = `Move FRONT_PORT to ${winnerFile}, or delete ${file}.`;
  } else if (origin?.source === 'shell') {
    source = `the shell overrides it with FRONT_PORT=${origin.value}`;
    advice = `Write FRONT_PORT=${origin.value} in ${target} to keep that port without the shell.`;
  } else {
    source = `no env file of the ${mode} mode declares FRONT_PORT`;
    advice = `Write FRONT_PORT=${ignored.value} in ${target}.`;
  }

  return (
    `${file} declares FRONT_PORT=${ignored.value}, but the port of the frontend does not come ` +
    `from that file: ${source}. ${advice}`
  );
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
