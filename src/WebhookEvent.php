<?php

declare(strict_types=1);

namespace SMounters\Billing;

final readonly class WebhookEvent
{
    public function __construct(
        public string $id,
        public string $type,
        public string $createdAt,
        public mixed $data,
    ) {
    }
}
