<?php

declare(strict_types=1);

namespace SMounters\Billing\Exception;

use Throwable;

class WebhookSignatureException extends WebhookException
{
    public function __construct(string $message = 'invalid webhook signature', int $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
