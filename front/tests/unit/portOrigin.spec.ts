// @vitest-environment node
/**
 * The origin of the port of the frontend.
 *
 * A developer who edits an env file expects the server to change its port.
 * When the file they edited is not the one the server reads, nothing happens
 * and the reason is invisible. These tests pin where the port comes from
 * and the warning about the templates that the frontend never reads.
 */
import { afterEach, describe, expect, it } from 'vitest';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

import { frontEnvFiles, resolveFrontPortOrigin } from '../../config/devPorts';
import {
  describeIonicPort,
  formatIgnoredWarning,
  formatPortReport,
  formatShadowWarning,
  formatTemplateWarning,
} from '../../scripts/ionic-port.mjs';

const scratchDirs: string[] = [];

/**
 * A directory with env files, so the tests never read the env files of the
 * machine that runs them.
 */
function fixture(params: { files: Record<string, string> }): string {
  const dir = mkdtempSync(join(tmpdir(), 'port-origin-'));

  scratchDirs.push(dir);

  for (const [name, content] of Object.entries(params.files)) {
    writeFileSync(join(dir, name), content);
  }

  return dir;
}

afterEach(() => {
  for (const dir of scratchDirs.splice(0)) {
    rmSync(dir, { recursive: true, force: true });
  }
});

describe('the origin of the port', () => {
  it('is the shell when the shell carries the port', () => {
    const origin = resolveFrontPortOrigin({ shell: { FRONT_PORT: '5174' }, files: [] });

    expect(origin.source).toBe('shell');
    expect(origin.value).toBe('5174');
  });

  it('is the env file of the frontend when the shell does not carry it', () => {
    const dir = fixture({ files: { '.env.development': 'FRONT_PORT=5301\n' } });

    const origin = resolveFrontPortOrigin({
      shell: {},
      files: frontEnvFiles({ dir, mode: 'development' }),
    });

    expect(origin.source).toBe('file');
    expect(origin.file).toBe(join(dir, '.env.development'));
    expect(origin.value).toBe('5301');
  });

  it('is the env file even when the shell carries an empty value', () => {
    const dir = fixture({ files: { '.env.development': 'FRONT_PORT=5301\n' } });

    const origin = resolveFrontPortOrigin({
      shell: { FRONT_PORT: '  ' },
      files: frontEnvFiles({ dir, mode: 'development' }),
    });

    expect(origin.source).toBe('file');
    expect(origin.file).toBe(join(dir, '.env.development'));
  });

  it('is the env file of the mode, even when a local variant declares another port', () => {
    const dir = fixture({ files: {
      '.env.local': 'FRONT_PORT=5300\n',
      '.env.development': 'FRONT_PORT=5301\n',
    } });

    const origin = resolveFrontPortOrigin({
      shell: {},
      files: frontEnvFiles({ dir, mode: 'development' }),
    });

    expect(origin.file).toBe(join(dir, '.env.development'));
    expect(origin.value).toBe('5301');
  });

  it('is the default of Ionic when no env file declares the port', () => {
    const dir = fixture({ files: { '.env.development': 'VITE_API_URL=http://localhost:8000/api\n' } });

    const origin = resolveFrontPortOrigin({
      shell: {},
      files: frontEnvFiles({ dir, mode: 'development' }),
    });

    expect(origin.source).toBe('default');
  });
});

describe('the description of the port', () => {
  it('names the env file that carries the port', () => {
    const dir = fixture({ files: { '.env.development': 'FRONT_PORT=5301\n' } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    expect(described.port).toBe(5301);
    expect(described.origin.source).toBe('file');
    expect(described.origin.file).toBe(join(dir, '.env.development'));
    expect(formatPortReport(described)).toBe(
      `the frontend port is 5301 (from ${join(dir, '.env.development')})`,
    );
  });

  it('names the shell when the shell overrides the env file', () => {
    const dir = fixture({ files: { '.env.development': 'FRONT_PORT=5301\n' } });

    const described = describeIonicPort({
      shell: { FRONT_PORT: '5174' },
      dir,
      mode: 'development',
    });

    expect(described.port).toBe(5174);
    expect(described.origin.source).toBe('shell');
    expect(formatPortReport(described)).toBe('the frontend port is 5174 (from the shell (FRONT_PORT))');
  });

  it('names the default of Ionic when no env file carries the port', () => {
    const dir = fixture({ files: {} });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    expect(described.port).toBe(8100);
    expect(formatPortReport(described)).toBe('the frontend port is 8100 (from the default of Ionic)');
  });
});

describe('the templates that the frontend does not read', () => {
  it('are reported when they declare another port', () => {
    const dir = fixture({ files: {
      '.env.development': 'FRONT_PORT=5301\n',
      '.env.example': 'FRONT_PORT=5174\n',
    } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    expect(described.templates).toHaveLength(1);
    expect(described.templates[0].file).toBe(join(dir, '.env.example'));
    expect(described.templates[0].value).toBe('5174');

    const warning = formatTemplateWarning({
      template: described.templates[0],
      origin: described.origin,
    });

    expect(warning).toContain(join(dir, '.env.example'));
    expect(warning).toContain('FRONT_PORT=5174');
    expect(warning).toContain(join(dir, '.env.development'));
  });

  it('are not reported when they declare the port in use', () => {
    const dir = fixture({ files: {
      '.env.development': 'FRONT_PORT=5301\n',
      '.env.example': 'FRONT_PORT=5301\n',
    } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    expect(described.templates).toHaveLength(0);
  });

  it('are not reported when they are the seed of the file that carries the port', () => {
    const dir = fixture({ files: {
      '.env.development': 'FRONT_PORT=5301\n',
      '.env.development.example': 'FRONT_PORT=5173\n',
    } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    expect(described.templates).toHaveLength(0);
  });

  it('are reported with the shell that overrides the env files', () => {
    const dir = fixture({ files: { '.env.example': 'FRONT_PORT=5174\n' } });

    const described = describeIonicPort({
      shell: { FRONT_PORT: '5301' },
      dir,
      mode: 'development',
    });

    expect(described.templates).toHaveLength(1);

    const warning = formatTemplateWarning({
      template: described.templates[0],
      origin: described.origin,
    });

    expect(warning).toContain('the shell overrides it with FRONT_PORT=5301');
  });

  it('name the file to edit when the shell overrides the env files', () => {
    const dir = fixture({ files: {
      '.env.development': 'FRONT_PORT=5173\n',
      '.env.example': 'FRONT_PORT=5174\n',
    } });

    const described = describeIonicPort({
      shell: { FRONT_PORT: '5301' },
      dir,
      mode: 'development',
    });

    const warning = formatTemplateWarning({
      template: described.templates[0],
      origin: described.origin,
    });

    expect(warning).toContain('the shell overrides it with FRONT_PORT=5301');
    expect(warning).toContain(`Write FRONT_PORT=5301 in ${join(dir, '.env.development')}`);
    expect(warning).not.toContain('start this one with FRONT_PORT=5174');
  });

  it('name the file to edit when the port comes from an env file', () => {
    const dir = fixture({ files: {
      '.env.development': 'FRONT_PORT=5301\n',
      '.env.example': 'FRONT_PORT=5174\n',
    } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    const warning = formatTemplateWarning({
      template: described.templates[0],
      origin: described.origin,
    });

    expect(warning).toContain(`Edit ${join(dir, '.env.development')}`);
    expect(warning).toContain('start this one with FRONT_PORT=5174');
  });
});

describe('the env file that declares the port but does not decide it', () => {
  it('is reported when the shell wins over it', () => {
    const dir = fixture({ files: { '.env.development': 'FRONT_PORT=5175\n' } });

    const described = describeIonicPort({
      shell: { FRONT_PORT: '5301' },
      dir,
      mode: 'development',
    });

    expect(described.port).toBe(5301);
    expect(described.shadowed).toHaveLength(1);
    expect(described.shadowed[0].file).toBe(join(dir, '.env.development'));
    expect(described.shadowed[0].value).toBe('5175');

    const warning = formatShadowWarning({
      shadowed: described.shadowed[0],
      origin: described.origin,
    });

    expect(warning).toContain(join(dir, '.env.development'));
    expect(warning).toContain('FRONT_PORT=5175');
    expect(warning).toContain('the shell overrides it with FRONT_PORT=5301');
    expect(warning).toContain(`Write FRONT_PORT=5301 in ${join(dir, '.env.development')}`);
  });

  it('is not reported when the env file of the mode decides the port', () => {
    const dir = fixture({ files: { '.env.development': 'FRONT_PORT=5174\n' } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    expect(described.shadowed).toHaveLength(0);
  });

  it('is not reported when it declares the port in use', () => {
    const dir = fixture({ files: { '.env.development': 'FRONT_PORT=5301\n' } });

    const described = describeIonicPort({
      shell: { FRONT_PORT: '5301' },
      dir,
      mode: 'development',
    });

    expect(described.port).toBe(5301);
    expect(described.shadowed).toHaveLength(0);
  });
});

describe('the warning about a file that another env file overrides', () => {
  it('names the file that wins over it', () => {
    const dir = fixture({ files: {
      '.env.development': 'FRONT_PORT=5174\n',
      '.env.production': 'FRONT_PORT=5175\n',
    } });

    const warning = formatShadowWarning({
      shadowed: { file: join(dir, '.env.development'), value: '5174' },
      origin: {
        source: 'file',
        file: join(dir, '.env.production'),
        value: '5175',
      },
    });

    expect(warning).toContain(join(dir, '.env.development'));
    expect(warning).toContain('FRONT_PORT=5174');
    expect(warning).toContain('FRONT_PORT=5175');
    expect(warning).toContain(`Edit ${join(dir, '.env.production')}`);
    expect(warning).toContain(`delete ${join(dir, '.env.development')}`);
  });
});

describe('the env files that do not decide the port', () => {
  it('does not decide the port when the generic file is the only file that declares it', () => {
    const dir = fixture({ files: { '.env': 'FRONT_PORT=5175\n' } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    expect(described.port).toBe(8100);
    expect(described.origin.source).toBe('default');
  });

  it('does not decide the port when a local variant is the only file that declares it', () => {
    const dir = fixture({ files: { '.env.local': 'FRONT_PORT=5175\n' } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    expect(described.port).toBe(8100);
    expect(described.origin.source).toBe('default');
  });

  it('does not decide the port when the local variant of the mode is the only file that declares it', () => {
    const dir = fixture({ files: { '.env.development.local': 'FRONT_PORT=5175\n' } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    expect(described.port).toBe(8100);
    expect(described.origin.source).toBe('default');
  });

  it('are reported when they declare the port', () => {
    const dir = fixture({ files: {
      '.env': 'FRONT_PORT=5175\n',
      '.env.local': 'FRONT_PORT=5176\n',
      '.env.development.local': 'FRONT_PORT=5177\n',
      '.env.development': 'FRONT_PORT=5174\n',
    } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    expect(described.port).toBe(5174);
    expect(described.ignored).toHaveLength(3);
    expect(described.ignored.map((entry) => entry.file)).toEqual([
      join(dir, '.env'),
      join(dir, '.env.local'),
      join(dir, '.env.development.local'),
    ]);
  });

  it('says which file the value belongs in', () => {
    const dir = fixture({ files: {
      '.env': 'FRONT_PORT=5175\n',
      '.env.development': 'FRONT_PORT=5174\n',
    } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    const warning = formatIgnoredWarning({
      ignored: described.ignored[0],
      origin: described.origin,
      mode: 'development',
      modeFile: join(dir, '.env.development'),
    });

    expect(warning).toContain(join(dir, '.env'));
    expect(warning).toContain('FRONT_PORT=5175');
    expect(warning).toContain(`Move FRONT_PORT to ${join(dir, '.env.development')}`);
    expect(warning).toContain(`delete ${join(dir, '.env')}`);
  });

  it('names the file of the mode when the shell carries the port', () => {
    const dir = fixture({ files: { '.env': 'FRONT_PORT=5175\n' } });

    const described = describeIonicPort({
      shell: { FRONT_PORT: '5301' },
      dir,
      mode: 'development',
    });

    const warning = formatIgnoredWarning({
      ignored: described.ignored[0],
      origin: described.origin,
      mode: 'development',
      modeFile: join(dir, '.env.development'),
    });

    expect(warning).toContain('the shell overrides it with FRONT_PORT=5301');
    expect(warning).toContain(`Write FRONT_PORT=5301 in ${join(dir, '.env.development')}`);
  });

  it('names the file of the mode when a local variant declares the port', () => {
    const dir = fixture({ files: {
      '.env.local': 'FRONT_PORT=5175\n',
      '.env.development': 'FRONT_PORT=5174\n',
    } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    const warning = formatIgnoredWarning({
      ignored: described.ignored[0],
      origin: described.origin,
      mode: 'development',
      modeFile: join(dir, '.env.development'),
    });

    expect(warning).toContain(join(dir, '.env.local'));
    expect(warning).toContain(`Move FRONT_PORT to ${join(dir, '.env.development')}`);
  });

  it('is not reported when it does not declare the port', () => {
    const dir = fixture({ files: { '.env.development': 'FRONT_PORT=5174\n' } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    expect(described.ignored).toHaveLength(0);
  });

  it('is not reported when it declares the port in use', () => {
    const dir = fixture({ files: {
      '.env': 'FRONT_PORT=5174\n',
      '.env.development': 'FRONT_PORT=5174\n',
    } });

    const described = describeIonicPort({ shell: {}, dir, mode: 'development' });

    expect(described.port).toBe(5174);
    expect(described.ignored).toHaveLength(0);
  });
});
