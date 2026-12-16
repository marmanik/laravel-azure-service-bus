# CLAUDE.md

Guidance for Claude Code when working in this repository.

## What this is

`marmanik/laravel-azure-service-bus` is a Laravel package (not an app). It talks to Azure Service Bus through its **REST API** using Laravel's `Http` client. It does not use AMQP or the Azure SDK. It provides:

- A standalone client (`AzureServiceBusClient`, also behind the `AzureServiceBus` facade) for queues, topics and subscriptions.
- A Laravel **queue driver** (`azure-service-bus`) so `dispatch()` and `queue:work` run on Service Bus queues.

Namespace: `Marmanik\AzureServiceBus\` → `src/`. Supports PHP ^8.2 and Laravel 11, 12 and 13 (Testbench 9, 10 and 11).

## Commands

```bash
composer test            # vendor/bin/pest (Unit, Feature, Arch suites)
composer test-coverage   # pest --coverage
composer format          # vendor/bin/pint
vendor/bin/pint --test   # lint check, as run in CI
vendor/bin/pest --filter "pushes a job"   # run a single test
```

CI (`.github/workflows/run-tests.yml`) runs Pint and Pest across PHP 8.2–8.4 × Laravel 11–13. PHP 8.2 is excluded for Laravel 13. When you add support for a new Laravel version, update `composer.json` (the `illuminate/*` packages, `orchestra/testbench`, the Pest plugins), the CI matrix, `README.md` and `CHANGELOG.md` together.

CI uses Composer 2.11. The Laravel 11 jobs apply a temporary, framework-only advisory blocking exception for compatibility testing because Laravel 11 is end of life. Audit reporting stays enabled. Keep this exception in the workflow, not the package's `composer.json`, and keep blocking enabled for other dependencies and Laravel versions.

## Architecture

```
src/
  AzureServiceBusServiceProvider.php  merges config, binds client singleton, registers 'azure-service-bus' queue connector
  AzureServiceBusClient.php           REST client: send / peekLock / receiveAndDelete / complete / abandon / counts
  SasTokenGenerator.php               builds SharedAccessSignature auth header (HMAC-SHA256)
  ServiceBusMessage.php               fluent (mutable) outgoing message builder (with* methods → BrokerProperties + custom headers)
  ReceivedMessage.php                 incoming message: body + BrokerProperties (LockToken, MessageId, DeliveryCount, …)
  Facades/AzureServiceBus.php
  Exceptions/AzureServiceBusException.php   named constructors (missingConfiguration, sendFailed, connectionFailed, …)
  Queue/
    AzureServiceBusConnector.php      builds client from queue connection config
    AzureServiceBusQueue.php          Illuminate\Queue\Queue implementation
    AzureServiceBusJob.php            Illuminate\Queue\Jobs\Job wrapping a ReceivedMessage
config/azure-service-bus.php          env-driven config (connection string OR namespace + SAS key)
```

### Key behaviours

- **Config resolution.** Credentials come from either a connection string (`Endpoint=sb://…;SharedAccessKeyName=…;SharedAccessKey=…`) or `namespace` + `sas_key_name` + `sas_key`. The connector checks, in order: `connection_string` in the queue connection config, then explicit namespace/SAS keys, then the package config through `AzureServiceBusClient::fromConfig()`. Timeout, retry and token-lifetime options apply on every path. The connector falls back from the connection config to the package config.
- **HTTP.** Every request builds a fresh SAS token and runs through `guard()`, which turns `ConnectionException` into `AzureServiceBusException::connectionFailed`. Retries use `throw: false`, and `retries + 1` is the total number of attempts. 429/503 are always retried. Connection errors are always retried for calls marked `safeToRepeat` (counts, peek-lock, renewLock). Sends, `receiveAndDelete`, complete and abandon are retried only on connect-phase failures (`failedBeforeSending()`), because a read timeout may mean Azure already acted. Do not retry 500s or other 4xx responses. A lock `Location` must pass `isOwnUrl()` before the SAS token is sent to it.
- **Settling queue jobs.** `AzureServiceBusJob` completes and abandons through `completeReceivedMessage()` / `abandonReceivedMessage()`, which use Azure's `Location` URL. They fall back to MessageId, then SequenceNumber, so messages without a MessageId still work. Long-poll receives use an HTTP timeout of the receive timeout plus 10s. The base URL is `https://{host}`, where `hostFor()` maps a bare namespace to `*.servicebus.windows.net` and leaves a full host (sovereign clouds) unchanged.
- **Scheduled times.** `withScheduledEnqueueTime()` converts to UTC before formatting. Keep that conversion.
- **Queue push.** The Laravel payload JSON is sent as the message body. `MessageId` is the payload's `uuid` (or `id`, or a new UUID). `later()` sets `ScheduledEnqueueTimeUtc` instead of using a delay queue.
- **Queue pop.** Uses **peek-lock**. `delete()` → `completeReceivedMessage`. `release()` → `abandonReceivedMessage`, so redelivery is controlled by Azure, which ignores the `$delay`. `attempts()` comes from Azure's `DeliveryCount`.
- **Foreign messages.** `AzureServiceBusJob::payload()` guarantees that the `job` and `data` keys exist. Messages produced outside Laravel would otherwise crash the worker.
- **`fail()`.** Completes the message on Azure, then logs to `failed_jobs`. Duplicate-key (SQLSTATE 23000) errors on `failed_jobs` from redelivered messages are swallowed on purpose. There is **no** dead-lettering on failure, because it was removed deliberately (see git history / CHANGELOG).
- **Sizes.** `size()` / `pendingSize()` read `ActiveMessageCount` and `delayedSize()` reads `ScheduledMessageCount`, both parsed from the queue's Atom XML description. `reservedSize()` returns 0 and `creationTimeOfOldestPendingJob()` returns null because Azure doesn't expose them.

## Conventions

- Every PHP file starts with `declare(strict_types=1);`. The Arch tests enforce this.
- Never leave `dd`, `dump`, `ray` or `var_dump` in the code. Arch tests enforce this too.
- Exceptions live in `src/Exceptions` and extend `Exception`. Add named static constructors on `AzureServiceBusException` instead of throwing raw exceptions.
- Use constructor property promotion, `readonly` properties and named arguments, as the existing code does. `ServiceBusMessage` is a fluent builder: its `with*` methods change the instance and return `$this`, so the object is not immutable.
- Format code with Laravel Pint (default preset). Run `composer format` before you commit.
- Record user-facing changes in `CHANGELOG.md`, and update `README.md` when config or public API changes.

## Testing

- The tests use Pest with Orchestra Testbench. `tests/TestCase.php` registers the provider and sets fake config (`test-namespace`, `TestKeyName`).
- **Never call real Azure.** Fake every request with `Http::fake([...])` keyed on `https://test-namespace.servicebus.windows.net/...`, then assert with `Http::assertSent`.
- Received-message responses need a `BrokerProperties` JSON header (containing `LockToken`, `MessageId`, `DeliveryCount`) for peek-lock behaviour.
- Suites: `tests/Unit` (client, token, message classes), `tests/Feature` (provider and queue driver through `QueueManager`), `tests/Arch`.

<!-- graphify-rules-start (managed by `graphify init`) -->
## Use Graphify before grep

This repository is indexed by Graphify: a code graph over its call, dependency, and test structure, exposed through a connected Graphify MCP server. Before reaching for grep or reading files, use the Graphify tools your MCP client lists (their exact names and descriptions are in the server's tool list) for what the graph knows and a text search does not:

- find where a symbol, function, or class is defined (instead of grepping for it)
- understand how something works, or where a behavior is handled
- find who calls a function, or what it calls
- see what a change affects (its blast radius) and which tests cover it
- map a file's dependencies and dependents

Fall back to grep or file reads only for what the graph does not model: literal string or comment matches, non-indexed files, or reading a file you have already located. If no Graphify tools are listed, check the MCP server connection.
<!-- graphify-rules-end -->
