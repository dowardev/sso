<?php

namespace Dowardev\SsoServer\Tests;

use PHPUnit\Framework\TestCase;

class ReleaseVersionTest extends TestCase
{
    public function test_the_manifest_version_matches_the_latest_changelog_entry(): void
    {
        $root = dirname(__DIR__);

        $manifest = json_decode(
            (string) file_get_contents($root.'/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $changelog = (string) file_get_contents($root.'/CHANGELOG.md');

        $this->assertSame(
            1,
            preg_match('/^## \[(\d+\.\d+\.\d+)\]/m', $changelog, $matches),
            'CHANGELOG.md has no released version heading'
        );
        $this->assertSame(
            $manifest['version'],
            $matches[1],
            'composer.json version must equal the latest CHANGELOG entry'
        );
    }
}
