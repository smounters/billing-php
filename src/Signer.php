<?php

declare(strict_types=1);

namespace SMounters\Billing;

final class Signer
{
    public static function hmacHex(string $secret, string $message): string
    {
        return hash_hmac('sha256', $message, $secret);
    }

    public static function nonce(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }

    /**
     * Signature headers for one POST; $procedure is "<service>/<method>", $body the exact bytes sent.
     *
     * @return array{sm-timestamp: string, sm-nonce: string, sm-signature: string}
     */
    public static function sign(string $secret, string $procedure, string $body, ?string $timestamp = null, ?string $nonce = null): array
    {
        $ts = $timestamp ?? (string) time();
        $nonce ??= self::nonce();
        $toSign = $ts . "\n" . $nonce . "\n" . $procedure . "\n" . hash('sha256', $body);

        return ['sm-timestamp' => $ts, 'sm-nonce' => $nonce, 'sm-signature' => self::hmacHex($secret, $toSign)];
    }
}
