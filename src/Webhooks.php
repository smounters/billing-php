<?php

declare(strict_types=1);

namespace SMounters\Billing;

use JsonException;
use SMounters\Billing\Exception\WebhookException;
use SMounters\Billing\Exception\WebhookSignatureException;
use SMounters\Billing\Exception\WebhookTimestampException;

final class Webhooks
{
    /**
     * Checks the signature over the raw body, then the age of the event, and returns the parsed event.
     * id, timestamp and signature come from the sm-webhook-* headers unless given directly.
     *
     * @param array<string, string|list<string>> $headers
     */
    public static function verify(
        string $rawBody,
        string $secret,
        array $headers = [],
        ?string $webhookId = null,
        string|int|null $timestamp = null,
        ?string $signature = null,
        int $toleranceSeconds = 300,
        ?int $now = null,
    ): WebhookEvent {
        $id = $webhookId ?? self::header($headers, 'sm-webhook-id');
        $ts = (string) ($timestamp ?? self::header($headers, 'sm-webhook-timestamp') ?? '');
        $sig = $signature ?? self::header($headers, 'sm-webhook-signature') ?? '';
        if ($id === null || $id === '' || preg_match('/^v1=[0-9a-f]{64}$/D', $sig) !== 1) {
            throw new WebhookSignatureException();
        }
        if (!hash_equals('v1=' . Signer::hmacHex($secret, "$id.$ts.$rawBody"), $sig)) {
            throw new WebhookSignatureException();
        }
        if (preg_match('/^\d+$/D', $ts) !== 1) {
            throw new WebhookTimestampException('webhook timestamp is missing or malformed');
        }
        if (abs(($now ?? time()) - (int) $ts) > $toleranceSeconds) {
            throw new WebhookTimestampException();
        }
        try {
            $event = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new WebhookException('webhook body is not valid JSON', 0, $e);
        }
        if (!is_array($event) || !isset($event['id'], $event['type'], $event['created_at']) || !is_string($event['id']) || !is_string($event['type']) || !is_string($event['created_at'])) {
            throw new WebhookException('webhook body is not an event');
        }

        return new WebhookEvent($event['id'], $event['type'], $event['created_at'], $event['data'] ?? null);
    }

    /** @param array<string, string|list<string>> $headers */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === $name) {
                return is_array($value) ? ($value[0] ?? null) : $value;
            }
        }

        return null;
    }
}
