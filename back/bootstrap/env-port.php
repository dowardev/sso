<?php

/**
 * Resolution of the port of the backend (SERVER_PORT).
 *
 * The backend has two profiles: development (`back/.env.development`) and
 * production (`back/.env.production`). The mode is `production` only when
 * `APP_ENV=production` is exported; in every other case it is `development`.
 *
 * The precedence, from the strongest to the weakest:
 *
 *   1. The `--port` option of `artisan serve`: an explicit request wins.
 *   2. `SERVER_PORT` in the environment of the process: the shell of the developer.
 *   3. `SERVER_PORT` in the env file of the mode: the file of the mode decides.
 *   4. `SERVER_PORT` in `back/.env`: the generic file, read by Laravel itself.
 *   5. 8000: the default of Laravel.
 *
 * This file runs BEFORE Laravel loads any env file (see bootstrap/app.php), so
 * the value it resolves is already in the environment when Laravel loads
 * `back/.env`. Laravel does not overwrite a variable that is already set, so
 * the port of the file of the mode survives the generic file.
 */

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

if (! function_exists('sso_env_port_mode')) {
    /**
     * The mode of the backend: `production` only when APP_ENV=production is exported.
     */
    function sso_env_port_mode(?string $appEnv = null): string
    {
        $appEnv ??= sso_env_port_value('APP_ENV');

        return $appEnv === 'production' ? 'production' : 'development';
    }
}

if (! function_exists('sso_env_port_file')) {
    /**
     * The env file of the mode: the only file that decides the port.
     */
    function sso_env_port_file(string $mode): string
    {
        return dirname(__DIR__).'/.env.'.$mode;
    }
}

if (! function_exists('sso_env_port_from_file')) {
    /**
     * Read SERVER_PORT from an env file.
     *
     * Accepts an optional `export ` prefix and quoted values, and ignores an
     * empty or non-numeric declaration. The LAST valid declaration wins, the
     * way dotenv reads a file.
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

            $value = trim(trim($value), "\"'");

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
     * @param  array{exported?: ?string, mode?: string, file?: string}  $options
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

        $mode = $options['mode'] ?? sso_env_port_mode();
        $file = $options['file'] ?? sso_env_port_file($mode);

        $fromFile = sso_env_port_from_file($file);

        if ($fromFile !== null) {
            return ['port' => $fromFile, 'origin' => $file];
        }

        return ['port' => null, 'origin' => 'the env file of Laravel'];
    }
}

if (! function_exists('sso_apply_env_port')) {
    /**
     * Publish the resolved port in the environment of the process.
     *
     * Only the console does it: in the web the port comes from the web server.
     *
     * @return array{port: ?string, origin: string}|null
     */
    function sso_apply_env_port(): ?array
    {
        if (PHP_SAPI !== 'cli') {
            return null;
        }

        $resolved = sso_resolve_env_port();

        if ($resolved['port'] === null) {
            return null;
        }

        putenv('SERVER_PORT='.$resolved['port']);
        $_ENV['SERVER_PORT'] = $resolved['port'];
        $_SERVER['SERVER_PORT'] = $resolved['port'];

        return $resolved;
    }
}
