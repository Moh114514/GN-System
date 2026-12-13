<?php

namespace App\Modules\DataImport\Application\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class HistoricalOrderFacts
{
    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public static function errors(array $data): array
    {
        $errors = [];
        $date = $data['occurred_on'] ?? null;
        if (! is_string($date) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $errors[] = __('data_import.actual_consumption_required');
        }

        $rate = $data['rate_bps'] ?? null;
        $fee = $data['commission_krw'] ?? null;
        if (! is_int($rate) || $rate < 0 || $rate > 10000 || ! is_int($fee) || $fee < 0) {
            $errors[] = __('data_import.historical_commission_required');
        } else {
            $expected = BigDecimal::of((int) ($data['amount_krw'] ?? 0))
                ->multipliedBy($rate)->dividedBy(10000, 0, RoundingMode::HalfUp)->toInt();
            if ($expected !== $fee) {
                $errors[] = __('data_import.historical_commission_mismatch', ['amount' => $expected]);
            }
        }

        return $errors;
    }
}
