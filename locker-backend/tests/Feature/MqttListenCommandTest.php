<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mqtt\Handlers\CommandResponseHandler;
use App\Mqtt\Handlers\CompartmentSnapshotHandler;
use App\Mqtt\Handlers\DeviceEventHandler;
use App\Mqtt\Handlers\LockerConnectionStateHandler;
use App\Mqtt\Handlers\LockerHeartbeatHandler;
use App\Mqtt\Handlers\RegistrationHandler;
use Database\Factories\LockerBankFactory;
use Illuminate\Console\Signals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PhpMqtt\Client\Facades\MQTT;
use RuntimeException;
use Tests\Fakes\FakeMqttClient;
use Tests\TestCase;

class MqttListenCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $heartbeatCacheKey;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->heartbeatCacheKey = (string) config('mqtt-client.heartbeat.cache_key');
    }

    public function test_it_subscribes_all_inbound_handlers_runs_the_loop_and_exits_successfully(): void
    {
        $client = new FakeMqttClient;

        MQTT::shouldReceive('connection')
            ->once()
            ->with('listener')
            ->andReturn($client);

        $expectedTopicPatterns = [
            app(RegistrationHandler::class)->topicPattern(),
            app(LockerHeartbeatHandler::class)->topicPattern(),
            app(CompartmentSnapshotHandler::class)->topicPattern(),
            app(LockerConnectionStateHandler::class)->topicPattern(),
            app(CommandResponseHandler::class)->topicPattern(),
            app(DeviceEventHandler::class)->topicPattern(),
        ];

        $this->artisan('mqtt:listen')->assertExitCode(0);

        $this->assertCount(6, $client->subscriptions);

        $actualTopicPatterns = array_column($client->subscriptions, 'topic');
        $this->assertSame($expectedTopicPatterns, $actualTopicPatterns);

        foreach ($client->subscriptions as $subscription) {
            $this->assertSame(1, $subscription['qos']);
            $this->assertIsCallable($subscription['callback']);
        }

        $this->assertTrue($client->lastLoopAllowSleep);
        $this->assertSame(10_000, $client->lastLoopSleepMicroseconds);
    }

    public function test_it_stops_the_loop_and_disconnects_cleanly_on_sigterm(): void
    {
        if (! extension_loaded('pcntl') || ! extension_loaded('posix')) {
            $this->markTestSkipped('pcntl and posix extensions are required to test SIGTERM handling.');
        }

        $client = new FakeMqttClient;
        $client->maxLoopIterations = 5;
        $client->registerLoopEventHandler(static function (): void {
            posix_kill(posix_getpid(), SIGTERM);
        });

        MQTT::shouldReceive('connection')
            ->once()
            ->with('listener')
            ->andReturn($client);

        Signals::resolveAvailabilityUsing(static fn (): bool => true);

        try {
            $this->artisan('mqtt:listen')->assertExitCode(0);
        } finally {
            $app = $this->app;
            Signals::resolveAvailabilityUsing(
                static fn (): bool => $app->runningInConsole()
                    && ! $app->runningUnitTests()
                    && extension_loaded('pcntl'),
            );
        }

        $this->assertSame(1, $client->loopIterations);
        $this->assertTrue($client->disconnected);
    }

    public function test_it_dispatches_inbound_messages_through_subscription_callbacks_into_real_handlers(): void
    {
        $client = new FakeMqttClient;

        MQTT::shouldReceive('connection')
            ->once()
            ->with('listener')
            ->andReturn($client);

        $lockerBank = LockerBankFactory::new()->create([
            'connection_status' => 'unknown',
            'last_heartbeat_at' => null,
        ]);

        $this->artisan('mqtt:listen')->assertExitCode(0);

        $timestamp = now()->toIso8601String();

        $client->dispatchInboundMessage(
            "locker/{$lockerBank->id}/state/heartbeat",
            (string) json_encode([
                'message_id' => '55555555-5555-5555-5555-555555555555',
                'timestamp' => $timestamp,
                'uptime_seconds' => 42,
            ]),
        );

        $lockerBank->refresh();

        $this->assertSame('online', $lockerBank->connection_status);
        $this->assertNotNull($lockerBank->last_heartbeat_at);
    }

    public function test_it_registers_a_loop_heartbeat_and_throttles_writes_within_the_configured_interval(): void
    {
        config()->set('mqtt-client.heartbeat.interval', 10);

        $client = new FakeMqttClient;

        MQTT::shouldReceive('connection')
            ->once()
            ->with('listener')
            ->andReturn($client);

        Cache::forget($this->heartbeatCacheKey);

        $this->artisan('mqtt:listen')->assertExitCode(0);

        $this->assertTrue(Cache::has($this->heartbeatCacheKey));
        $this->artisan('mqtt:health')->assertExitCode(0);

        Cache::forget($this->heartbeatCacheKey);

        $client->fireLoopEventHandlers();

        $this->assertFalse(Cache::has($this->heartbeatCacheKey));
    }

    public function test_it_returns_failure_when_the_listener_connection_cannot_be_opened(): void
    {
        MQTT::shouldReceive('connection')
            ->once()
            ->with('listener')
            ->andThrow(new RuntimeException('broker unreachable'));

        $this->artisan('mqtt:listen')
            ->expectsOutputToContain('An error occurred: broker unreachable')
            ->assertExitCode(1);
    }
}
