<?php

declare(strict_types=1);

namespace SMounters\Billing\Tests\Live;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SMounters\Billing\Client;
use SMounters\Billing\Exception\BillingException;
use SMounters\Billing\Gen\Billing\BillingPaymentPurpose;
use SMounters\Billing\Gen\Billing\ChargeUsageRequest;
use SMounters\Billing\Gen\Billing\CreateCustomerRequest;
use SMounters\Billing\Gen\Billing\Customer;
use SMounters\Billing\Gen\Billing\CustomerMetadata;
use SMounters\Billing\Gen\Billing\RecordCustomerPaymentRequest;
use SMounters\Billing\Gen\Billing\UsageCost;
use SMounters\Billing\Gen\Common\Money;
use SMounters\Billing\Transport;

/** Scenario against a real stand (dev by default); skipped without BILLING_API_KEY. */
#[Group('live')]
final class LiveTest extends TestCase
{
    public function testScenario(): void
    {
        $apiKey = (string) getenv('BILLING_API_KEY');
        if ($apiKey === '') {
            self::markTestSkipped('BILLING_API_KEY is not set');
        }
        $billing = new Client($apiKey, (string) getenv('BILLING_API_SECRET'), getenv('BILLING_BASE_URL') ?: Transport::DEFAULT_BASE_URL);
        $suffix = PHP_VERSION_ID . '-' . (int) (microtime(true) * 1000);
        $customerId = '';
        try {
            $created = $billing->customers()->createCustomer(new CreateCustomerRequest(
                customer: new Customer(externalId: "sdk-ci-$suffix", metadata: new CustomerMetadata(values: ['name' => 'SDK CI'])),
            ));
            $customerId = (string) $created->customer?->id;
            self::assertNotSame('', $customerId, 'createCustomer: no customer id returned');

            $payment = new RecordCustomerPaymentRequest(
                customerId: $customerId,
                purpose: BillingPaymentPurpose::BALANCE,
                amount: new Money('10', 'USD'),
                externalId: "sdk-ci-pay-$suffix",
                idempotencyKey: Transport::uuidv7(),
            );
            $first = $billing->customers()->recordCustomerPayment($payment);
            $paymentId = (string) $first->payment?->id;
            self::assertNotSame('', $paymentId, 'recordCustomerPayment: no payment id returned');

            $repeat = $billing->customers()->recordCustomerPayment($payment);
            self::assertSame($paymentId, $repeat->payment?->id, 'the same key must return the same payment');

            $balance = $billing->customers()->getCustomerBalance(['id' => $customerId]);
            self::assertEqualsWithDelta(10.0, (float) $balance->balance?->available?->amount, 0.0001);

            $billing->customers()->chargeUsage(new ChargeUsageRequest(
                customerId: $customerId,
                cost: new UsageCost(amount: new Money('1.5', 'USD')),
                idempotencyKey: Transport::uuidv7(),
                externalRef: 'sdk-ci-charge',
            ));
            $after = $billing->customers()->getCustomerBalance(['id' => $customerId]);
            self::assertEqualsWithDelta(8.5, (float) $after->balance?->available?->amount, 0.0001);

            $transactions = $billing->customers()->listCustomerTransactions(['customerId' => $customerId]);
            self::assertGreaterThanOrEqual(2, count($transactions->items ?? []));

            try {
                $billing->customers()->getCustomer(['id' => Transport::uuidv7()]);
                self::fail('getCustomer with an unknown id must throw');
            } catch (BillingException $e) {
                self::assertSame('not_found', $e->errorCode);
            }

            $billing->catalog()->listPlans();
        } finally {
            if ($customerId !== '') {
                try {
                    $billing->customers()->deleteCustomer(['id' => $customerId]);
                } catch (\Throwable $e) {
                    fwrite(STDERR, "live: cleanup failed (customer $customerId): {$e->getMessage()}\n");
                }
            }
        }
    }
}
