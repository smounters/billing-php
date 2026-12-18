<?php

declare(strict_types=1);

namespace SMounters\Billing\Exception;

use Throwable;

class RateLimitedException extends BillingException
{
    /**
     * @param list<Violation> $violations
     * @param ?float $retryAfter Seconds to wait, from Retry-After, when the server sent it.
     */
    public function __construct(
        string $message,
        string $errorCode,
        ?int $httpStatus = null,
        ?string $reason = null,
        array $violations = [],
        ?string $requestId = null,
        public readonly ?float $retryAfter = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, $httpStatus, $reason, $violations, $requestId, $previous);
    }
}
