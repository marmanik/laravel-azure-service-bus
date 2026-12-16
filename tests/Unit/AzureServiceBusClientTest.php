<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Marmanik\AzureServiceBus\AzureServiceBusClient;
use Marmanik\AzureServiceBus\Exceptions\AzureServiceBusException;
use Marmanik\AzureServiceBus\ReceivedMessage;
use Marmanik\AzureServiceBus\ServiceBusMessage;

it('builds from connection string', function () {
    $cs = 'Endpoint=sb://myns.servicebus.windows.net/;SharedAccessKeyName=RootManageSharedAccessKey;SharedAccessKey=abc123=';
    $client = AzureServiceBusClient::fromConnectionString($cs);
    expect($client)->toBeInstanceOf(AzureServiceBusClient::class);
});

it('throws on invalid connection string', function () {
    expect(fn () => AzureServiceBusClient::fromConnectionString('invalid'))
        ->toThrow(AzureServiceBusException::class);
});

it('sends message to queue', function () {
    Http::fake([
        'https://test-namespace.servicebus.windows.net/my-queue/messages' => Http::response('', 201),
    ]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret');
    $message = ServiceBusMessage::create('{"test":true}');

    $client->sendToQueue('my-queue', $message);

    Http::assertSent(function ($request) {
        return $request->url() === 'https://test-namespace.servicebus.windows.net/my-queue/messages'
            && $request->method() === 'POST';
    });
});

it('receives and deletes message', function () {
    Http::fake([
        'https://test-namespace.servicebus.windows.net/my-queue/messages/head*' => Http::response(
            '{"order_id":1}',
            200,
            ['BrokerProperties' => '{"MessageId":"msg-1","LockToken":"lock-1","DeliveryCount":1}'],
        ),
    ]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret');
    $received = $client->receiveAndDelete('my-queue');

    expect($received)->not->toBeNull()
        ->and($received->getMessageId())->toBe('msg-1');
});

it('peek-locks a message', function () {
    Http::fake([
        'https://test-namespace.servicebus.windows.net/my-queue/messages/head*' => Http::response(
            '{"data":"test"}',
            200,
            ['BrokerProperties' => '{"MessageId":"msg-2","LockToken":"lock-2"}'],
        ),
    ]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret');
    $received = $client->peekLock('my-queue');

    Http::assertSent(fn ($request) => $request->method() === 'POST');
    expect($received)->not->toBeNull();
});

it('returns null when queue is empty', function () {
    Http::fake([
        'https://test-namespace.servicebus.windows.net/empty-queue/messages/head*' => Http::response('', 204),
    ]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret');
    $received = $client->peekLock('empty-queue');

    expect($received)->toBeNull();
});

it('completes a message', function () {
    Http::fake([
        'https://test-namespace.servicebus.windows.net/my-queue/messages/msg-1/lock-1' => Http::response('', 200),
    ]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret');
    $client->completeMessage('my-queue', 'msg-1', 'lock-1');

    Http::assertSent(fn ($request) => $request->method() === 'DELETE');
});

it('abandons a message', function () {
    Http::fake([
        'https://test-namespace.servicebus.windows.net/my-queue/messages/msg-1/lock-1' => Http::response('', 200),
    ]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret');
    $client->abandonMessage('my-queue', 'msg-1', 'lock-1');

    Http::assertSent(fn ($request) => $request->method() === 'PUT');
});

it('throws on send failure', function () {
    Http::fake([
        'https://test-namespace.servicebus.windows.net/my-queue/messages' => Http::response('Internal Server Error', 500),
    ]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret', retries: 1);
    $message = ServiceBusMessage::create('{}');

    expect(fn () => $client->sendToQueue('my-queue', $message))
        ->toThrow(AzureServiceBusException::class);
});

it('throws AzureServiceBusException on a non-retryable send failure and does not retry it', function () {
    Http::fake(['*' => Http::response('Internal Server Error', 500)]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret', retries: 3, retryDelayMs: 0);

    expect(fn () => $client->sendToQueue('my-queue', ServiceBusMessage::create('{}')))
        ->toThrow(AzureServiceBusException::class);

    Http::assertSentCount(1);
});

it('retries a send that Azure rejected as server busy', function () {
    Http::fakeSequence()
        ->push('Server Busy', 503)
        ->push('', 201);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret', retries: 3, retryDelayMs: 0);
    $client->sendToQueue('my-queue', ServiceBusMessage::create('{}'));

    Http::assertSentCount(2);
});

it('returns null from peekLock when the queue does not exist', function () {
    Http::fake(['*' => Http::response('', 404)]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret', retries: 3, retryDelayMs: 0);

    expect($client->peekLock('missing-queue'))->toBeNull();
    Http::assertSentCount(1);
});

it('throws AzureServiceBusException when a receive is unauthorized', function () {
    Http::fake(['*' => Http::response('Unauthorized', 401)]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret', retries: 3, retryDelayMs: 0);

    expect(fn () => $client->peekLock('my-queue'))->toThrow(AzureServiceBusException::class);
});

it('returns zero message count when the queue description cannot be read', function () {
    Http::fake(['*' => Http::response('Unauthorized', 401)]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret', retries: 3, retryDelayMs: 0);

    expect($client->getMessageCount('my-queue'))->toBe(0);
    Http::assertSentCount(1);
});

it('gives long-poll receives an HTTP timeout longer than the server-side wait', function () {
    $timeouts = [];
    Http::fake(function ($request, $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'];

        return Http::response('', 204);
    });

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret', timeout: 30);
    $client->peekLock('my-queue', 30);
    $client->receiveAndDelete('my-queue', 30);
    $client->receiveFromSubscription('topic', 'sub', 30);

    expect($timeouts)->toHaveCount(3)->each->toBeGreaterThan(30);
});

it('applies timeout settings when built from a connection string', function () {
    $timeouts = [];
    Http::fake(function ($request, $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'];

        return Http::response('', 201);
    });

    $cs = 'Endpoint=sb://myns.servicebus.windows.net/;SharedAccessKeyName=Key;SharedAccessKey=abc=';
    AzureServiceBusClient::fromConnectionString($cs, timeout: 7)
        ->sendToQueue('q', ServiceBusMessage::create('{}'));

    expect($timeouts)->toBe([7]);
});

it('supports sovereign cloud endpoints from a connection string', function () {
    Http::fake(['*' => Http::response('', 201)]);

    $cs = 'Endpoint=sb://myns.servicebus.usgovcloudapi.net/;SharedAccessKeyName=Key;SharedAccessKey=abc=';
    AzureServiceBusClient::fromConnectionString($cs)->sendToQueue('q', ServiceBusMessage::create('{}'));

    Http::assertSent(fn ($request) => $request->url() === 'https://myns.servicebus.usgovcloudapi.net/q/messages');
});

it('renews the returned lock location when the message id differs from the sequence number', function (string $namespace, string $entityPath, bool $subscription) {
    $host = AzureServiceBusClient::hostFor($namespace);
    $location = "https://{$host}/{$entityPath}/messages/42/lock-1";
    Http::preventStrayRequests();
    Http::fake([
        "https://{$host}/{$entityPath}/messages/head*" => Http::response('{}', 201, [
            'Location' => $location,
            'BrokerProperties' => '{"MessageId":"business-id","SequenceNumber":42,"LockToken":"lock-1"}',
        ]),
        $location => Http::response('', 200),
    ]);

    $client = new AzureServiceBusClient($namespace, 'TestKey', 'secret');
    $received = $subscription
        ? $client->receiveFromSubscription('topic', 'sub')
        : $client->peekLock($entityPath);
    $client->renewLock($received);

    expect($received->getMessageId())->toBe('business-id')
        ->and($received->getLockLocation())->toBe($location);
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && $request->url() === $location
        && $request->body() === '');
})->with([
    'queue' => ['test-namespace', 'my-queue', false],
    'subscription' => ['test-namespace', 'topic/subscriptions/sub', true],
    'sovereign cloud' => ['test-namespace.servicebus.usgovcloudapi.net', 'my-queue', false],
]);

it('rejects renewal without a lock location in the configured namespace', function (?string $location) {
    Http::preventStrayRequests();
    Http::fake();
    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret');
    $received = new ReceivedMessage('{}', ['MessageId' => 'business-id'], 'lock-1', lockLocation: $location);

    expect(fn () => $client->renewLock($received))->toThrow(AzureServiceBusException::class);

    Http::assertNothingSent();
})->with([
    'missing location' => [null],
    'different namespace' => ['https://other-namespace.servicebus.windows.net/my-queue/messages/42/lock-1'],
    'insecure location' => ['http://test-namespace.servicebus.windows.net/my-queue/messages/42/lock-1'],
]);

it('preserves an encoded lock location unchanged', function () {
    $location = 'https://test-namespace.servicebus.windows.net/my-queue/messages/ref%2F42/lock-1?timeout=60';
    Http::preventStrayRequests();
    Http::fake([
        'https://test-namespace.servicebus.windows.net/my-queue/messages/head*' => Http::response('{}', 201, [
            'Location' => $location,
            'BrokerProperties' => '{"MessageId":"business-id","LockToken":"lock-1"}',
        ]),
        $location => Http::response('', 200),
    ]);
    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret');

    $client->renewLock($client->peekLock('my-queue'));

    Http::assertSent(fn ($request) => $request->url() === $location && $request->method() === 'POST');
});

it('throws when renewing an expired lock', function () {
    $location = 'https://test-namespace.servicebus.windows.net/my-queue/messages/42/lock-1';
    Http::fake([$location => Http::response('', 404)]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret');
    $received = new ReceivedMessage('{}', ['MessageId' => 'business-id'], 'lock-1', lockLocation: $location);

    expect(fn () => $client->renewLock($received))
        ->toThrow(AzureServiceBusException::class);
});

it('abandons a subscription message', function () {
    Http::fake([
        'https://test-namespace.servicebus.windows.net/topic/subscriptions/sub/messages/msg-1/lock-1' => Http::response('', 200),
    ]);

    $client = new AzureServiceBusClient('test-namespace', 'TestKey', 'secret');
    $client->abandonSubscriptionMessage('topic', 'sub', 'msg-1', 'lock-1');

    Http::assertSent(fn ($request) => $request->method() === 'PUT');
});
