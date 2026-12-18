<?php

declare(strict_types=1);

namespace SMounters\Billing;

use JsonSerializable;

/** Base of the generated request and response types; properties are the camelCase wire names. */
abstract readonly class Dto implements JsonSerializable
{
    /** @param array<array-key, mixed> $d */
    abstract public static function fromArray(array $d): static;

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $out = [];
        foreach (get_object_vars($this) as $name => $value) {
            if ($value !== null && $value !== []) {
                $out[(string) $name] = Wire::out($value);
            }
        }

        return $out;
    }
}
