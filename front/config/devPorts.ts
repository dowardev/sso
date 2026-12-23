/**
 * The ports the local development servers listen on.
 *
 * The defaults are the ports Ionic and Laravel use out of the box (8100 and
 * 8000), so a clone works without any extra configuration and nothing has to
 * be pinned to a port this project does not own.
 *
 * Each port has two places to live. The env file of the project (the one the
 * setup script writes) is the default of this project, and the shell
 * overrides it for a single run, which is what a developer needs when the
 * default port is already taken by another project on the same machine. The
 * shell wins, because an exported variable is the more explicit statement.
 *
 * Each port has one canonical value in its env file:
 *
 * - the frontend port lives in `FRONT_PORT`, in the env file of the mode of
 *   the frontend, because that is the file the Vite configuration reads;
 * - the backend port lives in `SERVER_PORT`, in the env file of the backend,
 *   because that is the variable `artisan serve` reads itself.
 *
 * The frontend has ONE env file that decides its port: the file of the mode
 * (`front/.env.development` in development). The other variants are not
 * sources of the port: the generic file (`.env`, without the name of a mode)
 * and the local ones (`.env.local`, `.env.<mode>.local`) are files that a
 * developer edits expecting the server to move, and nothing happens. Every
 * extra variant is another guess a developer has to make, so the port has
 * one home and the entry points of the frontend say so: they name the file
 * that decides the port, and report a value written in another file as
 * ignored, with the file it belongs in.
 */

import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

// The extension is part of the specifier on purpose: the hook of the Ionic
// CLI is loaded by Node itself, and Node resolves a relative specifier of a
// TypeScript file only when it carries the extension.
//
// The extension is necessary but NOT sufficient: Node only executes a
// TypeScript file when it strips the types, and it does that from 22.18
// (and from 23.6). On an older runtime the hook aborts the CLI before Vite
// starts, so the frontend declares the runtime it needs in `engines` and the
// test of the entry points checks that capability before loading the chain.
import { backendEnvMode, ignoredEnvFiles, modeEnvFile } from './envMode.ts';

export const DEFAULT_FRONT_PORT = 8100;
export const DEFAULT_BACK_PORT = 8000;

export interface DevPorts {
  front: number;
  back: number;
}

export interface PortEnv {
  FRONT_PORT?: string;
  BACK_PORT?: string;
  SERVER_PORT?: string;
}

function resolvePort(params: {
  value: string | undefined;
  fallback: number;
  name: string;
}): number {
  const { value, fallback, name } = params;

  if (value === undefined || value.trim() === '') {
    return fallback;
  }

  const parsed = Number(value.trim());

  if (!Number.isInteger(parsed) || parsed < 1 || parsed > 65535) {
    throw new Error(`${name} must be an integer between 1 and 65535, got "${value}"`);
  }

  return parsed;
}

/**
 * The value of a port from the shell, or from the env file when the shell
 * does not carry one. An empty value counts as no value, so an exported but
 * empty variable does not hide the value of the env file.
 */
function pickPort(params: {
  shell: PortEnv;
  file: PortEnv;
  key: 'FRONT_PORT' | 'BACK_PORT';
}): string | undefined {
  const { shell, file, key } = params;
  const shellValue = shell[key];

  if (shellValue !== undefined && shellValue.trim() !== '') {
    return shellValue;
  }

  const fileValue = file[key];

  return fileValue !== undefined && fileValue.trim() !== '' ? fileValue : undefined;
}

/**
 * The value of a declaration, the way dotenv reads it.
 *
 * An unquoted value ends at the first space or `#`, so `SERVER_PORT=4000 # the
 * port` declares 4000 and not "4000 # the port". A quoted value keeps
 * everything inside its quotes.
 */
function stripEnvComment(value: string): string {
  const trimmed = value.trim();

  if (trimmed.startsWith('"') || trimmed.startsWith("'")) {
    const quote = trimmed[0];
    const end = trimmed.indexOf(quote, 1);

    return end === -1 ? trimmed : trimmed.slice(1, end);
  }

  const cut = trimmed.search(/[\s#]/);

  return cut === -1 ? trimmed : trimmed.slice(0, cut);
}

/**
 * The value of a key in an env file of the project. Only the last
 * occurrence counts, which is the one a reader sees, and the quotes around
 * the value are removed. The `export` prefix is accepted, because dotenv
 * accepts it and both Laravel and Vite read these files with dotenv: a
 * reader that ignored it would disagree with the server it describes.
 */
export function readEnvFileValue(params: { file: string; key: string }): string | undefined {
  const { file, key } = params;

  if (!existsSync(file)) {
    return undefined;
  }

  const pattern = new RegExp(`^\\s*(?:export\\s+)?${key}\\s*=\\s*(.*)$`);
  let found: string | undefined;

  for (const line of readFileSync(file, 'utf8').split('\n')) {
    const match = pattern.exec(line);

    if (match) {
      found = stripEnvComment(match[1].trim());
    }
  }

  return found;
}

/**
 * The port declared in an env file, the way the backend resolves it: the LAST
 * valid declaration wins and a declaration that is not a port decides nothing.
 *
 * The port of the backend is quiet about an invalid value on purpose: the
 * server ignores it too, and the proxy of the frontend has to point at the
 * port the server really listens on, not at the port a broken declaration
 * would suggest.
 */
export function readEnvPortValue(params: { file: string; key: string }): number | undefined {
  const { file, key } = params;

  if (!existsSync(file)) {
    return undefined;
  }

  const pattern = new RegExp(`^\\s*(?:export\\s+)?${key}\\s*=\\s*(.*)$`);
  let found: number | undefined;

  for (const line of readFileSync(file, 'utf8').split('\n')) {
    const match = pattern.exec(line);

    if (!match) {
      continue;
    }

    const value = stripEnvComment(match[1].trim());

    if (value === '') {
      continue;
    }

    const parsed = Number(value);

    if (Number.isInteger(parsed) && parsed >= 1 && parsed <= 65535) {
      found = parsed;
    }
  }

  return found;
}

/**
 * The env files of the frontend that carry the configuration of the mode.
 *
 * There is exactly one: the file of the mode. The frontend reads several
 * env files for the rest of the variables, but the port has a single home,
 * so a developer never has to guess which variant carries it.
 */
export function frontEnvFiles(params: { dir: string; mode: string }): string[] {
  return [modeEnvFile(params)];
}

/**
 * The env files of the frontend that do NOT decide the port: the generic
 * file, the base of every mode, and the local variants of the mode. A port
 * written in one of them is inert, so the entry points of the frontend
 * report the value it declares and the file that value belongs in.
 */
export function frontIgnoredEnvFiles(params: { dir: string; mode: string }): string[] {
  return ignoredEnvFiles(params).map((source) => source.file);
}

/**
 * The port declared by the env file of the mode of the frontend.
 */
export function frontPortEnv(params: { dir: string; mode: string }): PortEnv {
  const env: PortEnv = {};

  for (const declaration of collectDeclarations({ files: frontEnvFiles(params), key: 'FRONT_PORT' })) {
    env.FRONT_PORT = declaration.value;
  }

  return env;
}

/**
 * The templates of the env files of the frontend. A template is a file that
 * the servers never read: it is the seed of a real env file, not the env
 * file itself. A developer who edits one expects the change to take
 * effect, so the entry points of the frontend say when a template declares
 * a port that the running server does not use.
 */
export function frontEnvTemplates(params: { dir: string }): string[] {
  const { dir } = params;

  if (!existsSync(dir)) {
    return [];
  }

  return readdirSync(dir)
    .filter((name) => /^\.env.*\.example$/.test(name))
    .sort()
    .map((name) => join(dir, name));
}

/**
 * Where the port of the frontend comes from: the shell, one of the env
 * files of the frontend, or the default of Ionic. It answers the question a
 * developer asks when the port is not the one they expected: which file
 * carries the value that the server actually used.
 */
/**
 * A declaration of the port in an env file that does not decide the port,
 * because another env file - or the shell - wins over it.
 */
export interface ShadowedPortDeclaration {
  file: string;
  value: string;
}

export interface FrontPortOrigin {
  source: 'shell' | 'file' | 'default';
  file?: string;
  value?: string;
  shadowed?: ShadowedPortDeclaration[];
  ignored?: ShadowedPortDeclaration[];
}

/**
 * The declarations of a key in a list of env files, in the order of the
 * list: the last one is the declaration a reader sees.
 */
function collectDeclarations(params: { files: string[]; key: string }): ShadowedPortDeclaration[] {
  const declarations: ShadowedPortDeclaration[] = [];

  for (const file of params.files) {
    const value = readEnvFileValue({ file, key: params.key });

    if (value !== undefined && value.trim() !== '') {
      declarations.push({ file, value: value.trim() });
    }
  }

  return declarations;
}

export function resolveFrontPortOrigin(params: {
  shell: PortEnv;
  files?: string[];
  ignoredFiles?: string[];
}): FrontPortOrigin {
  const { shell, files = [], ignoredFiles = [] } = params;

  // The env file of the mode is the one that decides the port. When the
  // shell carries one, the file is declared but shadowed: a developer who
  // edited it expects the port to move, and the shell says otherwise.
  const declarations = collectDeclarations({ files, key: 'FRONT_PORT' });

  // The files that do not decide the port at all: the generic file and the
  // local variants. A value written there never decides anything, and the
  // developer who wrote it expects it to.
  const ignored = collectDeclarations({ files: ignoredFiles, key: 'FRONT_PORT' });

  const shellValue = shell.FRONT_PORT;

  if (shellValue !== undefined && shellValue.trim() !== '') {
    return { source: 'shell', value: shellValue.trim(), shadowed: declarations, ignored };
  }

  const winner = declarations[declarations.length - 1];

  if (!winner) {
    return { source: 'default', shadowed: [], ignored };
  }

  return {
    source: 'file',
    file: winner.file,
    value: winner.value,
    shadowed: declarations.slice(0, -1),
    ignored,
  };
}

/**
 * The env files of the backend, in the order the backend reads them: the
 * file of the mode decides, and it is the only file that decides.
 *
 * The mode is the one the backend console reads: the process environment
 * names it (`APP_ENV`) and the default is the mode of the development. This
 * is the same rule the backend applies (see `back/bootstrap/env-mode.php`),
 * so the proxy of the frontend points at the port of the backend that really
 * listens: the generic file of the backend is not a source anymore.
 */
export function backendEnvFiles(params: { dir: string; appEnv?: string }): string[] {
  const { dir, appEnv } = params;

  return [join(dir, `.env.${backendEnvMode({ appEnv })}`)];
}

/**
 * The port of the frontend: the shell, then the env file of the mode of the
 * frontend, then the default of the tool.
 */
export function resolveFrontPort(params: { shell: PortEnv; file: PortEnv }): number {
  const { shell, file } = params;

  return resolvePort({
    value: pickPort({ shell, file, key: 'FRONT_PORT' }),
    fallback: DEFAULT_FRONT_PORT,
    name: 'FRONT_PORT',
  });
}

/**
 * The port of the backend: the shell, then the environment, then the env files
 * of the backend, then the default of the tool.
 *
 * The order is the one of the backend itself (see
 * `back/bootstrap/env-port.php`): `BACK_PORT` is the explicit request of the
 * root script, an exported `SERVER_PORT` is the statement of the shell, and
 * then the file of the mode decides, with the generic file as the fallback.
 */
export function resolveBackPort(params: { shell: PortEnv; backendDir?: string; appEnv?: string }): number {
  const { shell, backendDir, appEnv } = params;
  const shellValue = shell.BACK_PORT;

  if (shellValue !== undefined && shellValue.trim() !== '') {
    return resolvePort({ value: shellValue, fallback: DEFAULT_BACK_PORT, name: 'BACK_PORT' });
  }

  const exported = shell.SERVER_PORT;

  if (exported !== undefined && exported.trim() !== '') {
    const parsed = Number(exported.trim());

    if (Number.isInteger(parsed) && parsed >= 1 && parsed <= 65535) {
      return parsed;
    }
  }

  if (backendDir) {
    for (const file of backendEnvFiles({ dir: backendDir, appEnv })) {
      const port = readEnvPortValue({ file, key: 'SERVER_PORT' });

      if (port !== undefined) {
        return port;
      }
    }
  }

  return DEFAULT_BACK_PORT;
}

/**
 * The ports of both servers, with the shell in front of the env files. The
 * `file` of the frontend carries the port declared by the env files of the
 * mode, which is the only place the port of the frontend comes from.
 */
export function resolveDevPorts(params: {
  shell?: PortEnv;
  file?: PortEnv;
  backendDir?: string;
  appEnv?: string;
}): DevPorts {
  const shell = params.shell ?? {};
  const file = params.file ?? {};

  return {
    front: resolveFrontPort({ shell, file }),
    back: resolveBackPort({ shell, backendDir: params.backendDir, appEnv: params.appEnv }),
  };
}
