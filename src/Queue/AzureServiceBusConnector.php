<?php

declare(strict_types=1);

namespace Marmanik\AzureServiceBus\Queue;

use Illuminate\Queue\Connectors\ConnectorInterface;
use Marmanik\AzureServiceBus\AzureServiceBusClient;

class AzureServiceBusConnector implements ConnectorInterface
{
    public function connect(array $config): AzureServiceBusQueue
    {
        $connectionString = $config['connection_string'] ?? null;

        $options = [
            'tokenTtl' => (int) ($config['sas_token_ttl'] ?? config('azure-service-bus.sas_token_ttl', 3600)),
            'timeout' => (int) ($config['timeout'] ?? config('azure-service-bus.timeout', 30)),
            'retries' => (int) ($config['retries'] ?? config('azure-service-bus.retries', 3)),
            'retryDelayMs' => (int) ($config['retry_delay_ms'] ?? config('azure-service-bus.retry_delay_ms', 1000)),
        ];

        if ($connectionString) {
            $client = AzureServiceBusClient::fromConnectionString($connectionString, ...$options);
        } elseif (isset($config['namespace'], $config['sas_key_name'], $config['sas_key'])) {
            $client = new AzureServiceBusClient(
                $config['namespace'],
                $config['sas_key_name'],
                $config['sas_key'],
                ...$options,
            );
        } else {
            $client = AzureServiceBusClient::fromConfig($options);
        }

        $defaultQueue = $config['queue'] ?? config('azure-service-bus.default_queue', 'default');

        return new AzureServiceBusQueue($client, $defaultQueue);
    }
}
