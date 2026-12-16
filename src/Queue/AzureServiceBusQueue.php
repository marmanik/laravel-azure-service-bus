<?php

declare(strict_types=1);

namespace Marmanik\AzureServiceBus\Queue;

use Carbon\Carbon;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Queue\Queue;
use Illuminate\Support\Str;
use Marmanik\AzureServiceBus\AzureServiceBusClient;
use Marmanik\AzureServiceBus\ServiceBusMessage;

class AzureServiceBusQueue extends Queue implements QueueContract
{
    public function __construct(
        private readonly AzureServiceBusClient $client,
        private readonly string $defaultQueue = 'default',
    ) {}

    public function size($queue = null): int
    {
        return $this->client->getMessageCount($this->getQueue($queue));
    }

    public function pendingSize($queue = null): int
    {
        return $this->client->getMessageCount($this->getQueue($queue));
    }

    public function delayedSize($queue = null): int
    {
        return $this->client->getScheduledMessageCount($this->getQueue($queue));
    }

    public function reservedSize($queue = null): int
    {
        // Azure Service Bus does not expose a count of locked messages
        return 0;
    }

    public function creationTimeOfOldestPendingJob($queue = null): ?int
    {
        // Not supported by Azure Service Bus
        return null;
    }

    public function push($job, $data = '', $queue = null): mixed
    {
        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $this->getQueue($queue), $data),
            $queue,
            null,
            fn ($payload, $queue) => $this->pushRaw($payload, $queue),
        );
    }

    public function pushRaw($payload, $queue = null, array $options = []): mixed
    {
        $messageId = $this->messageIdFor($payload);

        $message = ServiceBusMessage::create($payload)
            ->withMessageId($messageId);

        $this->client->sendToQueue($this->getQueue($queue), $message);

        return $messageId;
    }

    public function later($delay, $job, $data = '', $queue = null): mixed
    {
        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $this->getQueue($queue), $data),
            $queue,
            $delay,
            fn ($payload, $queue) => $this->pushDelayed($delay, $payload, $this->getQueue($queue)),
        );
    }

    public function pop($queue = null): ?AzureServiceBusJob
    {
        $queueName = $this->getQueue($queue);
        $received = $this->client->peekLock($queueName);

        if ($received === null) {
            return null;
        }

        return new AzureServiceBusJob(
            container: $this->container,
            client: $this->client,
            receivedMessage: $received,
            connectionName: $this->connectionName,
            queue: $queueName,
        );
    }

    protected function getQueue(?string $queue): string
    {
        return $queue ?? $this->defaultQueue;
    }

    private function pushDelayed(mixed $delay, string $payload, string $queue): mixed
    {
        $messageId = $this->messageIdFor($payload);

        $availableAt = $this->availableAt($delay);
        $scheduledTime = Carbon::createFromTimestamp($availableAt, 'UTC');

        $message = ServiceBusMessage::create($payload)
            ->withMessageId($messageId)
            ->withScheduledEnqueueTime($scheduledTime);

        $this->client->sendToQueue($queue, $message);

        return $messageId;
    }

    /**
     * Use the Laravel payload's UUID as the Service Bus MessageId so the two
     * correlate (and duplicate detection works); fall back to a new UUID for
     * raw payloads that are not Laravel job JSON.
     */
    private function messageIdFor(string $payload): string
    {
        $decoded = json_decode($payload, true);

        if (is_array($decoded)) {
            foreach (['uuid', 'id'] as $key) {
                $value = $decoded[$key] ?? null;

                if ((is_string($value) && $value !== '') || is_int($value)) {
                    return (string) $value;
                }
            }
        }

        return (string) Str::uuid();
    }
}
