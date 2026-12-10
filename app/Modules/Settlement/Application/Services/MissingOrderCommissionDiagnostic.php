<?php

namespace App\Modules\Settlement\Application\Services;

use Illuminate\Support\Facades\DB;

final class MissingOrderCommissionDiagnostic
{
    /** @return array{string, int, string} */
    public function summarize(): array
    {
        $query = DB::table('orders as o')
            ->where('o.status', 'completed')
            ->where('o.record_status', 'active')
            ->where('o.source_type', 'agent')
            ->whereNull('o.deleted_at')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('order_commissions as oc')->whereColumn('oc.order_id', 'o.id'));

        return [
            '已完成代理商订单缺少推广费快照',
            (clone $query)->count(),
            $query->orderBy('o.id')->limit(100)->pluck('o.id')->implode(', '),
        ];
    }
}
