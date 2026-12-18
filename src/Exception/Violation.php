<?php

declare(strict_types=1);

namespace SMounters\Billing\Exception;

final readonly class Violation
{
    public function __construct(
        public string $field,
        public string $rule,
        public string $message,
    ) {
    }
}
