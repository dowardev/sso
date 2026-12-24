<?php

/*
| The mode of the backend and the env file that decides.
|
| The model: one file per mode decides. The file of the mode
| (`back/.env.development`, `back/.env.production`, `back/.env.testing`) is the
| only file whose declarations are applied. The generic file (`back/.env`) and
| the local variants (`back/.env.local`, `back/.env.<mode>.local`) are read
| only to REPORT the declarations they hold: those are ignored, and the report
| names the file of the mode where each one belongs.
|
| The one exception is a missing file of the mode: when it does not exist and
| the generic file does, the generic file decides, so a server that still
| carries it keeps serving. The report names the fallback.
|
| The mode is named by the command line (`--env=<mode>`), by the process
| environment (`APP_ENV`) or by the channel of the mode (`SSO_ENV_MODE`). An
| `APP_ENV` written inside a file never selects the mode: this file runs
| before Laravel loads any env file.
|
| The mode travels to the processes that this process starts through
| `SSO_ENV_MODE`, and not through `APP_ENV`: `APP_ENV` is the value that the
| file of the mode declares (the development file declares `local`, and the
| limiters of the development server read it), and publishing the mode there
| would overwrite it.
|
| This file runs in the bootstrap of the application, before Laravel loads any
| env file, exactly like `env-port.php` does for the port.
*/

if (! function_exists('sso_env_strip_comment')) {
    /**
     * The value of a declaration, the way dotenv reads it.
     *
     * An unquoted value ends at the first `#` and the spaces around it are
     * trimmed, so `SERVER_PORT=4000 # the port` declares 4000 and
     * `APP_NAME=two words` declares "two words". A quoted value keeps
     * everything inside its quotes.
     */
    function sso_env_strip_comment(string $value): string
    {
        $value = trim($value);

        if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
            $quote = $value[0];
            $end = strpos($value, $quote, 1);

            return $end === false ? $value : substr($value, 1, $end - 1);
        }

        $cut = strpos($value, '#');

        return rtrim($cut === false ? $value : substr($value, 0, $cut));
    }
}

if (! function_exists('sso_env_mode_option')) {
    /**
     * The mode named by the command line: `--env=<mode>` or `--env <mode>`.
     *
     * A name that is not a plain name is ignored: the process environment
     * decides then, and the mode of the package decides when that is silent.
     *
     * @param  array<int, string>  $argv
     */
    function sso_env_mode_option(array $argv): ?string
    {
        foreach (array_values($argv) as $index => $argument) {
            if (! is_string($argument)) {
                continue;
            }

            if (str_starts_with($argument, '--env=')) {
                $value = substr($argument, 6);
            } elseif ($argument === '--env' && isset($argv[$index + 1]) && is_string($argv[$index + 1])) {
                $value = $argv[$index + 1];
            } else {
                continue;
            }

            return sso_env_mode_name($value);
        }

        return null;
    }
}

if (! function_exists('sso_env_mode_name')) {
    /**
     * A mode name, when it is one.
     *
     * `local` is not a mode: the local variants are never sources, so a
     * request for that mode names no file that decides.
     */
    function sso_env_mode_name(?string $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || strtolower($value) === 'local') {
            return null;
        }

        if (preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return null;
        }

        return $value;
    }
}

if (! function_exists('sso_env_mode_process_app_env')) {
    /**
     * The mode named by the process environment.
     *
     * Only the process environment selects the mode. An `APP_ENV` declared
     * inside an env file never does: this file runs before Laravel loads any
     * env file, so a declaration inside a file is not visible here.
     */
    function sso_env_mode_process_app_env(): ?string
    {
        $value = getenv('APP_ENV');

        if (! is_string($value)) {
            return null;
        }

        return sso_env_mode_name($value);
    }
}

if (! function_exists('sso_env_mode_channel')) {
    /**
     * The variable that carries the mode to the processes that this process
     * starts.
     *
     * The channel is a variable of the project: `APP_ENV` belongs to the file
     * of the mode (the app reads it through `config('app.env')`, and the
     * development file declares `local` to relax the limits of the
     * development server), so the mode travels somewhere else.
     */
    function sso_env_mode_channel(): string
    {
        return 'SSO_ENV_MODE';
    }
}

if (! function_exists('sso_env_mode_process_channel')) {
    /**
     * The mode named by the channel of the process.
     *
     * The channel is published by the process that resolved the mode, so the
     * processes it starts read the same file of the mode.
     */
    function sso_env_mode_process_channel(): ?string
    {
        $value = getenv(sso_env_mode_channel());

        if (! is_string($value)) {
            return null;
        }

        return sso_env_mode_name($value);
    }
}

if (! function_exists('sso_env_mode')) {
    /**
     * The mode of the backend: the name of the env file that decides.
     *
     * The command line wins over the process environment, the process
     * environment wins over the channel of the mode, and the channel wins over
     * the default. The default is `development` in the console and
     * `production` in a web request: a server that names no mode reads the
     * file of the production, and a command that names no mode reads the file
     * of the development. The built-in server of PHP (`cli-server`) is a
     * console: the server of `php artisan serve` reads the file of the
     * development.
     *
     * @param  array<string, mixed>  $options
     */
    function sso_env_mode(array $options = []): string
    {
        $argv = $options['argv'] ?? ($_SERVER['argv'] ?? []);
        $option = sso_env_mode_option(is_array($argv) ? $argv : []);

        if ($option !== null) {
            return $option;
        }

        $appEnv = array_key_exists('appEnv', $options)
            ? $options['appEnv']
            : sso_env_mode_process_app_env();

        $appEnv = sso_env_mode_name(is_string($appEnv) ? $appEnv : null);

        if ($appEnv !== null) {
            return $appEnv;
        }

        $channel = array_key_exists('channel', $options)
            ? $options['channel']
            : sso_env_mode_process_channel();

        $channel = sso_env_mode_name(is_string($channel) ? $channel : null);

        if ($channel !== null) {
            return $channel;
        }

        if (array_key_exists('default', $options)) {
            return $options['default'];
        }

        $sapi = $options['sapi'] ?? PHP_SAPI;

        return in_array($sapi, ['cli', 'phpdbg', 'cli-server'], true) ? 'development' : 'production';
    }
}

if (! function_exists('sso_env_files')) {
    /**
     * The env files of the backend.
     *
     * `mode` is the only file that decides. `generic` and the entries of
     * `local` are read only to report what they hold.
     *
     * @param  array<string, mixed>  $options
     * @return array{mode: string, generic: string, local: array<int, string>}
     */
    function sso_env_files(string $mode, array $options = []): array
    {
        $dir = $options['dir'] ?? dirname(__DIR__);
        $name = '.'.'env'.'.'.$mode;

        $files = [
            'mode' => $dir.'/'.$name,
            'generic' => $dir.'/.'.'env',
            'local' => [
                $dir.'/.'.'env'.'.local',
                $dir.'/'.$name.'.local',
            ],
        ];

        $overrides = $options['files'] ?? [];

        if (isset($overrides['mode']) && is_string($overrides['mode'])) {
            $files['mode'] = $overrides['mode'];
        }

        if (isset($overrides['generic']) && is_string($overrides['generic'])) {
            $files['generic'] = $overrides['generic'];
        }

        if (isset($overrides['local']) && is_array($overrides['local'])) {
            $files['local'] = array_values(array_filter($overrides['local'], 'is_string'));
        }

        return $files;
    }
}

if (! function_exists('sso_env_declarations')) {
    /**
     * The declarations of an env file, the way dotenv reads them.
     *
     * An optional `export ` prefix is accepted, a quoted value keeps
     * everything inside its quotes, an unquoted value ends at the first space
     * or `#`, and the comments and the blank lines are ignored. The LAST
     * declaration of a name wins, like dotenv does.
     *
     * @return array<string, string>
     */
    function sso_env_declarations(string $file): array
    {
        if (! is_file($file) || ! is_readable($file)) {
            return [];
        }

        $declarations = [];

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            $position = strpos($line, '=');

            if ($position === false) {
                continue;
            }

            $name = trim(substr($line, 0, $position));

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                continue;
            }

            $declarations[$name] = sso_env_strip_comment(trim(substr($line, $position + 1)));
        }

        return $declarations;
    }
}

if (! function_exists('sso_env_effective_declarations')) {
    /**
     * The declarations that decide: the ones of the file of the mode.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, string>
     */
    function sso_env_effective_declarations(string $mode, array $options = []): array
    {
        $files = sso_env_files($mode, $options);

        return sso_env_declarations($files['mode']);
    }
}

if (! function_exists('sso_env_ignored_declarations')) {
    /**
     * The declarations that the generic file and the local variants hold and
     * the file of the mode does not: they are ignored, and each one is
     * reported with the file of the mode where it belongs.
     *
     * @param  array<string, mixed>  $options
     * @return array<int, array{name: string, declared_in: string, belongs_in: string}>
     */
    function sso_env_ignored_declarations(string $mode, array $options = []): array
    {
        $files = sso_env_files($mode, $options);
        $effectiveFile = $options['effective'] ?? $files['mode'];
        $effective = array_keys(sso_env_declarations($effectiveFile));

        $sources = [['label' => 'the generic file', 'file' => $files['generic']]];

        foreach ($files['local'] as $file) {
            $sources[] = ['label' => 'the local variant', 'file' => $file];
        }

        $ignored = [];

        foreach ($sources as $source) {
            foreach (array_keys(sso_env_declarations($source['file'])) as $name) {
                if (in_array($name, $effective, true)) {
                    continue;
                }

                $ignored[] = [
                    'name' => $name,
                    'declared_in' => $source['label'],
                    'belongs_in' => $files['mode'],
                ];
            }
        }

        return $ignored;
    }
}

if (! function_exists('sso_env_ignored_report')) {
    /**
     * The lines of the report of the ignored declarations.
     *
     * The report names every declaration that does not apply and the file of
     * the mode where each one belongs.
     *
     * @param  array<int, array{name: string, declared_in: string, belongs_in: string}>  $ignored
     * @param  array<string, mixed>  $options
     * @return array<int, string>
     */
    function sso_env_ignored_report(array $ignored, array $options = []): array
    {
        if ($ignored === []) {
            return [];
        }

        $mode = $options['mode'] ?? 'the mode';
        $belongs = $ignored[0]['belongs_in'];

        $lines = [
            sprintf(
                'backend-env: %d declaration(s) of the ignored files do not apply in the mode %s.',
                count($ignored),
                $mode
            ),
            sprintf('backend-env: the mode reads only %s. The declarations belong there:', $belongs),
        ];

        foreach ($ignored as $entry) {
            $lines[] = sprintf('backend-env:   %s (%s)', $entry['name'], $entry['declared_in']);
        }

        return $lines;
    }
}

if (! function_exists('sso_apply_env_mode')) {
    /**
     * The mode of the backend and the file that decides.
     *
     * The mode is published in the channel of the mode (`SSO_ENV_MODE`) so the
     * process and every process it starts (the server of `php artisan serve`,
     * a worker, a command that spawns another one) read the same file of the
     * mode. The file of the mode is the file Laravel loads, and it decides
     * every variable.
     *
     * `APP_ENV` is not published: it is the value that the file of the mode
     * declares, and the app reads it through `config('app.env')`. Publishing
     * the mode there would overwrite the value of the file and would change
     * the behavior of the code that reads the environment of the app (the
     * limiters of the development server read `local`).
     *
     * The publication is unconditional on purpose: the mode travels to the
     * children of the process, and a child that resolves the mode on its own
     * could resolve a different one (the built-in server of PHP is not a
     * console command). The suite declares its own mode with `force="true"`
     * in `back/phpunit.xml`, so a published mode never decides the mode of
     * the tests.
     *
     * @param  array<string, mixed>  $options
     * @return array{mode: string, file: string, mode_file: string, fallback: bool, ignored: array<int, array{name: string, declared_in: string, belongs_in: string}>}
     */
    function sso_apply_env_mode(array $options = []): array
    {
        $mode = sso_env_mode($options);
        $files = sso_env_files($mode, $options);
        $modeFile = $files['mode'];
        $file = $modeFile;
        $fallback = false;

        if (! is_file($modeFile) && is_file($files['generic'])) {
            // The file of the mode is missing and the generic file exists: the
            // generic file decides so a server that still carries it keeps
            // serving. The report names the fallback.
            $file = $files['generic'];
            $fallback = true;
        }

        if ($options['publish'] ?? true) {
            $channel = sso_env_mode_channel();

            putenv($channel.'='.$mode);
            $_ENV[$channel] = $mode;
            $_SERVER[$channel] = $mode;
        }

        return [
            'mode' => $mode,
            'file' => $file,
            'mode_file' => $modeFile,
            'fallback' => $fallback,
            'ignored' => sso_env_ignored_declarations($mode, array_merge($options, ['effective' => $file])),
        ];
    }
}
