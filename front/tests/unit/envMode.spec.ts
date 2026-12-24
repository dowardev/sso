import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
  CLIENT_ENV_PREFIX,
  modeEnvDefines,
  modeEnvFile,
  readEnvDeclarations,
  resolveModeEnv,
} from '../../config/envMode';

describe('the env file of the mode of the frontend', () => {
  let dir: string;

  beforeEach(() => {
    dir = mkdtempSync(join(tmpdir(), 'sso-env-mode-'));
  });

  afterEach(() => {
    rmSync(dir, { recursive: true, force: true });
  });

  function write(name: string, contents: string): string {
    const file = join(dir, name);

    writeFileSync(file, contents);

    return file;
  }

  it('is the only file whose declarations decide', () => {
    write('.env.development', 'VITE_API_URL=http://localhost:8000/api\nFRONT_PORT=5173\n');
    write('.env', 'VITE_API_URL=http://localhost:9999/api\n');

    const resolved = resolveModeEnv({ dir, mode: 'development', shell: {} });

    expect(resolved.values['VITE_API_URL']).toBe('http://localhost:8000/api');
    expect(resolved.values['FRONT_PORT']).toBe('5173');
    expect(resolved.file).toBe(join(dir, '.env.development'));
  });

  it('is named after the mode', () => {
    expect(modeEnvFile({ dir: '/tmp/front', mode: 'production' })).toBe(
      join('/tmp/front', '.env.production'),
    );
  });

  it('reports the declarations of the generic file and of the local variants as ignored', () => {
    write('.env.development', 'VITE_API_URL=http://localhost:8000/api\n');
    write('.env', 'VITE_API_URL=http://localhost:9999/api\nMAIL_HOST=smtp.example.com\n');
    write('.env.local', 'VITE_LOCAL_ONLY=1\n');

    const resolved = resolveModeEnv({ dir, mode: 'development', shell: {} });

    const ignored = resolved.ignored.map((entry) => entry.name);

    expect(ignored).toContain('MAIL_HOST');
    expect(ignored).toContain('VITE_LOCAL_ONLY');
    expect(ignored).not.toContain('VITE_API_URL');
  });

  it('names the file of the mode where every ignored declaration belongs', () => {
    write('.env.development', 'VITE_API_URL=http://localhost:8000/api\n');
    write('.env', 'MAIL_HOST=smtp.example.com\n');
    write('.env.local', 'MAIL_PORT=1025\n');

    const resolved = resolveModeEnv({ dir, mode: 'development', shell: {} });

    for (const entry of resolved.ignored) {
      expect(entry.belongsIn).toBe(join(dir, '.env.development'));
    }

    const generic = resolved.ignored.find((entry) => entry.name === 'MAIL_HOST');
    const local = resolved.ignored.find((entry) => entry.name === 'MAIL_PORT');

    expect(generic?.declaredIn).toBe('the generic file');
    expect(local?.declaredIn).toBe('the local variant');
  });

  it('never lets a value of an ignored file reach the client', () => {
    write('.env.development', 'VITE_API_URL=http://localhost:8000/api\n');
    write('.env', 'VITE_ONLY_GENERIC=http://localhost:9999/api\n');
    write('.env.local', 'VITE_ONLY_LOCAL=1\n');

    const resolved = resolveModeEnv({ dir, mode: 'development', shell: {} });

    expect(resolved.client['VITE_ONLY_GENERIC']).toBeUndefined();
    expect(resolved.client['VITE_ONLY_LOCAL']).toBeUndefined();
    expect(resolved.client['VITE_API_URL']).toBe('http://localhost:8000/api');
  });

  it('lets the shell win over the file of the mode', () => {
    write('.env.development', 'VITE_API_URL=http://localhost:8000/api\n');

    const resolved = resolveModeEnv({
      dir,
      mode: 'development',
      shell: { VITE_API_URL: 'http://localhost:9000/api' },
    });

    expect(resolved.client['VITE_API_URL']).toBe('http://localhost:9000/api');
    expect(resolved.values['VITE_API_URL']).toBe('http://localhost:8000/api');
  });

  it('exposes only the prefixed variables to the client', () => {
    write('.env.development', 'VITE_API_URL=http://localhost:8000/api\nFRONT_PORT=5173\n');

    const resolved = resolveModeEnv({ dir, mode: 'development', shell: {} });

    expect(Object.keys(resolved.client)).toEqual(['VITE_API_URL']);
    expect(resolved.values['FRONT_PORT']).toBe('5173');
    expect(CLIENT_ENV_PREFIX).toBe('VITE_');
  });

  it('reads the declarations the way the project reads them', () => {
    const file = write(
      '.env.development',
      [
        '# a comment',
        'export VITE_QUOTED="a value"',
        'VITE_INLINE=http://localhost:8000/api # the port',
        'VITE_LAST=last',
        'VITE_SPACED=two words',
        'NOT_A_DECLARATION',
      ].join('\n'),
    );

    const declarations = readEnvDeclarations({ file });

    expect(declarations['VITE_QUOTED']).toBe('a value');
    expect(declarations['VITE_INLINE']).toBe('http://localhost:8000/api');
    expect(declarations['VITE_LAST']).toBe('last');
    expect(declarations['VITE_SPACED']).toBe('two words');
    expect(declarations['VITE_EXPORTED']).toBeUndefined();
    expect(declarations['NOT_A_DECLARATION']).toBeUndefined();
  });

  it('publishes the value of the shell for a name that an ignored file also declares', () => {
    write('.env.development', 'VITE_API_URL=http://localhost:8000/api\n');
    write('.env', 'VITE_FROM_SHELL=ignored\n');

    const resolved = resolveModeEnv({
      dir,
      mode: 'development',
      shell: { VITE_FROM_SHELL: 'http://localhost:9000/api' },
    });

    const defines = modeEnvDefines({ modeEnv: resolved });

    expect(defines['import.meta.env.VITE_FROM_SHELL']).toBe(
      JSON.stringify('http://localhost:9000/api'),
    );
    expect(defines['import.meta.env.VITE_API_URL']).toBe(
      JSON.stringify('http://localhost:8000/api'),
    );
  });

  it('neutralizes a name of an ignored file that nobody declares', () => {
    write('.env.development', 'VITE_API_URL=http://localhost:8000/api\n');
    write('.env', 'VITE_ONLY_GENERIC=http://localhost:9999/api\n');

    const resolved = resolveModeEnv({ dir, mode: 'development', shell: {} });

    const defines = modeEnvDefines({ modeEnv: resolved });

    expect(defines['import.meta.env.VITE_ONLY_GENERIC']).toBe('undefined');
  });

  it('reports nothing when there is nothing to report', () => {
    write('.env.development', 'VITE_API_URL=http://localhost:8000/api\n');

    const resolved = resolveModeEnv({ dir, mode: 'development', shell: {} });

    expect(resolved.ignored).toEqual([]);
  });
});
