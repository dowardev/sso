/**
 * The ports the local development servers listen on.
 *
 * The defaults are the ones the project has always used, so a clone works
 * without any extra configuration. `FRONT_PORT` and `BACK_PORT` override them
 * when the defaults are already taken by another project on the same machine,
 * which is the common case for anyone who develops several projects at once.
 */

export const DEFAULT_FRONT_PORT = 8101;
export const DEFAULT_BACK_PORT = 8001;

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
