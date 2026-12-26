<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const OLD_CODES = "'duplicate','misentry','test','wrong_link','other'";

    private const NEW_CODES = "'duplicate','misentry','test','wrong_link','no_arrival','customer_cancel','customer_request','other'";

    public function up(): void
    {
        DB::statement('ALTER TABLE order_lifecycle_snapshots DROP CONSTRAINT IF EXISTS order_lifecycle_snapshots_reason_code_check');
        DB::statement(
            'ALTER TABLE order_lifecycle_snapshots ADD CONSTRAINT order_lifecycle_snapshots_reason_code_check CHECK (reason_code IS NULL OR reason_code IN ('
            .self::NEW_CODES.'))',
        );
    }

    public function down(): void
    {
        if (DB::table('order_lifecycle_snapshots')->whereIn('reason_code', ['no_arrival', 'customer_cancel', 'customer_request'])->exists()) {
            throw new RuntimeException('订单生命周期快照已记录新增原因码，禁止自动回滚；请保留新原因码并通过受控补偿流程处理。');
        }

        DB::statement('ALTER TABLE order_lifecycle_snapshots DROP CONSTRAINT IF EXISTS order_lifecycle_snapshots_reason_code_check');
        DB::statement(
            'ALTER TABLE order_lifecycle_snapshots ADD CONSTRAINT order_lifecycle_snapshots_reason_code_check CHECK (reason_code IS NULL OR reason_code IN ('
            .self::OLD_CODES.'))',
        );
    }
};
