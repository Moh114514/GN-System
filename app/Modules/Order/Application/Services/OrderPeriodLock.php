<?php

namespace App\Modules\Order\Application\Services;

use App\Infrastructure\Concurrency\SettlementPeriodLock;
use App\Modules\Order\Infrastructure\Models\Order;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Order-side adapter for the shared agent + consumption-month mutex.
 *
 * Settlement ignores orders without an agent or occurred_on, so those orders
 * do not take a period lock. Multi-month corrections lock both months up front
 * in sorted order; after row locks are taken callers must re-run
 * ensureOrderLocked() so a concurrent month move cannot leave a new month
 * unprotected.
 */
final class OrderPeriodLock
{
    /**
     * @return list<string>
     */
    public static function scopesForOrder(Order $order): array
    {
        return self::scopesForAgentDate(
            $order->agent_id === null ? null : (int) $order->agent_id,
            $order->occurred_on,
        );
    }

    /**
     * @return list<string>
     */
    public static function scopesForAgentDate(?int $agentId, DateTimeInterface|string|null $date): array
    {
        if ($agentId === null || $agentId < 1 || $date === null || $date === '') {
            return [];
        }

        return [SettlementPeriodLock::forDate($agentId, $date)];
    }

    /**
     * Acquire all locks up front before row locks are taken.
     *
     * @param  list<string>  $extraScopes
     * @return list<string>
     */
    public static function lockForOrder(Order $order, array $extraScopes = []): array
    {
        return SettlementPeriodLock::lockScopes([
            ...self::scopesForOrder($order),
            ...$extraScopes,
        ]);
    }

    /**
     * Acquire additional locks discovered after the row lock was obtained.
     *
     * @param  list<string>  $lockedScopes
     * @return list<string>
     */
    public static function ensureOrderLocked(Order $order, array $lockedScopes): array
    {
        $missing = array_values(array_diff(self::scopesForOrder($order), $lockedScopes));
        if ($missing === []) {
            return $lockedScopes;
        }

        return SettlementPeriodLock::lockScopes([...$lockedScopes, ...$missing]);
    }

    /**
     * @param  list<string>  $extraScopes
     * @return list<string>
     */
    public static function lockForAgentDate(?int $agentId, DateTimeInterface|string|null $date, array $extraScopes = []): array
    {
        return SettlementPeriodLock::lockScopes([
            ...self::scopesForAgentDate($agentId, $date),
            ...$extraScopes,
        ]);
    }

    public static function scopeForAgentDate(?int $agentId, DateTimeInterface|string|null $date): ?string
    {
        return self::scopesForAgentDate($agentId, $date)[0] ?? null;
    }

    public static function dateScope(int $agentId, CarbonImmutable $date): string
    {
        return SettlementPeriodLock::forDate($agentId, $date);
    }
}
