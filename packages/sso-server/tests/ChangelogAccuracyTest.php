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

    private function lockedVersions(): array
    {
        $locked = [];
        foreach ($this->lock()['packages'] as $package) {
            $locked[$package['name']] = $package['version'];
        }
        foreach ($this->lock()['packages-dev'] as $package) {
            $locked[$package['name']] = $package['version'];
        }

        return $locked;
    }

    private function changelog(): string
    {
        return (string) file_get_contents(dirname(__DIR__).'/CHANGELOG.md');
    }

    /**
     * The body of the given release, from its heading up to the next release heading.
     */
    private function releaseSection(string $version): string
    {
        $pattern = '/^## \['.preg_quote($version, '/').'\].*?(?=^## \[|\z)/ms';

        $this->assertSame(
            1,
            preg_match($pattern, $this->changelog(), $matches),
            'CHANGELOG.md has no section for version '.$version
        );

        return $matches[0];
    }

    /**
     * The Security subsection of a release body, or an empty string when it has none.
     */
    private function securitySection(string $section): string
    {
        $pattern = '/^### Security\s*$.*?(?=^### |^## \[|\z)/ms';

        return preg_match($pattern, $section, $matches) === 1 ? $matches[0] : '';
    }

    public function test_the_platform_pin_lives_in_the_manifest_and_is_mirrored_by_the_lockfile(): void
    {
        $manifest = $this->manifest();

        $this->assertSame('8.3.0', $manifest['config']['platform']['php']);
        $this->assertSame($manifest['config']['platform']['php'], $this->lock()['platform-overrides']['php']);
        $this->assertFileDoesNotExist(dirname(__DIR__).'/config/platform.php');
    }

    public function test_the_changelog_describes_the_platform_pin_as_a_manifest_entry(): void
    {
        $changelog = $this->changelog();

        // `config.platform.php` is a composer.json configuration key, not a file: the changelog
        // must name it exactly once, and only as an entry of the manifest.
        $this->assertSame(
            1,
            substr_count($changelog, 'config.platform.php'),
            'the platform pin must be mentioned exactly once, as a manifest entry'
        );
        $this->assertStringContainsString(
            'the `config.platform.php` entry in `composer.json` pins the lockfile',
            $changelog
        );
        $this->assertStringNotContainsString('config/platform.php', $changelog);
    }

    public function test_the_changelog_does_not_claim_that_ci_declares_the_php_floor(): void
    {
        $changelog = $this->changelog();

        $this->assertDoesNotMatchRegularExpression(
            '/CI\b[^.]*\bdeclares?\b[^.]*\b(floor|minimum|requirement)s?\b/i',
            $changelog,
            'the changelog must not claim that CI declares the PHP floor'
        );
        $this->assertStringContainsString('CI itself runs PHP 8.4', $changelog);
    }

    public function test_the_security_entry_of_the_current_release_matches_the_locked_versions(): void
    {
        $manifest = $this->manifest();
        $security = $this->securitySection($this->releaseSection($manifest['version']));

        if ($security === '') {
            $this->markTestSkipped('the current release declares no security changes');
        }

        preg_match_all(
            '/`([a-z0-9\/_.-]+)` moves from `([^`]+)` to `([^`]+)`/',
            $security,
            $matches,
            PREG_SET_ORDER
        );
        $this->assertNotEmpty($matches, 'the Security entry must state each package as "moves from X to Y"');

        $locked = $this->lockedVersions();
        foreach ($matches as $match) {
            $this->assertArrayHasKey($match[1], $locked, $match[1].' is not part of the resolved tree');
            $this->assertSame($match[3], $locked[$match[1]], $match[1].' does not match the locked version');
            $this->assertNotSame($match[2], $match[3], $match[1].' is declared as upgraded but states the same version');
        }
    }

    public function test_the_security_entry_of_the_0_3_0_release_states_its_versions(): void
    {
        $security = $this->securitySection($this->releaseSection('0.3.0'));

        $this->assertStringContainsString('`egulias/email-validator` moves from `4.0.5` to `4.0.7`', $security);
        $this->assertStringContainsString('`league/commonmark` moves from `2.11.4` to `2.12.0`', $security);
        $this->assertStringContainsString('`nette/utils` moves from `v4.1.6` to `v4.1.7`', $security);

        preg_match_all(
            '/`([a-z0-9\/_.-]+)` moves from `([^`]+)` to `([^`]+)`/',
            $security,
            $found,
            PREG_SET_ORDER
        );
        $this->assertCount(
            3,
            $found,
            'the 0.3.0 Security entry must name every package it upgrades, and only those'
        );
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
