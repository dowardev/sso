<?php

namespace Dowardev\SsoServer\Tests;

use PHPUnit\Framework\TestCase;

class ReleaseVersionTest extends TestCase
{
    /**
     * The changelog lists the releases newest first, so its FIRST version heading is the
     * current release. The ordering itself is asserted, so the convention cannot drift
     * silently.
     */
    public function test_the_manifest_version_matches_the_current_changelog_release(): void
    {
        $root = dirname(__DIR__);

        $manifest = json_decode(
            (string) file_get_contents($root.'/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $changelog = (string) file_get_contents($root.'/CHANGELOG.md');

        $this->assertGreaterThan(
            0,
            preg_match_all('/^## \[(\d+\.\d+\.\d+)\]/m', $changelog, $matches),
            'CHANGELOG.md has no released version heading'
        );

        $current = $matches[1][0];

        $this->assertSame(
            $manifest['version'],
            $current,
            'composer.json version must equal the current CHANGELOG release'
        );
        $this->assertSame(
            $current,
            $this->newest($matches[1]),
            'the CHANGELOG version headings must stay ordered newest first'
        );
    }

    /**
     * @param  list<string>  $versions
     */
    private function newest(array $versions): string
    {
        $newest = $versions[0];
        foreach ($versions as $version) {
            if (version_compare($version, $newest, '>')) {
                $newest = $version;
            }
        }

        return $newest;
    }
}
