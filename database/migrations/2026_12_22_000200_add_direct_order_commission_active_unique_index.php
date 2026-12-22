<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('direct_order_commissions')
            ->select('order_id')
            ->selectRaw('COUNT(*)::int AS active_count')
            ->where('status', 'active')
            ->groupBy('order_id')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('order_id')
            ->get();

        if ($duplicates->isNotEmpty()) {
            $sample = $duplicates->take(20)
                ->map(static fn (object $row): string => (int) $row->order_id.'('.(int) $row->active_count.')')
                ->implode(', ');

            throw new RuntimeException(
                'Cannot add the active direct commission unique index: '
                .$duplicates->count()
                .' order(s) have multiple active rows. Sample order IDs (active count): '.$sample.'. '
                .'Resolve the duplicate commission facts before retrying; the migration did not modify any rows.',
            );
        }

        DB::statement("CREATE UNIQUE INDEX direct_order_commissions_active_order_unique ON direct_order_commissions (order_id) WHERE status = 'active'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS direct_order_commissions_active_order_unique');
    }
};
