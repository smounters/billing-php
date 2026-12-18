# smounters/billing

Official SMounters Billing SDK for PHP 8.2+: signed requests, safe retries, idempotency keys, typed errors, webhook verification.
Documentation: <https://docs.smounters.com>.

> **Server only.** The API secret signs every request. Never put it in a browser, a mobile app or a log.

## Install

```sh
composer require smounters/billing guzzlehttp/guzzle
```

Requires PHP 8.2 or newer. The SDK talks through PSR-18 and PSR-17: it uses Guzzle when installed, otherwise any PSR-18
client and PSR-17 factories that `php-http/discovery` finds (Symfony HttpClient, Buzz, ...), or the ones you pass in.

## Quick start

```php
<?php

use SMounters\Billing\Client;
use SMounters\Billing\Gen\Billing\BillingPaymentPurpose;
use SMounters\Billing\Gen\Billing\ChargeUsageRequest;
use SMounters\Billing\Gen\Billing\CreateCustomerRequest;
use SMounters\Billing\Gen\Billing\Customer;
use SMounters\Billing\Gen\Billing\RecordCustomerPaymentRequest;
use SMounters\Billing\Gen\Billing\UsageCost;
use SMounters\Billing\Gen\Common\Money;

require __DIR__ . '/vendor/autoload.php';

$billing = new Client(getenv('SMOUNTERS_API_KEY'), getenv('SMOUNTERS_SECRET'));

// externalId is your own user id.
$created = $billing->customers()->createCustomer(new CreateCustomerRequest(
    customer: new Customer(externalId: 'user-42', email: 'ann@example.com'),
));
$customerId = $created->customer->id;

// Record a payment that tops up the balance; externalId is your payment id, required.
$billing->customers()->recordCustomerPayment(new RecordCustomerPaymentRequest(
    customerId: $customerId,
    amount: new Money('10.50', 'USD'),
    purpose: BillingPaymentPurpose::BALANCE,
    externalId: 'pay-1001',
));

// Charge a usage cost from the balance; externalRef is your own reference.
$billing->customers()->chargeUsage(new ChargeUsageRequest(
    customerId: $customerId,
    cost: new UsageCost(amount: new Money('0.25', 'USD')),
    externalRef: 'job-123',
));

// Catalog reads.
$plans = $billing->catalog()->listPlans();
```

Every method takes a request object, a plain array with the wire (camelCase) keys, or nothing:
`$billing->customers()->getCustomer(['externalId' => 'user-42'])`. The 53 methods of the API are on
`$billing->customers()` and `$billing->catalog()`; the request and response classes live in
`SMounters\Billing\Gen\Billing` and `SMounters\Billing\Gen\Common` (generated from the OpenAPI spec, readonly).
Fields are nullable because the server omits empty values: check for `null` where it matters.

Money is `new Money(amount, currency)`. Pass `amount` as a string (`'10.50'`) and keep it a string: a float is rejected.
Use `bcmath` or a decimal library for arithmetic. Unknown fields in a response are ignored, and an unknown enum value is
kept as the raw string (a known one is the backed enum case).

### Keys, URLs and test mode

- `apiKey` is `smk_...`; a key with the `smk_test_` prefix works in test mode (test customers, test limits).
- `baseUrl` defaults to `https://api.smounters.com`. Use `https://dev-api.smounters.com` for the dev stand.
- `timeout` (default 30 s) bounds a call with its retries; it is also set on the default Guzzle client. With your own
  client, set the per-request timeout on that client. `maxRetries` (default 3) applies to safe retries only.
- `httpClient`, `requestFactory`, `streamFactory` take your own PSR-18 client and PSR-17 factories (proxies, mTLS, a fake in tests).

```php
$billing = new Client(
    apiKey: 'smk_...',
    secret: '...',
    baseUrl: 'https://dev-api.smounters.com',
    timeout: 10.0,
    maxRetries: 2,
);
```

### Idempotency and retries

Every request that has an `idempotencyKey` field gets a UUIDv7 key from the SDK (sent in the body), and retries reuse it.
Pass your own key to make a repeat across processes safe too. Reads (`get*`, `list*`) and calls with a key are retried on
429, 502, 503, 504 and network errors, honouring `Retry-After`, with exponential backoff and jitter. Writes without a key
are never retried. Every attempt is signed again with a new timestamp and nonce.

## Errors

All failures are `SMounters\Billing\Exception\BillingException` (`errorCode`, `getMessage()`, `reason`, `violations`,
`httpStatus`, `requestId`). Frequent cases have their own classes, all extending it:

```php
use SMounters\Billing\Exception\BillingException;
use SMounters\Billing\Exception\InsufficientFundsException;
use SMounters\Billing\Exception\RateLimitedException;
use SMounters\Billing\Exception\ValidationException;

try {
    $billing->customers()->chargeUsage($request);
} catch (InsufficientFundsException) {
    // not enough balance
} catch (RateLimitedException $e) {
    echo 'retry after ', $e->retryAfter, " s\n";
} catch (ValidationException $e) {
    var_dump($e->violations); // list of Violation(field, rule, message)
} catch (BillingException $e) {
    echo $e->errorCode, ' ', $e->reason, ' ', $e->requestId;
}
```

Also `AuthenticationException` (a bad key or signature) and `IdempotencyConflictException`. `errorCode` is the Connect code
(`not_found`, `invalid_argument`, ...); `reason` is an i18n key (for example `billingInsufficientFunds`).

## Pagination

```php
use SMounters\Billing\Gen\Billing\ListCustomersRequest;
use SMounters\Billing\Paginator;

foreach (Paginator::iterate($billing->customers()->listCustomers(...), new ListCustomersRequest()) as $customer) {
    echo $customer->externalId, "\n";
}
```

`iterate` returns a `Generator`. Offset lists stop at `result.page.total` (the server caps offsets at 10000); keyset lists
(audit, ledger, deliveries) follow `result.page.nextToken`.

## Webhooks

Each endpoint has its own secret, shown once when the endpoint is created. Verify the raw body before parsing it: the
signature covers the exact bytes received, so use `$request->getContent()` and do not re-serialize JSON.

Laravel:

```php
// routes/api.php
Route::post('/webhooks/smounters', SmountersWebhookController::class);

// app/Http/Controllers/SmountersWebhookController.php
use Illuminate\Http\Request;
use SMounters\Billing\Exception\WebhookException;
use SMounters\Billing\Webhooks;

final class SmountersWebhookController
{
    public function __invoke(Request $request)
    {
        try {
            $event = Webhooks::verify(
                $request->getContent(),
                config('services.smounters.webhook_secret'),
                $request->headers->all(),
            );
        } catch (WebhookException) {
            abort(400, 'invalid');
        }
        if ($event->type === 'payment.recorded') {
            // handle $event->data; deduplicate by $event->id
        }

        return response()->json(['ok' => true]);
    }
}
```

`verify` returns a `WebhookEvent` (`id`, `type`, `createdAt`, `data`) and throws `WebhookSignatureException` or
`WebhookTimestampException` (both extend `WebhookException`). The signature covers `id.timestamp.body`, is compared in
constant time, and events older than 300 s are rejected (`toleranceSeconds`). Disable CSRF for this route.

## Tests

```sh
composer install
composer stan   # phpstan, level max
composer test   # signing, webhook and error vectors, retries, pagination: no network
```

The live scenario (`tests/Live/LiveTest.php`, group `live`) runs against the dev server on a schedule and on demand
(Actions, live). It needs the repo secrets `BILLING_API_KEY`, `BILLING_API_SECRET` and `BILLING_BASE_URL`; without
`BILLING_API_KEY` it is skipped. Locally, without PHP installed:

```sh
docker run --rm -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer composer:2 composer install
docker run --rm -e BILLING_API_KEY -e BILLING_API_SECRET -e BILLING_BASE_URL \
  -v "$PWD":/app -w /app composer:2 vendor/bin/phpunit --group live
```

## Development

The DTOs and the method table in `src/Gen` are generated from the API spec and never edited by hand:

```sh
scripts/gen.sh [path-to-smounters-apps]   # default ../smounters-apps; needs python3
```

It also copies the reference `vectors.json` into `tests/`. Commit the result together with the spec change.

Releases are git tags (`v1.2.3`). Packagist reads them: the owner submits `https://github.com/smounters/billing-php` once
at <https://packagist.org/packages/submit> and enables the GitHub integration (the Packagist GitHub app, or the hook
under the repository's Webhooks), so each tag is published without a release workflow.

## License

MIT
