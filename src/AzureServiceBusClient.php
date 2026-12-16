<?php

declare(strict_types=1);

namespace Marmanik\AzureServiceBus;

use GuzzleHttp\Exception\ConnectException;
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

    /**
     * Build a client from the package config. $options (tokenTtl, timeout,
     * retries, retryDelayMs) override the matching config values, so a queue
     * connection can tune them while sharing the package credentials.
     *
     * @param  array{tokenTtl?: int, timeout?: int, retries?: int, retryDelayMs?: int}  $options
     */
    public static function fromConfig(array $options = []): self
    {
        $options = array_merge([
            'tokenTtl' => (int) config('azure-service-bus.sas_token_ttl', 3600),
            'timeout' => (int) config('azure-service-bus.timeout', 30),
            'retries' => (int) config('azure-service-bus.retries', 3),
            'retryDelayMs' => (int) config('azure-service-bus.retry_delay_ms', 1000),
        ], array_intersect_key($options, array_flip(['tokenTtl', 'timeout', 'retries', 'retryDelayMs'])));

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

    /**
     * Destructive read. Never retried after the request may have reached
     * Azure: a lost response would otherwise delete one message and return
     * the next.
     */
    public function receiveAndDelete(string $queue, int $timeout = 30): ?ReceivedMessage
    {
        $url = "{$this->baseUrl}/{$queue}/messages/head?timeout={$timeout}";

        return $this->receive($queue, $this->guard(
            fn () => $this->httpClient($this->longPollTimeout($timeout))->delete($url),
        ));
    }

    public function peekLock(string $queue, int $timeout = 30): ?ReceivedMessage
    {
        $url = "{$this->baseUrl}/{$queue}/messages/head?timeout={$timeout}";

        // A repeated peek-lock only locks another message; the first one is
        // released when its lock expires, so retrying is safe.
        return $this->receive($queue, $this->guard(
            fn () => $this->httpClient($this->longPollTimeout($timeout), safeToRepeat: true)->post($url, []),
        ));
    }

    public function completeMessage(string $queue, string $messageId, string $lockToken): void
    {
        $this->settle('DELETE', $this->lockedMessageUrl($queue, $messageId, $lockToken))
            ?: throw AzureServiceBusException::deleteFailed($queue, $messageId, $lockToken);
    }

    public function abandonMessage(string $queue, string $messageId, string $lockToken): void
    {
        $this->settle('PUT', $this->lockedMessageUrl($queue, $messageId, $lockToken))
            ?: throw AzureServiceBusException::abandonFailed($queue, $messageId, $lockToken);
    }

    /**
     * Complete a received message using Azure's own lock URL (its `Location`),
     * falling back to MessageId / SequenceNumber when there is none. Works for
     * messages without a MessageId, which the explicit-id form cannot address.
     *
     * @param  string  $entityPath  Queue name, or "{topic}/subscriptions/{sub}".
     */
    public function completeReceivedMessage(string $entityPath, ReceivedMessage $message): void
    {
        $this->settle('DELETE', $this->receivedMessageUrl($entityPath, $message))
            ?: throw AzureServiceBusException::deleteFailed($entityPath, $this->messageReference($message), $message->getLockToken());
    }

    /**
     * Abandon a received message using Azure's own lock URL; see
     * completeReceivedMessage().
     *
     * @param  string  $entityPath  Queue name, or "{topic}/subscriptions/{sub}".
     */
    public function abandonReceivedMessage(string $entityPath, ReceivedMessage $message): void
    {
        $this->settle('PUT', $this->receivedMessageUrl($entityPath, $message))
            ?: throw AzureServiceBusException::abandonFailed($entityPath, $this->messageReference($message), $message->getLockToken());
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
        if ($location === null || ! $this->isOwnUrl($location)) {
            throw AzureServiceBusException::invalidLockLocation();
        }

        $response = $this->guard(fn () => $this->httpClient(safeToRepeat: true)->send('POST', $location));

        if (! $response->successful()) {
            throw AzureServiceBusException::renewLockFailed($location);
        }
    }

    public function receiveFromSubscription(string $topic, string $sub, int $timeout = 30): ?ReceivedMessage
    {
        $url = "{$this->baseUrl}/{$topic}/subscriptions/{$sub}/messages/head?timeout={$timeout}";

        return $this->receive("{$topic}/subscriptions/{$sub}", $this->guard(
            fn () => $this->httpClient($this->longPollTimeout($timeout), safeToRepeat: true)->post($url, []),
        ));
    }

    public function completeSubscriptionMessage(string $topic, string $sub, string $msgId, string $lockToken): void
    {
        $this->settle('DELETE', $this->lockedMessageUrl("{$topic}/subscriptions/{$sub}", $msgId, $lockToken))
            ?: throw AzureServiceBusException::deleteFailed("{$topic}/subscriptions/{$sub}", $msgId, $lockToken);
    }

    public function abandonSubscriptionMessage(string $topic, string $sub, string $msgId, string $lockToken): void
    {
        $this->settle('PUT', $this->lockedMessageUrl("{$topic}/subscriptions/{$sub}", $msgId, $lockToken))
            ?: throw AzureServiceBusException::abandonFailed("{$topic}/subscriptions/{$sub}", $msgId, $lockToken);
    }

    /**
     * Complete (DELETE) or abandon (PUT) a locked message. Not safe to repeat:
     * a second call after a lost response fails because the lock is gone.
     */
    private function settle(string $method, string $url): bool
    {
        return $this->guard(fn () => $this->httpClient()->send($method, $url))->successful();
    }

    private function receivedMessageUrl(string $entityPath, ReceivedMessage $message): string
    {
        $location = $message->getLockLocation();

        if ($location !== null && $this->isOwnUrl($location)) {
            return $location;
        }

        return $this->lockedMessageUrl($entityPath, $this->messageReference($message), $message->getLockToken());
    }

    private function messageReference(ReceivedMessage $message): string
    {
        return $message->getMessageId() ?? (string) ($message->getSequenceNumber() ?? '');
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
        $response = $this->guard(fn () => $this->httpClient(safeToRepeat: true)->get("{$this->baseUrl}/{$queue}"));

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

        $response = $this->guard(fn () => $this->httpClient()
            ->withHeaders($headers)
            ->withBody($message->getBody(), $message->getContentType())
            ->post($url));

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
    private function httpClient(?int $timeout = null, bool $safeToRepeat = false): PendingRequest
    {
        $token = $this->tokenGenerator->generate($this->baseUrl);

        return Http::withHeaders(['Authorization' => $token])
            ->timeout($timeout ?? $this->timeout)
            ->retry(
                // `retries` counts retries; Laravel counts total attempts.
                max(0, $this->retries) + 1,
                $this->retryDelayMs,
                fn (?Throwable $e) => self::isRetryable($e, $safeToRepeat),
                throw: false,
            );
    }

    /**
     * Run a request and surface transport failures as AzureServiceBusException,
     * so callers only ever have to catch the package's own exception type.
     *
     * @param  \Closure(): Response  $request
     */
    private function guard(\Closure $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $e) {
            throw AzureServiceBusException::connectionFailed($e->getMessage(), $e);
        }
    }

    /**
     * @param  bool  $safeToRepeat  True when running the request twice has no
     *                              extra effect (reads, peek-lock receives, lock
     *                              renewal). Otherwise a connection error is only
     *                              retried when the request never reached Azure.
     */
    private static function isRetryable(?Throwable $e, bool $safeToRepeat): bool
    {
        if ($e instanceof ConnectionException) {
            return $safeToRepeat || self::failedBeforeSending($e);
        }

        return $e instanceof RequestException
            && in_array($e->response->status(), self::RETRYABLE_STATUSES, true);
    }

    /**
     * True when the connection failed before the request was sent (DNS, TCP
     * connect, TLS handshake, connect timeout). A read timeout is excluded:
     * Azure may already have enqueued, deleted or completed the message.
     */
    private static function failedBeforeSending(ConnectionException $e): bool
    {
        $previous = $e->getPrevious();
        $errno = $previous instanceof ConnectException && method_exists($previous, 'getHandlerContext')
            ? ($previous->getHandlerContext()['errno'] ?? null)
            : null;

        if ($errno === null && preg_match('/cURL error (\d+)/', $e->getMessage(), $matches)) {
            $errno = (int) $matches[1];
        }

        // 6: resolve host, 7: connect, 35: TLS handshake.
        if (in_array($errno, [6, 7, 35], true)) {
            return true;
        }

        // 28 covers both connect and transfer timeouts; only the first is safe.
        return $errno === 28 && str_contains($e->getMessage(), 'Connection timed out');
    }

    /**
     * True when $url points at this client's namespace over HTTPS, so the SAS
     * token may be sent to it. Host is compared case-insensitively and an
     * explicit default port (443) is accepted.
     */
    private function isOwnUrl(string $url): bool
    {
        $parts = parse_url($url);

        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https') {
            return false;
        }

        return strcasecmp($parts['host'] ?? '', self::hostFor($this->namespace)) === 0
            && in_array($parts['port'] ?? 443, [443], true);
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
