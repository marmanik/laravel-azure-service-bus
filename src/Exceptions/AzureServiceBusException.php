<?php

declare(strict_types=1);

namespace Marmanik\AzureServiceBus\Exceptions;

use Exception;

class AzureServiceBusException extends Exception
{
    public static function connectionFailed(string $reason, ?\Throwable $previous = null): self
    {
        return new self("Azure Service Bus connection failed: {$reason}", 0, $previous);
    }

    public static function sendFailed(string $queue, int $statusCode, string $body): self
    {
        return new self("Failed to send message to '{$queue}'. HTTP {$statusCode}: {$body}");
    }

    public static function receiveFailed(string $queue, int $statusCode, string $body): self
    {
        return new self("Failed to receive message from '{$queue}'. HTTP {$statusCode}: {$body}");
    }

    public static function deleteFailed(string $queue, string $messageId, string $lockToken): self
    {
        return new self("Failed to delete message '{$messageId}' with lock '{$lockToken}' from '{$queue}'");
    }

    public static function abandonFailed(string $queue, string $messageId, string $lockToken): self
    {
        return new self("Failed to abandon message '{$messageId}' with lock '{$lockToken}' on '{$queue}'");
    }

    public static function renewLockFailed(string $location): self
    {
        return new self("Failed to renew message lock at '{$location}'");
    }

    public static function invalidLockLocation(): self
    {
        return new self('Cannot renew lock: the message must have an HTTPS Location URL in the configured Service Bus namespace.');
    }

    public static function missingConfiguration(string $key): self
    {
        return new self("Missing Azure Service Bus configuration: '{$key}'");
    }
}
