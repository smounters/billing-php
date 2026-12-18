<?php

declare(strict_types=1);

namespace SMounters\Billing\Tests;

use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SMounters\Billing\Client;
use SMounters\Billing\Exception\AuthenticationException;
use SMounters\Billing\Exception\BillingException;
use SMounters\Billing\Exception\IdempotencyConflictException;
use SMounters\Billing\Exception\InsufficientFundsException;
use SMounters\Billing\Exception\RateLimitedException;
use SMounters\Billing\Exception\ValidationException;
use SMounters\Billing\Gen\Billing\BillingPaymentPurpose;
use SMounters\Billing\Gen\Billing\Customer;
use SMounters\Billing\Gen\Billing\ListCustomersRequest;
use SMounters\Billing\Gen\Billing\ListCustomersResponse;
use SMounters\Billing\Gen\Billing\RecordCustomerPaymentRequest;
use SMounters\Billing\Gen\Common\ListQuery;
use SMounters\Billing\Gen\Common\ListResult;
use SMounters\Billing\Gen\Common\Money;
use SMounters\Billing\Gen\Common\Page;
use SMounters\Billing\Paginator;
use SMounters\Billing\Signer;
use SMounters\Billing\Tests\Support\Fake;
use SMounters\Billing\Tests\Support\NetworkError;

final class ClientTest extends TestCase
{
    private const UUID7 = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    private static function str(mixed $v): string
    {
        self::assertIsString($v);

        return $v;
    }

    private static function payment(): RecordCustomerPaymentRequest
    {
        return new RecordCustomerPaymentRequest(
            customerId: Fake::UUID,
            amount: new Money('10.50', 'USD'),
            purpose: BillingPaymentPurpose::BALANCE,
        );
    }

    public function testRequestShapeAndSignature(): void
    {
        $fake = new Fake(Fake::ok());
        $fake->customers()->listCustomers();
        $req = $fake->requests[0];
        self::assertSame('POST', $req->getMethod());
        self::assertSame('https://api.smounters.com/rpc/rpc.v1.billing.CustomerService/ListCustomers', (string) $req->getUri());
        self::assertSame('{}', $fake->body());
        self::assertSame(Fake::KEY, $req->getHeaderLine('sm-api-key'));
        self::assertSame('application/json', $req->getHeaderLine('content-type'));
        self::assertStringStartsWith('smounters-billing-php/', $req->getHeaderLine('user-agent'));
        $sig = Signer::sign(Fake::SECRET, 'rpc.v1.billing.CustomerService/ListCustomers', '{}', $req->getHeaderLine('sm-timestamp'), $req->getHeaderLine('sm-nonce'));
        self::assertSame($sig['sm-signature'], $req->getHeaderLine('sm-signature'));
    }

    public function testMoneyStaysAStringAndFloatsAreRejected(): void
    {
        $fake = new Fake(Fake::ok());
        $fake->customers()->recordCustomerPayment(self::payment());
        $body = $fake->json();
        self::assertSame(['amount' => '10.50', 'currency' => 'USD'], $body['amount']);
        self::assertSame('BILLING_PAYMENT_PURPOSE_BALANCE', $body['purpose']);

        $this->expectException(InvalidArgumentException::class);
        $fake->customers()->recordCustomerPayment(['customerId' => Fake::UUID, 'amount' => ['amount' => 1.5, 'currency' => 'USD']]);
    }

    public function testArrayRequestAndGeneratedIdempotencyKey(): void
    {
        $fake = new Fake(Fake::ok());
        $fake->customers()->recordCustomerPayment(['customerId' => Fake::UUID, 'amount' => ['amount' => '1', 'currency' => 'USD']]);
        self::assertMatchesRegularExpression(self::UUID7, self::str($fake->json()['idempotencyKey'] ?? null));
    }

    public function testUnknownFieldsAndEnumValuesAreKept(): void
    {
        $res = (new Fake(Fake::ok(json_encode([
            'items' => [['id' => Fake::UUID, 'externalId' => 'c1', 'futureField' => 42]],
            'result' => ['page' => ['total' => '1']],
            'newThing' => true,
        ], JSON_THROW_ON_ERROR))))->customers()->listCustomers();
        self::assertCount(1, $res->items);
        self::assertSame('c1', $res->items[0]->externalId);
        self::assertSame(1, $res->result?->page?->total);

        $payment = \SMounters\Billing\Gen\Billing\BillingPayment::fromArray(['purpose' => 'BILLING_PAYMENT_PURPOSE_FUTURE']);
        self::assertSame('BILLING_PAYMENT_PURPOSE_FUTURE', $payment->purpose);
        $known = \SMounters\Billing\Gen\Billing\BillingPayment::fromArray(['purpose' => 'BILLING_PAYMENT_PURPOSE_BALANCE']);
        self::assertSame(BillingPaymentPurpose::BALANCE, $known->purpose);
    }

    public function testRetriesAReadOn503WithAFreshSignature(): void
    {
        $fake = new Fake(new Response(503, [], 'down'), Fake::ok());
        $fake->customers()->listCustomers();
        self::assertCount(2, $fake->requests);
        [$a, $b] = $fake->requests;
        self::assertSame($fake->body(0), $fake->body(1));
        self::assertNotSame($a->getHeaderLine('sm-nonce'), $b->getHeaderLine('sm-nonce'));
        self::assertNotSame($a->getHeaderLine('sm-signature'), $b->getHeaderLine('sm-signature'));
        self::assertCount(1, $fake->slept);
        self::assertLessThanOrEqual(0.5, $fake->slept[0]);
    }

    public function testRetriesNetworkErrors(): void
    {
        $fake = new Fake(new NetworkError('boom'), Fake::ok());
        $fake->customers()->listCustomers();
        self::assertCount(2, $fake->requests);
    }

    public function testHonoursRetryAfterOn429(): void
    {
        $fake = new Fake(Fake::failure(429, '{"code":"resource_exhausted","message":"slow"}', ['retry-after' => '2']), Fake::ok());
        $fake->customers()->listCustomers();
        self::assertSame([2.0], $fake->slept);
    }

    public function testDoesNotRetryAWriteWithoutAKey(): void
    {
        $fake = new Fake(new Response(503, [], 'down'));
        try {
            $fake->customers()->blockCustomer(['customerId' => Fake::UUID]);
            self::fail('expected an exception');
        } catch (BillingException) {
            self::assertCount(1, $fake->requests);
        }
    }

    public function testRetriesAWriteWithAKeyAndKeepsIt(): void
    {
        $fake = new Fake(new Response(503, [], 'down'), Fake::ok());
        $fake->customers()->recordCustomerPayment(self::payment());
        self::assertCount(2, $fake->requests);
        self::assertSame($fake->body(0), $fake->body(1));
        self::assertMatchesRegularExpression(self::UUID7, self::str($fake->json()['idempotencyKey'] ?? null));
    }

    public function testRaisesAfterMaxRetries(): void
    {
        $fake = new Fake(new Response(503, [], 'down'), new Response(503, [], 'down'), new Response(503, [], 'down'));
        try {
            $fake->customers(2)->listCustomers();
            self::fail('expected an exception');
        } catch (BillingException $e) {
            self::assertSame('unavailable', $e->errorCode);
            self::assertSame(503, $e->httpStatus);
            self::assertCount(3, $fake->requests);
        }
    }

    public function testNetworkErrorOnAWriteWithoutAKeyIsRaised(): void
    {
        $fake = new Fake(new NetworkError('boom'));
        try {
            $fake->customers()->unblockCustomer(['customerId' => Fake::UUID]);
            self::fail('expected an exception');
        } catch (BillingException $e) {
            self::assertSame('unavailable', $e->errorCode);
        }
    }

    public function testTimeoutMessageMapsToDeadlineExceeded(): void
    {
        $this->expectException(BillingException::class);
        $this->expectExceptionMessage('timed out');
        (new Fake(new NetworkError('cURL error 28: Operation timed out')))->customers(0)->listCustomers();
    }

    public function testRateLimited(): void
    {
        $fake = new Fake(Fake::failure(429, '{"code":"resource_exhausted","message":"slow"}', ['retry-after' => '7']));
        try {
            $fake->customers(0)->listCustomers();
            self::fail('expected an exception');
        } catch (RateLimitedException $e) {
            self::assertSame(7.0, $e->retryAfter);
            self::assertSame(429, $e->httpStatus);
        }
    }

    public function testAuthenticationAndValidation(): void
    {
        $this->expectException(AuthenticationException::class);
        (new Fake(Fake::failure(401, '{"code":"unauthenticated","message":"apiKeyInvalid"}')))->customers()->listCustomers();
    }

    public function testValidation(): void
    {
        $this->expectException(ValidationException::class);
        (new Fake(Fake::failure(400, '{"code":"invalid_argument","message":"bad"}')))->customers()->listCustomers();
    }

    public function testReasons(): void
    {
        $with = static fn (string $reason): string => json_encode([
            'code' => 'failed_precondition',
            'message' => $reason,
            'details' => [['type' => 'google.rpc.ErrorInfo', 'value' => '', 'debug' => ['reason' => $reason]]],
        ], JSON_THROW_ON_ERROR);
        try {
            (new Fake(Fake::failure(400, $with('billingInsufficientFunds'))))->customers()->chargeUsage();
            self::fail('expected an exception');
        } catch (InsufficientFundsException) {
        }
        try {
            (new Fake(Fake::failure(409, $with('billingIdempotencyConflict'))))->customers(0)->recordCustomerPayment(self::payment());
            self::fail('expected an exception');
        } catch (IdempotencyConflictException $e) {
            self::assertSame('billingIdempotencyConflict', $e->reason);
        }
    }

    public function testNonJsonGatewayError(): void
    {
        $fake = new Fake(new Response(502, ['content-type' => 'text/html'], '<html>bad gateway</html>'));
        try {
            $fake->customers(0)->getCustomer(['id' => Fake::UUID]);
            self::fail('expected an exception');
        } catch (BillingException $e) {
            self::assertSame(['unavailable', 502], [$e->errorCode, $e->httpStatus]);
        }
    }

    public function testRequiresCredentials(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Client('', '');
    }

    public function testClientExposesBothServices(): void
    {
        $client = new Client(Fake::KEY, Fake::SECRET);
        self::assertSame(
            ['listPlans', 'listServices', 'listTopUpOffers'],
            array_values(array_diff(get_class_methods($client->catalog()), ['__construct'])),
        );
    }

    public function testCatalogDecodesItems(): void
    {
        $res = (new Fake(Fake::ok('{"items":[]}')))->catalog()->listPlans();
        self::assertSame([], $res->items);
    }

    public function testPaginateOffset(): void
    {
        $all = array_map(fn (int $i) => new Customer(externalId: (string) $i), range(0, 4));
        $list = function (array $request) use ($all): ListCustomersResponse {
            /** @var array{query?: array{page?: array{offset?: int}}} $request */
            $offset = (int) ($request['query']['page']['offset'] ?? 0);

            return new ListCustomersResponse(items: array_slice($all, $offset, 2), result: new ListResult(page: new Page(total: 5)));
        };
        $seen = [];
        foreach (Paginator::iterate($list, new ListCustomersRequest()) as $c) {
            self::assertInstanceOf(Customer::class, $c);
            $seen[] = $c->externalId;
        }
        self::assertSame(['0', '1', '2', '3', '4'], $seen);
    }

    public function testPaginateKeyset(): void
    {
        $tokens = ['' => ['a', 't1'], 't1' => ['b', 't2'], 't2' => ['c', null]];
        $calls = [];
        $list = function (array $request) use ($tokens, &$calls): ListCustomersResponse {
            /** @var array{query?: array{page?: array{token?: string}}} $request */
            $token = $request['query']['page']['token'] ?? '';
            $calls[] = $token;
            [$name, $next] = $tokens[$token];

            return new ListCustomersResponse(items: [new Customer(externalId: $name)], result: new ListResult(page: new Page(nextToken: $next)));
        };
        $seen = [];
        foreach (Paginator::iterate($list, new ListCustomersRequest(query: new ListQuery(search: 'x'))) as $c) {
            self::assertInstanceOf(Customer::class, $c);
            $seen[] = $c->externalId;
        }
        self::assertSame(['a', 'b', 'c'], $seen);
        self::assertSame(['', 't1', 't2'], $calls);
    }

    public function testPaginateStopsAtTheOffsetCap(): void
    {
        $calls = 0;
        $list = function () use (&$calls): ListCustomersResponse {
            $calls++;

            return new ListCustomersResponse(items: array_fill(0, 5000, new Customer()), result: new ListResult(page: new Page(total: 10000)));
        };
        iterator_to_array(Paginator::iterate($list), false);
        self::assertSame(2, $calls);
    }

    public function testOmittedListsReadAsEmpty(): void
    {
        self::assertSame([], ListCustomersResponse::fromArray([])->items);
        self::assertSame(['query' => ['page' => ['limit' => 10]]], json_decode((string) json_encode(new ListCustomersRequest(query: new ListQuery(page: new Page(limit: 10)))), true));
    }
}
