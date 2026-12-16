<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Marmanik\AzureServiceBus\Queue\AzureServiceBusJob;
use Marmanik\AzureServiceBus\Queue\AzureServiceBusQueue;

it('registers the azure-service-bus queue connector', function () {
    $manager = app(QueueManager::class);

    config()->set('queue.connections.azure-test', [
        'driver' => 'azure-service-bus',
        'queue' => 'test-queue',
        'namespace' => 'test-namespace',
        'sas_key_name' => 'TestKeyName',
        'sas_key' => 'dGVzdC1rZXktdmFsdWU=',
    ]);

    $connection = $manager->connection('azure-test');
    expect($connection)->toBeInstanceOf(AzureServiceBusQueue::class);
});

it('pushes a job to the queue', function () {
    Http::fake([
        'https://test-namespace.servicebus.windows.net/test-queue/messages' => Http::response('', 201),
    ]);

    config()->set('queue.connections.azure-push-test', [
        'driver' => 'azure-service-bus',
        'queue' => 'test-queue',
        'namespace' => 'test-namespace',
        'sas_key_name' => 'TestKeyName',
        'sas_key' => 'dGVzdC1rZXktdmFsdWU=',
    ]);

    $manager = app(QueueManager::class);
    $queue = $manager->connection('azure-push-test');
    $queue->pushRaw('{"test":"payload"}', 'test-queue');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'test-queue/messages'));
});

it('pops a job from the queue', function () {
    Http::fake([
        'https://test-namespace.servicebus.windows.net/test-queue/messages/head*' => Http::response(
            '{"job":"App\\Jobs\\TestJob","data":{},"uuid":"test-uuid"}',
            200,
            ['BrokerProperties' => '{"MessageId":"msg-pop-1","LockToken":"lock-pop-1","DeliveryCount":1}'],
        ),
    ]);

    config()->set('queue.connections.azure-pop-test', [
        'driver' => 'azure-service-bus',
        'queue' => 'test-queue',
        'namespace' => 'test-namespace',
        'sas_key_name' => 'TestKeyName',
        'sas_key' => 'dGVzdC1rZXktdmFsdWU=',
    ]);

    $manager = app(QueueManager::class);
    $queue = $manager->connection('azure-pop-test');
    $job = $queue->pop('test-queue');

    expect($job)->toBeInstanceOf(AzureServiceBusJob::class)
        ->and($job->getJobId())->toBe('msg-pop-1');
});

it('reports pending, delayed and reserved sizes', function () {
    Http::fake([
        'https://test-namespace.servicebus.windows.net/test-queue' => Http::response(
            '<entry xmlns="http://www.w3.org/2005/Atom"><content type="application/xml">'
            .'<QueueDescription xmlns="http://schemas.microsoft.com/netservices/2010/10/servicebus/connect">'
            .'<MessageCount>10</MessageCount>'
            .'<CountDetails xmlns:d2p1="http://schemas.microsoft.com/netservices/2011/06/servicebus">'
            .'<d2p1:ActiveMessageCount>5</d2p1:ActiveMessageCount>'
            .'<d2p1:DeadLetterMessageCount>2</d2p1:DeadLetterMessageCount>'
            .'<d2p1:ScheduledMessageCount>3</d2p1:ScheduledMessageCount>'
            .'</CountDetails>'
            .'</QueueDescription></content></entry>',
            200,
        ),
    ]);

    config()->set('queue.connections.azure-size-test', [
        'driver' => 'azure-service-bus',
        'queue' => 'test-queue',
        'namespace' => 'test-namespace',
        'sas_key_name' => 'TestKeyName',
        'sas_key' => 'dGVzdC1rZXktdmFsdWU=',
    ]);

    $queue = app(QueueManager::class)->connection('azure-size-test');

    expect($queue->size())->toBe(5)
        ->and($queue->pendingSize())->toBe(5)
        ->and($queue->delayedSize())->toBe(3)
        ->and($queue->reservedSize())->toBe(0)
        ->and($queue->creationTimeOfOldestPendingJob())->toBeNull();
});

function azureConnection(string $name, array $overrides = []): AzureServiceBusQueue
{
    config()->set("queue.connections.{$name}", array_merge([
        'driver' => 'azure-service-bus',
        'queue' => 'test-queue',
        'namespace' => 'test-namespace',
        'sas_key_name' => 'TestKeyName',
        'sas_key' => 'dGVzdC1rZXktdmFsdWU=',
    ], $overrides));

    return app(QueueManager::class)->connection($name);
}

function sentBrokerProperties(Request $request): array
{
    return json_decode($request->header('BrokerProperties')[0], true);
}

it('pushes a raw non-JSON payload with a generated message id', function () {
    Http::fake(['*' => Http::response('', 201)]);

    $id = azureConnection('azure-raw-test')->pushRaw('plain text', 'test-queue');

    expect(Str::isUuid($id))->toBeTrue();
    Http::assertSent(fn (Request $request) => sentBrokerProperties($request)['MessageId'] === $id);
});

it('schedules delayed jobs in UTC regardless of the app timezone', function () {
    Http::fake(['*' => Http::response('', 201)]);
    $originalTz = date_default_timezone_get();
    date_default_timezone_set('Europe/Athens');
    Carbon::setTestNow(Carbon::create(2026, 1, 1, 10, 0, 0, 'UTC'));

    try {
        azureConnection('azure-later-test')->later(600, 'App\Jobs\Foo', [], 'test-queue');

        Http::assertSent(fn (Request $request) => sentBrokerProperties($request)['ScheduledEnqueueTimeUtc']
            === 'Thu, 01 Jan 2026 10:10:00 GMT');
    } finally {
        Carbon::setTestNow();
        date_default_timezone_set($originalTz);
    }
});

it('uses the queue connection timeout when configured with a connection string', function () {
    $timeouts = [];
    Http::fake(function ($request, $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'];

        return Http::response('', 201);
    });

    azureConnection('azure-cs-test', [
        'namespace' => null,
        'connection_string' => 'Endpoint=sb://test-namespace.servicebus.windows.net/;SharedAccessKeyName=Key;SharedAccessKey=abc=',
        'timeout' => 12,
    ])->pushRaw('{}', 'test-queue');

    expect($timeouts)->toBe([12]);
});

it('uses the queue connection timeout when credentials come from the package config', function () {
    $timeouts = [];
    Http::fake(function ($request, $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'];

        return Http::response('', 201);
    });

    azureConnection('azure-pkg-test', [
        'namespace' => null,
        'sas_key_name' => null,
        'sas_key' => null,
        'timeout' => 90,
    ])->pushRaw('{}', 'test-queue');

    expect($timeouts)->toBe([90]);
});

it('chooses the message id from uuid, then id, ignoring unusable values', function (string $payload, ?string $expected) {
    Http::fake(['*' => Http::response('', 201)]);

    $id = azureConnection('azure-id-test')->pushRaw($payload, 'test-queue');

    $expected === null
        ? expect(Str::isUuid($id))->toBeTrue()
        : expect($id)->toBe($expected);
})->with([
    'uuid' => ['{"uuid":"u-1","id":"abc"}', 'u-1'],
    'empty uuid falls back to id' => ['{"uuid":"","id":"abc"}', 'abc'],
    'integer id' => ['{"id":7}', '7'],
    'array uuid is ignored' => ['{"uuid":[1]}', null],
]);

it('completes and abandons popped jobs through the lock location', function (string $action, string $httpMethod) {
    $location = 'https://test-namespace.servicebus.windows.net/test-queue/messages/42/lock-1';
    Http::preventStrayRequests();
    Http::fake([
        'https://test-namespace.servicebus.windows.net/test-queue/messages/head*' => Http::response('{"foreign":true}', 201, [
            'Location' => $location,
            'BrokerProperties' => '{"SequenceNumber":42,"LockToken":"lock-1","DeliveryCount":1}',
        ]),
        $location => Http::response('', 200),
    ]);

    $job = azureConnection('azure-settle-test')->pop('test-queue');
    $action === 'delete' ? $job->delete() : $job->release();

    Http::assertSent(fn (Request $request) => $request->url() === $location && $request->method() === $httpMethod);
})->with([
    'delete' => ['delete', 'DELETE'],
    'release' => ['release', 'PUT'],
]);
