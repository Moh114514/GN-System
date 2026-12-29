<?php

namespace App\Modules\Settlement\Application\Services;

/**
 * Canonical JSON hashing used by reconciliation previews and idempotency.
 * Associative keys are sorted; list order is preserved after callers sort
 * row collections by stable business keys.
 */
final class SettlementFactHasher
{
    public static function hash(mixed $value): string
    {
        return hash('sha256', json_encode(self::canonical($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    public static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            if (is_object($value)) {
                return self::canonical((array) $value);
            }

            return $value;
        }
        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::canonical($item), $value);
        }
        $normalised = [];
        foreach ($value as $key => $item) {
            $normalised[(string) $key] = self::canonical($item);
        }
        ksort($normalised);

        return $normalised;
    }

    public static function normaliseSnapshot(mixed $snapshot): mixed
    {
        if (is_string($snapshot)) {
            $decoded = json_decode($snapshot, true);

            return is_array($decoded) ? self::normaliseSnapshot($decoded) : $snapshot;
        }
        if (! is_array($snapshot)) {
            return $snapshot;
        }
        if (array_is_list($snapshot)) {
            return array_map(static fn (mixed $item): mixed => self::normaliseSnapshot($item), $snapshot);
        }
        $normalised = [];
        foreach ($snapshot as $key => $item) {
            $normalised[(string) $key] = self::normaliseSnapshot($item);
        }
        ksort($normalised);

        return $normalised;
    }
}
