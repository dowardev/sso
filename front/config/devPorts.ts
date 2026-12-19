/**
 * The ports the local development servers listen on.
 *
 * The defaults are the ports Vite and Laravel use out of the box (5173 and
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

export const DEFAULT_FRONT_PORT = 5173;
export const DEFAULT_BACK_PORT = 8000;

export interface DevPorts {
  front: number;
  back: number;
}

export interface PortEnv {
  FRONT_PORT?: string;
  BACK_PORT?: string;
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
      found = match[1].trim().replace(/^["'](.*)["']$/, '$1');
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
  const { dir, mode } = params;

  return [join(dir, `.env.${mode}`)];
}

/**
 * The env files of the frontend that do NOT decide the port: the generic
 * file, the base of every mode, and the local variants of the mode. A port
 * written in one of them is inert, so the entry points of the frontend
 * report the value it declares and the file that value belongs in.
 */
export function frontIgnoredEnvFiles(params: { dir: string; mode: string }): string[] {
  const { dir, mode } = params;

  return [
    join(dir, '.env'),
    join(dir, '.env.local'),
    join(dir, `.env.${mode}.local`),
  ];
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
 * files of the frontend, or the default of Vite. It answers the question a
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
 * The env files of the backend, in the order Laravel reads them: the file of
 * the mode when the environment names one, and the generic one otherwise.
 */
export function backendEnvFiles(params: { dir: string; appEnv?: string }): string[] {
  const { dir, appEnv } = params;
  const files: string[] = [];

  if (appEnv) {
    files.push(join(dir, `.env.${appEnv}`));
  }

  files.push(join(dir, '.env'));

  return files;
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
 * The port of the backend: the shell, then the env file of the backend
 * (`SERVER_PORT`, the variable `artisan serve` reads), then the default of
 * the tool.
 */
export function resolveBackPort(params: { shell: PortEnv; backendDir?: string; appEnv?: string }): number {
  const { shell, backendDir, appEnv } = params;
  const shellValue = shell.BACK_PORT;

  if (shellValue !== undefined && shellValue.trim() !== '') {
    return resolvePort({ value: shellValue, fallback: DEFAULT_BACK_PORT, name: 'BACK_PORT' });
  }

  if (backendDir) {
    for (const file of backendEnvFiles({ dir: backendDir, appEnv })) {
      const value = readEnvFileValue({ file, key: 'SERVER_PORT' });

      if (value !== undefined && value.trim() !== '') {
        return resolvePort({ value, fallback: DEFAULT_BACK_PORT, name: 'SERVER_PORT' });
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
