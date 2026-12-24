<?php

namespace Tests\Unit;

use App\Support\PasskeyOrigins;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PasskeyOriginsTest extends TestCase
{
    public function test_keeps_the_frontend_origin_of_the_mode(): void
    {
        $origins = PasskeyOrigins::resolve([
            'apiUrl' => 'http://localhost:8000',
            'frontendUrl' => 'http://localhost:5173',
        ]);

        $this->assertContains('http://localhost:5173', $origins);
        $this->assertContains('http://localhost:8000', $origins);
    }

    #[DataProvider('invalidFrontendOrigins')]
    public function test_discards_a_frontend_origin_that_is_not_an_http_origin(string $value): void
    {
        $origins = PasskeyOrigins::resolve([
            'apiUrl' => 'http://localhost:8000',
            'frontendUrl' => $value,
        ]);

        $this->assertNotContains($value, $origins);
        $this->assertSame(['http://localhost:8000'], $origins);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function invalidFrontendOrigins(): array
    {
        return [
            'not an url' => ['not-an-url'],
            'a scheme that is not http' => ['javascript:alert(1)'],
            'a file' => ['file:///etc/passwd'],
            'a scheme that is not http either' => ['ftp://example.com'],
            'a host without a scheme' => ['localhost:8100'],
            'a scheme without a host' => ['http://'],
        ];
    }

    public function test_falls_back_to_the_default_of_the_development_mode_when_nothing_is_declared(): void
    {
        $origins = PasskeyOrigins::resolve([
            'apiUrl' => 'http://localhost:8000',
            'frontendUrl' => null,
        ]);

        $this->assertContains(PasskeyOrigins::DEFAULT_FRONTEND_ORIGIN, $origins);
    }

    public function test_normalizes_the_origins(): void
    {
        $origins = PasskeyOrigins::resolve([
            'apiUrl' => 'http://localhost:8000/',
            'frontendUrl' => 'HTTP://LOCALHOST:8100/auth/callback',
        ]);

        $this->assertContains('http://localhost:8100', $origins);
        $this->assertContains('http://localhost:8000', $origins);
    }

    public function test_the_explicit_list_of_the_operator_wins(): void
    {
        $origins = PasskeyOrigins::resolve([
            'explicit' => 'https://app.example.com, https://admin.example.com',
            'apiUrl' => 'http://localhost:8000',
            'frontendUrl' => 'http://localhost:8100',
        ]);

        $this->assertSame(['https://app.example.com', 'https://admin.example.com'], $origins);
    }

    public function test_the_api_origin_is_always_present(): void
    {
        $origins = PasskeyOrigins::resolve([
            'apiUrl' => 'not-an-url',
            'frontendUrl' => 'http://localhost:8100',
        ]);

        $this->assertContains(PasskeyOrigins::DEFAULT_API_ORIGIN, $origins);
    }

    public function test_the_derived_frontend_origin_follows_the_port_of_the_shell(): void
    {
        $_SERVER['FRONT_PORT'] = '8101';
        $_ENV['FRONT_PORT'] = '8101';
        putenv('FRONT_PORT=8101');

        try {
            $origins = PasskeyOrigins::resolve([
                'apiUrl' => 'http://localhost:8000',
                'frontendUrl' => 'http://localhost:8100',
            ]);

            $this->assertContains('http://localhost:8101', $origins);
            $this->assertNotContains('http://localhost:8100', $origins);
        } finally {
            unset($_SERVER['FRONT_PORT'], $_ENV['FRONT_PORT']);
            putenv('FRONT_PORT');
        }
    }

    public function test_the_explicit_list_of_the_operator_is_not_reinterpreted(): void
    {
        $_SERVER['FRONT_PORT'] = '8101';
        $_ENV['FRONT_PORT'] = '8101';
        putenv('FRONT_PORT=8101');

        try {
            $origins = PasskeyOrigins::resolve([
                'explicit' => 'https://app.example.com',
                'apiUrl' => 'http://localhost:8000',
                'frontendUrl' => 'http://localhost:8100',
            ]);

            $this->assertSame(['https://app.example.com'], $origins);
        } finally {
            unset($_SERVER['FRONT_PORT'], $_ENV['FRONT_PORT']);
            putenv('FRONT_PORT');
        }
    }
}
