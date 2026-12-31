<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('settlement_late_requests')) {
            return;
        }

        Schema::create('settlement_late_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('request_id', 36);
            $table->foreignId('case_id')->constrained('settlement_late_cases')->restrictOnDelete();
            $table->string('action', 16);
            $table->char('payload_hash', 64);
            $table->string('preview_token', 64);
            $table->unsignedInteger('expected_revision');
            $table->unsignedInteger('result_revision');
            $table->string('result_status', 32);
            $table->foreignId('result_event_id')->nullable()->constrained('settlement_late_case_events')->restrictOnDelete();
            $table->foreignId('result_adjustment_id')->nullable()->constrained('settlement_adjustments')->restrictOnDelete();
            $table->string('result_adjustment_key', 128)->nullable();
            $table->jsonb('result_snapshot')->default('{}');
            $table->timestamps();

            $table->unique(['actor_id', 'request_id'], 'settlement_late_requests_actor_request_unique');
            $table->index(['case_id', 'action'], 'settlement_late_requests_case_action_index');
            $table->index('result_event_id', 'settlement_late_requests_result_event_index');
            $table->index('result_adjustment_id', 'settlement_late_requests_result_adjustment_index');
        });

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE settlement_late_requests DROP CONSTRAINT IF EXISTS settlement_late_requests_action_check');
            DB::statement("ALTER TABLE settlement_late_requests ADD CONSTRAINT settlement_late_requests_action_check CHECK (action IN ('revise', 'reverse'))");
            DB::statement('ALTER TABLE settlement_late_requests DROP CONSTRAINT IF EXISTS settlement_late_requests_result_status_check');
            DB::statement("ALTER TABLE settlement_late_requests ADD CONSTRAINT settlement_late_requests_result_status_check CHECK (result_status IN ('posted', 'reversed'))");
            DB::statement('ALTER TABLE settlement_late_requests DROP CONSTRAINT IF EXISTS settlement_late_requests_expected_revision_check');
            DB::statement('ALTER TABLE settlement_late_requests ADD CONSTRAINT settlement_late_requests_expected_revision_check CHECK (expected_revision >= 1)');
            DB::statement('ALTER TABLE settlement_late_requests DROP CONSTRAINT IF EXISTS settlement_late_requests_result_revision_check');
            DB::statement('ALTER TABLE settlement_late_requests ADD CONSTRAINT settlement_late_requests_result_revision_check CHECK (result_revision >= 1)');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('settlement_late_requests') && DB::table('settlement_late_requests')->exists()) {
            throw new RuntimeException('补差修订/冲正请求记录已存在；请先备份并走受控恢复，禁止直接回滚');
        }

        Schema::dropIfExists('settlement_late_requests');
    }
};
