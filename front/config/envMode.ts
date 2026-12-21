/**
 * The env file of the mode of the frontend, and the variables it decides.
 *
 * The model: one file per mode decides. The file of the mode
 * (`front/.env.development`, `front/.env.production`) is the only file whose
 * declarations are applied. The generic file (`front/.env`) and the local
 * variants (`front/.env.local`, `front/.env.<mode>.local`) are read only to
 * REPORT the declarations they hold: those are ignored, and the report names
 * the file of the mode where each one belongs.
 *
 * The shell wins over the file of the mode, because an exported variable is
 * the more explicit statement of a developer who wants a single run to
 * behave differently.
 *
 * Vite itself loads the generic file and the local variants on its own, so
 * the values that reach the application are published by this module through
 * the `define` of the Vite configuration: the file of the mode decides, and
 * a declaration of an ignored file never reaches the application.
 */

import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';

/**
 * The prefix of the variables that reach the application. It is the prefix
 * of Vite, and the Vite configuration declares it explicitly so the two
 * never disagree.
 */
export const CLIENT_ENV_PREFIX = 'VITE_';

/**
 * A declaration of an env file that does not decide anything, because the
 * file of the mode does not hold it.
 */
export interface IgnoredEnvDeclaration {
  name: string;
  declaredIn: string;
  belongsIn: string;
}

/**
 * The env of the mode of the frontend.
 */
export interface ModeEnv {
  mode: string;
  file: string;
  /** The declarations of the file of the mode: every variable of the mode. */
  values: Record<string, string>;
  /** The variables that reach the application: the shell wins over the file. */
  client: Record<string, string>;
  /** The declarations of the ignored files that the file of the mode lacks. */
  ignored: IgnoredEnvDeclaration[];
}

const DECLARATION = /^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/;

/**
 * The value of a declaration, the way dotenv reads it.
 *
 * An unquoted value ends at the first `#` and the spaces around it are
 * trimmed, so `SERVER_PORT=4000 # the port` declares 4000 and
 * `VITE_SPACED=two words` declares "two words". A quoted value keeps
 * everything inside its quotes.
 */
function stripEnvComment(value: string): string {
  const trimmed = value.trim();

  if (trimmed.startsWith('"') || trimmed.startsWith("'")) {
    const quote = trimmed[0];
    const end = trimmed.indexOf(quote, 1);

    return end === -1 ? trimmed : trimmed.slice(1, end);
  }

  const cut = trimmed.indexOf('#');

  return (cut === -1 ? trimmed : trimmed.slice(0, cut)).trim();
}

/**
 * The declarations of an env file, the way dotenv reads them.
 *
 * An optional `export ` prefix is accepted, a quoted value keeps everything
 * inside its quotes, an unquoted value ends at the first `#`, and the
 * comments and the blank lines are ignored. The LAST declaration of a
 * name wins, like dotenv does.
 */
export function readEnvDeclarations(params: { file: string }): Record<string, string> {
  const { file } = params;

  if (!existsSync(file)) {
    return {};
  }

  const declarations: Record<string, string> = {};

  for (const line of readFileSync(file, 'utf8').split('\n')) {
    const match = DECLARATION.exec(line);

    if (!match) {
      continue;
    }

    declarations[match[1]] = stripEnvComment(match[2]);
  }

  return declarations;
}

/**
 * The env file of the mode: the file that decides.
 */
export function modeEnvFile(params: { dir: string; mode: string }): string {
  const { dir, mode } = params;

  return join(dir, `.env.${mode}`);
}

/**
 * The env files that do NOT decide: the generic file, the base of every
 * mode, and the local variants of the mode. A declaration written in one of
 * them is inert, so the frontend reports it and names the file where it
 * belongs.
 */
export function ignoredEnvFiles(params: {
  dir: string;
  mode: string;
}): Array<{ label: string; file: string }> {
  const { dir, mode } = params;

  return [
    { label: 'the generic file', file: join(dir, '.env') },
    { label: 'the local variant', file: join(dir, '.env.local') },
    { label: 'the local variant', file: join(dir, `.env.${mode}.local`) },
  ];
}

/**
 * A mode name, when it is one.
 *
 * `local` is not a mode: the local variants are never sources, so a request
 * for that mode names no file that decides. The rule is the same one the
 * backend applies (see `back/bootstrap/env-mode.php`).
 */
export function envModeName(value: string | undefined): string | undefined {
  if (typeof value !== 'string') {
    return undefined;
  }

  const trimmed = value.trim();

  if (trimmed === '' || trimmed.toLowerCase() === 'local') {
    return undefined;
  }

  if (!/^[A-Za-z0-9_-]+$/.test(trimmed)) {
    return undefined;
  }

  return trimmed;
}

/**
 * The mode of the backend, as the console of the backend sees it: the
 * process environment decides, and the default is the mode of the
 * development. The frontend follows it so the proxy points at the port of
 * the backend that really runs.
 */
export function backendEnvMode(params: { appEnv?: string }): string {
  return envModeName(params.appEnv) ?? 'development';
}

/**
 * The env of the mode of the frontend: the declarations that decide, the
 * variables that reach the application, and the declarations that are
 * ignored.
 */
export function resolveModeEnv(params: {
  dir: string;
  mode: string;
  shell?: Record<string, string | undefined>;
  prefix?: string;
}): ModeEnv {
  const { dir, mode } = params;
  const shell = params.shell ?? {};
  const prefix = params.prefix ?? CLIENT_ENV_PREFIX;
  const file = modeEnvFile({ dir, mode });
  const values = readEnvDeclarations({ file });

  const ignored: IgnoredEnvDeclaration[] = [];

  for (const source of ignoredEnvFiles({ dir, mode })) {
    for (const name of Object.keys(readEnvDeclarations({ file: source.file }))) {
      if (name in values) {
        continue;
      }

      ignored.push({ name, declaredIn: source.label, belongsIn: file });
    }
  }

  const client: Record<string, string> = {};

  for (const [name, value] of Object.entries(values)) {
    if (name.startsWith(prefix)) {
      client[name] = value;
    }
  }

  for (const [name, value] of Object.entries(shell)) {
    if (value === undefined || value.trim() === '') {
      continue;
    }

    if (!name.startsWith(prefix)) {
      continue;
    }

    client[name] = value;
  }

  return { mode, file, values, client, ignored };
}

/**
 * The `define` of the Vite configuration: the variables that reach the
 * application.
 *
 * The variables of the mode are published with their value, and a name that
 * only an ignored file declares is neutralized, so it never reaches the
 * application. A name that the shell declares is published with the value
 * of the shell even when an ignored file also declares it: the shell wins
 * over every file.
 */
export function modeEnvDefines(params: { modeEnv: ModeEnv }): Record<string, string> {
  const { modeEnv } = params;
  const defines: Record<string, string> = {};

  for (const [name, value] of Object.entries(modeEnv.client)) {
    defines[`import.meta.env.${name}`] = JSON.stringify(value);
  }

  for (const entry of modeEnv.ignored) {
    if (!entry.name.startsWith(CLIENT_ENV_PREFIX)) {
      continue;
    }

    if (entry.name in modeEnv.client) {
      continue;
    }

    defines[`import.meta.env.${entry.name}`] = 'undefined';
  }

  return defines;
}

/**
 * The lines of the report of the ignored declarations.
 *
 * The report names every declaration that does not apply and the file of
 * the mode where each one belongs.
 */
export function modeEnvReport(params: { modeEnv: ModeEnv }): string[] {
  const { modeEnv } = params;

  if (modeEnv.ignored.length === 0) {
    return [];
  }

  const lines = [
    `frontend-env: ${modeEnv.ignored.length} declaration(s) of the ignored files do not apply in the mode ${modeEnv.mode}.`,
    `frontend-env: the mode reads only ${modeEnv.file}. The declarations belong there:`,
  ];

  for (const entry of modeEnv.ignored) {
    lines.push(`frontend-env:   ${entry.name} (${entry.declaredIn})`);
  }

  return lines;
}
