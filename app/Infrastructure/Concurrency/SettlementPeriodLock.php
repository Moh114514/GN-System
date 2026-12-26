<?php

namespace App\Infrastructure\Concurrency;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Transaction-scoped advisory mutex for one agent and one consumption month.
 *
 * Settlement generation/refresh, order registration/correction/rollback/
 * restore/void/delete, imports and import rollback must all acquire the same
 * key(s) before reading or writing orders/commissions/settlements for that
 * agent-month. Keys are acquired in sorted order so multi-month operations
 * (for example moving an order between months) cannot deadlock each other.
 *
 * PostgreSQL advisory transaction locks are released automatically when the
 * transaction commits or rolls back, so no lock rows are left behind.
 */
final class SettlementPeriodLock
{
    private const PREFIX = 'gn:settlement-period:';

    public static function agentMonth(int $agentId, string $yearMonth): string
    {
        if (preg_match('/^\d{4}-\d{2}$/', $yearMonth) !== 1) {
            throw new LogicException('Settlement period lock requires YYYY-MM.');
        }

        return self::PREFIX.'agent:'.$agentId.':month:'.$yearMonth;
    }

    public static function forDate(int $agentId, DateTimeInterface|string $date): string
    {
        $month = $date instanceof DateTimeInterface
            ? CarbonImmutable::instance($date)->setTimezone('Asia/Shanghai')->format('Y-m')
            : CarbonImmutable::parse($date, 'Asia/Shanghai')->format('Y-m');

        return self::agentMonth($agentId, $month);
    }

    /**
     * @param  list<DateTimeInterface|string|null>  $dates
     * @return list<string>
     */
    public static function scopesForDates(int $agentId, array $dates): array
    {
        $scopes = [];
        foreach ($dates as $date) {
            if ($date === null || $date === '') {
                continue;
            }
            $scopes[] = self::forDate($agentId, $date);
        }

        return self::normalize($scopes);
    }

    /**
     * Acquire one or more agent-month locks in deterministic sorted order.
     *
     * Must be called inside the same database transaction that reads or writes
     * the business facts being protected; the lock is released at commit or
     * rollback and never has to be unlocked manually.
     *
     * @param  list<string>  $scopes
     * @return list<string> the normalized lock keys acquired
     */
    public static function lockScopes(array $scopes): array
    {
        $scopes = self::normalize($scopes);
        if ($scopes === []) {
            return [];
        }
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Settlement period locks must be acquired inside a database transaction.');
        }

        foreach ($scopes as $scope) {
            DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0)) AS lock_acquired', [$scope]);
        }

        return $scopes;
    }

    /**
     * @param  list<string>  $scopes
     * @return list<string>
     */
    private static function normalize(array $scopes): array
    {
        $scopes = array_values(array_unique(array_filter(
            $scopes,
            static fn (string $scope): bool => $scope !== '',
        )));
        sort($scopes, SORT_STRING);

        return $scopes;
    }
}
