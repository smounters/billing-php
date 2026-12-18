<?php

declare(strict_types=1);

namespace SMounters\Billing\Exception;

use RuntimeException;
use Throwable;

/** Any failed call. $reason is the google.rpc.ErrorInfo i18n key, e.g. billingInsufficientFunds. */
class BillingException extends RuntimeException
{
    /** @param list<Violation> $violations */
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly ?int $httpStatus = null,
        public readonly ?string $reason = null,
        public readonly array $violations = [],
        public readonly ?string $requestId = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
