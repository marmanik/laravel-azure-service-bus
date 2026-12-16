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
- Stop retrying response timeouts on sends, `receiveAndDelete()`, complete and abandon, where Azure may already have acted. Only connect-phase failures are retried there, while reads, peek-lock and lock renewal still retry any connection error
- Throw `AzureServiceBusException::connectionFailed` (with the original `ConnectionException` as previous) for network failures instead of leaking `Illuminate\Http\Client\ConnectionException`
- `retries` now counts retries after the first attempt (`retries = 3` means up to 4 attempts) instead of total attempts
- Fix `renewLock()` rejecting valid lock URLs whose host differs in case from the configured namespace, or that name the default port 443
- Fix per-connection `timeout`, `retries`, `retry_delay_ms` and `sas_token_ttl` being ignored when the queue connection uses the package credentials. `AzureServiceBusClient::fromConfig()` accepts overrides
- Add `completeReceivedMessage()` and `abandonReceivedMessage()`, which settle through Azure's `Location` URL (falling back to MessageId or SequenceNumber). The queue driver uses them, so messages without a MessageId can be completed and released
- Fix `pushRaw()` picking a random MessageId when `uuid` is empty but `id` is set, and failing on a non-string `uuid`
- Allow Laravel 11 only in the legacy CI jobs despite its end-of-life advisories, retaining audit reporting and security blocking for other dependencies; keep CI framework and Testbench requirements in `require-dev`

## 1.0.0 - 2024-01-01

- Initial release
