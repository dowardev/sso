<?php

namespace Tests\Feature;

use App\Services\PasskeyService;
use App\Support\OriginNormalizer;
use ReflectionProperty;
use Tests\TestCase;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;

class PasskeyAllowedOriginsTest extends TestCase
{
    public function test_the_effective_allowlist_holds_the_origins_of_the_running_application(): void
    {
        $origins = config('passkey.allowed_origins');

        $this->assertIsArray($origins);
        $this->assertNotEmpty($origins);

        foreach ($origins as $origin) {
            $this->assertNotNull(
                OriginNormalizer::normalize($origin),
                "the origin {$origin} of the allowlist is not an http(s) origin"
            );
        }
    }

    public function test_the_effective_allowlist_follows_the_frontend_origin_of_the_mode(): void
    {
        // A checkout whose env file of the mode names an old port has to end
        // up with that port in the allowlist: the backend trusts the origin
        // of the mode instead of a fixed port.
        $this->withFrontendUrl('http://localhost:5173');

        $this->assertSame('http://localhost:5173', config('app.frontend_url'));
        $this->assertContains('http://localhost:5173', config('passkey.allowed_origins'));
    }

    public function test_a_broken_frontend_origin_does_not_reach_the_allowlist(): void
    {
        $this->withFrontendUrl('not-an-url');

        $this->assertNotContains('not-an-url', config('passkey.allowed_origins'));

        foreach (config('passkey.allowed_origins') as $origin) {
            $this->assertNotNull(OriginNormalizer::normalize($origin));
        }
    }

    public function test_the_service_hands_the_effective_allowlist_to_the_factory(): void
    {
        $service = app(PasskeyService::class);

        $factoryProperty = new ReflectionProperty(PasskeyService::class, 'factory');
        $factoryProperty->setAccessible(true);
        $factory = $factoryProperty->getValue($service);

        $allowedProperty = new ReflectionProperty(CeremonyStepManagerFactory::class, 'allowedOrigins');
        $allowedProperty->setAccessible(true);

        $this->assertSame(config('passkey.allowed_origins'), $allowedProperty->getValue($factory));
    }

    /**
     * Rebuild the application with a declared frontend origin, the way a
     * checkout whose env file of the mode names an old port boots.
     */
    private function withFrontendUrl(string $value): void
    {
        $previousServer = $_SERVER['FRONTEND_URL'] ?? null;
        $previousEnv = $_ENV['FRONTEND_URL'] ?? null;

        $_SERVER['FRONTEND_URL'] = $value;
        $_ENV['FRONTEND_URL'] = $value;
        putenv("FRONTEND_URL={$value}");

        try {
            $this->refreshApplication();
        } finally {
            if ($previousServer === null) {
                unset($_SERVER['FRONTEND_URL']);
            } else {
                $_SERVER['FRONTEND_URL'] = $previousServer;
            }

            if ($previousEnv === null) {
                unset($_ENV['FRONTEND_URL']);
            } else {
                $_ENV['FRONTEND_URL'] = $previousEnv;
            }

            if ($previousServer === null && $previousEnv === null) {
                putenv('FRONTEND_URL');
            } else {
                putenv('FRONTEND_URL='.($previousServer ?? $previousEnv));
            }
        }
    }
}
