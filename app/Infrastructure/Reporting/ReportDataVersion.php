<?php

namespace App\Infrastructure\Reporting;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Shared, language-neutral data version for cached reporting snapshots.
 *
 * Order, commission and settlement write paths call bump() after a successful
 * commit so dashboards and exports do not serve stale aggregates for up to the
 * cache TTL. Cache failures never break a business write.
 */
final class ReportDataVersion
{
    public const CACHE_KEY = 'report:data-version';

    public static function current(): int
    {
        try {
            $value = Cache::get(self::CACHE_KEY);

            return is_numeric($value) ? max(1, (int) $value) : 1;
        } catch (Throwable $exception) {
            Log::warning('Report data version read failed; using base version.', [
                'exception' => $exception->getMessage(),
            ]);

            return 1;
        }
    }

    public static function bump(): void
    {
        try {
            Cache::add(self::CACHE_KEY, 1, now()->addDays(30));
            Cache::increment(self::CACHE_KEY);
        } catch (Throwable $exception) {
            Log::warning('Report data version bump failed; cached snapshots expire by TTL.', [
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
