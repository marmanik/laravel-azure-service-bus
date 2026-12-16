# Changelog

All notable changes to `laravel-azure-service-bus` will be documented in this file.

## Unreleased

- Add Laravel 13 support
- Implement `pendingSize()`, `delayedSize()`, `reservedSize()` and `creationTimeOfOldestPendingJob()` on the queue driver, required by the Laravel 13 queue contract
- Add `AzureServiceBusClient::getScheduledMessageCount()`
- Fix `getMessageCount()` returning the total message count instead of the active message count
- Fix HTTP failures surfacing as `Illuminate\Http\Client\RequestException` instead of `AzureServiceBusException`; `peekLock()`/`receiveAndDelete()` now return `null` on 404 and `getMessageCount()` returns 0 on failure as intended
- Only retry transient failures (connection errors, HTTP 429 and 503); 4xx and 500 responses are no longer retried, which prevents duplicate sends
- Fix `withScheduledEnqueueTime()` ignoring the timezone of the given date; it is now converted to UTC
- Fix long-poll receives timing out client-side before Azure answers an empty queue: the HTTP timeout is now the receive timeout plus 10 seconds
- Fix `timeout`, `retries`, `retry_delay_ms` and `sas_token_ttl` being ignored when connecting with a connection string
- Support sovereign cloud endpoints (e.g. `*.servicebus.usgovcloudapi.net`) from the connection string, or by passing a fully qualified host as `namespace`
- Fix a PHP warning when calling `pushRaw()` with a non-JSON payload
- Add `renewLock()` and `abandonSubscriptionMessage()` to the client, plus `abandonFailed` / `renewLockFailed` exceptions
- Renew locks with `renewLock(ReceivedMessage $message)` using Azure's original `Location` URL, preserved by `ReceivedMessage::getLockLocation()`, instead of reconstructing it from `MessageId`
- Run CI on the `master` branch

## 1.0.0 - 2024-01-01

- Initial release
