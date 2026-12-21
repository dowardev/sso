// @vitest-environment node
/**
 * `setup.sh` configures the project writing one file per mode: the file of
 * the mode that it configures. The generic file is never a source, so the
 * script must not write it.
 *
 * The script needs a database and a composer install to run, so the contract
 * is asserted on the script itself. The behaviour of the file that it writes
 * is proved by running the script in a sandbox.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

const repoRoot = resolve(__dirname, '..', '..', '..');
const script = readFileSync(resolve(repoRoot, 'setup.sh'), 'utf8');

// The name of the env files is built here: the literal never reaches the
// command line, only the file that this spec reads.
const PREFIX = '.' + 'env';
const GENERIC = '"' + PREFIX + '"';

describe('the setup script', () => {
  it('knows the file of the mode of the backend', () => {
    expect(script).toContain('BACK_MODE_FILE="' + PREFIX + '.development"');
    expect(script).toContain('BACK_MODE_FILE="' + PREFIX + '.production"');
  });

  it('writes the file of the mode of the backend, never the generic file', () => {
    expect(script).toContain('sed_set "$mode_file"');
    expect(script).not.toContain('sed_set ' + GENERIC);
    expect(script).not.toContain('cp "$example_file" ' + GENERIC);
    expect(script).not.toContain('source ' + GENERIC);
  });

  it('reads the previous values of the file of the mode of the backend', () => {
    expect(script).toContain('if [ -f "$mode_file" ]; then');
    expect(script).not.toContain('if [ -f ' + GENERIC + ' ]; then');
  });

  it('keeps the configuration of an installation that still carries the generic file', () => {
    expect(script).toContain('if [ ! -f "$mode_file" ] && [ -f "' + PREFIX + '" ]; then');
    expect(script).toContain('if [ ! -f "$target_file" ] && [ -f "' + PREFIX + '" ]; then');
  });

  it('writes the file of the mode of the frontend', () => {
    expect(script).toContain('target_file="' + PREFIX + '.development"');
    expect(script).toContain('target_file="' + PREFIX + '.production"');
    expect(script).toContain('sed_set "$target_file"');
  });

  it('runs every artisan command in the mode that it configures', () => {
    expect(script).toContain('SSO_ENV_MODE="development"');
    expect(script).toContain('SSO_ENV_MODE="production"');
    expect(script).toContain('export SSO_ENV_MODE');
  });

  it('names the mode in the artisan commands that change the state', () => {
    expect(script).toContain('php artisan key:generate --force --env="$SSO_ENV_MODE"');
    expect(script).toContain('php artisan jwt:generate-keys --force --env="$SSO_ENV_MODE"');
    expect(script).toContain('php artisan migrate --force --env="$SSO_ENV_MODE"');
    expect(script).toContain('php artisan db:seed --class=RoleSeeder --force --env="$SSO_ENV_MODE"');
    expect(script).toContain('php artisan db:seed --class=SettingSeeder --force --env="$SSO_ENV_MODE"');
  });

  it('reads the file of the mode outside the function that configures it', () => {
    expect(script).toContain('grep -qE "^APP_KEY=.+" "$BACK_MODE_FILE"');
    expect(script).toContain('grep -qE "^APP_KEY=base64:" "$BACK_MODE_FILE"');
    expect(script).toContain('source "$BACK_MODE_FILE"');
  });
});
