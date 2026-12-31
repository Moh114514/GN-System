<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('settlement_late_cases')) {
            Schema::create('settlement_late_cases', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('source_order_id')->constrained('orders')->restrictOnDelete();
                $table->foreignId('order_commission_id')->nullable()->constrained('order_commissions')->restrictOnDelete();
                $table->foreignId('agent_id')->constrained('agents')->restrictOnDelete();
                $table->date('source_period_start');
                $table->date('source_period_end');
                $table->foreignId('source_settlement_id')->nullable()->constrained('settlements')->restrictOnDelete();
                $table->char('source_fingerprint', 64);
                $table->jsonb('source_facts')->default('{}');
                $table->bigInteger('source_consumption_krw');
                $table->bigInteger('source_commission_krw');
                $table->bigInteger('confirmed_consumption_krw');
                $table->bigInteger('confirmed_commission_krw');
                $table->string('status', 32)->default('pending_review');
                $table->unsignedInteger('revision')->default(1);
                $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
                $table->timestamp('submitted_at');
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('review_note')->nullable();
                $table->text('return_reason')->nullable();
                $table->text('evidence_reference')->nullable();
                $table->date('offline_payment_date')->nullable();
                $table->string('offline_currency', 3)->nullable();
                $table->decimal('offline_amount', 18, 2)->nullable();
                $table->decimal('offline_exchange_rate', 18, 6)->nullable();
                $table->string('offline_payee', 255)->nullable();
                $table->boolean('offline_payee_matches_agent')->default(false);
                $table->foreignId('offline_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('offline_confirmed_at')->nullable();
                $table->foreignId('target_settlement_id')->nullable()->constrained('settlements')->restrictOnDelete();
                $table->text('skip_reason')->nullable();
                $table->foreignId('target_selected_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('target_selected_at')->nullable();
                $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('posted_at')->nullable();
                $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->text('reversal_reason')->nullable();
                $table->timestamps();
                $table->unique('source_order_id');
                $table->index(['status', 'agent_id']);
                $table->index('source_settlement_id');
                $table->index('target_settlement_id');
                $table->index('order_commission_id');
            });
        }

        if (! Schema::hasTable('settlement_late_case_events')) {
            Schema::create('settlement_late_case_events', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('late_case_id')->constrained('settlement_late_cases')->cascadeOnDelete();
                $table->string('event', 32);
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedInteger('revision')->nullable();
                $table->string('from_status', 32)->nullable();
                $table->string('to_status', 32)->nullable();
                $table->jsonb('before')->nullable();
                $table->jsonb('after')->nullable();
                $table->text('reason')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['late_case_id', 'id']);
            });
        }

        if (! Schema::hasColumn('settlement_adjustments', 'kind')) {
            Schema::table('settlement_adjustments', function (Blueprint $table): void {
                $table->string('kind', 32)->default('unknown')->after('adjustment_key');
            });
        }
        if (! Schema::hasColumn('settlement_adjustments', 'late_case_id')) {
            Schema::table('settlement_adjustments', function (Blueprint $table): void {
                $table->foreignId('late_case_id')->nullable()->after('order_commission_id')->constrained('settlement_late_cases')->restrictOnDelete();
                $table->unsignedInteger('revision')->nullable()->after('late_case_id');
                $table->foreignId('reserved_target_settlement_id')->nullable()->after('target_settlement_id')->constrained('settlements')->restrictOnDelete();
                $table->index(['late_case_id', 'revision'], 'settlement_adjustments_late_case_revision_index');
                $table->index('reserved_target_settlement_id', 'settlement_adjustments_reserved_target_index');
                $table->index('kind', 'settlement_adjustments_kind_index');
            });
        }

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE settlement_adjustments DROP CONSTRAINT IF EXISTS settlement_adjustments_kind_check');
            DB::statement("ALTER TABLE settlement_adjustments ADD CONSTRAINT settlement_adjustments_kind_check CHECK (kind IN ('unknown', 'paid_order_correction', 'negative_balance_carry', 'late_order', 'late_reversal'))");
            DB::statement('ALTER TABLE settlement_late_cases DROP CONSTRAINT IF EXISTS settlement_late_cases_status_check');
            DB::statement("ALTER TABLE settlement_late_cases ADD CONSTRAINT settlement_late_cases_status_check CHECK (status IN ('pending_review', 'returned', 'awaiting_target', 'posted', 'offline_paid', 'reversed', 'dismissed'))");
            DB::statement('ALTER TABLE settlement_adjustments DROP CONSTRAINT IF EXISTS settlement_adjustments_revision_check');
            DB::statement('ALTER TABLE settlement_adjustments ADD CONSTRAINT settlement_adjustments_revision_check CHECK (revision IS NULL OR revision >= 1)');
        }

        // Only classify legacy rows whose provenance can be proven from stable
        // keys or the structured snapshot written by the existing gateways.
        // Everything else remains "unknown" for manual review.
        DB::table('settlement_adjustments')
            ->where('kind', 'unknown')
            ->where(function ($query): void {
                $query->where('adjustment_key', 'like', 'carry:settlement:%')
                    ->orWhereRaw("snapshot->>'source' = ?", ['negative_balance_carry']);
            })
            ->update(['kind' => 'negative_balance_carry']);

        DB::table('settlement_adjustments')
            ->where('kind', 'unknown')
            ->whereNotNull('source_order_id')
            ->whereNotNull('original_settlement_id')
            ->whereRaw("jsonb_exists(snapshot, 'before')")
            ->whereRaw("jsonb_exists(snapshot, 'after')")
            ->update(['kind' => 'paid_order_correction']);
    }

    public function down(): void
    {
        $hasLateData = (Schema::hasTable('settlement_late_cases') && DB::table('settlement_late_cases')->exists())
            || (Schema::hasTable('settlement_late_case_events') && DB::table('settlement_late_case_events')->exists())
            || (Schema::hasColumn('settlement_adjustments', 'kind')
                && DB::table('settlement_adjustments')->where('kind', '!=', 'unknown')->exists());
        if ($hasLateData) {
            throw new RuntimeException('补结个案、事件或已分类差额已存在；请先备份并通过受控恢复方案处理，禁止直接回滚此迁移。');
        }

        if (Schema::hasColumn('settlement_adjustments', 'kind') && Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE settlement_adjustments DROP CONSTRAINT IF EXISTS settlement_adjustments_kind_check');
            DB::statement('ALTER TABLE settlement_adjustments DROP CONSTRAINT IF EXISTS settlement_adjustments_revision_check');
        }

        if (Schema::hasColumn('settlement_adjustments', 'late_case_id')) {
            Schema::table('settlement_adjustments', function (Blueprint $table): void {
                $table->dropIndex('settlement_adjustments_late_case_revision_index');
                $table->dropIndex('settlement_adjustments_reserved_target_index');
                $table->dropIndex('settlement_adjustments_kind_index');
                $table->dropConstrainedForeignId('reserved_target_settlement_id');
                $table->dropConstrainedForeignId('late_case_id');
                $table->dropColumn(['revision', 'kind']);
            });
        }

        Schema::dropIfExists('settlement_late_case_events');
        Schema::dropIfExists('settlement_late_cases');
    }
};
