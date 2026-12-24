<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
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
    use RefreshDatabase;

    protected function tearDown(): void
    {
        unset($_SERVER['FRONT_PORT'], $_ENV['FRONT_PORT']);
        putenv('FRONT_PORT');

        parent::tearDown();
    }

    public function test_the_cors_layer_accepts_the_origin_the_run_uses(): void
    {
        // The declared origin is the one the file of the mode names, and the
        // shell overrides its port for this run.
        config(['app.frontend_url' => 'http://localhost:8100']);
        $this->withFrontendPort('8101');

        $response = $this->get('/api/setup/status', ['Origin' => 'http://localhost:8101']);

        $response->assertHeader('Access-Control-Allow-Origin', 'http://localhost:8101');
        $response->assertHeaderMissing('X-CORS-Rejected');
    }

    public function test_the_cors_layer_still_rejects_an_origin_that_is_not_the_one_of_the_run(): void
    {
        config(['app.frontend_url' => 'http://localhost:8100']);
        $this->withFrontendPort('8101');

        $response = $this->get('/api/setup/status', ['Origin' => 'http://localhost:9999']);

        $response->assertHeader('X-CORS-Rejected', 'origin-not-allowed');
        $response->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_without_an_exported_port_the_declared_origin_decides(): void
    {
        config(['app.frontend_url' => 'http://localhost:8100']);

        $response = $this->get('/api/setup/status', ['Origin' => 'http://localhost:8100']);

        $response->assertHeader('Access-Control-Allow-Origin', 'http://localhost:8100');
        $response->assertHeaderMissing('X-CORS-Rejected');
    }

    private function withFrontendPort(string $port): void
    {
        $_SERVER['FRONT_PORT'] = $port;
        $_ENV['FRONT_PORT'] = $port;
        putenv("FRONT_PORT={$port}");
    }
}
