<?php

declare(strict_types=1);

namespace SMounters\Billing;

use BackedEnum;
use InvalidArgumentException;
use stdClass;

/** Typed reads from decoded JSON and the reverse; used by the generated types. */
final class Wire
{
    /** @param array<array-key, mixed> $d */
    public static function raw(array $d, string $k): mixed
    {
        return $d[$k] ?? null;
    }

    /** @param array<array-key, mixed> $d */
    public static function string(array $d, string $k): ?string
    {
        $v = $d[$k] ?? null;
        if (is_float($v)) {
            throw new InvalidArgumentException("$k must be a string, not a float");
        }

        return is_string($v) ? $v : (is_int($v) ? (string) $v : null);
    }

    /** @param array<array-key, mixed> $d */
    public static function int(array $d, string $k): ?int
    {
        $v = $d[$k] ?? null;

        return is_int($v) ? $v : (is_string($v) && is_numeric($v) ? (int) $v : null);
    }

    /** @param array<array-key, mixed> $d */
    public static function float(array $d, string $k): ?float
    {
        $v = $d[$k] ?? null;

        return is_int($v) || is_float($v) ? (float) $v : (is_string($v) && is_numeric($v) ? (float) $v : null);
    }

    /** @param array<array-key, mixed> $d */
    public static function bool(array $d, string $k): ?bool
    {
        $v = $d[$k] ?? null;

        return is_bool($v) ? $v : null;
    }

    /**
     * @template T of BackedEnum
     * @param array<array-key, mixed> $d
     * @param class-string<T> $class
     * @return T|string|null
     */
    public static function enum(array $d, string $k, string $class): BackedEnum|string|null
    {
        $v = $d[$k] ?? null;

        return is_string($v) ? ($class::tryFrom($v) ?? $v) : null;
    }

    /**
     * @template T of Dto
     * @param array<array-key, mixed> $d
     * @param class-string<T> $class
     * @return T|null
     */
    public static function object(array $d, string $k, string $class): ?Dto
    {
        $v = $d[$k] ?? null;

        return is_array($v) ? $class::fromArray($v) : null;
    }

    /**
     * @template T of Dto
     * @param array<array-key, mixed> $d
     * @param class-string<T> $class
     * @return list<T>|null
     */
    public static function objects(array $d, string $k, string $class): ?array
    {
        $v = $d[$k] ?? null;
        if (!is_array($v)) {
            return null;
        }
        $out = [];
        foreach ($v as $item) {
            if (is_array($item)) {
                $out[] = $class::fromArray($item);
            }
        }

        return $out;
    }

    /**
     * @template T of BackedEnum
     * @param array<array-key, mixed> $d
     * @param class-string<T> $class
     * @return list<T|string>|null
     */
    public static function enums(array $d, string $k, string $class): ?array
    {
        $v = $d[$k] ?? null;
        if (!is_array($v)) {
            return null;
        }
        $out = [];
        foreach ($v as $item) {
            if (is_string($item)) {
                $out[] = $class::tryFrom($item) ?? $item;
            }
        }

        return $out;
    }

    /**
     * @param array<array-key, mixed> $d
     * @param 'string'|'int'|'float'|'bool'|'mixed' $kind
     * @return ($kind is 'string' ? list<string>|null : ($kind is 'int' ? list<int>|null : ($kind is 'bool' ? list<bool>|null : list<mixed>|null)))
     */
    public static function list(array $d, string $k, string $kind): ?array
    {
        $v = $d[$k] ?? null;

        return is_array($v) ? array_values(array_filter($v, self::checker($kind))) : null;
    }

    /**
     * @param array<array-key, mixed> $d
     * @param 'string'|'int'|'float'|'bool'|null $kind
     * @return ($kind is 'string' ? array<string, string>|null : array<string, mixed>|null)
     */
    public static function map(array $d, string $k, ?string $kind = null): ?array
    {
        $v = $d[$k] ?? null;
        if (!is_array($v)) {
            return null;
        }
        /** @var array<string, mixed> $v */
        return $kind === null ? $v : array_filter($v, self::checker($kind));
    }

    /** @return callable(mixed): bool */
    private static function checker(string $kind): callable
    {
        return match ($kind) {
            'int' => is_int(...),
            'float' => is_numeric(...),
            'mixed' => static fn (): bool => true,
            'bool' => is_bool(...),
            default => is_string(...),
        };
    }

    /** Converts a property value to what json_encode writes; an empty message stays an object. */
    public static function out(mixed $v): mixed
    {
        if ($v instanceof Dto) {
            return $v->jsonSerialize() ?: new stdClass();
        }
        if ($v instanceof BackedEnum) {
            return $v->value;
        }
        if (is_array($v)) {
            return array_map(self::out(...), $v);
        }

        return $v;
    }
}
