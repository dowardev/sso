<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The contract of the templates of the env files.
 *
 * One file per mode decides, so every mode template has to declare the keys
 * that the mode needs: the set of keys of the modes is the same, and the
 * exceptions are the ones that a single mode owns.
 */
class EnvTemplateContractTest extends TestCase
{
    private const PREFIX = '.'.'env';

    private const SUFFIX = '.'.'example';

    /** The keys that only one mode declares. */
    private const OWNED = [
        'development' => ['APP_KEY', 'SERVER_PORT'],
        'production' => ['APP_KEY'],
        'testing' => [],
    ];

    public function test_every_mode_template_declares_the_same_keys(): void
    {
        $base = array_values(array_diff($this->keys($this->template('development')), self::OWNED['development']));

        foreach (['production', 'testing'] as $mode) {
            $this->assertSame(
                $base,
                array_values(array_diff($this->keys($this->template($mode)), self::OWNED[$mode])),
                'The template of the mode '.$mode.' does not declare the keys of the other modes.'
            );
        }
    }

    public function test_the_port_of_the_development_server_is_declared_only_by_the_development(): void
    {
        $this->assertContains('SERVER_PORT', $this->keys($this->template('development')));
        $this->assertNotContains('SERVER_PORT', $this->keys($this->template('production')));
        $this->assertNotContains('SERVER_PORT', $this->keys($this->template('testing')));
    }

    public function test_the_generic_template_never_instructs_the_copy_of_a_mode_template_into_it(): void
    {
        $text = file_get_contents($this->generic());

        foreach (['development', 'production', 'testing'] as $mode) {
            $modeTemplate = self::PREFIX.'.'.$mode.self::SUFFIX;

            $this->assertDoesNotMatchRegularExpression(
                '/^\s*cp\s+'.preg_quote($modeTemplate, '/').'\s+'.preg_quote(self::PREFIX, '/').'\s*$/m',
                $text,
                'The generic template still instructs the copy of '.$modeTemplate.' into the generic file.'
            );
        }
    }

    public function test_the_generic_template_names_the_template_of_every_mode(): void
    {
        $text = file_get_contents($this->generic());

        foreach (['development', 'production', 'testing'] as $mode) {
            $this->assertStringContainsString(
                self::PREFIX.'.'.$mode.self::SUFFIX,
                $text,
                'The generic template does not name the template of the mode '.$mode.'.'
            );
        }
    }

    /**
     * @return array<int, string>
     */
    private function keys(string $path): array
    {
        $keys = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }

            if (! str_contains($line, '=')) {
                continue;
            }

            $keys[] = trim(explode('=', $line, 2)[0]);
        }

        sort($keys);

        return $keys;
    }

    private function template(string $mode): string
    {
        return dirname(__DIR__, 2).'/'.self::PREFIX.'.'.$mode.self::SUFFIX;
    }

    private function generic(): string
    {
        return dirname(__DIR__, 2).'/'.self::PREFIX.self::SUFFIX;
    }
}
