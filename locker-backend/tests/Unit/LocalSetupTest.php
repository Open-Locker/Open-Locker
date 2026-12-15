<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The local setup must work from .env.example and the getting-started guides
 * without hidden values (issue #448).
 */
class LocalSetupTest extends TestCase
{
    /**
     * @return array<string, string>
     */
    private function envExample(): array
    {
        $values = [];
        $lines = file(dirname(__DIR__, 2).'/.env.example', FILE_IGNORE_NEW_LINES) ?: [];
        foreach ($lines as $line) {
            if (preg_match('/^([A-Z0-9_]+)=(.*)$/', $line, $match) === 1) {
                $values[$match[1]] = trim(preg_replace('/\s+#.*$/', '', $match[2]) ?? '');
            }
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    private function guides(): array
    {
        $docs = dirname(__DIR__, 3).'/website/src/content/docs';
        $paths = [
            'en' => $docs.'/dokumentation/getting-started.md',
            'de' => $docs.'/de/dokumentation/getting-started.md',
        ];
        if (! is_file($paths['en'])) {
            $this->markTestSkipped('The website guides are not in this checkout.');
        }

        return array_map(fn (string $path): string => (string) file_get_contents($path), $paths);
    }

    public function test_env_example_has_the_reverb_values_that_artisan_needs_to_boot(): void
    {
        $env = $this->envExample();

        $this->assertSame('reverb', $env['BROADCAST_CONNECTION'] ?? null);
        foreach (['REVERB_APP_ID', 'REVERB_APP_KEY', 'REVERB_APP_SECRET'] as $key) {
            $this->assertNotEmpty($env[$key] ?? '', $key.' must be set in .env.example');
        }
    }

    public function test_env_example_leaves_the_app_key_empty_for_key_generate(): void
    {
        $this->assertSame('', $this->envExample()['APP_KEY'] ?? null);
    }

    public function test_guides_generate_the_app_key_before_the_stack_starts_and_need_no_broadcast_workaround(): void
    {
        foreach ($this->guides() as $language => $guide) {
            $keyGenerate = strpos($guide, 'artisan key:generate');
            $start = strpos($guide, 'docker compose up -d');
            $this->assertNotFalse($keyGenerate, $language.': no key:generate step');
            $this->assertNotFalse($start, $language.': no docker compose up step');
            $this->assertLessThan($start, $keyGenerate, $language.': long-running services must start with the key');
            $this->assertStringNotContainsString('BROADCAST_CONNECTION=log', $guide, $language);
            $this->assertDoesNotMatchRegularExpression(
                '/docker compose (run|exec)[^\n]*key:generate/',
                $guide,
                $language.': the app container runs as www-data and cannot write the mounted .env',
            );
            $this->assertStringContainsString(
                "grep -q '^APP_KEY=.' .env || php artisan key:generate",
                $guide,
                $language.': a second run must keep the existing APP_KEY',
            );
        }
    }
}
