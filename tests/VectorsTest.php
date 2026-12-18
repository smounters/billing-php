<?php

declare(strict_types=1);

namespace SMounters\Billing\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SMounters\Billing\Exception\BillingException;
use SMounters\Billing\Exception\WebhookSignatureException;
use SMounters\Billing\Exception\Violation;
use SMounters\Billing\Exception\WebhookTimestampException;
use SMounters\Billing\Signer;
use SMounters\Billing\Tests\Support\Fake;
use SMounters\Billing\Webhooks;

/**
 * @phpstan-type Signing array{secret: string, timestamp: string, nonce: string, procedure: string, body: string, body_sha256: string, headers: array<string, string>}
 * @phpstan-type Hook array{name: string, secret: string, id: string, timestamp: int, header: string, now: int, expected: string, body: string}
 * @phpstan-type Failure array{name: string, http_status: int, content_type: string, body: string, expected: array{code: string, message: string, reason: ?string, violations: list<array{field: string, rule: string, message: string}>}}
 * @phpstan-type Vectors array{request_signing: list<Signing>, webhook_signing: array{tolerance_seconds: int, cases: list<Hook>}, errors: list<Failure>}
 */
final class VectorsTest extends TestCase
{
    /** @return Vectors */
    private static function vectors(): array
    {
        /** @var Vectors */
        return json_decode((string) file_get_contents(__DIR__ . '/vectors.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array{Signing}> */
    public static function requestSigning(): array
    {
        $out = [];
        foreach (self::vectors()['request_signing'] as $v) {
            $out[$v['nonce']] = [$v];
        }

        return $out;
    }

    /** @return array<string, array{Hook}> */
    public static function webhookCases(): array
    {
        $out = [];
        foreach (self::vectors()['webhook_signing']['cases'] as $c) {
            $out[$c['name']] = [$c];
        }

        return $out;
    }

    /** @return array<string, array{Failure}> */
    public static function errorCases(): array
    {
        $out = [];
        foreach (self::vectors()['errors'] as $v) {
            $out[$v['name']] = [$v];
        }

        return $out;
    }

    /** @param Signing $v */
    #[DataProvider('requestSigning')]
    public function testRequestSigning(array $v): void
    {
        $sig = Signer::sign($v['secret'], $v['procedure'], $v['body'], $v['timestamp'], $v['nonce']);
        self::assertSame($v['body_sha256'], hash('sha256', $v['body']));
        self::assertSame(
            ['sm-timestamp' => $v['headers']['sm-timestamp'], 'sm-nonce' => $v['headers']['sm-nonce'], 'sm-signature' => $v['headers']['sm-signature']],
            $sig,
        );
    }

    /** @param Hook $c */
    #[DataProvider('webhookCases')]
    public function testWebhookSigning(array $c): void
    {
        $verify = fn () => Webhooks::verify(
            $c['body'],
            $c['secret'],
            ['SM-Webhook-Id' => $c['id'], 'sm-webhook-timestamp' => (string) $c['timestamp'], 'sm-webhook-signature' => [$c['header']]],
            toleranceSeconds: self::vectors()['webhook_signing']['tolerance_seconds'],
            now: $c['now'],
        );
        if ($c['expected'] === 'valid') {
            $event = $verify();
            self::assertSame($c['id'], $event->id);
            self::assertSame('payment.recorded', $event->type);
        } elseif ($c['expected'] === 'expired') {
            $this->expectException(WebhookTimestampException::class);
            $verify();
        } else {
            $this->expectException(WebhookSignatureException::class);
            $verify();
        }
    }

    /** @param Failure $v */
    #[DataProvider('errorCases')]
    public function testErrorVectors(array $v): void
    {
        $fake = new Fake(Fake::failure($v['http_status'], $v['body'], ['content-type' => $v['content_type']]));
        try {
            $fake->customers(0)->listCustomers();
            self::fail('expected an exception');
        } catch (BillingException $e) {
            $x = $v['expected'];
            self::assertSame($x['code'], $e->errorCode);
            self::assertSame($x['message'], $e->getMessage());
            self::assertSame($v['http_status'], $e->httpStatus);
            self::assertSame($x['reason'], $e->reason);
            self::assertSame(
                $x['violations'],
                array_map(fn (Violation $o) => ['field' => $o->field, 'rule' => $o->rule, 'message' => $o->message], $e->violations),
            );
        }
    }
}
