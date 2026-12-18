<?php

declare(strict_types=1);

namespace SMounters\Billing\Exception;

use Throwable;

class WebhookTimestampException extends WebhookException
{
    public function __construct(string $message = 'webhook timestamp is outside the tolerance', int $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
