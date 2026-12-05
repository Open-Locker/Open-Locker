<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class RedisQueueConfigTest extends TestCase
{
    private const ENV_KEY = 'REDIS_QUEUE_BLOCK_FOR';

    private string|false $previousGetenv;

    private bool $hadEnvKey;

    private mixed $previousEnvValue;

    private bool $hadServerKey;

    private mixed $previousServerValue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousGetenv = getenv(self::ENV_KEY);
        $this->hadEnvKey = array_key_exists(self::ENV_KEY, $_ENV);
        $this->previousEnvValue = $this->hadEnvKey ? $_ENV[self::ENV_KEY] : null;
        $this->hadServerKey = array_key_exists(self::ENV_KEY, $_SERVER);
        $this->previousServerValue = $this->hadServerKey ? $_SERVER[self::ENV_KEY] : null;
    }

    protected function tearDown(): void
    {
        if ($this->previousGetenv === false) {
            putenv(self::ENV_KEY);
        } else {
            putenv(self::ENV_KEY.'='.$this->previousGetenv);
        }

        if ($this->hadEnvKey) {
            $_ENV[self::ENV_KEY] = $this->previousEnvValue;
        } else {
            unset($_ENV[self::ENV_KEY]);
        }

        if ($this->hadServerKey) {
            $_SERVER[self::ENV_KEY] = $this->previousServerValue;
        } else {
            unset($_SERVER[self::ENV_KEY]);
        }

        parent::tearDown();
    }

    public function test_redis_queue_defaults_to_five_second_blocking_pop(): void
    {
        $this->setEnvValue(null);

        $config = require dirname(__DIR__, 2).'/config/queue.php';

        $this->assertSame(5, $config['connections']['redis']['block_for']);
    }

    #[DataProvider('blockForValuesProvider')]
    public function test_redis_queue_block_for_enforces_bounded_positive_integer(?string $envValue, int $expected): void
    {
        $this->setEnvValue($envValue);

        $config = require dirname(__DIR__, 2).'/config/queue.php';

        $this->assertSame($expected, $config['connections']['redis']['block_for']);
    }

    /**
     * @return array<string, array{0: ?string, 1: int}>
     */
    public static function blockForValuesProvider(): array
    {
        return [
            'unset uses default' => [null, 5],
            'maximum bounded override' => ['6', 6],
            'minimum positive override' => ['1', 1],
            'above default-worker Docker stop budget falls back' => ['7', 5],
            'above event-worker margin falls back' => ['8', 5],
            'at Docker stop budget falls back' => ['10', 5],
            'zero falls back to prevent SIGTERM stall' => ['0', 5],
            'negative falls back' => ['-3', 5],
            'fractional value falls back' => ['1.5', 5],
            'boolean true literal falls back instead of becoming 1' => ['true', 5],
            'parenthesized true literal falls back instead of becoming 1' => ['(true)', 5],
            'boolean false literal falls back' => ['false', 5],
            'empty falls back' => ['', 5],
            'null literal falls back' => ['null', 5],
            'non-numeric falls back' => ['abc', 5],
        ];
    }

    #[DataProvider('composeFilesProvider')]
    public function test_event_worker_uses_bounded_subsecond_sleep_with_blocking_redis_pop(string $composeFile): void
    {
        $parsed = Yaml::parseFile(dirname(__DIR__, 2).'/'.$composeFile);
        $this->assertIsArray($parsed);

        $service = $parsed['services']['event-worker'] ?? null;
        $this->assertIsArray($service);

        $environment = $service['environment'] ?? null;
        $this->assertIsArray($environment);
        $this->assertSame('redis', $environment['QUEUE_CONNECTION'] ?? null);

        $command = $service['command'] ?? null;
        $this->assertIsString($command);

        $tokens = preg_split('/\s+/', trim($command));
        $this->assertIsArray($tokens);
        $this->assertContains('--queue=events', $tokens);
        $this->assertContains('--sleep=0.1', $tokens);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function composeFilesProvider(): array
    {
        return [
            'dev' => ['docker-compose.yml'],
            'prod' => ['docker-compose.prod.yml'],
            'coolify' => ['docker-compose.prod.coolify.yml'],
        ];
    }

    private function setEnvValue(?string $value): void
    {
        if ($value === null) {
            putenv(self::ENV_KEY);
            unset($_ENV[self::ENV_KEY], $_SERVER[self::ENV_KEY]);

            return;
        }

        putenv(self::ENV_KEY.'='.$value);
        $_ENV[self::ENV_KEY] = $value;
        $_SERVER[self::ENV_KEY] = $value;
    }
}
