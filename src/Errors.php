<?php

declare(strict_types=1);

namespace SMounters\Billing;

use Psr\Http\Message\ResponseInterface;
use SMounters\Billing\Exception\AuthenticationException;
use SMounters\Billing\Exception\BillingException;
use SMounters\Billing\Exception\IdempotencyConflictException;
use SMounters\Billing\Exception\InsufficientFundsException;
use SMounters\Billing\Exception\RateLimitedException;
use SMounters\Billing\Exception\ValidationException;
use SMounters\Billing\Exception\Violation;

/** Maps a failed response to an exception. */
final class Errors
{
    private const CODE_BY_STATUS = [
        400 => 'invalid_argument',
        401 => 'unauthenticated',
        403 => 'permission_denied',
        404 => 'not_found',
        409 => 'aborted',
        429 => 'resource_exhausted',
        499 => 'canceled',
        500 => 'internal',
        501 => 'unimplemented',
        502 => 'unavailable',
        503 => 'unavailable',
        504 => 'deadline_exceeded',
    ];

    /** Non-JSON bodies (proxies, gateways) become Connect errors by HTTP status. */
    public static function fromResponse(ResponseInterface $res): BillingException
    {
        $status = $res->getStatusCode();
        $text = trim((string) $res->getBody());
        $parsed = null;
        if (str_contains(strtolower($res->getHeaderLine('content-type')), 'json')) {
            $parsed = json_decode($text, true);
        }
        if (is_array($parsed) && is_string($parsed['code'] ?? null)) {
            $code = $parsed['code'];
            $message = is_scalar($parsed['message'] ?? null) ? (string) $parsed['message'] : '';
            $details = $parsed['details'] ?? null;
        } else {
            $code = self::CODE_BY_STATUS[$status] ?? 'unknown';
            $message = $text !== '' ? $text : ($res->getReasonPhrase() ?: "HTTP $status");
            $details = null;
        }
        $reason = self::detail($details, 'google.rpc.ErrorInfo')['reason'] ?? null;
        $reason = is_string($reason) ? $reason : null;
        $violations = self::violations(self::detail($details, 'buf.validate.Violations'));
        $requestId = $res->getHeaderLine('x-request-id') ?: null;

        if ($code === 'resource_exhausted') {
            return new RateLimitedException($message, $code, $status, $reason, $violations, $requestId, self::numericRetryAfter($res));
        }
        $class = match (true) {
            $code === 'unauthenticated' => AuthenticationException::class,
            $reason === 'billingInsufficientFunds' => InsufficientFundsException::class,
            $reason === 'billingIdempotencyConflict' => IdempotencyConflictException::class,
            $code === 'invalid_argument' => ValidationException::class,
            default => BillingException::class,
        };

        return new $class($message, $code, $status, $reason, $violations, $requestId);
    }

    /** Seconds from Retry-After (a number or an HTTP date), or null. */
    public static function retryAfter(ResponseInterface $res): ?float
    {
        $value = trim($res->getHeaderLine('retry-after'));
        if ($value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return max(0.0, (float) $value);
        }
        $at = strtotime($value);

        return $at === false ? null : max(0.0, (float) ($at - time()));
    }

    private static function numericRetryAfter(ResponseInterface $res): ?float
    {
        $value = $res->getHeaderLine('retry-after');

        return is_numeric($value) ? (float) $value : null;
    }

    /** @return array<array-key, mixed> */
    private static function detail(mixed $details, string $type): array
    {
        foreach (is_array($details) ? $details : [] as $detail) {
            if (is_array($detail) && ($detail['type'] ?? null) === $type) {
                return is_array($detail['debug'] ?? null) ? $detail['debug'] : [];
            }
        }

        return [];
    }

    /**
     * @param array<array-key, mixed> $debug
     * @return list<Violation>
     */
    private static function violations(array $debug): array
    {
        $out = [];
        $items = is_array($debug['violations'] ?? null) ? $debug['violations'] : [];
        foreach ($items as $v) {
            if (!is_array($v)) {
                continue;
            }
            $field = is_array($v['field'] ?? null) ? $v['field'] : [];
            $names = [];
            foreach (is_array($field['elements'] ?? null) ? $field['elements'] : [] as $e) {
                $names[] = is_array($e) && is_string($e['fieldName'] ?? null) ? $e['fieldName'] : '';
            }
            $out[] = new Violation(
                implode('.', $names),
                is_string($v['ruleId'] ?? null) ? $v['ruleId'] : '',
                is_string($v['message'] ?? null) ? $v['message'] : '',
            );
        }

        return $out;
    }
}
