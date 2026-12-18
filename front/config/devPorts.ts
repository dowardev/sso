/**
 * The ports the local development servers listen on.
 *
 * The defaults are the ports Vite and Laravel use out of the box (5173 and
 * 8000), so a clone works without any extra configuration and nothing has to
 * be pinned to a port this project does not own. `FRONT_PORT` and `BACK_PORT`
 * override them when those defaults are already taken by another project on
 * the same machine, which is the common case for anyone who develops several
 * projects at once.
 */

export const DEFAULT_FRONT_PORT = 5173;
export const DEFAULT_BACK_PORT = 8000;

export interface DevPorts {
  front: number;
  back: number;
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

export function resolveDevPorts(params: { env: Record<string, string | undefined> }): DevPorts {
  const { env } = params;

  return {
    front: resolvePort({
      value: env.FRONT_PORT,
      fallback: DEFAULT_FRONT_PORT,
      name: 'FRONT_PORT',
    }),
    back: resolvePort({
      value: env.BACK_PORT,
      fallback: DEFAULT_BACK_PORT,
      name: 'BACK_PORT',
    }),
  };
}
