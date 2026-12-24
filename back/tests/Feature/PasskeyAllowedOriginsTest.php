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
        //
        // The explicit list of the operator is emptied for this test, so the
        // list that is observed is the derived one and not the one the env
        // file of the mode happens to declare.
        $this->withEnvironment([
            'FRONTEND_URL' => 'http://localhost:5173',
            'PASSKEY_ALLOWED_ORIGINS' => '',
        ]);

        $this->assertSame('http://localhost:5173', config('app.frontend_url'));
        $this->assertContains('http://localhost:5173', config('passkey.allowed_origins'));
    }

    public function test_the_explicit_allowlist_of_the_operator_wins(): void
    {
        // The list the operator reviews is the one the application uses: it
        // is not merged with the derived origins and it is not reinterpreted.
        $this->withEnvironment([
            'FRONTEND_URL' => 'http://localhost:5173',
            'PASSKEY_ALLOWED_ORIGINS' => 'https://app.example.com, https://admin.example.com',
        ]);

        $this->assertSame(
            ['https://app.example.com', 'https://admin.example.com'],
            config('passkey.allowed_origins')
        );
    }

    public function test_a_broken_frontend_origin_does_not_reach_the_allowlist(): void
    {
        $this->withEnvironment([
            'FRONTEND_URL' => 'not-an-url',
            'PASSKEY_ALLOWED_ORIGINS' => '',
        ]);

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

    public function test_the_allowlist_follows_the_port_the_shell_exports(): void
    {
        // The allowlist is resolved when the application boots, so the port
        // the shell exports has to be declared before the boot that observes
        // it: the origin of the run replaces the port of the file of the mode.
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
     * @param  array<string, string>  $values
     */
    private function withEnvironment(array $values): void
    {
        $previous = [];

        foreach ($values as $name => $value) {
            $previous[$name] = getenv($name);

            $_SERVER[$name] = $value;
            $_ENV[$name] = $value;
            putenv("{$name}={$value}");
        }

        try {
            $this->refreshApplication();
        } finally {
            foreach ($previous as $name => $value) {
                if ($value === false) {
                    unset($_SERVER[$name], $_ENV[$name]);
                    putenv($name);

                    continue;
                }

                $_SERVER[$name] = $value;
                $_ENV[$name] = $value;
                putenv("{$name}={$value}");
            }
        }
    }
}
