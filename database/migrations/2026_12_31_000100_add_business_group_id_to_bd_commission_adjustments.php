<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('bd_commission_adjustments', 'business_group_id')) {
            Schema::table('bd_commission_adjustments', function (Blueprint $table): void {
                $table->unsignedBigInteger('business_group_id')->nullable()->after('bd_user_id');
                $table->index(['quarterly_commission_id', 'business_group_id'], 'bd_commission_adjustments_period_group_idx');
                $table->index(['source_quarterly_commission_id', 'business_group_id'], 'bd_commission_adjustments_source_period_group_idx');
            });
        }

        // Conservative backfill for historical rows whose business group can be
        // proven without guessing. Ambiguous or orderless rows stay NULL.
        $adjustments = DB::table('bd_commission_adjustments')
            ->whereNull('business_group_id')
            ->whereNotNull('source_order_id')
            ->orderBy('id')
            ->get(['id', 'bd_user_id', 'amount_krw', 'source_order_id', 'source_quarterly_commission_id']);

        foreach ($adjustments as $adjustment) {
            $groupId = null;
            $adjustmentBdId = $adjustment->bd_user_id === null ? null : (int) $adjustment->bd_user_id;

            // Pass 1: negative reversals linked to a source quarter item.
            if ($adjustment->source_quarterly_commission_id !== null && (int) $adjustment->amount_krw < 0) {
                $sourceItems = DB::table('bd_quarterly_commission_items')
                    ->where('quarterly_commission_id', (int) $adjustment->source_quarterly_commission_id)
                    ->where('order_id', (int) $adjustment->source_order_id)
                    ->get(['bd_user_id', 'business_group_id']);

                if ($sourceItems->count() === 1) {
                    $sourceItem = $sourceItems->first();
                    $itemBdId = $sourceItem->bd_user_id === null ? null : (int) $sourceItem->bd_user_id;
                    $itemGroupId = $sourceItem->business_group_id === null ? null : (int) $sourceItem->business_group_id;
                    if ($itemGroupId !== null && $itemGroupId > 0 && ($adjustmentBdId === null || $adjustmentBdId === $itemBdId)) {
                        $groupId = $itemGroupId;
                    }
                }
            }

            // Pass 2: remaining rows provably matching the order attribution snapshot.
            if ($groupId === null) {
                $rawSnapshot = DB::table('orders')
                    ->where('id', (int) $adjustment->source_order_id)
                    ->value('business_attribution_snapshot');
                $snapshot = is_string($rawSnapshot)
                    ? json_decode($rawSnapshot, true)
                    : (is_array($rawSnapshot) ? $rawSnapshot : null);

                if (is_array($snapshot)) {
                    $group = is_array($snapshot['business_group'] ?? null) ? $snapshot['business_group'] : [];
                    $bd = is_array($group['bd_manager'] ?? null) ? $group['bd_manager'] : [];
                    $snapshotGroupId = isset($group['business_group_id']) && is_numeric($group['business_group_id']) && (int) $group['business_group_id'] > 0
                        ? (int) $group['business_group_id']
                        : null;
                    $snapshotBdId = isset($bd['user_id']) && is_numeric($bd['user_id']) && (int) $bd['user_id'] > 0
                        ? (int) $bd['user_id']
                        : null;

                    if ($snapshotGroupId !== null && ($adjustmentBdId === null || $adjustmentBdId === $snapshotBdId)) {
                        $groupId = $snapshotGroupId;
                    }
                }
            }

            if ($groupId !== null) {
                DB::table('bd_commission_adjustments')
                    ->where('id', (int) $adjustment->id)
                    ->whereNull('business_group_id')
                    ->update(['business_group_id' => $groupId]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('bd_commission_adjustments', 'business_group_id')) {
            if (DB::table('bd_commission_adjustments')->whereNotNull('business_group_id')->exists()) {
                throw new RuntimeException('BD提成调整已记录业务组归属事实，禁止直接回滚删除该字段。');
            }

            Schema::table('bd_commission_adjustments', function (Blueprint $table): void {
                $table->dropIndex('bd_commission_adjustments_period_group_idx');
                $table->dropIndex('bd_commission_adjustments_source_period_group_idx');
                $table->dropColumn('business_group_id');
            });
        }
    }
};
