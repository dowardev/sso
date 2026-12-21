<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../bootstrap/env-port.php';

class ServerPortResolverTest extends TestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = sys_get_temp_dir().'/sso-port-'.bin2hex(random_bytes(6));
        mkdir($this->workspace, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->workspace.'/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->workspace)) {
            rmdir($this->workspace);
        }

        parent::tearDown();
    }

    private function writeEnvFile(string $name, string $contents): string
    {
        $file = $this->workspace.'/'.$name;
        file_put_contents($file, $contents);

        return $file;
    }

    public function test_the_exported_port_wins_over_the_file_of_the_mode(): void
    {
        $file = $this->writeEnvFile('mode', "SERVER_PORT=4000\n");

        $resolved = sso_resolve_env_port(['exported' => '4500', 'file' => $file]);

        $this->assertSame('4500', $resolved['port']);
        $this->assertSame('the environment', $resolved['origin']);
    }

    public function test_the_file_of_the_mode_decides_when_the_environment_is_silent(): void
    {
        $file = $this->writeEnvFile('mode', "APP_ENV=local\nSERVER_PORT=4000\n");

        $resolved = sso_resolve_env_port(['exported' => null, 'file' => $file]);

        $this->assertSame('4000', $resolved['port']);
        $this->assertSame($file, $resolved['origin']);
    }

    public function test_an_empty_exported_value_counts_as_absent(): void
    {
        $file = $this->writeEnvFile('mode', "SERVER_PORT=4000\n");

        $resolved = sso_resolve_env_port(['exported' => '   ', 'file' => $file]);

        $this->assertSame('4000', $resolved['port']);
        $this->assertSame($file, $resolved['origin']);
    }

    public function test_a_missing_file_leaves_the_decision_to_laravel(): void
    {
        $resolved = sso_resolve_env_port([
            'exported' => null,
            'file' => $this->workspace.'/absent',
        ]);

        $this->assertNull($resolved['port']);
        $this->assertSame('the default of Laravel', $resolved['origin']);
    }

    /**
     * The generic file is not a source: it is read only to report the
     * declarations that do not apply. So it never decides the port.
     */
    public function test_the_generic_file_never_decides_the_port(): void
    {
        $mode = $this->writeEnvFile('mode', "APP_ENV=local\n");
        $generic = $this->writeEnvFile('generic', "SERVER_PORT=8000\n");

        $resolved = sso_resolve_env_port([
            'exported' => null,
            'file' => $mode,
        ]);

        $this->assertNull($resolved['port']);
        $this->assertSame('the default of Laravel', $resolved['origin']);
        $this->assertSame('8000', sso_env_port_from_file($generic));
    }

    /**
     * The exception of the configuration: when the file of the mode does not
     * exist and the generic file does, the generic file decides the port too,
     * so an installation that still carries it keeps the port it declares.
     */
    public function test_the_generic_file_decides_the_port_when_the_file_of_the_mode_is_missing(): void
    {
        $generic = $this->writeEnvFile('generic', "SERVER_PORT=4100\n");

        $resolved = sso_resolve_env_port([
            'exported' => null,
            'mode_file' => $this->workspace.'/.env.development',
            'generic_file' => $generic,
        ]);

        $this->assertSame('4100', $resolved['port']);
        $this->assertSame($generic, $resolved['origin']);
    }

    public function test_the_file_of_the_mode_wins_over_the_generic_file(): void
    {
        $generic = $this->writeEnvFile('generic', "SERVER_PORT=4100\n");
        $mode = $this->writeEnvFile('mode', "SERVER_PORT=4200\n");

        $resolved = sso_resolve_env_port([
            'exported' => null,
            'mode_file' => $mode,
            'generic_file' => $generic,
        ]);

        $this->assertSame('4200', $resolved['port']);
        $this->assertSame($mode, $resolved['origin']);
    }

    public function test_the_generic_file_does_not_decide_the_port_when_the_file_of_the_mode_exists(): void
    {
        $generic = $this->writeEnvFile('generic', "SERVER_PORT=4100\n");
        $mode = $this->writeEnvFile('mode', "APP_ENV=local\n");

        $resolved = sso_resolve_env_port([
            'exported' => null,
            'mode_file' => $mode,
            'generic_file' => $generic,
        ]);

        $this->assertNull($resolved['port']);
        $this->assertSame('the default of Laravel', $resolved['origin']);
    }

    public function test_an_inline_comment_does_not_hide_the_port(): void
    {
        $file = $this->writeEnvFile('mode', "SERVER_PORT=4000 # the port\n");

        $this->assertSame('4000', sso_env_port_from_file($file));
    }

    public function test_the_port_is_published_only_for_the_serve_command(): void
    {
        $this->assertTrue(sso_env_port_is_serve_command(['artisan', 'serve']));
        $this->assertTrue(sso_env_port_is_serve_command(['artisan', '--env=development', 'serve']));
        $this->assertFalse(sso_env_port_is_serve_command(['artisan', 'migrate']));
        $this->assertFalse(sso_env_port_is_serve_command(['artisan']));
    }

    /**
     * A port in the command line is the strongest source: the developer asked
     * for that port in that run. The env files of the backend only decide the
     * port when the command line does not name one.
     */
    public function test_the_files_of_the_backend_decide_nothing_when_the_command_line_names_the_port(): void
    {
        $file = $this->writeEnvFile('mode', "SERVER_PORT=4000\n");
        $before = getenv('SERVER_PORT');

        $resolved = sso_apply_env_port([
            'argv' => ['artisan', 'serve', '--port=5100'],
            'exported' => null,
            'file' => $file,
        ]);

        $this->assertNull($resolved);
        $this->assertSame($before, getenv('SERVER_PORT'));
    }

    public function test_the_port_of_the_file_is_published_when_the_command_line_names_none(): void
    {
        $file = $this->writeEnvFile('mode', "SERVER_PORT=4000\n");
        $previousPort = getenv('SERVER_PORT');
        $previousEnv = $_ENV['SERVER_PORT'] ?? null;
        $previousServer = $_SERVER['SERVER_PORT'] ?? null;

        try {
            $resolved = sso_apply_env_port([
                'argv' => ['artisan', 'serve'],
                'exported' => null,
                'file' => $file,
            ]);

            $this->assertSame('4000', $resolved['port']);
            $this->assertSame('4000', getenv('SERVER_PORT'));
        } finally {
            if (is_string($previousPort)) {
                putenv('SERVER_PORT='.$previousPort);
            } else {
                putenv('SERVER_PORT');
            }

            if ($previousEnv === null) {
                unset($_ENV['SERVER_PORT']);
            } else {
                $_ENV['SERVER_PORT'] = $previousEnv;
            }

            if ($previousServer === null) {
                unset($_SERVER['SERVER_PORT']);
            } else {
                $_SERVER['SERVER_PORT'] = $previousServer;
            }
        }
    }

    public function test_the_mode_is_the_one_that_the_resolver_of_the_mode_resolves(): void
    {
        $this->assertSame('production', sso_env_port_mode('production'));
        $this->assertSame('testing', sso_env_port_mode('testing'));

        $this->withProcessAppEnv(null, function (): void {
            // `local` is not the name of a mode: the default of the console decides.
            $this->assertSame('development', sso_env_port_mode('local'));
            $this->assertSame('development', sso_env_port_mode(null));
        });
    }

    public function test_the_env_option_of_artisan_selects_the_mode_and_its_file(): void
    {
        $this->assertSame('production', sso_env_port_mode(null, ['artisan', 'serve', '--env=production']));
        $this->assertSame('production', sso_env_port_mode(null, ['artisan', 'serve', '--env', 'production']));
        $this->assertSame('staging', sso_env_port_mode(null, ['artisan', 'serve', '--env=staging']));
        $this->assertSame(sso_env_port_file('production'), sso_env_port_mode_file(['artisan', 'serve', '--env=production']));

        $this->withProcessAppEnv(null, function (): void {
            $this->assertSame(sso_env_port_file('development'), sso_env_port_mode_file(['artisan', 'serve']));
        });
    }

    public function test_the_profile_comes_from_the_process_environment_and_never_from_a_file(): void
    {
        $file = $this->writeEnvFile('generic', "APP_ENV=production\nSERVER_PORT=4000\n");

        $this->withProcessAppEnv(null, function () use ($file): void {
            $this->assertNull(sso_env_port_process_app_env());
            $this->assertSame('development', sso_env_port_mode());
            $this->assertSame('4000', sso_resolve_env_port(['file' => $file])['port']);
        });

        $this->withProcessAppEnv('production', function (): void {
            $this->assertSame('production', sso_env_port_process_app_env());
            $this->assertSame('production', sso_env_port_mode());
        });
    }

    /** Runs the callback with the given APP_ENV of the process environment. */
    private function withProcessAppEnv(?string $value, callable $callback): void
    {
        $previous = getenv('APP_ENV');
        $previousChannel = getenv('SSO_ENV_MODE');

        putenv($value === null ? 'APP_ENV' : 'APP_ENV='.$value);
        putenv('SSO_ENV_MODE');

        try {
            $callback();
        } finally {
            putenv(is_string($previous) ? 'APP_ENV='.$previous : 'APP_ENV');
            putenv(is_string($previousChannel) ? 'SSO_ENV_MODE='.$previousChannel : 'SSO_ENV_MODE');
        }
    }

    public function test_the_file_of_the_mode_is_the_file_of_that_mode(): void
    {
        $this->assertStringEndsWith('/.env.development', sso_env_port_file('development'));
        $this->assertStringEndsWith('/.env.production', sso_env_port_file('production'));
    }

    public function test_a_declaration_with_the_export_prefix_is_accepted(): void
    {
        $file = $this->writeEnvFile('mode', "export SERVER_PORT=4000\n");

        $this->assertSame('4000', sso_env_port_from_file($file));
    }

    public function test_a_quoted_value_is_accepted(): void
    {
        $file = $this->writeEnvFile('mode', "SERVER_PORT=\"4000\"\n");

        $this->assertSame('4000', sso_env_port_from_file($file));
    }

    public function test_the_last_valid_declaration_wins_the_way_dotenv_reads_a_file(): void
    {
        $file = $this->writeEnvFile('mode', "SERVER_PORT=4000\nSERVER_PORT=4100\n");

        $this->assertSame('4100', sso_env_port_from_file($file));
    }

    public function test_a_declaration_that_is_not_a_port_never_decides(): void
    {
        $file = $this->writeEnvFile('mode', "SERVER_PORT=4000\nSERVER_PORT=abc\n");

        $this->assertSame('4000', sso_env_port_from_file($file));
    }

    public function test_a_port_out_of_range_is_ignored(): void
    {
        $this->assertNull(sso_env_port_from_file($this->writeEnvFile('low', "SERVER_PORT=0\n")));
        $this->assertNull(sso_env_port_from_file($this->writeEnvFile('high', "SERVER_PORT=70000\n")));
    }

    public function test_an_empty_declaration_is_ignored(): void
    {
        $file = $this->writeEnvFile('mode', "SERVER_PORT=\nOTHER=1\n");

        $this->assertNull(sso_env_port_from_file($file));
    }

    public function test_a_non_numeric_declaration_is_ignored(): void
    {
        $file = $this->writeEnvFile('mode', "SERVER_PORT=abc\n");

        $this->assertNull(sso_env_port_from_file($file));
    }

    public function test_a_commented_declaration_is_ignored(): void
    {
        $file = $this->writeEnvFile('mode', "# SERVER_PORT=4000\n");

        $this->assertNull(sso_env_port_from_file($file));
    }

    public function test_another_variable_does_not_decide_the_port(): void
    {
        $file = $this->writeEnvFile('mode', "SERVER_PORT_OTHER=4000\nAPP_PORT=4000\n");

        $this->assertNull(sso_env_port_from_file($file));
    }

    public function test_the_port_of_the_mode_file_is_the_only_deciding_file(): void
    {
        $file = $this->writeEnvFile('mode', "SERVER_PORT=4000\n");

        $this->assertSame('4000', sso_env_port_from_file($file));
        $this->assertNull(sso_env_port_from_file($this->workspace.'/absent'));
    }
}
