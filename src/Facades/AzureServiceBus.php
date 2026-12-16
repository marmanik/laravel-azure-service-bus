<?php

declare(strict_types=1);

namespace Marmanik\AzureServiceBus\Facades;

use Illuminate\Support\Facades\Facade;
use Marmanik\AzureServiceBus\AzureServiceBusClient;
use Marmanik\AzureServiceBus\ReceivedMessage;
use Marmanik\AzureServiceBus\ServiceBusMessage;

/**
 * @method static void sendToQueue(string $queue, ServiceBusMessage $message)
 * @method static void sendToTopic(string $topic, ServiceBusMessage $message)
 * @method static ReceivedMessage|null receiveAndDelete(string $queue, int $timeout = 30)
 * @method static ReceivedMessage|null peekLock(string $queue, int $timeout = 30)
 * @method static void completeMessage(string $queue, string $messageId, string $lockToken)
 * @method static void abandonMessage(string $queue, string $messageId, string $lockToken)
 * @method static void completeReceivedMessage(string $entityPath, ReceivedMessage $message)
 * @method static void abandonReceivedMessage(string $entityPath, ReceivedMessage $message)
 * @method static ReceivedMessage|null receiveFromSubscription(string $topic, string $sub, int $timeout = 30)
 * @method static void renewLock(ReceivedMessage $message)
 * @method static int getMessageCount(string $queue)
 * @method static int getScheduledMessageCount(string $queue)
 * @method static void completeSubscriptionMessage(string $topic, string $sub, string $msgId, string $lockToken)
 * @method static void abandonSubscriptionMessage(string $topic, string $sub, string $msgId, string $lockToken)
 *
 * @see AzureServiceBusClient
 */
class AzureServiceBus extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return AzureServiceBusClient::class;
    }
}
