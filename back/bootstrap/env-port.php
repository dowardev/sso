<?php

/**
 * Resolution of the port of the backend (SERVER_PORT).
 *
 * The port comes from the file of the mode: `back/.env.development`,
 * `back/.env.production`, `back/.env.testing`, whatever mode the process
 * resolved. The mode is resolved by `env-mode.php`, the single source of
 * truth: the command line names it (`--env=<mode>`), the process environment
 * exports it (`APP_ENV`) or the channel of the mode carries it
 * (`SSO_ENV_MODE`).
 *
 * The precedence, from the strongest to the weakest:
 *
 *   1. The `--port` option of `artisan serve`: an explicit request wins.
 *   2. `SERVER_PORT` in the environment of the process: the shell of the developer.
 *   3. `SERVER_PORT` in the env file of the mode: the file of the mode decides.
 *   4. 8000: the default of Laravel.
 *
 * The generic file (`back/.env`) is not in the chain: under this model it is
 * read only to report the declarations that do not apply. The one exception
 * is the exception of the configuration: when the file of the mode does not
 * exist and the generic file does, the generic file decides, so an
 * installation that still carries it keeps the port it declares.
 *
 * A value that is not a port is ignored: an invalid declaration never decides
 * anything, and the next source of the precedence is consulted. The origin of
 * the value is reported, so a port that was ignored is visible.
 *
 * This file runs BEFORE Laravel loads any env file (see bootstrap/app.php), so
 * the value it resolves is already in the environment when Laravel loads the
 * file of the mode. Laravel does not overwrite a variable that is already set,
 * so the port of the file of the mode survives.
 */

require_once __DIR__.'/env-mode.php';

if (! function_exists('sso_env_port_value')) {
    /**
     * Read a variable of the environment of the process.
     *
     * A variable that is not exported is invisible here: `set SERVER_PORT 4000`
     * in fish creates a shell-local variable that never reaches the child
     * process, and this function cannot see it.
     */
    function sso_env_port_value(string $name): ?string
    {
        $candidates = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];

        foreach ($candidates as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}

if (! function_exists('sso_env_port_env_option')) {
    /**
     * The `--env` option of artisan: the env file Laravel loads. Both forms
     * are read: `--env=production` and `--env production`.
     *
     * @param  array<int, string>  $argv
     */
    function sso_env_port_env_option(array $argv): ?string
    {
        foreach ($argv as $index => $argument) {
            if ($argument === '--env') {
                $value = $argv[$index + 1] ?? null;

                return is_string($value) && $value !== '' ? $value : null;
            }

            if (str_starts_with($argument, '--env=')) {
                $value = substr($argument, strlen('--env='));

                return $value !== '' ? $value : null;
            }
        }

        return null;
    }
}

if (! function_exists('sso_env_port_process_app_env')) {
    /**
     * The `APP_ENV` of the environment of the PROCESS.
     *
     * Only the process environment selects the profile. An `APP_ENV`
     * declared inside an env file never does: this file runs before Laravel
     * loads any env file. The frontend reads the profile with the same rule.
     */
    function sso_env_port_process_app_env(): ?string
    {
        $value = getenv('APP_ENV');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}

if (! function_exists('sso_env_port_mode')) {
    /**
     * The mode of the backend: the name of the env file that decides.
     *
     * The mode is resolved by the resolver of the mode, the single source of
     * truth: the command line wins over the process environment, and the
     * process environment wins over the channel of the mode.
     *
     * @param  array<int, string>  $argv
     */
    function sso_env_port_mode(?string $appEnv = null, array $argv = []): string
    {
        $options = ['argv' => $argv];

        if ($appEnv !== null) {
            $options['appEnv'] = $appEnv;
        }

        return sso_env_mode($options);
    }
}

if (! function_exists('sso_env_port_mode_file')) {
    /**
     * The env file of the mode: the file that decides the port. It is the
     * file that the resolver of the mode chose, so the port and the rest of
     * the configuration always come from the same file.
     *
     * @param  array<int, string>  $argv
     */
    function sso_env_port_mode_file(array $argv = []): string
    {
        return sso_env_port_file(sso_env_port_mode(null, $argv));
    }
}

if (! function_exists('sso_env_port_file')) {
    /**
     * The env file of the mode: the file that decides the port.
     */
    function sso_env_port_file(string $mode): string
    {
        return dirname(__DIR__).'/.env.'.$mode;
    }
}

if (! function_exists('sso_env_port_generic_file')) {
    /**
     * The generic env file of the backend: the file that is reported, never a
     * source of configuration.
     */
    function sso_env_port_generic_file(): string
    {
        return dirname(__DIR__).'/.env';
    }
}

if (! function_exists('sso_env_port_strip_comment')) {
    /**
     * The value of a declaration, the way dotenv reads it.
     *
     * An unquoted value ends at the first `#` and the spaces around it are
     * trimmed, so `SERVER_PORT=4000 # the port` declares 4000. A quoted value
     * keeps everything inside its quotes.
     */
    function sso_env_port_strip_comment(string $value): string
    {
        return sso_env_strip_comment($value);
    }
}

if (! function_exists('sso_env_port_from_file')) {
    /**
     * Read SERVER_PORT from an env file.
     *
     * Accepts an optional `export ` prefix and quoted values, and ignores an
     * empty or non-numeric declaration. The LAST valid declaration wins: a
     * declaration that is not a port never decides anything.
     */
    function sso_env_port_from_file(string $file): ?string
    {
        if (! is_file($file) || ! is_readable($file)) {
            return null;
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES);
        $port = null;

        foreach ($lines ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, strlen('export ')));
            }

            if (! str_contains($line, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $line, 2);

            if (trim($name) !== 'SERVER_PORT') {
                continue;
            }

            $value = sso_env_port_strip_comment($value);

            if (! sso_env_port_is_valid($value)) {
                continue;
            }

            $port = $value;
        }

        return $port;
    }
}

if (! function_exists('sso_env_port_is_valid')) {
    /**
     * Whether a value is a port: a number between 1 and 65535.
     */
    function sso_env_port_is_valid(?string $value): bool
    {
        if ($value === null || ! ctype_digit($value)) {
            return false;
        }

        $port = (int) $value;

        return $port >= 1 && $port <= 65535;
    }
}

if (! function_exists('sso_env_port_has_explicit_option')) {
    /**
     * Whether the command line carries an explicit `--port`.
     *
     * An explicit request is stronger than every file and every variable.
     */
    function sso_env_port_has_explicit_option(array $argv): bool
    {
        foreach ($argv as $argument) {
            if ($argument === '--port' || str_starts_with($argument, '--port=')) {
                return true;
            }
        }

        return false;
    }
}

if (! function_exists('sso_resolve_env_port')) {
    /**
     * Resolve the port of the backend and the origin of the value.
     *
     * @param  array{exported?: ?string, mode?: string, file?: string, argv?: array<int, string>}  $options
     * @return array{port: ?string, origin: string}
     */
    function sso_resolve_env_port(array $options = []): array
    {
        $exported = array_key_exists('exported', $options)
            ? $options['exported']
            : sso_env_port_value('SERVER_PORT');

        if (is_string($exported) && sso_env_port_is_valid(trim($exported))) {
            return ['port' => trim($exported), 'origin' => 'the environment'];
        }

        $explicit = array_key_exists('file', $options);

        if ($explicit) {
            $file = $options['file'];
        } elseif (array_key_exists('mode_file', $options)) {
            $file = $options['mode_file'];
        } elseif (array_key_exists('mode', $options)) {
            $file = sso_env_port_file($options['mode']);
        } else {
            $file = sso_env_port_mode_file($options['argv'] ?? []);
        }

        $fromFile = sso_env_port_from_file($file);

        if ($fromFile !== null) {
            return ['port' => $fromFile, 'origin' => $file];
        }

        // The file of the mode is the only file that decides the port. The one
        // exception is the exception of the configuration: when the file of
        // the mode does not exist and the generic file does, the generic file
        // decides, so an installation that still carries it keeps the port it
        // declares instead of falling back to the default.
        if (! $explicit && ! is_file($file)) {
            $generic = array_key_exists('generic_file', $options)
                ? $options['generic_file']
                : sso_env_port_generic_file();

            $fromGeneric = sso_env_port_from_file($generic);

            if ($fromGeneric !== null) {
                return ['port' => $fromGeneric, 'origin' => $generic];
            }
        }

        return ['port' => null, 'origin' => 'the default of Laravel'];
    }
}

if (! function_exists('sso_env_port_is_serve_command')) {
    /**
     * Whether the command is `serve`, the only command that reads SERVER_PORT.
     *
     * Every other command of artisan has no use for the port of the server, so
     * the value does not travel to them: a test run does not carry the port of
     * the development server.
     */
    function sso_env_port_is_serve_command(array $argv): bool
    {
        return in_array('serve', $argv, true);
    }
}

if (! function_exists('sso_apply_env_port')) {
    /**
     * Publish the resolved port in the environment of the process.
     *
     * Only the console does it, and only for `artisan serve`: in the web the
     * port comes from the web server, and no other command reads it.
     *
     * A port in the command line is the strongest source: the developer asked
     * for that port in that run, so the env files of the backend decide
     * nothing and nothing is published. The option of artisan carries the
     * value, and Laravel reads it before the environment.
     *
     * @param  array{exported?: ?string, mode?: string, file?: string, argv?: array<int, string>}  $options
     * @return array{port: ?string, origin: string}|null
     */
    function sso_apply_env_port(array $options = []): ?array
    {
        if (PHP_SAPI !== 'cli') {
            return null;
        }

        $argv = $options['argv'] ?? ($_SERVER['argv'] ?? []);

        if (! sso_env_port_is_serve_command($argv)) {
            return null;
        }

        if (sso_env_port_has_explicit_option($argv)) {
            return null;
        }

        $resolved = sso_resolve_env_port(array_merge(['argv' => $argv], $options));

        if ($resolved['port'] === null) {
            return null;
        }

        putenv('SERVER_PORT='.$resolved['port']);
        $_ENV['SERVER_PORT'] = $resolved['port'];
        $_SERVER['SERVER_PORT'] = $resolved['port'];

        return $resolved;
    }
}
