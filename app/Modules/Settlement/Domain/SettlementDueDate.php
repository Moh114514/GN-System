<?php

namespace App\Modules\Settlement\Domain;

use Carbon\CarbonImmutable;

final class SettlementDueDate
{
    public static function forConsumptionMonth(CarbonImmutable $date): string
    {
        return $date->startOfMonth()->addMonth()->addDays(9)->toDateString();
    }
}
