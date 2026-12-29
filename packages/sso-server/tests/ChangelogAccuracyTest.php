<?php

namespace Dowardev\SsoServer\Tests;

use PHPUnit\Framework\TestCase;

class ChangelogAccuracyTest extends TestCase
{
    private function manifest(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__).'/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    private function lock(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__).'/composer.lock'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    private function changelog(): string
    {
        return (string) file_get_contents(dirname(__DIR__).'/CHANGELOG.md');
    }

    public function test_the_platform_pin_lives_in_the_manifest_and_is_mirrored_by_the_lockfile(): void
    {
        $manifest = $this->manifest();

        $this->assertSame('8.3.0', $manifest['config']['platform']['php']);
        $this->assertSame($manifest['config']['platform']['php'], $this->lock()['platform-overrides']['php']);
        $this->assertFileDoesNotExist(dirname(__DIR__).'/config/platform.php');
        $this->assertStringContainsString(
            'the `config.platform.php` entry in `composer.json` pins the lockfile',
            $this->changelog()
        );
    }

    public function test_the_changelog_never_points_at_a_config_platform_php_file(): void
    {
        $this->assertStringNotContainsString(
            '`config.platform.php` pins the lockfile',
            $this->changelog()
        );
    }

    public function test_the_changelog_does_not_claim_that_ci_declares_the_php_floor(): void
    {
        $this->assertStringNotContainsString('and CI already declare', $this->changelog());
        $this->assertStringContainsString('CI itself runs PHP 8.4', $this->changelog());
    }

    public function test_the_security_entry_states_the_locked_versions(): void
    {
        $locked = [];
        foreach ($this->lock()['packages'] as $package) {
            $locked[$package['name']] = $package['version'];
        }
        foreach ($this->lock()['packages-dev'] as $package) {
            $locked[$package['name']] = $package['version'];
        }

        $this->assertSame('4.0.7', $locked['egulias/email-validator']);
        $this->assertSame('2.12.0', $locked['league/commonmark']);
        $this->assertSame('v4.1.7', $locked['nette/utils']);

        $changelog = $this->changelog();
        $this->assertStringContainsString('`egulias/email-validator` moves from `4.0.5` to `4.0.7`', $changelog);
        $this->assertStringContainsString('`league/commonmark` from `2.11.4` to `2.12.0`', $changelog);
        $this->assertStringContainsString('`nette/utils` from `v4.1.6` to `v4.1.7`', $changelog);
    }

    public function test_the_changelog_does_not_claim_pint_1322_is_the_first_release_clearing_the_advisory(): void
    {
        $changelog = $this->changelog();

        $this->assertStringNotContainsString(
            '`1.32.2` is the first release that clears its own security advisory',
            $changelog
        );
        $this->assertStringNotContainsString(
            'no Pint release resolves the advisory while still supporting PHP 8.2',
            $changelog
        );
    }

    public function test_the_changelog_names_the_advisory_and_the_pinned_pint_line(): void
    {
        $changelog = $this->changelog();

        $this->assertStringContainsString('GHSA-x3fj-vxgr-g763', $changelog);
        $this->assertStringContainsString('`^1.32.2`', $changelog);
        $this->assertStringContainsString('`1.30.7`', $changelog);
    }
}
