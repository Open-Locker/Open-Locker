<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class RedisQueueConfigTest extends TestCase
{
    private string|false $previousEnv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = getenv('REDIS_QUEUE_BLOCK_FOR');
    }

    protected function tearDown(): void
    {
        if ($this->previousEnv === false) {
            putenv('REDIS_QUEUE_BLOCK_FOR');
            unset($_ENV['REDIS_QUEUE_BLOCK_FOR'], $_SERVER['REDIS_QUEUE_BLOCK_FOR']);
        } else {
            putenv('REDIS_QUEUE_BLOCK_FOR='.$this->previousEnv);
            $_ENV['REDIS_QUEUE_BLOCK_FOR'] = $this->previousEnv;
            $_SERVER['REDIS_QUEUE_BLOCK_FOR'] = $this->previousEnv;
        }

        parent::tearDown();
    }

    public function test_redis_queue_defaults_to_five_second_blocking_pop(): void
    {
        putenv('REDIS_QUEUE_BLOCK_FOR');
        unset($_ENV['REDIS_QUEUE_BLOCK_FOR'], $_SERVER['REDIS_QUEUE_BLOCK_FOR']);

        $config = require dirname(__DIR__, 2).'/config/queue.php';

        $this->assertSame(5, $config['connections']['redis']['block_for']);
    }

    #[DataProvider('blockForValuesProvider')]
    public function test_redis_queue_block_for_enforces_bounded_positive_integer(?string $envValue, int $expected): void
    {
        if ($envValue === null) {
            putenv('REDIS_QUEUE_BLOCK_FOR');
            unset($_ENV['REDIS_QUEUE_BLOCK_FOR'], $_SERVER['REDIS_QUEUE_BLOCK_FOR']);
        } else {
            putenv('REDIS_QUEUE_BLOCK_FOR='.$envValue);
            $_ENV['REDIS_QUEUE_BLOCK_FOR'] = $envValue;
            $_SERVER['REDIS_QUEUE_BLOCK_FOR'] = $envValue;
        }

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
            'maximum bounded override' => ['8', 8],
            'minimum positive override' => ['1', 1],
            'above Docker stop budget margin falls back' => ['9', 5],
            'at Docker stop budget falls back' => ['10', 5],
            'zero falls back to prevent SIGTERM stall' => ['0', 5],
            'negative falls back' => ['-3', 5],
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

        $command = $parsed['services']['event-worker']['command'] ?? null;
        $this->assertIsString($command);
        $this->assertStringContainsString('--queue=events', $command);
        $this->assertStringContainsString('--sleep=0.1', $command);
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
}
