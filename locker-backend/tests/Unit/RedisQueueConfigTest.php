<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class RedisQueueConfigTest extends TestCase
{
    public function test_redis_queue_uses_fixed_five_second_blocking_pop(): void
    {
        $config = require dirname(__DIR__, 2).'/config/queue.php';

        $this->assertSame(5, $config['connections']['redis']['block_for']);
    }

    #[DataProvider('composeFilesProvider')]
    public function test_queue_worker_uses_bounded_subsecond_sleep_with_blocking_redis_pop(string $composeFile): void
    {
        $parsed = Yaml::parseFile(dirname(__DIR__, 2).'/'.$composeFile);
        $this->assertIsArray($parsed);

        $service = $parsed['services']['queue-worker'] ?? null;
        $this->assertIsArray($service);

        $environment = $service['environment'] ?? null;
        $this->assertIsArray($environment);
        $this->assertSame('redis', $environment['QUEUE_CONNECTION'] ?? null);

        $command = $service['command'] ?? null;
        $this->assertIsString($command);

        $tokens = preg_split('/\s+/', trim($command));
        $this->assertIsArray($tokens);
        $this->assertContains('--queue=default', $tokens);
        $this->assertContains('--sleep=0.1', $tokens);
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
}
