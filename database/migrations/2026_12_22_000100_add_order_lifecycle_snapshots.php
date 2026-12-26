<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_lifecycle_snapshots', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->uuid('operation_id')->unique();
            $table->string('action', 32);
            $table->char('payload_hash', 64);
            $table->string('before_status', 16);
            $table->string('before_record_status', 16);
            $table->timestampTz('before_deleted_at')->nullable();
            $table->string('before_version', 32);
            $table->string('after_version', 32);
            $table->jsonb('snapshot')->nullable();
            $table->string('provenance', 24)->default('runtime');
            $table->foreignId('restored_from_snapshot_id')->nullable()
                ->constrained('order_lifecycle_snapshots')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason_code', 24)->nullable();
            $table->text('reason')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique('restored_from_snapshot_id', 'order_lifecycle_snapshots_restored_from_unique');
            $table->index(['order_id', 'id'], 'order_lifecycle_snapshots_order_id_index');
            $table->index(['order_id', 'action', 'created_at'], 'order_lifecycle_snapshots_order_action_index');
            $table->index(['order_id', 'before_version'], 'order_lifecycle_snapshots_order_version_index');
        });

        DB::statement(
            'ALTER TABLE order_lifecycle_snapshots ADD CONSTRAINT order_lifecycle_snapshots_action_check CHECK (action IN ('
            ."'updated','corrected','cancelled','reopened','deleted','restored','rollback_completed','void_completed',"
            ."'delete_with_effects','complete_existing','reconfirmed','restore_completion','restore_original'))",
        );
        DB::statement(
            "ALTER TABLE order_lifecycle_snapshots ADD CONSTRAINT order_lifecycle_snapshots_provenance_check CHECK (provenance IN ('runtime','audit_reconstruction'))",
        );
        DB::statement(
            "ALTER TABLE order_lifecycle_snapshots ADD CONSTRAINT order_lifecycle_snapshots_reason_code_check CHECK (reason_code IS NULL OR reason_code IN ('duplicate','misentry','test','wrong_link','other'))",
        );
    }

    public function down(): void
    {
        if (Schema::hasTable('order_lifecycle_snapshots') && DB::table('order_lifecycle_snapshots')->exists()) {
            throw new RuntimeException('订单生命周期快照已记录操作、回退或恢复事实，禁止自动回滚；请保留新表并通过受控补偿流程处理。');
        }

        Schema::dropIfExists('order_lifecycle_snapshots');
    }
};
