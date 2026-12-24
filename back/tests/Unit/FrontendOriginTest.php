<?php

namespace Tests\Unit;

use App\Support\FrontendOrigin;
use PHPUnit\Framework\TestCase;

class FrontendOriginTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->withoutFrontendPort();

        parent::tearDown();
    }

    public function test_the_declared_origin_decides_when_the_shell_exports_no_port(): void
    {
        $this->assertSame('http://localhost:8100', FrontendOrigin::resolve('http://localhost:8100'));
    }

    public function test_the_port_of_the_shell_replaces_the_port_of_a_local_origin(): void
    {
        $this->withFrontendPort('8101');

        $this->assertSame('http://localhost:8101', FrontendOrigin::resolve('http://localhost:8100'));
    }

    public function test_the_port_of_the_shell_reaches_an_origin_without_a_port(): void
    {
        $this->withFrontendPort('8101');

        $this->assertSame('http://localhost:8101', FrontendOrigin::resolve('http://localhost'));
    }

    public function test_the_port_the_scheme_implies_is_not_part_of_the_origin(): void
    {
        $this->withFrontendPort('80');

        // The browser serializes http://localhost:80 as http://localhost, so
        // the origin the backend names has to be the one the browser sends.
        $this->assertSame('http://localhost', FrontendOrigin::resolve('http://localhost'));
    }

    public function test_the_port_https_implies_is_not_part_of_the_origin(): void
    {
        $this->withFrontendPort('443');

        $this->assertSame('https://localhost', FrontendOrigin::resolve('https://localhost'));
    }

    public function test_the_default_of_the_development_mode_follows_the_port_of_the_shell(): void
    {
        $this->withFrontendPort('8101');

        $this->assertSame('http://localhost:8101', FrontendOrigin::resolve(null));
        $this->assertSame('http://localhost:8101', FrontendOrigin::resolve(''));
    }

    public function test_a_broken_declaration_resolves_to_nothing(): void
    {
        $this->withFrontendPort('8101');

        $this->assertNull(FrontendOrigin::resolve('not-an-url'));
    }

    public function test_the_port_of_the_shell_does_not_reach_a_remote_origin(): void
    {
        $this->withFrontendPort('8101');

        // Both port variables describe a development server: in production the
        // frontend is a static bundle with no port of its own.
        $this->assertSame('https://app.example.com', FrontendOrigin::resolve('https://app.example.com'));
    }

    public function test_the_origin_is_normalized(): void
    {
        $this->assertSame('https://app.example.com', FrontendOrigin::resolve('HTTPS://APP.EXAMPLE.COM:443'));
    }

    public function test_a_declaration_that_is_not_a_port_decides_nothing(): void
    {
        $this->withFrontendPort('not-a-port');

        $this->assertSame('http://localhost:8100', FrontendOrigin::resolve('http://localhost:8100'));
    }

    public function test_a_port_out_of_range_decides_nothing(): void
    {
        $this->withFrontendPort('70000');

        $this->assertSame('http://localhost:8100', FrontendOrigin::resolve('http://localhost:8100'));
    }

    private function withFrontendPort(string $port): void
    {
        $_SERVER['FRONT_PORT'] = $port;
        $_ENV['FRONT_PORT'] = $port;
        putenv("FRONT_PORT={$port}");
    }

    private function withoutFrontendPort(): void
    {
        unset($_SERVER['FRONT_PORT'], $_ENV['FRONT_PORT']);
        putenv('FRONT_PORT');
    }
}
