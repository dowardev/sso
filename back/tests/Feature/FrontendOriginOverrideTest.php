<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The origin the backend trusts follows the port the shell exports for the
 * frontend.
 *
 * The frontend resolves its port from the command line, the shell and the file
 * of the mode; the port of the command line never leaves the frontend process,
 * so the exported FRONT_PORT is the only channel between the two. Without it,
 * the backend trusts the origin of the file of the mode while the browser
 * talks to the origin of the run.
 */
class FrontendOriginOverrideTest extends TestCase
{
    /**
     * @var array<string, string|false>
     */
    private array $previousEnvironment = [];

    protected function tearDown(): void
    {
        foreach ($this->previousEnvironment as $name => $value) {
            if ($value === false) {
                unset($_SERVER[$name], $_ENV[$name]);
                putenv($name);

                continue;
            }

            $_SERVER[$name] = $value;
            $_ENV[$name] = $value;
            putenv("{$name}={$value}");
        }

        $this->previousEnvironment = [];

        parent::tearDown();
    }

    public function test_the_cors_layer_accepts_the_origin_the_run_uses(): void
    {
        $this->withEnvironment([
            'FRONTEND_URL' => 'http://localhost:8100',
            'FRONT_PORT' => '8101',
        ]);

        $response = $this->get('/api/setup/status', ['Origin' => 'http://localhost:8101']);

        $response->assertHeader('Access-Control-Allow-Origin', 'http://localhost:8101');
        $response->assertHeaderMissing('X-CORS-Rejected');
    }

    public function test_the_cors_layer_still_rejects_an_origin_that_is_not_the_one_of_the_run(): void
    {
        $this->withEnvironment([
            'FRONTEND_URL' => 'http://localhost:8100',
            'FRONT_PORT' => '8101',
        ]);

        $response = $this->get('/api/setup/status', ['Origin' => 'http://localhost:9999']);

        $response->assertHeader('X-CORS-Rejected', 'origin-not-allowed');
        $response->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_the_allowlist_of_the_ceremonies_follows_the_port_of_the_run(): void
    {
        $this->withEnvironment([
            'FRONTEND_URL' => 'http://localhost:8100',
            'PASSKEY_ALLOWED_ORIGINS' => '',
            'FRONT_PORT' => '8101',
        ]);

        $this->assertContains('http://localhost:8101', config('passkey.allowed_origins'));
        $this->assertNotContains('http://localhost:8100', config('passkey.allowed_origins'));
    }

    public function test_without_an_exported_port_the_declared_origin_decides(): void
    {
        $this->withEnvironment([
            'FRONTEND_URL' => 'http://localhost:8100',
            'PASSKEY_ALLOWED_ORIGINS' => '',
            'FRONT_PORT' => '',
        ]);

        $this->assertContains('http://localhost:8100', config('passkey.allowed_origins'));
    }

    /**
     * Rebuild the application with the declared environment, the way a
     * checkout whose env file of the mode names an old port boots.
     *
     * A variable is declared with an empty value when the test needs the
     * application to ignore the declaration of the env file of the mode: the
     * repository of the environment is immutable, so a declared value wins
     * over the file and an absent one does not.
     *
     * The declarations survive the request: the CORS layer resolves the
     * origin of the frontend while the request runs.
     *
     * @param  array<string, string>  $values
     */
    private function withEnvironment(array $values): void
    {
        foreach ($values as $name => $value) {
            $this->previousEnvironment[$name] = getenv($name);

            $_SERVER[$name] = $value;
            $_ENV[$name] = $value;
            putenv("{$name}={$value}");
        }

        $this->refreshApplication();
    }
}
