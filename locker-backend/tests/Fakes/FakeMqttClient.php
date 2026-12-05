<?php

declare(strict_types=1);

namespace Tests\Fakes;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\MqttClient;

class FakeMqttClient implements MqttClient
{
    /** @var array<int, array{topic: string, payload: string, qos: int, retain: bool}> */
    public array $published = [];

    /** @var array<int, array{topic: string, callback: ?callable, qos: int}> */
    public array $subscriptions = [];

    /** @var array<int, \Closure> */
    private array $loopEventHandlers = [];

    public ?bool $lastLoopAllowSleep = null;

    public ?int $lastLoopSleepMicroseconds = null;

    public int $loopIterations = 0;

    public ?int $maxLoopIterations = 1;

    public bool $disconnected = false;

    private bool $connected = true;

    public function connect(?ConnectionSettings $settings = null, bool $useCleanSession = false): void
    {
        $this->connected = true;
    }

    public function disconnect(): void
    {
        $this->disconnected = true;
        $this->connected = false;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function publish(string $topic, string $message, int $qualityOfService = 0, bool $retain = false): void
    {
        $this->published[] = [
            'topic' => $topic,
            'payload' => $message,
            'qos' => $qualityOfService,
            'retain' => $retain,
        ];
    }

    public function subscribe(string $topicFilter, ?callable $callback = null, int $qualityOfService = 0): void
    {
        $this->subscriptions[] = [
            'topic' => $topicFilter,
            'callback' => $callback,
            'qos' => $qualityOfService,
        ];
    }

    public function unsubscribe(string $topicFilter): void {}

    public function interrupt(): void {}

    public function loop(bool $allowSleep = true, bool $exitWhenQueuesEmpty = false, ?int $queueWaitLimit = null): void
    {
        $this->lastLoopAllowSleep = $allowSleep;
        $this->fireLoopEventHandlers();
    }

    /**
     * Invoke registered loop event handlers, as the real client would on each iteration.
     */
    public function fireLoopEventHandlers(int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            foreach ($this->loopEventHandlers as $handler) {
                $handler($this, 0.0);
            }
        }
    }

    /**
     * Deliver an inbound message to every subscription whose filter matches the topic.
     */
    public function dispatchInboundMessage(string $topic, string $message): void
    {
        foreach ($this->subscriptions as $subscription) {
            $callback = $subscription['callback'];
            if ($callback === null) {
                continue;
            }

            if ($this->topicMatches($subscription['topic'], $topic)) {
                $callback($topic, $message);
            }
        }
    }

    private function topicMatches(string $filter, string $topic): bool
    {
        $regex = preg_quote($filter, '/');
        $regex = str_replace(['\+', '\#'], ['[^/]+', '.+'], $regex);

        return (bool) preg_match('#^'.$regex.'$#', $topic);
    }

    public function loopOnce(float $loopStartedAt, bool $allowSleep = false, int $sleepMicroseconds = 100000): void
    {
        $this->lastLoopAllowSleep = $allowSleep;
        $this->lastLoopSleepMicroseconds = $sleepMicroseconds;
        $this->loopIterations++;
        $this->fireLoopEventHandlers();

        if ($this->maxLoopIterations !== null && $this->loopIterations >= $this->maxLoopIterations) {
            $this->connected = false;
        }
    }

    public function getHost(): string
    {
        return 'localhost';
    }

    public function getPort(): int
    {
        return 1883;
    }

    public function getClientId(): string
    {
        return 'fake-client';
    }

    public function getReceivedBytes(): int
    {
        return 0;
    }

    public function getSentBytes(): int
    {
        return 0;
    }

    public function registerLoopEventHandler(\Closure $callback): MqttClient
    {
        $this->loopEventHandlers[] = $callback;

        return $this;
    }

    public function unregisterLoopEventHandler(?\Closure $callback = null): MqttClient
    {
        if ($callback === null) {
            $this->loopEventHandlers = [];

            return $this;
        }

        $this->loopEventHandlers = array_values(array_filter(
            $this->loopEventHandlers,
            static fn (\Closure $handler): bool => $handler !== $callback,
        ));

        return $this;
    }

    public function registerPublishEventHandler(\Closure $callback): MqttClient
    {
        return $this;
    }

    public function unregisterPublishEventHandler(?\Closure $callback = null): MqttClient
    {
        return $this;
    }

    public function registerMessageReceivedEventHandler(\Closure $callback): MqttClient
    {
        return $this;
    }

    public function unregisterMessageReceivedEventHandler(?\Closure $callback = null): MqttClient
    {
        return $this;
    }
}
