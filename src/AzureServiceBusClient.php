<?php

declare(strict_types=1);

namespace Marmanik\AzureServiceBus;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Marmanik\AzureServiceBus\Exceptions\AzureServiceBusException;
use Throwable;

class AzureServiceBusClient
{
    /**
     * Seconds added on top of a long-poll receive timeout so the HTTP client
     * never gives up before Azure answers an empty receive with 204.
     */
    private const LONG_POLL_GRACE_SECONDS = 10;

    /**
     * HTTP statuses Azure returns when a request was NOT processed and can be
     * safely retried (throttled / server busy).
     */
    private const RETRYABLE_STATUSES = [429, 503];

    private readonly SasTokenGenerator $tokenGenerator;

    private readonly string $baseUrl;

    /**
     * @param  string  $namespace  Either the namespace name ("my-ns", resolved to
     *                             my-ns.servicebus.windows.net) or a fully qualified
     *                             host ("my-ns.servicebus.usgovcloudapi.net").
     */
    public function __construct(
        private readonly string $namespace,
        private readonly string $sasKeyName,
        private readonly string $sasKey,
        private readonly int $tokenTtl = 3600,
        private readonly int $timeout = 30,
        private readonly int $retries = 3,
        private readonly int $retryDelayMs = 1000,
    ) {
        $this->tokenGenerator = new SasTokenGenerator($namespace, $sasKeyName, $sasKey, $tokenTtl);
        $this->baseUrl = 'https://'.self::hostFor($namespace);
    }

    public static function fromConfig(): self
    {
        $options = [
            'tokenTtl' => (int) config('azure-service-bus.sas_token_ttl', 3600),
            'timeout' => (int) config('azure-service-bus.timeout', 30),
            'retries' => (int) config('azure-service-bus.retries', 3),
            'retryDelayMs' => (int) config('azure-service-bus.retry_delay_ms', 1000),
        ];

        $connectionString = config('azure-service-bus.connection_string');

        if ($connectionString) {
            return self::fromConnectionString($connectionString, ...$options);
        }

        $namespace = config('azure-service-bus.namespace');
        if (! $namespace) {
            throw AzureServiceBusException::missingConfiguration('namespace');
        }

        $sasKeyName = config('azure-service-bus.sas_key_name');
        if (! $sasKeyName) {
            throw AzureServiceBusException::missingConfiguration('sas_key_name');
        }

        $sasKey = config('azure-service-bus.sas_key');
        if (! $sasKey) {
            throw AzureServiceBusException::missingConfiguration('sas_key');
        }

        return new self($namespace, $sasKeyName, $sasKey, ...$options);
    }

    public static function fromConnectionString(
        string $connectionString,
        int $tokenTtl = 3600,
        int $timeout = 30,
        int $retries = 3,
        int $retryDelayMs = 1000,
    ): self {
        $parsed = self::parseConnectionString($connectionString);

        return new self(
            namespace: $parsed['namespace'],
            sasKeyName: $parsed['sasKeyName'],
            sasKey: $parsed['sasKey'],
            tokenTtl: $tokenTtl,
            timeout: $timeout,
            retries: $retries,
            retryDelayMs: $retryDelayMs,
        );
    }

    /**
     * Return the number of active messages waiting in the queue.
     *
     * Calls the Azure Service Bus management REST endpoint:
     *   GET https://{namespace}.servicebus.windows.net/{queue}
     *
     * The response is an Atom XML document whose <QueueDescription> element
     * contains <MessageCountDetails> with an <d2p1:ActiveMessageCount> child
     * that reflects messages available for immediate delivery (excludes
     * scheduled, deferred, and dead-lettered messages).
     */
    public function getMessageCount(string $queue): int
    {
        $xml = $this->queueDescription($queue);

        if ($xml === null) {
            return 0;
        }

        // ActiveMessageCount — messages ready for immediate delivery,
        // falling back to the total MessageCount from the QueueDescription
        return $this->countFromDescription($xml, 'ActiveMessageCount')
            ?? $this->countFromDescription($xml, 'MessageCount')
            ?? 0;
    }

    /**
     * Get the number of scheduled (delayed) messages in a queue, read from
     * the <ScheduledMessageCount> element of the queue's <CountDetails>.
     */
    public function getScheduledMessageCount(string $queue): int
    {
        $xml = $this->queueDescription($queue);

        if ($xml === null) {
            return 0;
        }

        return $this->countFromDescription($xml, 'ScheduledMessageCount') ?? 0;
    }

    public function sendToQueue(string $queue, ServiceBusMessage $message): void
    {
        $this->sendMessage("{$this->baseUrl}/{$queue}/messages", $queue, $message);
    }

    public function sendToTopic(string $topic, ServiceBusMessage $message): void
    {
        $this->sendMessage("{$this->baseUrl}/{$topic}/messages", $topic, $message);
    }

    public function receiveAndDelete(string $queue, int $timeout = 30): ?ReceivedMessage
    {
        $url = "{$this->baseUrl}/{$queue}/messages/head?timeout={$timeout}";

        return $this->receive($queue, $this->httpClient($this->longPollTimeout($timeout))->delete($url));
    }

    public function peekLock(string $queue, int $timeout = 30): ?ReceivedMessage
    {
        $url = "{$this->baseUrl}/{$queue}/messages/head?timeout={$timeout}";

        return $this->receive($queue, $this->httpClient($this->longPollTimeout($timeout))->post($url, []));
    }

    public function completeMessage(string $queue, string $messageId, string $lockToken): void
    {
        $response = $this->httpClient()->delete($this->lockedMessageUrl($queue, $messageId, $lockToken));

        if (! $response->successful()) {
            throw AzureServiceBusException::deleteFailed($queue, $messageId, $lockToken);
        }
    }

    public function abandonMessage(string $queue, string $messageId, string $lockToken): void
    {
        $response = $this->httpClient()->put($this->lockedMessageUrl($queue, $messageId, $lockToken), []);

        if (! $response->successful()) {
            throw AzureServiceBusException::abandonFailed($queue, $messageId, $lockToken);
        }
    }

    /**
     * Extend the peek-lock on a message so long-running processing does not
     * lose the lock (and have the message redelivered) before it completes.
     * Use Azure's Location unchanged: its message reference may be a sequence
     * number rather than the application-defined MessageId.
     */
    public function renewLock(ReceivedMessage $message): void
    {
        $location = $message->getLockLocation();

        // Never send the namespace's SAS token to a different origin.
        if ($location === null || ! str_starts_with($location, $this->baseUrl.'/')) {
            throw AzureServiceBusException::invalidLockLocation();
        }

        $response = $this->httpClient()->send('POST', $location);

        if (! $response->successful()) {
            throw AzureServiceBusException::renewLockFailed($location);
        }
    }

    public function receiveFromSubscription(string $topic, string $sub, int $timeout = 30): ?ReceivedMessage
    {
        $url = "{$this->baseUrl}/{$topic}/subscriptions/{$sub}/messages/head?timeout={$timeout}";

        return $this->receive(
            "{$topic}/subscriptions/{$sub}",
            $this->httpClient($this->longPollTimeout($timeout))->post($url, []),
        );
    }

    public function completeSubscriptionMessage(string $topic, string $sub, string $msgId, string $lockToken): void
    {
        $response = $this->httpClient()->delete($this->lockedMessageUrl("{$topic}/subscriptions/{$sub}", $msgId, $lockToken));

        if (! $response->successful()) {
            throw AzureServiceBusException::deleteFailed("{$topic}/subscriptions/{$sub}", $msgId, $lockToken);
        }
    }

    public function abandonSubscriptionMessage(string $topic, string $sub, string $msgId, string $lockToken): void
    {
        $response = $this->httpClient()->put($this->lockedMessageUrl("{$topic}/subscriptions/{$sub}", $msgId, $lockToken), []);

        if (! $response->successful()) {
            throw AzureServiceBusException::abandonFailed("{$topic}/subscriptions/{$sub}", $msgId, $lockToken);
        }
    }

    private function receive(string $source, Response $response): ?ReceivedMessage
    {
        if ($response->status() === 204 || $response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            throw AzureServiceBusException::receiveFailed($source, $response->status(), $response->body());
        }

        return $this->parseResponse($response);
    }

    private function lockedMessageUrl(string $entityPath, string $messageId, string $lockToken): string
    {
        return "{$this->baseUrl}/{$entityPath}/messages/".rawurlencode($messageId).'/'.rawurlencode($lockToken);
    }

    private function longPollTimeout(int $receiveTimeout): int
    {
        return max($this->timeout, $receiveTimeout + self::LONG_POLL_GRACE_SECONDS);
    }

    private function queueDescription(string $queue): ?\SimpleXMLElement
    {
        $response = $this->httpClient()->get("{$this->baseUrl}/{$queue}");

        if (! $response->successful()) {
            return null;
        }

        $xml = @simplexml_load_string($response->body());

        return $xml === false ? null : $xml;
    }

    private function countFromDescription(\SimpleXMLElement $xml, string $element): ?int
    {
        // Matched by local name: the count details live in a different XML
        // namespace than the QueueDescription itself.
        $nodes = $xml->xpath("//*[local-name()='{$element}']");

        return ! empty($nodes) ? (int) $nodes[0] : null;
    }

    private function sendMessage(string $url, string $destination, ServiceBusMessage $message): void
    {
        $headers = ['Content-Type' => $message->getContentType()];

        $brokerProperties = $message->getBrokerProperties();
        if (! empty($brokerProperties)) {
            $headers['BrokerProperties'] = json_encode($brokerProperties);
        }

        foreach ($message->getCustomProperties() as $key => $value) {
            $headers[$key] = $value;
        }

        $response = $this->httpClient()
            ->withHeaders($headers)
            ->withBody($message->getBody(), $message->getContentType())
            ->post($url);

        if (! $response->successful()) {
            throw AzureServiceBusException::sendFailed($destination, $response->status(), $response->body());
        }
    }

    private function parseResponse(Response $response): ReceivedMessage
    {
        $brokerPropertiesHeader = $response->header('BrokerProperties');
        $brokerProperties = $brokerPropertiesHeader ? (json_decode($brokerPropertiesHeader, true) ?? []) : [];

        $lockToken = '';
        if (isset($brokerProperties['LockToken'])) {
            $lockToken = (string) $brokerProperties['LockToken'];
        } else {
            $locationHeader = $response->header('Location');
            if ($locationHeader && preg_match('/\/([^\/]+)$/', $locationHeader, $matches)) {
                $lockToken = $matches[1];
            }
        }

        $contentType = $response->header('Content-Type') ?: 'application/json';

        return new ReceivedMessage(
            body: $response->body(),
            brokerProperties: $brokerProperties,
            lockToken: $lockToken,
            contentType: $contentType,
            lockLocation: $response->header('Location') ?: null,
        );
    }

    /**
     * Only transient failures are retried: connection errors and the statuses
     * Azure uses for "request not processed" (429 throttled, 503 server busy).
     * Everything else (401, 404, 500, …) is returned immediately so the caller
     * can handle it, and is never retried — retrying a 500 on send could
     * enqueue the same message twice.
     */
    private function httpClient(?int $timeout = null): PendingRequest
    {
        $token = $this->tokenGenerator->generate($this->baseUrl);

        return Http::withHeaders(['Authorization' => $token])
            ->timeout($timeout ?? $this->timeout)
            ->retry(
                max(1, $this->retries),
                $this->retryDelayMs,
                fn (?Throwable $e) => self::isRetryable($e),
                throw: false,
            );
    }

    private static function isRetryable(?Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true;
        }

        return $e instanceof RequestException
            && in_array($e->response->status(), self::RETRYABLE_STATUSES, true);
    }

    /**
     * Resolve the namespace into a fully qualified host. A bare namespace name
     * maps to the public Azure cloud; anything containing a dot is used as-is.
     */
    public static function hostFor(string $namespace): string
    {
        return str_contains($namespace, '.') ? $namespace : "{$namespace}.servicebus.windows.net";
    }

    private static function parseConnectionString(string $connectionString): array
    {
        $parts = explode(';', $connectionString);
        $params = [];

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $segments = explode('=', $part, 2);
            if (count($segments) === 2) {
                $params[$segments[0]] = $segments[1];
            }
        }

        if (! isset($params['Endpoint'])) {
            throw AzureServiceBusException::connectionFailed('Missing Endpoint in connection string');
        }

        if (! isset($params['SharedAccessKeyName'])) {
            throw AzureServiceBusException::connectionFailed('Missing SharedAccessKeyName in connection string');
        }

        if (! isset($params['SharedAccessKey'])) {
            throw AzureServiceBusException::connectionFailed('Missing SharedAccessKey in connection string');
        }

        $endpoint = $params['Endpoint'];
        $host = parse_url($endpoint, PHP_URL_HOST) ?: $endpoint;

        // Public cloud hosts are reduced to the bare namespace name; sovereign
        // cloud hosts (usgovcloudapi.net, chinacloudapi.cn, …) are kept whole.
        $namespace = str_ends_with($host, '.servicebus.windows.net')
            ? substr($host, 0, -strlen('.servicebus.windows.net'))
            : $host;

        return [
            'namespace' => $namespace,
            'sasKeyName' => $params['SharedAccessKeyName'],
            'sasKey' => $params['SharedAccessKey'],
        ];
    }
}
