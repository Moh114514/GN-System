<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('settlement_update_operations')) {
            Schema::create('settlement_update_operations', function (Blueprint $table): void {
                $table->id();
                $table->date('period_start');
                $table->date('period_end');
                $table->uuid('settlement_run_id')->nullable();
                $table->foreign('settlement_run_id')->references('id')->on('settlement_runs')->nullOnDelete();
                $table->string('action', 32);
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('request_id', 64)->unique();
                $table->char('request_hash', 64);
                $table->text('reason');
                $table->string('status', 24)->default('pending');
                $table->unsignedInteger('total_items')->default(0);
                $table->unsignedInteger('succeeded_items')->default(0);
                $table->unsignedInteger('unchanged_items')->default(0);
                $table->unsignedInteger('stale_items')->default(0);
                $table->unsignedInteger('failed_items')->default(0);
                $table->unsignedInteger('manual_items')->default(0);
                $table->timestamp('queued_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->index(['period_start', 'period_end']);
                $table->index(['actor_id', 'created_at']);
                $table->index('status');
            });
        }

        if (! Schema::hasTable('settlement_update_previews')) {
            Schema::create('settlement_update_previews', function (Blueprint $table): void {
                $table->string('token', 64)->primary();
                $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
                $table->string('action', 32);
                $table->date('period_start');
                $table->date('period_end');
                $table->foreignId('agent_id')->constrained('agents')->restrictOnDelete();
                $table->foreignId('settlement_id')->nullable()->constrained('settlements')->restrictOnDelete();
                $table->uuid('settlement_run_id')->nullable();
                $table->foreign('settlement_run_id')->references('id')->on('settlement_runs')->nullOnDelete();
                $table->char('before_hash', 64);
                $table->char('after_hash', 64);
                $table->jsonb('payload')->default('{}');
                $table->timestamp('expires_at');
                $table->timestamp('consumed_at')->nullable();
                $table->foreignId('consumed_by_operation_id')->nullable()->constrained('settlement_update_operations')->nullOnDelete();
                $table->timestamps();
                $table->index(['actor_id', 'action', 'agent_id']);
                $table->index('expires_at');
            });
        }

        if (! Schema::hasTable('settlement_update_items')) {
            Schema::create('settlement_update_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('operation_id')->constrained('settlement_update_operations')->cascadeOnDelete();
                $table->foreignId('agent_id')->constrained('agents')->restrictOnDelete();
                $table->string('action', 32);
                $table->foreignId('target_settlement_id')->nullable()->constrained('settlements')->restrictOnDelete();
                $table->string('preview_token', 64)->nullable()->index();
                $table->char('before_hash', 64)->nullable();
                $table->char('after_hash', 64)->nullable();
                $table->jsonb('before_facts')->nullable();
                $table->jsonb('after_facts')->nullable();
                $table->jsonb('diff')->nullable();
                $table->string('status', 24)->default('pending');
                $table->string('outcome_code', 64)->nullable();
                $table->string('error_message_key', 160)->nullable();
                $table->jsonb('error_parameters')->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('executed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('retry_of_item_id')->nullable()->constrained('settlement_update_items')->nullOnDelete();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();
                $table->unique(['operation_id', 'agent_id', 'action'], 'settlement_update_items_operation_agent_action_unique');
                $table->index(['status', 'updated_at']);
                $table->index(['action', 'status']);
            });
        }

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE settlement_update_operations DROP CONSTRAINT IF EXISTS settlement_update_operations_status_check');
            DB::statement("ALTER TABLE settlement_update_operations ADD CONSTRAINT settlement_update_operations_status_check CHECK (status IN ('pending', 'running', 'completed', 'partial_success', 'failed'))");
            DB::statement('ALTER TABLE settlement_update_operations DROP CONSTRAINT IF EXISTS settlement_update_operations_action_check');
            DB::statement("ALTER TABLE settlement_update_operations ADD CONSTRAINT settlement_update_operations_action_check CHECK (action IN ('refresh', 'supplement', 'link'))");
            DB::statement('ALTER TABLE settlement_update_items DROP CONSTRAINT IF EXISTS settlement_update_items_status_check');
            DB::statement("ALTER TABLE settlement_update_items ADD CONSTRAINT settlement_update_items_status_check CHECK (status IN ('pending', 'processing', 'succeeded', 'unchanged', 'stale', 'failed', 'manual'))");
            DB::statement('ALTER TABLE settlement_update_items DROP CONSTRAINT IF EXISTS settlement_update_items_action_check');
            DB::statement("ALTER TABLE settlement_update_items ADD CONSTRAINT settlement_update_items_action_check CHECK (action IN ('refresh', 'supplement', 'link'))");
        }
    }

    public function down(): void
    {
        $hasData = (Schema::hasTable('settlement_update_operations') && DB::table('settlement_update_operations')->exists())
            || (Schema::hasTable('settlement_update_items') && DB::table('settlement_update_items')->exists())
            || (Schema::hasTable('settlement_update_previews') && DB::table('settlement_update_previews')->exists());
        if ($hasData) {
            throw new RuntimeException('月结更新操作或预览记录已存在；请先备份并通过受控恢复方案处理，禁止直接回滚此迁移。');
        }

        Schema::dropIfExists('settlement_update_items');
        Schema::dropIfExists('settlement_update_previews');
        Schema::dropIfExists('settlement_update_operations');
    }
};
