<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mqtt\Handlers\AbstractInboundMqttHandler;
use App\Mqtt\Handlers\CommandResponseHandler;
use App\Mqtt\Handlers\CompartmentSnapshotHandler;
use App\Mqtt\Handlers\DeviceEventHandler;
use App\Mqtt\Handlers\LockerConnectionStateHandler;
use App\Mqtt\Handlers\LockerHeartbeatHandler;
use App\Mqtt\Handlers\RegistrationHandler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PhpMqtt\Client\Contracts\MqttClient;
use PhpMqtt\Client\Facades\MQTT;

class MqttListen extends Command
{
    /**
     * php-mqtt/client polls its non-blocking socket and sleeps between idle
     * iterations. Its default loop() sleeps 100 ms, which adds up to 100 ms
     * latency to every inbound command response and device event.
     */
    private const LOOP_SLEEP_MICROSECONDS = 10_000;

    /** @var string */
    protected $signature = 'mqtt:listen';

    /** @var string */
    protected $description = 'Starts a long-running process to listen for MQTT messages.';

    private bool $shouldStop = false;

    public function __construct(
        private readonly RegistrationHandler $registrationHandler,
        private readonly LockerHeartbeatHandler $lockerHeartbeatHandler,
        private readonly CompartmentSnapshotHandler $compartmentSnapshotHandler,
        private readonly LockerConnectionStateHandler $lockerConnectionStateHandler,
        private readonly CommandResponseHandler $commandResponseHandler,
        private readonly DeviceEventHandler $deviceEventHandler,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info('Starting MQTT listener...');
        Log::info('Starting MQTT listener...');

        try {
            $mqtt = MQTT::connection('listener');

            foreach ($this->handlers() as $handler) {
                $this->subscribe($mqtt, $handler);
            }

            $this->registerHeartbeat($mqtt);
            $this->shouldStop = false;
            $this->installSignalHandlers();

            $loopStartedAt = microtime(true);

            while (! $this->shouldStop) {
                $mqtt->loopOnce($loopStartedAt, true, self::LOOP_SLEEP_MICROSECONDS);
            }

            if ($mqtt->isConnected()) {
                $mqtt->disconnect();
            }

            return Command::SUCCESS;
        } catch (\Exception $e) {
            $this->error('An error occurred: '.$e->getMessage());

            return Command::FAILURE;
        }
    }

    private function installSignalHandlers(): void
    {
        if (! function_exists('pcntl_async_signals') || ! function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);

        $stop = function (): void {
            $this->shouldStop = true;
        };

        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
    }

    /**
     * Emit a liveness pulse on each loop iteration (throttled), so mqtt:health
     * can detect a wedged-but-running listener.
     */
    private function registerHeartbeat(MqttClient $mqtt): void
    {
        $key = (string) config('mqtt-client.heartbeat.cache_key');
        $interval = (int) config('mqtt-client.heartbeat.interval');
        $lastBeat = 0.0;

        $mqtt->registerLoopEventHandler(function () use ($key, $interval, &$lastBeat): void {
            $now = microtime(true);
            if ($now - $lastBeat >= $interval) {
                Cache::put($key, time(), now()->addMinute());
                $lastBeat = $now;
            }
        });
    }

    /**
     * @return array<int, AbstractInboundMqttHandler>
     */
    private function handlers(): array
    {
        return [
            $this->registrationHandler,
            $this->lockerHeartbeatHandler,
            $this->compartmentSnapshotHandler,
            $this->lockerConnectionStateHandler,
            $this->commandResponseHandler,
            $this->deviceEventHandler,
        ];
    }

    private function subscribe(
        MqttClient $mqtt,
        AbstractInboundMqttHandler $handler,
    ): void {
        $this->info('Subscribing to: '.$handler->topicPattern());

        $mqtt->subscribe(
            $handler->topicPattern(),
            static fn (string $topic, string $message) => $handler->handleMessage($topic, $message),
            1,
        );
    }
}
