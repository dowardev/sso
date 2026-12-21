<?php

namespace Tests\Unit;

use App\Bootstrap\LoadModeEnvironmentFile;
use Illuminate\Foundation\Application;
use Illuminate\Support\Env;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../bootstrap/env-mode.php';

class EnvModeResolverTest extends TestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = sys_get_temp_dir().'/sso-env-mode-'.bin2hex(random_bytes(6));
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

    public function test_the_env_option_of_the_command_line_selects_the_mode(): void
    {
        $mode = sso_env_mode(['argv' => ['artisan', 'serve', '--env=production']]);

        $this->assertSame('production', $mode);
    }

    public function test_the_process_environment_selects_the_mode(): void
    {
        $mode = sso_env_mode(['argv' => ['artisan'], 'appEnv' => 'testing']);

        $this->assertSame('testing', $mode);
    }

    public function test_the_mode_is_development_when_nothing_names_one(): void
    {
        $mode = sso_env_mode(['argv' => ['artisan'], 'appEnv' => null, 'channel' => null]);

        $this->assertSame('development', $mode);
    }

    public function test_the_option_of_the_command_line_wins_over_the_process_environment(): void
    {
        $mode = sso_env_mode(['argv' => ['artisan', '--env=production'], 'appEnv' => 'testing']);

        $this->assertSame('production', $mode);
    }

    public function test_an_app_env_declared_inside_a_file_never_selects_the_mode(): void
    {
        $this->writeEnvFile('generic', "APP_ENV=production\n");

        $mode = sso_env_mode(['argv' => ['artisan'], 'appEnv' => null, 'channel' => null]);

        $this->assertSame('development', $mode);
    }

    public function test_the_local_name_is_not_a_mode(): void
    {
        $mode = sso_env_mode(['argv' => ['artisan'], 'appEnv' => 'local', 'channel' => null]);

        $this->assertSame('development', $mode);
    }

    public function test_the_console_default_is_development(): void
    {
        $mode = sso_env_mode(['argv' => ['artisan'], 'appEnv' => null, 'channel' => null, 'sapi' => 'cli']);

        $this->assertSame('development', $mode);
    }

    public function test_the_web_default_is_production(): void
    {
        $mode = sso_env_mode(['argv' => ['index.php'], 'appEnv' => null, 'channel' => null, 'sapi' => 'web']);

        $this->assertSame('production', $mode);
    }

    /**
     * @param  array<int, string>  $local
     * @return array<string, mixed>
     */
    private function files(array $local = []): array
    {
        return [
            'files' => [
                'mode' => $this->writeEnvFile('mode', $this->modeContents),
                'generic' => $this->writeEnvFile('generic', $this->genericContents),
                'local' => array_map(fn (string $contents): string => $this->writeEnvFile('local-'.bin2hex(random_bytes(3)), $contents), $local),
            ],
        ];
    }

    private string $modeContents = "APP_KEY=base64:mode\n";

    private string $genericContents = '';

    public function test_the_file_of_the_mode_is_the_only_file_that_decides(): void
    {
        $this->modeContents = "APP_KEY=base64:mode\n";
        $this->genericContents = "APP_KEY=base64:generic\nAPP_NAME=generic\n";

        $effective = sso_env_effective_declarations('development', $this->files());

        $this->assertSame(['APP_KEY' => 'base64:mode'], $effective);
    }

    public function test_a_declaration_of_the_generic_file_that_the_mode_file_does_not_have_is_reported(): void
    {
        $this->modeContents = "APP_KEY=base64:mode\n";
        $this->genericContents = "APP_KEY=base64:generic\nMAIL_HOST=smtp.example.com\n";

        $options = $this->files();
        $ignored = sso_env_ignored_declarations('development', $options);

        $this->assertCount(1, $ignored);
        $this->assertSame('MAIL_HOST', $ignored[0]['name']);
        $this->assertSame('the generic file', $ignored[0]['declared_in']);
        $this->assertSame($options['files']['mode'], $ignored[0]['belongs_in']);
    }

    public function test_a_declaration_that_the_mode_file_holds_is_not_reported(): void
    {
        $this->modeContents = "APP_KEY=base64:mode\n";
        $this->genericContents = "APP_KEY=base64:generic\n";

        $ignored = sso_env_ignored_declarations('development', $this->files());

        $this->assertSame([], $ignored);
    }

    public function test_the_file_of_the_mode_decides_when_it_exists(): void
    {
        $options = $this->files();

        $result = sso_apply_env_mode([
            'argv' => ['artisan'],
            'appEnv' => null,
            'channel' => null,
            'sapi' => 'cli',
            'publish' => false,
            'files' => $options['files'],
        ]);

        $this->assertFalse($result['fallback']);
        $this->assertSame($options['files']['mode'], $result['file']);
        $this->assertSame($options['files']['mode'], $result['mode_file']);
    }

    public function test_the_generic_file_decides_when_the_file_of_the_mode_is_missing(): void
    {
        $generic = $this->writeEnvFile('generic', "APP_KEY=base64:generic\n");
        $missing = $this->workspace.'/missing-mode-file';

        $result = sso_apply_env_mode([
            'argv' => ['artisan'],
            'appEnv' => null,
            'channel' => null,
            'sapi' => 'cli',
            'publish' => false,
            'files' => [
                'mode' => $missing,
                'generic' => $generic,
                'local' => [],
            ],
        ]);

        $this->assertTrue($result['fallback']);
        $this->assertSame($generic, $result['file']);
        $this->assertSame($missing, $result['mode_file']);
    }

    public function test_the_local_variants_are_reported_as_ignored(): void
    {
        $this->modeContents = "APP_KEY=base64:mode\n";
        $this->genericContents = '';

        $options = $this->files([
            "MAIL_HOST=smtp.example.com\n",
            "MAIL_PORT=1025\n",
        ]);

        $ignored = sso_env_ignored_declarations('development', $options);

        $names = array_column($ignored, 'name');
        $this->assertContains('MAIL_HOST', $names);
        $this->assertContains('MAIL_PORT', $names);
        $this->assertSame('the local variant', $ignored[0]['declared_in']);
        $this->assertSame($options['files']['mode'], $ignored[0]['belongs_in']);
    }

    public function test_the_report_names_every_ignored_declaration_and_the_file_of_the_mode(): void
    {
        $this->modeContents = "APP_KEY=base64:mode\n";
        $this->genericContents = "MAIL_HOST=smtp.example.com\n";

        $options = $this->files();
        $ignored = sso_env_ignored_declarations('development', $options);
        $report = implode("\n", sso_env_ignored_report($ignored));

        $this->assertStringContainsString('MAIL_HOST', $report);
        $this->assertStringContainsString('the generic file', $report);
        $this->assertStringContainsString($options['files']['mode'], $report);
    }

    public function test_the_channel_of_the_mode_selects_the_mode_when_the_process_environment_is_silent(): void
    {
        $mode = sso_env_mode([
            'argv' => ['artisan'],
            'appEnv' => null,
            'channel' => null,
            'channel' => 'production',
        ]);

        $this->assertSame('production', $mode);
    }

    public function test_the_process_environment_wins_over_the_channel_of_the_mode(): void
    {
        $mode = sso_env_mode([
            'argv' => ['artisan'],
            'appEnv' => 'testing',
            'channel' => null,
            'channel' => 'production',
        ]);

        $this->assertSame('testing', $mode);
    }

    public function test_the_default_of_the_console_is_published(): void
    {
        $previous = getenv('SSO_ENV_MODE');
        $previousAppEnv = getenv('APP_ENV');
        putenv('SSO_ENV_MODE');
        putenv('APP_ENV');

        try {
            $result = sso_apply_env_mode([
                'argv' => ['artisan'],
                'appEnv' => null,
                'channel' => null,
                'sapi' => 'cli',
                'files' => $this->files(),
            ]);

            $this->assertSame('development', $result['mode']);
            $this->assertSame('development', getenv('SSO_ENV_MODE'));
        } finally {
            if ($previous === false) {
                putenv('SSO_ENV_MODE');
            } else {
                putenv('SSO_ENV_MODE='.$previous);
            }

            if ($previousAppEnv === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV='.$previousAppEnv);
            }
        }
    }

    /**
     * The mode travels in its own channel: `APP_ENV` is the value that the
     * file of the mode declares, and the app reads it through
     * `config('app.env')`. Publishing the mode there would overwrite the value
     * of the file.
     */
    public function test_the_publication_never_changes_the_app_env_of_the_process(): void
    {
        $previous = getenv('SSO_ENV_MODE');
        $previousAppEnv = getenv('APP_ENV');
        putenv('SSO_ENV_MODE');
        putenv('APP_ENV=local');

        try {
            $result = sso_apply_env_mode([
                'argv' => ['artisan'],
                'appEnv' => null,
                'channel' => null,
                'sapi' => 'cli',
                'files' => $this->files(),
            ]);

            $this->assertSame('development', $result['mode']);
            $this->assertSame('development', getenv('SSO_ENV_MODE'));
            $this->assertSame('local', getenv('APP_ENV'));
        } finally {
            if ($previous === false) {
                putenv('SSO_ENV_MODE');
            } else {
                putenv('SSO_ENV_MODE='.$previous);
            }

            if ($previousAppEnv === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV='.$previousAppEnv);
            }
        }
    }

    public function test_the_built_in_server_of_php_reads_the_file_of_the_development(): void
    {
        $mode = sso_env_mode(['argv' => ['index.php'], 'appEnv' => null, 'channel' => null, 'sapi' => 'cli-server']);

        $this->assertSame('development', $mode);
    }

    public function test_the_mode_named_by_the_command_line_is_published(): void
    {
        $previous = getenv('SSO_ENV_MODE');
        $previousAppEnv = getenv('APP_ENV');
        putenv('SSO_ENV_MODE');
        putenv('APP_ENV');

        try {
            $result = sso_apply_env_mode([
                'argv' => ['artisan', 'serve', '--env=production'],
                'appEnv' => null,
                'channel' => null,
                'sapi' => 'cli',
                'files' => $this->files(),
            ]);

            $this->assertSame('production', $result['mode']);
            $this->assertSame('production', getenv('SSO_ENV_MODE'));
        } finally {
            if ($previous === false) {
                putenv('SSO_ENV_MODE');
            } else {
                putenv('SSO_ENV_MODE='.$previous);
            }

            if ($previousAppEnv === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV='.$previousAppEnv);
            }
        }
    }

    public function test_the_default_of_the_web_is_published(): void
    {
        $previous = getenv('SSO_ENV_MODE');
        $previousAppEnv = getenv('APP_ENV');
        putenv('SSO_ENV_MODE');
        putenv('APP_ENV');

        try {
            $result = sso_apply_env_mode([
                'argv' => ['index.php'],
                'appEnv' => null,
                'channel' => null,
                'sapi' => 'web',
                'files' => $this->files(),
            ]);

            $this->assertSame('production', $result['mode']);
            $this->assertSame('production', getenv('SSO_ENV_MODE'));
        } finally {
            if ($previous === false) {
                putenv('SSO_ENV_MODE');
            } else {
                putenv('SSO_ENV_MODE='.$previous);
            }

            if ($previousAppEnv === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV='.$previousAppEnv);
            }
        }
    }

    /**
     * The framework switches the file of the environment on its own: it reads
     * `<file of the mode>.<APP_ENV of the process>` when that file exists. The
     * local variants are reported and never read, so the switch is disabled.
     */
    public function test_the_local_variant_is_never_the_file_that_laravel_loads(): void
    {
        $probe = 'SSO_MODE_PROBE_'.bin2hex(random_bytes(6));
        file_put_contents($this->workspace.'/mode-file', $probe.'=mode'."\n");
        file_put_contents($this->workspace.'/mode-file.local', $probe.'=local'."\n");

        $previousAppEnv = getenv('APP_ENV');
        putenv('APP_ENV=local');

        try {
            $app = new Application($this->workspace);
            $app->loadEnvironmentFrom('mode-file');

            (new LoadModeEnvironmentFile)->bootstrap($app);

            $this->assertSame('mode-file', $app->environmentFile());
            $this->assertSame('mode', Env::get($probe));
        } finally {
            if ($previousAppEnv === false) {
                putenv('APP_ENV');
            } else {
                putenv('APP_ENV='.$previousAppEnv);
            }
        }
    }
}
