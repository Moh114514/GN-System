<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentGradeAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Agent\Infrastructure\Models\PolicyGrade;
use App\Modules\Agent\Infrastructure\Models\PolicySystem;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Order\Application\Contracts\DailyOrderGateway;
use App\Modules\Order\Application\Data\DailyOrderData;
use App\Modules\Settlement\Application\Services\SettlementCoverageReader;
use App\Modules\Settlement\Application\Services\SettlementGenerator;
use App\Modules\Settlement\Application\Services\SettlementLateProgressService;
use App\Modules\Settlement\Application\Services\SettlementLateService;
use App\Modules\Settlement\Application\Services\SettlementRefreshService;
use App\Modules\Settlement\Application\Services\SettlementRunManager;
use App\Modules\Settlement\Application\Services\SettlementWorkflow;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementConfiguration;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateCase;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateCaseEvent;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateRequest;
use App\Modules\Settlement\Infrastructure\Models\SettlementUpdatePreview;
use App\Modules\Settlement\Presentation\Livewire\SettlementLateDetail;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DomainException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase 2 regression coverage (R07-R10, R13-R16): late revision/reversal
 * previews, target protection, validated refresh, request idempotency,
 * posting progress, rollback safety, legacy previews and CSV export.
 */
class SettlementFixPhaseTwoTest extends TestCase
{
    use RefreshDatabase;

    private User $submitter;

    private User $reviewer;

    private Institution $institution;

    private PolicyGrade $grade;

    private AgentTypeCode $type;

    private Agent $agent;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-08-01 09:00:00');
        config([
            'queue.default' => 'sync',
            'dingtalk.enabled' => false,
            'services.settlement_exchange_rate.enabled' => false,
            'settlements.late_write_enabled' => true,
        ]);
        Storage::fake('local');
        // Committed-connection concurrency tests bootstrap their own fixtures on
        // the pgsql_committed connection; seeding inside the RefreshDatabase
        // transaction here would hold row locks that block that connection.
        if (preg_match('/^test_(r08|r09)_concurrent_/', (string) $this->name()) === 1) {
            return;
        }
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        SettlementConfiguration::query()->updateOrCreate(
            ['effective_from' => '2026-01-01'],
            [
                'boundary_day' => 1,
                'generation_day' => 5,
                'trigger_time' => '09:00:00',
                'timezone' => 'Asia/Shanghai',
                'created_by' => null,
            ],
        );
        $this->submitter = User::factory()->superAdmin()->withTwoFactor()->create(['email' => 'p2-submitter@example.invalid']);
        $this->reviewer = User::factory()->superAdmin()->withTwoFactor()->create(['email' => 'p2-reviewer@example.invalid']);
        $system = PolicySystem::query()->create(['name' => '月结政策', 'is_active' => true]);
        $this->grade = PolicyGrade::query()->create([
            'policy_system_id' => $system->id,
            'name' => '标准级',
            'sort_order' => 10,
            'is_active' => true,
        ]);
        $this->type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $this->institution = Institution::query()->firstOrFail();
        CommissionRule::query()->create([
            'policy_grade_id' => $this->grade->id,
            'institution_id' => $this->institution->id,
            'rate_bps' => 1000,
            'effective_month' => '2026-01-01',
            'is_active' => true,
        ]);
        $this->agent = Agent::query()->create([
            'agent_type_code_id' => $this->type->id,
            'code' => 'P2-JG',
            'name' => '二期补结代理商',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        AgentGradeAssignment::query()->create([
            'agent_id' => $this->agent->id,
            'policy_grade_id' => $this->grade->id,
            'effective_month' => '2026-01-01',
            'approved_by' => $this->submitter->id,
            'reason' => '测试',
        ]);
        $this->customer = Customer::query()->create([
            'code' => 'P2-CUST-1',
            'name' => '二期漏单客户',
            'source_agent_id' => $this->agent->id,
            'owner_id' => $this->submitter->id,
        ]);
        Auth::login($this->submitter);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ---------------------------------------------------------------------
    // Shared scenario helpers
    // ---------------------------------------------------------------------

    private function late(): SettlementLateService
    {
        return app(SettlementLateService::class);
    }

    /** @return array{0: int, 1: Settlement} */
    private function settledJulyWithPendingAugust(int $augustNormalAmount = 300_000): array
    {
        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        $sourceOrder = $this->createOrder(500_000, '2026-07-11');
        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        $this->createOrder($augustNormalAmount, '2026-08-10');
        $run = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $target = Settlement::query()->where('settlement_run_id', $run->id)->where('agent_id', $this->agent->id)->sole();

        return [$sourceOrder, $target];
    }

    /**
     * @return array{0: SettlementLateCase, 1: Settlement}
     */
    private function postedCaseOnPendingAugust(): array
    {
        [$sourceOrder, $target] = $this->settledJulyWithPendingAugust();
        Auth::login($this->submitter);
        $case = $this->late()->submitCase($sourceOrder, '补录漏单', '2026-07-31', 'evidence-1');
        Auth::login($this->reviewer);
        $this->late()->approveForTarget($case->id, '未付款');
        $preview = $this->late()->previewTargetPost($case->id, (int) $target->id);
        $posted = $this->late()->postToTarget($case->id, $preview['preview_token'], '补结入账');

        return [$posted->fresh(), $target->fresh()];
    }

    /**
     * @return array{0: SettlementLateCase, 1: Settlement}
     */
    private function postedCaseOnSettledAugust(): array
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        $workflow->settle($target->id, $this->reviewer->id, null);

        return [$case, $target->fresh()];
    }

    /** @return array{case: SettlementLateCase, preview: array<string, mixed>, request_id: string} */
    private function revise(int $caseId, int $newConsumption, int $newCommission, string $reason, ?string $requestId = null): array
    {
        Auth::login($this->reviewer);
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $preview = $this->late()->previewRevision($caseId, $newConsumption, $newCommission, (int) $case->revision);
        $requestId ??= (string) Str::uuid();
        $result = $this->late()->revisePosted($caseId, $newConsumption, $newCommission, $reason, (int) $case->revision, $requestId, $preview['preview_token']);

        return ['case' => $result, 'preview' => $preview, 'request_id' => $requestId];
    }

    /** @return array{case: SettlementLateCase, preview: array<string, mixed>, request_id: string} */
    private function reverse(int $caseId, string $reason, ?string $requestId = null): array
    {
        Auth::login($this->reviewer);
        $case = SettlementLateCase::query()->findOrFail($caseId);
        $preview = $this->late()->previewReversal($caseId, (int) $case->revision);
        $requestId ??= (string) Str::uuid();
        $result = $this->late()->reversePosted($caseId, $reason, (int) $case->revision, $requestId, $preview['preview_token']);

        return ['case' => $result, 'preview' => $preview, 'request_id' => $requestId];
    }

    /** @return array<string, mixed>|null */
    private function progress(int $caseId): ?array
    {
        return app(SettlementLateProgressService::class)->forCase(SettlementLateCase::query()->findOrFail($caseId));
    }

    /** @param list<string> $allowedMessages */
    private function assertThrowsMessage(callable $action, array $allowedMessages, string $context = ''): DomainException
    {
        try {
            $action();
        } catch (DomainException $exception) {
            if ($allowedMessages !== []) {
                $this->assertContains($exception->getMessage(), $allowedMessages, $context);
            }

            return $exception;
        }
        $this->fail('Expected DomainException. '.$context);
    }

    /** @return array<string, mixed> */
    private function targetState(Settlement $target): array
    {
        $target->refresh();
        $items = DB::table('settlement_items')->where('settlement_id', $target->id)->orderBy('id')->get()->map(static fn ($row): array => [
            'order_commission_id' => (int) $row->order_commission_id,
            'consumption_krw' => (int) $row->consumption_krw,
            'commission_krw' => (int) $row->commission_krw,
            'rule_snapshot' => is_string($row->rule_snapshot) ? json_decode($row->rule_snapshot, true) : $row->rule_snapshot,
        ])->all();

        return [
            'status' => (string) $target->status,
            'generation_status' => (string) $target->generation_status,
            'total_consumption_krw' => (int) $target->total_consumption_krw,
            'total_commission_krw' => (int) $target->total_commission_krw,
            'item_count' => (int) $target->item_count,
            'snapshot' => $target->snapshot,
            'items' => $items,
        ];
    }

    /** @return array<string, int> */
    private function residueCounts(int $caseId): array
    {
        $adjustmentIds = SettlementAdjustment::query()->where('late_case_id', $caseId)->pluck('id')->all();

        return [
            'adjustments' => SettlementAdjustment::query()->where('late_case_id', $caseId)->count(),
            'events' => SettlementLateCaseEvent::query()->where('late_case_id', $caseId)->count(),
            'requests' => SettlementLateRequest::query()->where('case_id', $caseId)->count(),
            'audit' => DB::table('activity_log')->where('log_name', 'settlement')->whereIn('event', ['late_case_revised', 'late_case_reversed'])->whereIn('subject_id', [$caseId])->count(),
            'refresh_audit' => DB::table('activity_log')->where('log_name', 'settlement')->where('event', 'refreshed')->when($adjustmentIds !== [], fn ($q) => $q->whereRaw("properties->>'late_case_id' = ?", [(string) $caseId]))->count(),
            'total_refresh_audit' => DB::table('activity_log')->where('log_name', 'settlement')->where('event', 'refreshed')->count(),
        ];
    }

    private function createOrder(int $amount, string $occurredOn): int
    {
        return app(DailyOrderGateway::class)->create(new DailyOrderData(
            customerId: $this->customer->id,
            institutionId: $this->institution->id,
            agentId: $this->agent->id,
            projectName: '二期补结项目',
            amountKrw: $amount,
            status: 'completed',
            completedOn: CarbonImmutable::parse($occurredOn),
            translatorName: null,
            notes: null,
            ownerId: $this->submitter->id,
            ipAddress: '127.0.0.1',
        ));
    }

    private function startAndSettleJuly(): Settlement
    {
        $run = app(SettlementRunManager::class)->start('manual', $this->submitter->id);
        $settlement = Settlement::query()->where('settlement_run_id', $run->id)->where('agent_id', $this->agent->id)->sole();
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($settlement->id, '200', $this->submitter->id, null);
        $workflow->settle($settlement->id, $this->submitter->id, null);

        return $settlement->fresh();
    }

    // ---------------------------------------------------------------------
    // R07 - unconfirmed changes before revision/reversal are not absorbed
    // ---------------------------------------------------------------------

    public function test_r07_revision_and_reversal_reject_new_target_orders_without_absorption(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $revisePreview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $reversePreview = $late->previewReversal($case->id, 1);
        $before = $this->targetState($target);
        $residue = $this->residueCounts($case->id);

        // A new completed order appears in the target month after preview.
        $this->createOrder(200_000, '2026-08-20');

        $pendingMessage = __('settlements.late.errors.target_has_pending_changes');
        $staleMessage = __('settlements.late.errors.preview_stale');
        $this->assertThrowsMessage(
            fn () => $late->previewRevision($case->id, 600_000, 60_000, 1),
            [$pendingMessage],
            'Fresh revision preview must reject a changed target.',
        );
        $this->assertThrowsMessage(
            fn () => $late->previewReversal($case->id, 1),
            [$pendingMessage],
            'Fresh reversal preview must reject a changed target.',
        );
        $this->assertThrowsMessage(
            fn () => $late->revisePosted($case->id, 600_000, 60_000, '不应吸收新订单', 1, (string) Str::uuid(), $revisePreview['preview_token']),
            [$pendingMessage, $staleMessage],
            'Revision execution must reject a target that changed after preview.',
        );
        $this->assertThrowsMessage(
            fn () => $late->reversePosted($case->id, '不应吸收新订单', 1, (string) Str::uuid(), $reversePreview['preview_token']),
            [$pendingMessage, $staleMessage],
            'Reversal execution must reject a target that changed after preview.',
        );

        $this->assertSame($before, $this->targetState($target), 'Target items, totals and snapshot must stay unchanged.');
        $this->assertSame($residue, $this->residueCounts($case->id), 'Rejected operations must not leave adjustment/event/request/audit residue.');
        $fresh = SettlementLateCase::query()->findOrFail($case->id);
        $this->assertSame(1, (int) $fresh->revision);
        $this->assertSame('posted', $fresh->status);
        $this->assertSame(500_000, (int) $fresh->confirmed_consumption_krw);
        $this->assertSame(50_000, (int) $fresh->confirmed_commission_krw);
        $this->assertSame(2, DB::table('settlement_update_previews')->whereIn('token', [$revisePreview['preview_token'], $reversePreview['preview_token']])->whereNull('consumed_at')->count());
    }

    public function test_r07_revision_and_reversal_reject_unclaimed_target_adjustments_without_absorption(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $revisePreview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $reversePreview = $late->previewReversal($case->id, 1);
        $before = $this->targetState($target);
        $residue = $this->residueCounts($case->id);

        $foreign = SettlementAdjustment::query()->create([
            'agent_id' => $this->agent->id,
            'source_order_id' => null,
            'order_commission_id' => null,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'reserved_target_settlement_id' => null,
            'adjustment_key' => 'test:unconfirmed-other-adjustment:'.$case->id,
            'kind' => 'paid_order_correction',
            'eligible_period_start' => '2026-08-01',
            'consumption_delta_krw' => 10_000,
            'commission_delta_krw' => 1_000,
            'reason' => '其他待吸收调整',
            'created_by' => $this->reviewer->id,
            'snapshot' => ['source' => 'test'],
        ]);

        $pendingMessage = __('settlements.late.errors.target_has_pending_changes');
        $staleMessage = __('settlements.late.errors.preview_stale');
        $this->assertThrowsMessage(fn () => $late->previewRevision($case->id, 600_000, 60_000, 1), [$pendingMessage]);
        $this->assertThrowsMessage(fn () => $late->previewReversal($case->id, 1), [$pendingMessage]);
        $this->assertThrowsMessage(
            fn () => $late->revisePosted($case->id, 600_000, 60_000, '不应吸收其他调整', 1, (string) Str::uuid(), $revisePreview['preview_token']),
            [$pendingMessage, $staleMessage],
        );
        $this->assertThrowsMessage(
            fn () => $late->reversePosted($case->id, '不应吸收其他调整', 1, (string) Str::uuid(), $reversePreview['preview_token']),
            [$pendingMessage, $staleMessage],
        );

        $this->assertNull($foreign->fresh()->target_settlement_id);
        $this->assertNull($foreign->fresh()->reserved_target_settlement_id);
        $this->assertSame($before, $this->targetState($target));
        $this->assertSame($residue, $this->residueCounts($case->id));
        $this->assertSame(1, (int) SettlementLateCase::query()->findOrFail($case->id)->revision);
    }

    public function test_r07_equal_value_order_replacement_is_rejected_for_revision_and_reversal(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust(300_000);
        Auth::login($this->reviewer);
        $late = $this->late();
        $revisePreview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $reversePreview = $late->previewReversal($case->id, 1);
        $before = $this->targetState($target);
        $residue = $this->residueCounts($case->id);
        $originalOrderIds = collect($before['items'])
            ->map(static fn (array $item): int => (int) data_get($item, 'rule_snapshot.order.id'))
            ->filter()
            ->values()
            ->all();
        $this->assertCount(1, $originalOrderIds);

        // Replace the original target order with a different order carrying the same totals.
        $replacementOrder = $this->createOrder(300_000, '2026-08-12');
        DB::table('orders')->where('id', $originalOrderIds[0])->update(['settlement_excluded' => true]);

        $pendingMessage = __('settlements.late.errors.target_has_pending_changes');
        $staleMessage = __('settlements.late.errors.preview_stale');
        $this->assertThrowsMessage(fn () => $late->previewRevision($case->id, 600_000, 60_000, 1), [$pendingMessage, $staleMessage]);
        $this->assertThrowsMessage(fn () => $late->previewReversal($case->id, 1), [$pendingMessage, $staleMessage]);
        $this->assertThrowsMessage(
            fn () => $late->revisePosted($case->id, 600_000, 60_000, '等额换单不得吸收', 1, (string) Str::uuid(), $revisePreview['preview_token']),
            [$pendingMessage, $staleMessage],
        );
        $this->assertThrowsMessage(
            fn () => $late->reversePosted($case->id, '等额换单不得吸收', 1, (string) Str::uuid(), $reversePreview['preview_token']),
            [$pendingMessage, $staleMessage],
        );

        $after = $this->targetState($target);
        $this->assertSame($before, $after);
        $afterOrderIds = collect($after['items'])
            ->map(static fn (array $item): int => (int) data_get($item, 'rule_snapshot.order.id'))
            ->filter()
            ->values()
            ->all();
        $this->assertSame($originalOrderIds, $afterOrderIds, 'Original target item order id must be retained.');
        $this->assertNotContains($replacementOrder, $afterOrderIds);
        $this->assertSame($residue, $this->residueCounts($case->id));
        $this->assertSame(1, (int) SettlementLateCase::query()->findOrFail($case->id)->revision);
    }

    public function test_r07_locked_target_rejects_later_period_pollution_and_appends_unassigned_only(): void
    {
        [$case, $target] = $this->postedCaseOnSettledAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $beforeTarget = $this->targetState($target);
        $beforeTargetAdjustments = SettlementAdjustment::query()->where('target_settlement_id', $target->id)->orderBy('id')->get()->toArray();

        // Later-period orders and unposted adjustments must not touch the locked target.
        CarbonImmutable::setTestNow('2026-10-05 09:00:00');
        $septemberOrder = $this->createOrder(250_000, '2026-09-15');
        $septemberAdjustment = SettlementAdjustment::query()->create([
            'agent_id' => $this->agent->id,
            'source_order_id' => null,
            'order_commission_id' => null,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'reserved_target_settlement_id' => null,
            'adjustment_key' => 'test:later-period-adjustment:'.$case->id,
            'kind' => 'paid_order_correction',
            'eligible_period_start' => '2026-09-01',
            'consumption_delta_krw' => 5_000,
            'commission_delta_krw' => 500,
            'reason' => '后续期间调整',
            'created_by' => $this->reviewer->id,
            'snapshot' => ['source' => 'test'],
        ]);

        $preview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $this->assertSame('locked_target_next_period', $preview['target']['mode']);
        $this->assertSame('2026-09-01', $preview['pending']['eligible_period_start']);
        $revised = $late->revisePosted($case->id, 600_000, 60_000, '锁定目标后追加修订', 1, (string) Str::uuid(), $preview['preview_token']);
        $this->assertSame(2, (int) $revised->revision);
        $adjustment = SettlementAdjustment::query()->where('adjustment_key', 'late:case:'.$case->id.':revision:2')->sole();
        $this->assertNull($adjustment->target_settlement_id);
        $this->assertNull($adjustment->reserved_target_settlement_id);
        $this->assertSame('2026-09-01', $adjustment->eligible_period_start->toDateString());
        $this->assertSame(100_000, (int) $adjustment->consumption_delta_krw);
        $this->assertSame(10_000, (int) $adjustment->commission_delta_krw);

        $this->assertSame($beforeTarget, $this->targetState($target), 'Locked target totals, items and snapshot must stay unchanged.');
        $this->assertSame($beforeTargetAdjustments, SettlementAdjustment::query()->where('target_settlement_id', $target->id)->orderBy('id')->get()->toArray());
        $this->assertNull($septemberAdjustment->fresh()->target_settlement_id);
        $this->assertSame(250_000, (int) DB::table('orders')->where('id', $septemberOrder)->value('amount_krw'));

        // Reversal on the locked target also appends only an unassigned adjustment.
        $reversePreview = $late->previewReversal($case->id, 2);
        $this->assertSame('locked_target_next_period', $reversePreview['target']['mode']);
        $this->assertSame(['consumption_krw' => -600_000, 'commission_krw' => -60_000], $reversePreview['delta']);
        $reversed = $late->reversePosted($case->id, '锁定目标后冲正', 2, (string) Str::uuid(), $reversePreview['preview_token']);
        $this->assertSame('reversed', $reversed->status);
        $reversal = SettlementAdjustment::query()->where('adjustment_key', 'late:case:'.$case->id.':revision:3')->sole();
        $this->assertNull($reversal->target_settlement_id);
        $this->assertSame('2026-09-01', $reversal->eligible_period_start->toDateString());
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('consumption_delta_krw'));
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('commission_delta_krw'));
        $this->assertSame($beforeTarget, $this->targetState($target));
    }

    // ---------------------------------------------------------------------
    // R08 - same-version concurrency (real PostgreSQL worker processes)
    // ---------------------------------------------------------------------

    public function test_r08_expected_revision_mismatch_is_rejected_with_required_wording(): void
    {
        [$case] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $preview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $this->assertSame('该补差已被其他人修改，请重新加载并核对。', __('settlements.late.errors.revision_stale'));
        $this->assertThrowsMessage(
            fn () => $late->previewRevision($case->id, 600_000, 60_000, 2),
            [__('settlements.late.errors.revision_stale')],
        );
        $this->assertThrowsMessage(
            fn () => $late->revisePosted($case->id, 600_000, 60_000, '旧版本页面提交', 2, (string) Str::uuid(), $preview['preview_token']),
            [__('settlements.late.errors.revision_stale'), __('settlements.late.errors.preview_stale')],
        );
        $this->assertSame(1, (int) SettlementLateCase::query()->findOrFail($case->id)->revision);
        $this->assertSame(0, SettlementLateRequest::query()->where('case_id', $case->id)->count());
        $this->assertNull(SettlementUpdatePreview::query()->whereKey($preview['preview_token'])->value('consumed_at'));
    }

    public function test_r08_concurrent_same_revision_revisions_only_one_commits(): void
    {
        $baseline = $this->referenceTableSnapshot();
        $tracked = [];
        $this->runCommitted(function () use (&$tracked): void {
            try {
                [$case, $target] = $this->committedPostedCase($tracked);
                $reviewerB = $this->committedSecondReviewer($tracked);
                $this->assertNotSame($this->reviewer->id, $reviewerB->id);
                $late = $this->late();
                Auth::login($this->reviewer);
                $beforeTarget = $this->targetState($target);
                $previewA = $late->previewRevision($case->id, 600_000, 60_000, 1);
                Auth::login($reviewerB);
                $previewB = $late->previewRevision($case->id, 700_000, 70_000, 1);
                $this->assertSame($this->reviewer->id, (int) SettlementUpdatePreview::query()->whereKey($previewA['preview_token'])->value('actor_id'));
                $this->assertSame($reviewerB->id, (int) SettlementUpdatePreview::query()->whereKey($previewB['preview_token'])->value('actor_id'));
                $tracked['preview_tokens'] = [$previewA['preview_token'], $previewB['preview_token']];
                $reqA = (string) Str::uuid();
                $reqB = (string) Str::uuid();

                $results = $this->runLateWorkers([
                    [
                        'action' => 'revise',
                        'actor_id' => $this->reviewer->id,
                        'args' => [
                            'case_id' => $case->id, 'new_consumption_krw' => 600_000, 'new_commission_krw' => 60_000,
                            'reason' => '并发修订A', 'expected_revision' => 1, 'request_id' => $reqA, 'preview_token' => $previewA['preview_token'],
                        ],
                    ],
                    [
                        'action' => 'revise',
                        'actor_id' => $reviewerB->id,
                        'args' => [
                            'case_id' => $case->id, 'new_consumption_krw' => 700_000, 'new_commission_krw' => 70_000,
                            'reason' => '并发修订B', 'expected_revision' => 1, 'request_id' => $reqB, 'preview_token' => $previewB['preview_token'],
                        ],
                    ],
                ]);

                $winners = array_values(array_filter($results, static fn (array $r): bool => ($r['result']['ok'] ?? false) === true));
                $losers = array_values(array_filter($results, static fn (array $r): bool => ($r['result']['ok'] ?? false) !== true));
                $this->assertCount(1, $winners, 'Exactly one concurrent revision must commit: '.json_encode($results, JSON_UNESCAPED_UNICODE));
                $this->assertCount(1, $losers, 'Exactly one concurrent revision must conflict: '.json_encode($results, JSON_UNESCAPED_UNICODE));
                $this->assertSame(DomainException::class, $losers[0]['result']['class'] ?? null);
                $this->assertSame(__('settlements.late.errors.revision_stale'), $losers[0]['result']['message'] ?? null);

                $freshCase = SettlementLateCase::query()->findOrFail($case->id);
                $this->assertSame(2, (int) $freshCase->revision);
                $this->assertSame('posted', $freshCase->status);
                $this->assertSame(1, SettlementAdjustment::query()->where('late_case_id', $case->id)->where('adjustment_key', 'late:case:'.$case->id.':revision:2')->count());
                $this->assertSame(2, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
                $this->assertSame(1, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->where('event', 'revised')->count());
                $this->assertSame(1, SettlementLateRequest::query()->where('case_id', $case->id)->count());
                $this->assertSame(1, SettlementUpdatePreview::query()->whereIn('token', [$previewA['preview_token'], $previewB['preview_token']])->whereNotNull('consumed_at')->count());

                $winnerRevision = (int) $freshCase->confirmed_consumption_krw === 600_000 ? 1 : 0;
                $winnerRequest = SettlementLateRequest::query()->where('case_id', $case->id)->sole();
                $this->assertSame($winnerRevision === 1 ? $reqA : $reqB, $winnerRequest->request_id);
                $this->assertSame($winnerRevision === 1 ? $this->reviewer->id : $reviewerB->id, (int) $winnerRequest->actor_id);
                $this->assertSame(0, SettlementLateRequest::query()->where('case_id', $case->id)->where('actor_id', $winnerRevision === 1 ? $reviewerB->id : $this->reviewer->id)->count());
                $expectedDelta = $winnerRevision === 1 ? [100_000, 10_000] : [200_000, 20_000];
                $this->assertSame($beforeTarget['total_consumption_krw'] + $expectedDelta[0], (int) $target->fresh()->total_consumption_krw);
                $this->assertSame($beforeTarget['total_commission_krw'] + $expectedDelta[1], (int) $target->fresh()->total_commission_krw);
            } finally {
                $this->cleanupCommitted($tracked);
            }
        });
        $this->assertSame($baseline, $this->referenceTableSnapshot(), 'Committed concurrency test must restore reference/configuration baseline.');
    }

    public function test_r08_concurrent_revision_and_reversal_same_revision_only_one_commits(): void
    {
        $tracked = [];
        $this->runCommitted(function () use (&$tracked): void {
            try {
                [$case, $target] = $this->committedPostedCase($tracked);
                $reviewerB = $this->committedSecondReviewer($tracked);
                $this->assertNotSame($this->reviewer->id, $reviewerB->id);
                $late = $this->late();
                Auth::login($this->reviewer);
                $beforeTarget = $this->targetState($target);
                $revisePreview = $late->previewRevision($case->id, 600_000, 60_000, 1);
                Auth::login($reviewerB);
                $reversePreview = $late->previewReversal($case->id, 1);
                $this->assertSame($this->reviewer->id, (int) SettlementUpdatePreview::query()->whereKey($revisePreview['preview_token'])->value('actor_id'));
                $this->assertSame($reviewerB->id, (int) SettlementUpdatePreview::query()->whereKey($reversePreview['preview_token'])->value('actor_id'));
                $tracked['preview_tokens'] = [$revisePreview['preview_token'], $reversePreview['preview_token']];
                $reqR = (string) Str::uuid();
                $reqV = (string) Str::uuid();

                $results = $this->runLateWorkers([
                    [
                        'action' => 'revise',
                        'actor_id' => $this->reviewer->id,
                        'args' => [
                            'case_id' => $case->id, 'new_consumption_krw' => 600_000, 'new_commission_krw' => 60_000,
                            'reason' => '并发修订', 'expected_revision' => 1, 'request_id' => $reqR, 'preview_token' => $revisePreview['preview_token'],
                        ],
                    ],
                    [
                        'action' => 'reverse',
                        'actor_id' => $reviewerB->id,
                        'args' => [
                            'case_id' => $case->id, 'reason' => '并发冲正', 'expected_revision' => 1,
                            'request_id' => $reqV, 'preview_token' => $reversePreview['preview_token'],
                        ],
                    ],
                ]);

                $winners = array_values(array_filter($results, static fn (array $r): bool => ($r['result']['ok'] ?? false) === true));
                $losers = array_values(array_filter($results, static fn (array $r): bool => ($r['result']['ok'] ?? false) !== true));
                $this->assertCount(1, $winners, 'Exactly one concurrent revise/reverse must commit: '.json_encode($results, JSON_UNESCAPED_UNICODE));
                $this->assertCount(1, $losers, 'Exactly one concurrent revise/reverse must conflict: '.json_encode($results, JSON_UNESCAPED_UNICODE));
                $this->assertSame(DomainException::class, $losers[0]['result']['class'] ?? null);
                $this->assertContains($losers[0]['result']['message'], [
                    __('settlements.late.errors.revision_stale'),
                    __('settlements.late.errors.revise_only_posted'),
                    __('settlements.late.errors.reverse_only_posted'),
                    __('settlements.late.errors.preview_stale'),
                ]);

                $freshCase = SettlementLateCase::query()->findOrFail($case->id);
                $this->assertSame(2, (int) $freshCase->revision);
                $this->assertSame(2, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
                $this->assertSame(1, SettlementLateRequest::query()->where('case_id', $case->id)->count());
                $this->assertSame(1, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->whereIn('event', ['revised', 'reversed'])->count());
                $this->assertSame(1, SettlementUpdatePreview::query()->whereIn('token', [$revisePreview['preview_token'], $reversePreview['preview_token']])->whereNotNull('consumed_at')->count());
                $winnerRequestRow = SettlementLateRequest::query()->where('case_id', $case->id)->sole();
                $afterTarget = $this->targetState($target);
                if ($freshCase->status === 'reversed') {
                    $this->assertSame($reviewerB->id, (int) $winnerRequestRow->actor_id);
                    $this->assertSame('reverse', $winnerRequestRow->action);
                    $this->assertSame(300_000, $afterTarget['total_consumption_krw']);
                    $this->assertSame(30_000, $afterTarget['total_commission_krw']);
                    $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('consumption_delta_krw'));
                } else {
                    $this->assertSame($this->reviewer->id, (int) $winnerRequestRow->actor_id);
                    $this->assertSame('revise', $winnerRequestRow->action);
                    $this->assertSame('posted', $freshCase->status);
                    $this->assertSame($beforeTarget['total_consumption_krw'] + 100_000, $afterTarget['total_consumption_krw']);
                    $this->assertSame($beforeTarget['total_commission_krw'] + 10_000, $afterTarget['total_commission_krw']);
                }
            } finally {
                $this->cleanupCommitted($tracked);
            }
        });
    }

    public function test_r09_concurrent_same_request_returns_single_effect(): void
    {
        $tracked = [];
        $this->runCommitted(function () use (&$tracked): void {
            try {
                [$case, $target] = $this->committedPostedCase($tracked);
                Auth::login($this->reviewer);
                $late = $this->late();
                $beforeTarget = $this->targetState($target);
                $preview = $late->previewRevision($case->id, 600_000, 60_000, 1);
                $tracked['preview_tokens'] = [$preview['preview_token']];
                $requestId = (string) Str::uuid();
                $job = [
                    'action' => 'revise',
                    'actor_id' => $this->reviewer->id,
                    'args' => [
                        'case_id' => $case->id, 'new_consumption_krw' => 600_000, 'new_commission_krw' => 60_000,
                        'reason' => '同一请求并发提交', 'expected_revision' => 1, 'request_id' => $requestId, 'preview_token' => $preview['preview_token'],
                    ],
                ];
                $results = $this->runLateWorkers([$job, $job]);

                foreach ($results as $result) {
                    $this->assertTrue($result['result']['ok'] ?? false, 'Same-request concurrency must succeed for both callers: '.json_encode($result, JSON_UNESCAPED_UNICODE));
                    $this->assertSame(2, $result['result']['result']['revision']);
                    $this->assertSame('posted', $result['result']['result']['status']);
                    $this->assertSame(600_000, $result['result']['result']['confirmed_consumption_krw']);
                    $this->assertSame(60_000, $result['result']['result']['confirmed_commission_krw']);
                }
                $this->assertSame(1, SettlementLateRequest::query()->where('case_id', $case->id)->count());
                $this->assertSame(1, SettlementLateRequest::query()->where('case_id', $case->id)->where('request_id', $requestId)->count());
                $this->assertSame(1, SettlementAdjustment::query()->where('late_case_id', $case->id)->where('adjustment_key', 'late:case:'.$case->id.':revision:2')->count());
                $this->assertSame(1, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->where('event', 'revised')->count());
                $this->assertNotNull(SettlementUpdatePreview::query()->whereKey($preview['preview_token'])->value('consumed_at'));
                $freshCase = SettlementLateCase::query()->findOrFail($case->id);
                $this->assertSame(2, (int) $freshCase->revision);
                $this->assertSame(600_000, (int) $freshCase->confirmed_consumption_krw);
                $this->assertSame($beforeTarget['total_consumption_krw'] + 100_000, (int) $target->fresh()->total_consumption_krw);
                $this->assertSame($beforeTarget['total_commission_krw'] + 10_000, (int) $target->fresh()->total_commission_krw);
            } finally {
                $this->cleanupCommitted($tracked);
            }
        });
    }

    public function test_r09_revision_request_replay_after_later_revision_returns_original_receipt(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();

        $previewA = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $requestA = (string) Str::uuid();
        $receiptA = $late->revisePosted($case->id, 600_000, 60_000, 'A改为60万', 1, $requestA, $previewA['preview_token']);
        $this->assertSame(2, (int) $receiptA->revision);
        $this->assertSame(600_000, (int) $receiptA->confirmed_consumption_krw);
        $requestRow = SettlementLateRequest::query()->where('actor_id', $this->reviewer->id)->where('request_id', $requestA)->sole();
        $this->assertSame(2, (int) $requestRow->result_revision);
        $this->assertNotNull($requestRow->result_event_id);
        $this->assertSame(1, (int) $requestRow->expected_revision);

        // Immediate replay returns the stored receipt without extra writes.
        $eventsAfterA = SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count();
        $adjustmentsAfterA = SettlementAdjustment::query()->where('late_case_id', $case->id)->count();
        $auditAfterA = $this->residueCounts($case->id)['audit'];
        $replayedImmediate = $late->revisePosted($case->id, 600_000, 60_000, 'A改为60万', 1, $requestA, $previewA['preview_token']);
        $this->assertSame(2, (int) $replayedImmediate->revision);
        $this->assertSame(600_000, (int) $replayedImmediate->confirmed_consumption_krw);
        $this->assertSame($eventsAfterA, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count());
        $this->assertSame($adjustmentsAfterA, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());

        // B revises again to 900,000 / 90,000 creating revision 3.
        $previewB = $late->previewRevision($case->id, 900_000, 90_000, 2);
        $requestB = (string) Str::uuid();
        $receiptB = $late->revisePosted($case->id, 900_000, 90_000, 'B改为90万', 2, $requestB, $previewB['preview_token']);
        $this->assertSame(3, (int) $receiptB->revision);
        $eventsAfterB = SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count();
        $adjustmentsAfterB = SettlementAdjustment::query()->where('late_case_id', $case->id)->count();
        $auditAfterB = $this->residueCounts($case->id)['audit'];

        // Late replay of A must return A's original receipt (rev 2, 600k), not current state (rev 3, 900k).
        $replayedLate = $late->revisePosted($case->id, 600_000, 60_000, 'A改为60万', 1, $requestA, $previewA['preview_token']);
        $this->assertSame(2, (int) $replayedLate->revision);
        $this->assertSame(600_000, (int) $replayedLate->confirmed_consumption_krw);
        $this->assertSame(60_000, (int) $replayedLate->confirmed_commission_krw);
        $this->assertSame('posted', $replayedLate->status);
        $fresh = SettlementLateCase::query()->findOrFail($case->id);
        $this->assertSame(3, (int) $fresh->revision);
        $this->assertSame(900_000, (int) $fresh->confirmed_consumption_krw);
        $this->assertSame($eventsAfterB, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count());
        $this->assertSame($adjustmentsAfterB, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
        $this->assertSame($auditAfterB, $this->residueCounts($case->id)['audit']);
        $this->assertSame(2, SettlementLateRequest::query()->where('case_id', $case->id)->count());
        $this->assertSame(3, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
        $this->assertSame(300_000 + 900_000, (int) $target->fresh()->total_consumption_krw);
    }

    public function test_r09_request_replay_works_after_expiry_and_with_flag_off(): void
    {
        [$case] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $preview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $requestA = (string) Str::uuid();
        $late->revisePosted($case->id, 600_000, 60_000, '超时重发测试', 1, $requestA, $preview['preview_token']);
        $requests = SettlementLateRequest::query()->where('case_id', $case->id)->count();
        $events = SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count();
        $adjustments = SettlementAdjustment::query()->where('late_case_id', $case->id)->count();

        // Advance far past preview TTL and turn the write flag off.
        CarbonImmutable::setTestNow('2026-09-05 15:00:00');
        config(['settlements.late_write_enabled' => false]);
        $replayed = $late->revisePosted($case->id, 600_000, 60_000, '超时重发测试', 1, $requestA, $preview['preview_token']);
        $this->assertSame(2, (int) $replayed->revision);
        $this->assertSame(600_000, (int) $replayed->confirmed_consumption_krw);
        $this->assertSame($requests, SettlementLateRequest::query()->where('case_id', $case->id)->count());
        $this->assertSame($events, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count());
        $this->assertSame($adjustments, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());

        // A brand new request while the flag is off is still blocked.
        config(['settlements.late_write_enabled' => true]);
        $freshPreview = $late->previewRevision($case->id, 650_000, 65_000, 2);
        config(['settlements.late_write_enabled' => false]);
        $this->assertThrowsMessage(
            fn () => $late->revisePosted($case->id, 650_000, 65_000, '关闭开关后新请求', 2, (string) Str::uuid(), $freshPreview['preview_token']),
            [__('settlements.late.errors.disabled')],
        );
        config(['settlements.late_write_enabled' => true]);
        $this->assertSame(2, (int) SettlementLateCase::query()->findOrFail($case->id)->revision);
    }

    public function test_r09_same_request_key_with_different_payload_is_rejected_and_actor_scoped(): void
    {
        [$case] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $preview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $requestId = (string) Str::uuid();
        $late->revisePosted($case->id, 600_000, 60_000, '原始请求', 1, $requestId, $preview['preview_token']);
        $caseBefore = SettlementLateCase::query()->findOrFail($case->id);
        $adjustmentsBefore = SettlementAdjustment::query()->where('late_case_id', $case->id)->count();
        $eventsBefore = SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count();
        $requestRowBefore = SettlementLateRequest::query()->where('request_id', $requestId)->sole();

        $conflict = __('settlements.reconciliation.errors.idempotency_conflict');
        // Changed amount
        $this->assertThrowsMessage(
            fn () => $late->revisePosted($case->id, 650_000, 60_000, '原始请求', 1, $requestId, $preview['preview_token']),
            [$conflict],
        );
        // Changed reason
        $this->assertThrowsMessage(
            fn () => $late->revisePosted($case->id, 600_000, 60_000, '不同原因', 1, $requestId, $preview['preview_token']),
            [$conflict],
        );
        // Changed expected revision
        $this->assertThrowsMessage(
            fn () => $late->revisePosted($case->id, 600_000, 60_000, '原始请求', 2, $requestId, $preview['preview_token']),
            [$conflict],
        );
        // Changed preview token
        $otherPreview = $late->previewRevision($case->id, 600_000, 60_000, 2);
        $this->assertThrowsMessage(
            fn () => $late->revisePosted($case->id, 600_000, 60_000, '原始请求', 1, $requestId, $otherPreview['preview_token']),
            [$conflict],
        );
        // Changed action
        $reversePreview = $late->previewReversal($case->id, 2);
        $this->assertThrowsMessage(
            fn () => $late->reversePosted($case->id, '原始请求', 1, $requestId, $reversePreview['preview_token']),
            [$conflict],
        );

        $this->assertSame((int) $caseBefore->revision, (int) SettlementLateCase::query()->findOrFail($case->id)->revision);
        $this->assertSame($adjustmentsBefore, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
        $this->assertSame($eventsBefore, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count());
        $this->assertSame($requestRowBefore->payload_hash, SettlementLateRequest::query()->where('request_id', $requestId)->sole()->payload_hash);
        $this->assertSame(1, SettlementLateRequest::query()->where('case_id', $case->id)->count());

        // Same request id from a different actor is an independent request key.
        $reviewer2 = User::factory()->superAdmin()->withTwoFactor()->create(['email' => 'p2-reviewer2@example.invalid']);
        Auth::login($reviewer2);
        $preview2 = $late->previewRevision($case->id, 650_000, 65_000, 2);
        $result2 = $late->revisePosted($case->id, 650_000, 65_000, '另一操作者同编号', 2, $requestId, $preview2['preview_token']);
        $this->assertSame(3, (int) $result2->revision);
        $this->assertSame(2, SettlementLateRequest::query()->where('request_id', $requestId)->count());
        $this->assertSame(1, SettlementLateRequest::query()->where('request_id', $requestId)->where('actor_id', $this->reviewer->id)->count());
        $this->assertSame(1, SettlementLateRequest::query()->where('request_id', $requestId)->where('actor_id', $reviewer2->id)->count());
    }

    public function test_r09_reverse_request_replay_and_zero_delta_rules(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $preview = $late->previewReversal($case->id, 1);
        $this->assertFalse($preview['no_change']);
        $this->assertSame(['consumption_krw' => -500_000, 'commission_krw' => -50_000], $preview['delta']);
        $requestId = (string) Str::uuid();
        $reversed = $late->reversePosted($case->id, '确认冲正', 1, $requestId, $preview['preview_token']);
        $this->assertSame('reversed', $reversed->status);
        $this->assertSame(2, (int) $reversed->revision);
        $eventsAfterReverse = SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count();
        $adjustmentsAfterReverse = SettlementAdjustment::query()->where('late_case_id', $case->id)->count();

        // Exact replay returns stored reversed receipt, no writes.
        $replay = $late->reversePosted($case->id, '确认冲正', 1, $requestId, $preview['preview_token']);
        $this->assertSame('reversed', $replay->status);
        $this->assertSame(2, (int) $replay->revision);
        $this->assertSame($eventsAfterReverse, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count());
        $this->assertSame($adjustmentsAfterReverse, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());

        // Same request id with a different reason is rejected.
        $this->assertThrowsMessage(
            fn () => $late->reversePosted($case->id, '不同冲正原因', 1, $requestId, $preview['preview_token']),
            [__('settlements.reconciliation.errors.idempotency_conflict')],
        );
        // A brand new request cannot reverse an already reversed case.
        $this->assertThrowsMessage(
            fn () => $late->previewReversal($case->id, 2),
            [__('settlements.late.errors.reverse_only_posted')],
        );
        $freshPreview = SettlementUpdatePreview::query()->create([
            'token' => bin2hex(random_bytes(32)),
            'actor_id' => $this->reviewer->id,
            'action' => 'late_reverse',
            'period_start' => $target->period_start->toDateString(),
            'period_end' => $target->period_end->toDateString(),
            'agent_id' => $this->agent->id,
            'settlement_id' => $target->id,
            'settlement_run_id' => $target->settlement_run_id,
            'before_hash' => str_repeat('a', 64),
            'after_hash' => str_repeat('b', 64),
            'payload' => ['preview_version' => 2, 'action' => 'reverse', 'case_id' => $case->id],
            'expires_at' => now()->addMinutes(30),
        ]);
        $this->assertThrowsMessage(
            fn () => $late->reversePosted($case->id, '再次冲正', 2, (string) Str::uuid(), $freshPreview->token),
            [__('settlements.late.errors.reverse_only_posted'), __('settlements.late.errors.revision_stale'), __('settlements.late.errors.preview_stale')],
        );
        $this->assertSame($eventsAfterReverse, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count());
        $this->assertSame($adjustmentsAfterReverse, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());

    }

    public function test_r09_zero_delta_reversal_sets_status_without_revision_bump(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $zeroRevise = $this->revise($case->id, 0, 0, '全额减记到零');
        $this->assertSame(2, (int) $zeroRevise['case']->revision);
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('consumption_delta_krw'));
        $zeroPreview = $late->previewReversal($case->id, 2);
        $this->assertTrue($zeroPreview['no_change']);
        $this->assertSame(['consumption_krw' => 0, 'commission_krw' => 0], $zeroPreview['delta']);
        $eventsBeforeZero = SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count();
        $adjustmentsBeforeZero = SettlementAdjustment::query()->where('late_case_id', $case->id)->count();
        $zeroRequest = (string) Str::uuid();
        $zeroReversed = $late->reversePosted($case->id, '零差额冲正', 2, $zeroRequest, $zeroPreview['preview_token']);
        $this->assertSame('reversed', $zeroReversed->status);
        $this->assertSame(2, (int) $zeroReversed->revision, 'Zero-delta reversal must not bump the revision.');
        $this->assertSame($eventsBeforeZero + 1, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count());
        $this->assertSame(1, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->where('event', 'reversed')->count());
        $this->assertSame($adjustmentsBeforeZero, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
        $zeroRow = SettlementLateRequest::query()->where('request_id', $zeroRequest)->sole();
        $this->assertSame(2, (int) $zeroRow->result_revision);
        $this->assertNull($zeroRow->result_adjustment_id);
        $this->assertNotNull($zeroRow->result_event_id);
        $zeroReplay = $late->reversePosted($case->id, '零差额冲正', 2, $zeroRequest, $zeroPreview['preview_token']);
        $this->assertSame('reversed', $zeroReplay->status);
        $this->assertSame($eventsBeforeZero + 1, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count());
        $progress = $this->progress($case->id);
        $this->assertNotNull($progress);
        $this->assertTrue($progress['is_reversed']);
        $this->assertSame('posted_pending_settlement', $progress['state']);
        $this->assertSame(300_000, (int) $target->fresh()->total_consumption_krw);
    }

    public function test_r09_zero_delta_revise_stores_request_without_writes(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $beforeTarget = $this->targetState($target);
        $residue = $this->residueCounts($case->id);
        $events = SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count();
        $preview = $late->previewRevision($case->id, 500_000, 50_000, 1);
        $this->assertTrue($preview['no_change']);
        $this->assertNull($preview['pending']['new_adjustment_key']);
        $this->assertSame(['consumption_krw' => 0, 'commission_krw' => 0], $preview['delta']);
        $requestId = (string) Str::uuid();
        $same = $late->revisePosted($case->id, 500_000, 50_000, '无变化修订', 1, $requestId, $preview['preview_token']);
        $this->assertSame(1, (int) $same->revision);
        $this->assertSame('posted', $same->status);
        $this->assertSame($events, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count());
        $this->assertSame($residue['adjustments'], SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
        $this->assertSame($residue['audit'], $this->residueCounts($case->id)['audit']);
        $this->assertSame($beforeTarget, $this->targetState($target));
        $row = SettlementLateRequest::query()->where('request_id', $requestId)->sole();
        $this->assertSame(1, (int) $row->result_revision);
        $this->assertNull($row->result_event_id);
        $this->assertNull($row->result_adjustment_id);
        $this->assertTrue((bool) data_get($row->result_snapshot, 'no_change'));
        $this->assertNotNull(SettlementUpdatePreview::query()->whereKey($preview['preview_token'])->value('consumed_at'));
        $this->assertSame(1, SettlementLateRequest::query()->where('case_id', $case->id)->count());
        $replay = $late->revisePosted($case->id, 500_000, 50_000, '无变化修订', 1, $requestId, $preview['preview_token']);
        $this->assertSame(1, (int) $replay->revision);
        $this->assertSame('posted', $replay->status);
        $this->assertSame(1, SettlementLateRequest::query()->where('case_id', $case->id)->count());
    }

    /**
     * @return array{0: SettlementLateCase, 1: Settlement, 2: int}
     */
    private function postLateCaseWithAugustTarget(int $sourceAmount, int $augustNormalAmount = 300_000): array
    {
        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        $sourceOrder = $this->createOrder($sourceAmount, '2026-07-11');
        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        $this->createOrder($augustNormalAmount, '2026-08-10');
        $run = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $target = Settlement::query()->where('settlement_run_id', $run->id)->where('agent_id', $this->agent->id)->sole();
        Auth::login($this->submitter);
        $case = $this->late()->submitCase($sourceOrder, '补录漏单', '2026-07-31', 'evidence-1');
        Auth::login($this->reviewer);
        $this->late()->approveForTarget($case->id, '未付款');
        $preview = $this->late()->previewTargetPost($case->id, (int) $target->id);
        $posted = $this->late()->postToTarget($case->id, $preview['preview_token'], '补结入账');

        return [$posted->fresh(), $target->fresh(), $sourceOrder];
    }

    // ---------------------------------------------------------------------
    // R13 - revision down then full reversal, negatives, cross-month pending
    // ---------------------------------------------------------------------

    public function test_r13_revision_down_then_full_reversal_exact_deltas(): void
    {
        [$case, $target] = $this->postLateCaseWithAugustTarget(1_000_000, 300_000);
        $revised = $this->revise($case->id, 900_000, 80_000, '下调到90万/8万');
        $this->assertSame(2, (int) $revised['case']->revision);
        $this->assertSame(['consumption_krw' => -100_000, 'commission_krw' => -20_000], $revised['preview']['delta']);
        $this->assertSame(900_000, (int) $revised['case']->confirmed_consumption_krw);
        $this->assertSame(80_000, (int) $revised['case']->confirmed_commission_krw);
        $revision = SettlementAdjustment::query()->where('adjustment_key', 'late:case:'.$case->id.':revision:2')->sole();
        $this->assertSame(-100_000, (int) $revision->consumption_delta_krw);
        $this->assertSame(-20_000, (int) $revision->commission_delta_krw);
        $this->assertSame('late_reversal', $revision->kind);
        $this->assertSame(2, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
        $this->assertSame(300_000 + 900_000, (int) $target->fresh()->total_consumption_krw);
        $this->assertSame(30_000 + 80_000, (int) $target->fresh()->total_commission_krw);

        $progressDown = $this->progress($case->id);
        $this->assertNotNull($progressDown);
        $this->assertFalse($progressDown['is_reversed'], 'Downward revision kind late_reversal must not be treated as reversed case.');
        $this->assertSame('posted_pending_settlement', $progressDown['state']);
        $this->assertSame('settlements.late.posting_progress.revision.posted_pending_settlement', $progressDown['label_key']);
        $this->assertSame(['consumption_krw' => 900_000, 'commission_krw' => 80_000], $progressDown['posted_unsettled_net']);

        $reversed = $this->reverse($case->id, '全额冲正');
        $this->assertSame(['consumption_krw' => -900_000, 'commission_krw' => -80_000], $reversed['preview']['delta']);
        $this->assertSame('reversed', $reversed['case']->status);
        $this->assertSame(3, (int) $reversed['case']->revision);
        $reversal = SettlementAdjustment::query()->where('adjustment_key', 'late:case:'.$case->id.':revision:3')->sole();
        $this->assertSame(-900_000, (int) $reversal->consumption_delta_krw);
        $this->assertSame(-80_000, (int) $reversal->commission_delta_krw);
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('consumption_delta_krw'));
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('commission_delta_krw'));
        $this->assertSame(300_000, (int) $target->fresh()->total_consumption_krw);
        $this->assertSame(30_000, (int) $target->fresh()->total_commission_krw);
        $this->assertSame(1, DB::table('settlement_items')->where('settlement_id', $target->id)->count());

        $progressReversed = $this->progress($case->id);
        $this->assertNotNull($progressReversed);
        $this->assertTrue($progressReversed['is_reversed']);
        $this->assertSame('posted_pending_settlement', $progressReversed['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.posted_pending_settlement', $progressReversed['label_key']);
        $this->assertSame(3, count($progressReversed['items']));
        $this->assertSame([], $progressReversed['anomalies']);

        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        $workflow->settle($target->id, $this->reviewer->id, null);
        $progressSettled = $this->progress($case->id);
        $this->assertNotNull($progressSettled);
        $this->assertSame('settled', $progressSettled['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.settled', $progressSettled['label_key']);
        $this->assertSame(['consumption_krw' => 0, 'commission_krw' => 0], $progressSettled['settled_net']);
        $this->assertSame(['consumption_krw' => 0, 'commission_krw' => 0], $progressSettled['pending_net']);
        $this->assertSame(['consumption_krw' => 0, 'commission_krw' => 0], $progressSettled['posted_unsettled_net']);
    }

    public function test_r13_locked_target_cross_month_pending_deltas_and_other_order_untouched(): void
    {
        [$case, $target] = $this->postLateCaseWithAugustTarget(100_000, 200_000);
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        $workflow->settle($target->id, $this->reviewer->id, null);
        $settledTarget = $this->targetState($target);
        $this->assertSame(300_000, $settledTarget['total_consumption_krw']);
        $this->assertSame(30_000, $settledTarget['total_commission_krw']);

        $revised = $this->revise($case->id, 80_000, 8_000, '锁定后下调到8万');
        $this->assertSame('locked_target_next_period', $revised['preview']['target']['mode']);
        $this->assertSame('2026-09-01', $revised['preview']['pending']['eligible_period_start']);
        $this->assertSame(['consumption_krw' => -20_000, 'commission_krw' => -2_000], $revised['preview']['delta']);
        $revision = SettlementAdjustment::query()->where('adjustment_key', 'late:case:'.$case->id.':revision:2')->sole();
        $this->assertNull($revision->target_settlement_id);
        $this->assertSame('2026-09-01', $revision->eligible_period_start->toDateString());
        $this->assertSame(-20_000, (int) $revision->consumption_delta_krw);
        $this->assertSame(-2_000, (int) $revision->commission_delta_krw);
        $this->assertSame($settledTarget, $this->targetState($target));

        $reversed = $this->reverse($case->id, '锁定后全额冲正');
        $this->assertSame(['consumption_krw' => -80_000, 'commission_krw' => -8_000], $reversed['preview']['delta']);
        $reversal = SettlementAdjustment::query()->where('adjustment_key', 'late:case:'.$case->id.':revision:3')->sole();
        $this->assertNull($reversal->target_settlement_id);
        $this->assertSame('2026-09-01', $reversal->eligible_period_start->toDateString());
        $this->assertSame(-80_000, (int) $reversal->consumption_delta_krw);
        $this->assertSame(-8_000, (int) $reversal->commission_delta_krw);
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('consumption_delta_krw'));
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('commission_delta_krw'));
        $this->assertSame($settledTarget, $this->targetState($target));

        $progressPending = $this->progress($case->id);
        $this->assertSame('pending_posting', $progressPending['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.pending_posting', $progressPending['label_key']);
        $this->assertSame(['consumption_krw' => -100_000, 'commission_krw' => -10_000], $progressPending['pending_net']);

        // October run creates the September bill that claims both unassigned adjustments.
        CarbonImmutable::setTestNow('2026-10-05 09:00:00');
        $septemberOrder = $this->createOrder(700_000, '2026-09-10');
        $septRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-10-05 09:00:00'));
        $september = Settlement::query()->where('settlement_run_id', $septRun->id)->where('agent_id', $this->agent->id)->sole();
        $this->assertSame(600_000, (int) $september->total_consumption_krw);
        $this->assertSame(60_000, (int) $september->total_commission_krw);
        $this->assertSame(3, (int) $september->item_count);
        $septemberCommissionId = (int) DB::table('order_commissions')->where('order_id', $septemberOrder)->value('id');
        $septemberItem = DB::table('settlement_items')->where('settlement_id', $september->id)->where('order_commission_id', $septemberCommissionId)->sole();
        $this->assertSame(700_000, (int) $septemberItem->consumption_krw);
        $this->assertSame(70_000, (int) $septemberItem->commission_krw);
        $this->assertSame((int) $september->id, (int) $revision->fresh()->target_settlement_id);
        $this->assertSame((int) $september->id, (int) $reversal->fresh()->target_settlement_id);
        $this->assertSame($settledTarget, $this->targetState($target));

        $progressPosted = $this->progress($case->id);
        $this->assertSame('posted_pending_settlement', $progressPosted['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.posted_pending_settlement', $progressPosted['label_key']);

        $workflow->approve($september->id, '200', $this->reviewer->id, null);
        $workflow->settle($september->id, $this->reviewer->id, null);
        $progressSettled = $this->progress($case->id);
        $this->assertSame('settled', $progressSettled['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.settled', $progressSettled['label_key']);
        $this->assertSame(0, (int) $progressSettled['settled_net']['consumption_krw']);
        $this->assertSame(0, (int) $progressSettled['settled_net']['commission_krw']);
    }

    public function test_r13_cumulative_unposted_revisions_use_recorded_net(): void
    {
        [$case, $target] = $this->postedCaseOnSettledAugust();
        $first = $this->revise($case->id, 400_000, 40_000, '第一次下调');
        $this->assertSame(['consumption_krw' => -100_000, 'commission_krw' => -10_000], $first['preview']['delta']);
        $second = $this->revise($case->id, 350_000, 35_000, '第二次下调');
        $this->assertSame(['consumption_krw' => -50_000, 'commission_krw' => -5_000], $second['preview']['delta']);
        $reversed = $this->reverse($case->id, '全冲');
        $this->assertSame(['consumption_krw' => -350_000, 'commission_krw' => -35_000], $reversed['preview']['delta']);
        $this->assertSame(4, (int) $reversed['case']->revision);
        $rows = SettlementAdjustment::query()->where('late_case_id', $case->id)->orderBy('id')->get();
        $this->assertCount(4, $rows);
        $this->assertSame(['late:case:'.$case->id.':revision:2', 'late:case:'.$case->id.':revision:3', 'late:case:'.$case->id.':revision:4'], [$rows[1]->adjustment_key, $rows[2]->adjustment_key, $rows[3]->adjustment_key]);
        $this->assertSame([-100_000, -50_000, -350_000], [$rows[1]->consumption_delta_krw, $rows[2]->consumption_delta_krw, $rows[3]->consumption_delta_krw]);
        $this->assertSame(0, (int) $rows->sum('consumption_delta_krw'));
        $this->assertSame(0, (int) $rows->sum('commission_delta_krw'));
        $this->assertSame(4, count($this->progress($case->id)['items']));
    }

    public function test_r13_per_field_independence_zero_values_and_negative_inputs(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);

        $commissionOnly = $this->revise($case->id, 500_000, 60_000, '只调整推广费');
        $this->assertSame(['consumption_krw' => 0, 'commission_krw' => 10_000], $commissionOnly['preview']['delta']);
        $consumptionOnly = $this->revise($case->id, 0, 60_000, '消费额归零');
        $this->assertSame(['consumption_krw' => -500_000, 'commission_krw' => 0], $consumptionOnly['preview']['delta']);
        $this->assertSame(0, (int) SettlementLateCase::query()->findOrFail($case->id)->confirmed_consumption_krw);
        $this->assertSame(60_000, (int) SettlementLateCase::query()->findOrFail($case->id)->confirmed_commission_krw);

        $amountError = __('settlements.late.errors.amounts_non_negative');
        $this->assertThrowsMessage(fn () => $this->late()->previewRevision($case->id, -1, 60_000, 3), [$amountError]);
        $this->assertThrowsMessage(fn () => $this->late()->previewRevision($case->id, 0, -5, 3), [$amountError]);
        $preview = $this->late()->previewRevision($case->id, 0, 60_000, 3);
        $this->assertThrowsMessage(
            fn () => $this->late()->revisePosted($case->id, -1, 60_000, '负数非法', 3, (string) Str::uuid(), $preview['preview_token']),
            [$amountError],
        );
        $this->assertSame(3, (int) SettlementLateCase::query()->findOrFail($case->id)->revision);

        $reversed = $this->reverse($case->id, '冲正剩余推广费');
        $this->assertSame(['consumption_krw' => 0, 'commission_krw' => -60_000], $reversed['preview']['delta']);
        $this->assertSame(4, (int) $reversed['case']->revision);
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('consumption_delta_krw'));
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('commission_delta_krw'));
        $this->assertSame(300_000, (int) $target->fresh()->total_consumption_krw);
        $this->assertSame(30_000, (int) $target->fresh()->total_commission_krw);
    }

    // ---------------------------------------------------------------------
    // R14 - failure injection, full rollback and retry
    // ---------------------------------------------------------------------

    public function test_r14_failure_after_adjustment_or_refresh_rolls_back_and_retry_succeeds(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $workflow = app(SettlementWorkflow::class);
        $beforeTarget = $this->targetState($target);
        $beforeResidue = $this->residueCounts($case->id);
        $beforeTargetAdjustments = SettlementAdjustment::query()->where('target_settlement_id', $target->id)->orderBy('id')->get()->toArray();
        $beforeCase = SettlementLateCase::query()->findOrFail($case->id);
        Notification::fake();

        $inject = false;
        $targetMarker = '';
        DB::listen(function (QueryExecuted $query) use (&$inject, &$targetMarker): void {
            if ($inject && $targetMarker !== '' && str_contains(strtolower($query->sql), $targetMarker)) {
                throw new RuntimeException('injected late rollback failure');
            }
        });

        // 1) Fail right after the signed adjustment insert (before refresh).
        $preview1 = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $request1 = (string) Str::uuid();
        $targetMarker = 'insert into "settlement_adjustments"';
        $inject = true;
        $caught1 = null;
        try {
            $late->revisePosted($case->id, 600_000, 60_000, '失败注入一', 1, $request1, $preview1['preview_token']);
        } catch (RuntimeException $exception) {
            $caught1 = $exception;
        } finally {
            $inject = false;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught1, 'Injected failure after adjustment insert must abort the write.');
        $this->assertRollbackState($case->id, $target, 1, $beforeTarget, $beforeResidue, $beforeTargetAdjustments, $preview1['preview_token']);
        $this->assertSame(0, SettlementLateRequest::query()->where('case_id', $case->id)->count());
        Notification::assertNothingSent();

        // Retry the same request id and preview succeeds exactly once.
        $retried = $late->revisePosted($case->id, 600_000, 60_000, '失败注入一', 1, $request1, $preview1['preview_token']);
        $this->assertSame(2, (int) $retried->revision);
        $this->assertSame(1, SettlementLateRequest::query()->where('request_id', $request1)->count());
        $replay = $late->revisePosted($case->id, 600_000, 60_000, '失败注入一', 1, $request1, $preview1['preview_token']);
        $this->assertSame(2, (int) $replay->revision);
        $this->assertSame(1, SettlementLateRequest::query()->where('request_id', $request1)->count());
        $this->assertSame(2, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
        $this->assertSame(1, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->where('event', 'revised')->count());

        // 2) Fail after refresh updates while recording the event (after adjustment + refresh + case update).
        $beforeTarget2 = $this->targetState($target);
        $beforeResidue2 = $this->residueCounts($case->id);
        $beforeTargetAdjustments2 = SettlementAdjustment::query()->where('target_settlement_id', $target->id)->orderBy('id')->get()->toArray();
        $preview2 = $late->previewRevision($case->id, 700_000, 70_000, 2);
        $request2 = (string) Str::uuid();
        $targetMarker = 'insert into "settlement_late_case_events"';
        $inject = true;
        $caught2 = null;
        try {
            $late->revisePosted($case->id, 700_000, 70_000, '失败注入二', 2, $request2, $preview2['preview_token']);
        } catch (RuntimeException $exception) {
            $caught2 = $exception;
        } finally {
            $inject = false;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught2, 'Injected failure after refresh must abort the write.');
        $this->assertRollbackState($case->id, $target, 2, $beforeTarget2, $beforeResidue2, $beforeTargetAdjustments2, $preview2['preview_token']);
        $this->assertSame(2, (int) SettlementLateCase::query()->findOrFail($case->id)->revision);
        $this->assertSame(1, SettlementLateRequest::query()->where('case_id', $case->id)->count());
        Notification::assertNothingSent();

        $retried2 = $late->revisePosted($case->id, 700_000, 70_000, '失败注入二', 2, $request2, $preview2['preview_token']);
        $this->assertSame(3, (int) $retried2->revision);
        $this->assertSame(3, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
        $this->assertSame(2, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->where('event', 'revised')->count());

        // 3) Locked-target reversal failure rolls back unassigned adjustment/status/event/request too.
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        $workflow->settle($target->id, $this->reviewer->id, null);
        $beforeTarget3 = $this->targetState($target);
        $beforeResidue3 = $this->residueCounts($case->id);
        $preview3 = $late->previewReversal($case->id, 3);
        $this->assertSame('locked_target_next_period', $preview3['target']['mode']);
        $request3 = (string) Str::uuid();
        $targetMarker = 'insert into "settlement_late_case_events"';
        $inject = true;
        $caught3 = null;
        try {
            $late->reversePosted($case->id, '锁定冲正失败注入', 3, $request3, $preview3['preview_token']);
        } catch (RuntimeException $exception) {
            $caught3 = $exception;
        } finally {
            $inject = false;
        }
        $this->assertInstanceOf(RuntimeException::class, $caught3, 'Injected failure during locked reversal must abort the write.');
        $this->assertSame($beforeTarget3, $this->targetState($target));
        $this->assertSame($beforeResidue3['adjustments'], SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
        $this->assertSame($beforeResidue3['events'], SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count());
        $this->assertSame($beforeResidue3['audit'], $this->residueCounts($case->id)['audit']);
        $this->assertSame(3, (int) SettlementLateCase::query()->findOrFail($case->id)->revision);
        $this->assertSame('posted', SettlementLateCase::query()->findOrFail($case->id)->status);
        $this->assertNull(SettlementUpdatePreview::query()->whereKey($preview3['preview_token'])->value('consumed_at'));
        $this->assertSame(0, SettlementLateRequest::query()->where('case_id', $case->id)->where('action', 'reverse')->count());
        Notification::assertNothingSent();

        $retried3 = $late->reversePosted($case->id, '锁定冲正失败注入', 3, $request3, $preview3['preview_token']);
        $this->assertSame('reversed', $retried3->status);
        $this->assertSame(4, (int) $retried3->revision);
        $this->assertSame(1, SettlementLateRequest::query()->where('request_id', $request3)->count());
        $this->assertSame(4, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
        $replay3 = $late->reversePosted($case->id, '锁定冲正失败注入', 3, $request3, $preview3['preview_token']);
        $this->assertSame('reversed', $replay3->status);
        $this->assertSame(4, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
    }

    /**
     * @param  array<string, mixed>  $beforeTarget
     * @param  array<string, int>  $beforeResidue
     * @param  list<array<string, mixed>>  $beforeTargetAdjustments
     */
    private function assertRollbackState(
        int $caseId,
        Settlement $target,
        int $expectedRevision,
        array $beforeTarget,
        array $beforeResidue,
        array $beforeTargetAdjustments,
        string $previewToken,
    ): void {
        $freshCase = SettlementLateCase::query()->findOrFail($caseId);
        $this->assertSame($expectedRevision, (int) $freshCase->revision);
        $this->assertSame($beforeResidue['adjustments'], SettlementAdjustment::query()->where('late_case_id', $caseId)->count());
        $this->assertSame($beforeResidue['events'], SettlementLateCaseEvent::query()->where('late_case_id', $caseId)->count());
        $this->assertSame($beforeResidue['audit'], $this->residueCounts($caseId)['audit']);
        $this->assertSame($beforeResidue['refresh_audit'], $this->residueCounts($caseId)['refresh_audit']);
        $this->assertSame($beforeTarget, $this->targetState($target));
        $this->assertSame($beforeTargetAdjustments, SettlementAdjustment::query()->where('target_settlement_id', $target->id)->orderBy('id')->get()->toArray());
        $this->assertNull(SettlementUpdatePreview::query()->whereKey($previewToken)->value('consumed_at'));
    }

    // ---------------------------------------------------------------------
    // R10 - reversed case progress follows real target attribution
    // ---------------------------------------------------------------------

    public function test_r10_reversed_case_progress_follows_attribution_rollback_and_settlement(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        $workflow->settle($target->id, $this->reviewer->id, null);
        $settledTarget = $this->targetState($target);

        $reversed = $this->reverse($case->id, '已结算目标冲正');
        $this->assertSame('reversed', $reversed['case']->status);
        $this->assertSame($settledTarget, $this->targetState($target));
        $reversal = SettlementAdjustment::query()->where('adjustment_key', 'late:case:'.$case->id.':revision:2')->sole();
        $this->assertNull($reversal->target_settlement_id);
        $this->assertSame('2026-09-01', $reversal->eligible_period_start->toDateString());
        $this->assertSame(-500_000, (int) $reversal->consumption_delta_krw);
        $this->assertSame(-50_000, (int) $reversal->commission_delta_krw);

        $progress = $this->progress($case->id);
        $this->assertNotNull($progress);
        $this->assertTrue($progress['is_reversed']);
        $this->assertSame('pending_posting', $progress['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.pending_posting', $progress['label_key']);
        $this->assertSame([], $progress['anomalies']);
        $this->assertSame(['consumption_krw' => -500_000, 'commission_krw' => -50_000], $progress['pending_net']);
        $this->assertSame(['consumption_krw' => 500_000, 'commission_krw' => 50_000], $progress['settled_net']);
        $this->assertSame(['consumption_krw' => 0, 'commission_krw' => 0], $progress['posted_unsettled_net']);
        $byRevision = collect($progress['items'])->keyBy('revision');
        $this->assertSame('settled', $byRevision[1]['state']);
        $this->assertSame('pending_posting', $byRevision[2]['state']);
        $this->assertSame('unassigned', $byRevision[2]['reason_code']);
        $this->assertNull($byRevision[2]['target_settlement_id']);
        $this->assertSame('settled', collect($progress['targets'])->firstWhere('settlement_id', $target->id)['state']);

        // caseDetail, coverage reader, order detail and export all share the same progress.
        $detail = $this->late()->caseDetail($case->id);
        $this->assertSame($progress, $detail['case']['posting_progress']);
        $adjustmentsByKey = collect($detail['adjustments'])->keyBy('key');
        $this->assertSame('settled', $adjustmentsByKey['late:order:'.$case->source_order_id.':principal']['posting_state']);
        $this->assertSame('pending_posting', $adjustmentsByKey[$reversal->adjustment_key]['posting_state']);
        $this->assertSame('unassigned', $adjustmentsByKey[$reversal->adjustment_key]['progress_reason_code']);
        $coverage = app(SettlementCoverageReader::class)->inspectPeriod('2026-07-31');
        $coverageRow = collect($coverage['rows'])->firstWhere('order_id', (int) $case->source_order_id);
        $this->assertSame($progress['state'], $coverageRow['case']['posting_progress']['state']);
        $this->actingAs($this->reviewer)->get(route('orders.show', (int) $case->source_order_id))
            ->assertOk()
            ->assertSee(__('settlements.late.posting_progress.reversal.pending_posting'));
        $this->actingAs($this->reviewer)->get(route('settlements.late.show', ['lateCase' => $case->id]))
            ->assertOk()
            ->assertSee('data-test="late-case-progress"', false)
            ->assertSee(__('settlements.late.posting_progress.reversal.pending_posting'));

        // September target claims the unassigned reversal -> posted pending settlement.
        CarbonImmutable::setTestNow('2026-10-05 09:00:00');
        $this->createOrder(700_000, '2026-09-10');
        $septRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-10-05 09:00:00'));
        $september = Settlement::query()->where('settlement_run_id', $septRun->id)->where('agent_id', $this->agent->id)->sole();
        $this->assertSame((int) $september->id, (int) $reversal->fresh()->target_settlement_id);
        $progressPosted = $this->progress($case->id);
        $this->assertSame('posted_pending_settlement', $progressPosted['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.posted_pending_settlement', $progressPosted['label_key']);
        $reversalItem = collect($progressPosted['items'])->firstWhere('adjustment_id', (int) $reversal->id);
        $this->assertSame('posted_pending_settlement', $reversalItem['state']);
        $this->assertSame((int) $september->id, $reversalItem['target_settlement_id']);
        $this->assertSame('2026-09-01', $reversalItem['target_period_start']);
        $this->assertSame('2026-09-30', $reversalItem['target_period_end']);
        $this->assertSame('pending_review', $reversalItem['target_status']);
        $this->assertCount(2, $progressPosted['targets']);
        $this->assertSame('settled', collect($progressPosted['targets'])->firstWhere('settlement_id', $target->id)['state']);
        $this->assertSame('posted_pending_settlement', collect($progressPosted['targets'])->firstWhere('settlement_id', $september->id)['state']);

        // Roll back the September target: progress recomputes to pending posting (rolled-back target, no premature completion).
        $workflow->approve($september->id, '200', $this->reviewer->id, null);
        $workflow->correctStatus($september->id, 'pending_review', '目标退回重生成', $this->reviewer->id, null);
        $september->refresh();
        $this->assertSame('pending_review', $september->status);
        $this->assertSame('pending', $september->generation_status);
        $this->assertNull($september->generated_at);
        $this->assertSame(0, (int) $september->item_count);
        $this->assertSame(0, DB::table('settlement_items')->where('settlement_id', $september->id)->count());
        $this->assertSame((int) $september->id, (int) $reversal->fresh()->target_settlement_id);
        $progressRolledBack = $this->progress($case->id);
        $this->assertSame('pending_posting', $progressRolledBack['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.pending_posting', $progressRolledBack['label_key']);
        $rolledBackItem = collect($progressRolledBack['items'])->firstWhere('adjustment_id', (int) $reversal->id);
        $this->assertSame('pending_posting', $rolledBackItem['state']);
        $this->assertSame('target_rolled_back', $rolledBackItem['reason_code']);
        $this->assertSame('reversed', SettlementLateCase::query()->findOrFail($case->id)->status);

        // Regenerate, approve and settle -> full completion only after the target is actually settled.
        app(SettlementGenerator::class)->regenerate($september->id);
        $september->refresh();
        $this->assertSame('generated', $september->generation_status);
        $progressRegenerated = $this->progress($case->id);
        $this->assertSame('posted_pending_settlement', $progressRegenerated['state']);
        $this->assertSame('posted_pending_settlement', collect($progressRegenerated['items'])->firstWhere('adjustment_id', (int) $reversal->id)['state']);

        $workflow->approve($september->id, '200', $this->reviewer->id, null);
        $workflow->settle($september->id, $this->reviewer->id, null);
        $progressSettled = $this->progress($case->id);
        $this->assertSame('settled', $progressSettled['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.settled', $progressSettled['label_key']);
        $this->assertSame([], $progressSettled['anomalies']);
        $this->assertSame(['consumption_krw' => 0, 'commission_krw' => 0], $progressSettled['settled_net']);
        foreach ($progressSettled['items'] as $item) {
            $this->assertSame('settled', $item['state']);
        }
        $this->assertSame($settledTarget, $this->targetState($target));

        // Multi-target list, detail page and export expose both target months and the same progress.
        $this->actingAs($this->reviewer)->get(route('settlements.late.index', ['selectedPeriodEnd' => '2026-07-31']))
            ->assertOk()
            ->assertSee('data-test="late-case-progress-'.$case->source_order_id.'"', false)
            ->assertSee('data-test="late-case-targets-'.$case->source_order_id.'"', false)
            ->assertSee(__('settlements.late.posting_progress.reversal.settled'))
            ->assertSee('2026-08-01')
            ->assertSee('2026-09-01');
        $this->actingAs($this->reviewer)->get(route('settlements.late.show', ['lateCase' => $case->id]))
            ->assertOk()
            ->assertSee('2026-08-01', false)
            ->assertSee('2026-09-01', false);
        $export = $this->actingAs($this->reviewer)->get(route('settlements.late.export', ['period_end' => '2026-07-31']));
        $export->assertOk();
        $csv = $export->streamedContent();
        $this->assertStringContainsString((string) $case->id, $csv);
        $this->assertStringContainsString('2026-08-01~2026-08-31', $csv);
        $this->assertStringContainsString('2026-09-01~2026-09-30', $csv);
    }

    public function test_r10_rejected_target_keeps_posted_pending_and_blocks_duplicate_reversal(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        $workflow->settle($target->id, $this->reviewer->id, null);
        $this->reverse($case->id, '冲正后进入九月');
        CarbonImmutable::setTestNow('2026-10-05 09:00:00');
        $septOrder = $this->createOrder(700_000, '2026-09-10');
        $septRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-10-05 09:00:00'));
        $september = Settlement::query()->where('settlement_run_id', $septRun->id)->where('agent_id', $this->agent->id)->sole();
        $workflow->reject($september->id, '资料有误', $this->reviewer->id, null);
        $september->refresh();
        $this->assertSame('rejected', $september->status);
        $this->assertSame('generated', $september->generation_status);
        $this->assertGreaterThan(0, (int) $september->item_count);
        $snapshotAdjustments = (array) data_get($september->snapshot, 'adjustments', []);
        $this->assertTrue(collect($snapshotAdjustments)->contains(fn (array $a): bool => str_starts_with((string) $a['key'], 'late:case:'.$case->id.':revision:')));
        $this->assertSame(70_000, (int) DB::table('order_commissions')->where('order_id', $septOrder)->value('amount_krw'));

        $progress = $this->progress($case->id);
        $this->assertSame('posted_pending_settlement', $progress['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.posted_pending_settlement', $progress['label_key']);
        $this->assertSame('posted_pending_settlement', collect($progress['items'])->firstWhere('revision', 2)['state']);
        $this->assertSame('rejected', collect($progress['items'])->firstWhere('revision', 2)['target_status']);

        // New reversal request is rejected; no duplicate reversal is written.
        Auth::login($this->reviewer);
        $this->assertThrowsMessage(fn () => $this->late()->previewReversal($case->id, 2), [__('settlements.late.errors.reverse_only_posted')]);
        $this->assertSame(1, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->where('event', 'reversed')->count());
        $this->assertSame(2, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
    }

    public function test_r10_reversal_on_pending_target_and_reservation_state(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        $reversed = $this->reverse($case->id, '待审核目标直接冲正');
        $this->assertSame('refresh_target', $reversed['preview']['target']['mode']);
        $this->assertSame('reversed', $reversed['case']->status);
        $this->assertSame(300_000, (int) $target->fresh()->total_consumption_krw);
        $this->assertSame(30_000, (int) $target->fresh()->total_commission_krw);
        $this->assertSame(2, SettlementAdjustment::query()->where('late_case_id', $case->id)->where('target_settlement_id', $target->id)->where('reserved_target_settlement_id', $target->id)->count());

        $progress = $this->progress($case->id);
        $this->assertSame('posted_pending_settlement', $progress['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.posted_pending_settlement', $progress['label_key']);
        foreach ($progress['items'] as $item) {
            $this->assertSame('posted_pending_settlement', $item['state']);
            $this->assertSame((int) $target->id, $item['target_settlement_id']);
        }

        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        $workflow->settle($target->id, $this->reviewer->id, null);
        $progressSettled = $this->progress($case->id);
        $this->assertSame('settled', $progressSettled['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.settled', $progressSettled['label_key']);
        $this->assertSame(300_000, (int) $target->fresh()->total_consumption_krw);
        $this->assertSame(30_000, (int) $target->fresh()->total_commission_krw);
    }

    public function test_r10_negative_carry_chain_blocks_completion_until_resolved(): void
    {
        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        SettlementAdjustment::query()->create([
            'agent_id' => $this->agent->id,
            'source_order_id' => null,
            'order_commission_id' => null,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'reserved_target_settlement_id' => null,
            'adjustment_key' => 'test:negative-commission:'.$this->agent->id,
            'kind' => 'paid_order_correction',
            'eligible_period_start' => '2026-08-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => -150_000,
            'reason' => '负推广费调整',
            'created_by' => $this->reviewer->id,
            'snapshot' => ['source' => 'test'],
        ]);
        $this->createOrder(100_000, '2026-08-10');
        $augRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $august = Settlement::query()->where('settlement_run_id', $augRun->id)->where('agent_id', $this->agent->id)->sole();
        $this->assertSame(-140_000, (int) $august->total_commission_krw);
        $carryAugust = SettlementAdjustment::query()->where('adjustment_key', 'carry:settlement:'.$august->id)->sole();
        $this->assertSame(-140_000, (int) $carryAugust->commission_delta_krw);

        $sourceOrder = $this->createOrder(500_000, '2026-07-11');
        Auth::login($this->submitter);
        $case = $this->late()->submitCase($sourceOrder, '补录漏单', '2026-07-31', 'evidence-1');
        Auth::login($this->reviewer);
        $this->late()->approveForTarget($case->id, '未付款');
        $preview = $this->late()->previewTargetPost($case->id, (int) $august->id);
        $this->late()->postToTarget($case->id, $preview['preview_token'], '补结入账');
        $this->assertSame(-90_000, (int) $august->fresh()->total_commission_krw);
        $this->assertSame(-90_000, (int) $carryAugust->fresh()->commission_delta_krw);

        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($august->id, '200', $this->reviewer->id, null);
        $workflow->settle($august->id, $this->reviewer->id, null);
        $this->reverse($case->id, '冲正后进入后续月份');

        $progressPending = $this->progress($case->id);
        $this->assertSame('pending_posting', $progressPending['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.pending_posting', $progressPending['label_key']);

        // September target claims the reversal and the August carry.
        CarbonImmutable::setTestNow('2026-10-05 09:00:00');
        $this->createOrder(100_000, '2026-09-10');
        $septRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-10-05 09:00:00'));
        $september = Settlement::query()->where('settlement_run_id', $septRun->id)->where('agent_id', $this->agent->id)->sole();
        $this->assertSame(-400_000, (int) $september->total_consumption_krw);
        $this->assertSame(-130_000, (int) $september->total_commission_krw);
        $this->assertSame((int) $september->id, (int) $carryAugust->fresh()->target_settlement_id);
        $carrySeptember = SettlementAdjustment::query()->where('adjustment_key', 'carry:settlement:'.$september->id)->sole();
        $this->assertSame(-130_000, (int) $carrySeptember->commission_delta_krw);

        $progressPosted = $this->progress($case->id);
        $this->assertSame('posted_pending_settlement', $progressPosted['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.posted_pending_settlement', $progressPosted['label_key']);
        $carryEntry = collect($progressPosted['carry'])->firstWhere('source_settlement_id', (int) $august->id);
        $this->assertNotNull($carryEntry);
        $this->assertSame('pending_unsettled', $carryEntry['state']);

        // Settling September still leaves the September negative carry unresolved.
        $workflow->approve($september->id, '200', $this->reviewer->id, null);
        $workflow->settle($september->id, $this->reviewer->id, null);
        $progressNotYet = $this->progress($case->id);
        $this->assertSame([], $progressNotYet['anomalies']);
        $this->assertSame('posted_pending_settlement', $progressNotYet['state'], 'Negative carry chain must not report settled/已冲正 prematurely.');
        $this->assertSame('settlements.late.posting_progress.reversal.posted_pending_settlement', $progressNotYet['label_key']);
        $carryUnclaimed = collect($progressNotYet['carry'])->firstWhere('source_settlement_id', (int) $september->id);
        $this->assertSame('pending_unclaimed', $carryUnclaimed['state']);
        $this->assertSame('pending_unclaimed', collect($progressNotYet['carry'])->firstWhere('source_settlement_id', (int) $august->id)['state']);

        // October claims the September carry (total commission becomes positive) and resolves the chain.
        CarbonImmutable::setTestNow('2026-11-05 09:00:00');
        $this->createOrder(2_000_000, '2026-10-10');
        $octRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-11-05 09:00:00'));
        $october = Settlement::query()->where('settlement_run_id', $octRun->id)->where('agent_id', $this->agent->id)->sole();
        $this->assertSame(70_000, (int) $october->total_commission_krw);
        $this->assertSame('posted_pending_settlement', $this->progress($case->id)['state']);
        $workflow->approve($october->id, '200', $this->reviewer->id, null);
        $workflow->settle($october->id, $this->reviewer->id, null);
        $progressSettled = $this->progress($case->id);
        $this->assertSame('settled', $progressSettled['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.settled', $progressSettled['label_key']);
        $this->assertSame([], $progressSettled['anomalies']);
        $this->assertTrue(collect($progressSettled['carry'])->every(static fn (array $entry): bool => $entry['state'] === 'resolved'));

        // Corrupt the carry chain: a missing downstream carry must surface needs_review, never 500.
        $carrySeptember->delete();
        $progressCorrupt = $this->progress($case->id);
        $this->assertNotNull($progressCorrupt);
        $this->assertSame('needs_review', $progressCorrupt['state']);
        $this->assertSame('settlements.late.posting_progress.needs_review', $progressCorrupt['label_key']);
        $codes = array_column($progressCorrupt['anomalies'], 'code');
        $this->assertContains('carry_invalid', $codes);
        $detailCorrupt = $this->late()->caseDetail($case->id);
        $this->assertSame('needs_review', $detailCorrupt['case']['posting_progress']['state']);
        $this->actingAs($this->reviewer)->get(route('settlements.late.show', ['lateCase' => $case->id]))
            ->assertOk()
            ->assertSee(__('settlements.late.posting_progress.needs_review'));
    }

    // ---------------------------------------------------------------------
    // R15 - flag off, legacy previews, historical reversed cases, export
    // ---------------------------------------------------------------------

    public function test_r15_flag_off_allows_reads_and_regular_settlement_but_blocks_late_writes(): void
    {
        [$postedCase, $target] = $this->postedCaseOnPendingAugust();
        $pendingOrder = $this->createOrder(300_000, '2026-07-12');
        $returnedOrder = $this->createOrder(200_000, '2026-07-13');
        $awaitingOrder = $this->createOrder(100_000, '2026-07-14');
        $candidateOrder = $this->createOrder(150_000, '2026-07-15');

        Auth::login($this->submitter);
        $pendingCase = $this->late()->submitCase($pendingOrder, '待复核', '2026-07-31');
        $returnedCase = $this->late()->submitCase($returnedOrder, '待退回', '2026-07-31');
        $awaitingCase = $this->late()->submitCase($awaitingOrder, '待选目标', '2026-07-31');
        Auth::login($this->reviewer);
        $this->late()->returnCase($returnedCase->id, '补充资料');
        $this->late()->approveForTarget($awaitingCase->id, '未付款');
        $revisionPreview = $this->late()->previewRevision($postedCase->id, 600_000, 60_000, 1);
        $reversalPreview = $this->late()->previewReversal($postedCase->id, 1);

        config(['settlements.late_write_enabled' => false]);
        $caseCount = SettlementLateCase::query()->count();
        $adjustmentCount = SettlementAdjustment::query()->count();
        $requestCount = SettlementLateRequest::query()->count();

        // Read-only surfaces stay available.
        $this->actingAs($this->reviewer)->get(route('settlements.late.index'))->assertOk()->assertSee(__('settlements.late.title'));
        $this->actingAs($this->reviewer)->get(route('settlements.late.show', ['lateCase' => $postedCase->id]))
            ->assertOk()
            ->assertSee('data-test="late-case-progress"', false)
            ->assertSee(__('settlements.late.posting_progress.revision.posted_pending_settlement'));
        $this->actingAs($this->reviewer)->get(route('orders.show', (int) $postedCase->source_order_id))
            ->assertOk()
            ->assertSee('data-test="late-case-notice"', false);
        $coverage = app(SettlementCoverageReader::class)->inspectPeriod('2026-07-31');
        $row = collect($coverage['rows'])->firstWhere('order_id', (int) $postedCase->source_order_id);
        $this->assertSame('settlements.late.posting_progress.revision.posted_pending_settlement', $row['case']['posting_progress']['label_key']);
        $detail = $this->late()->caseDetail($postedCase->id);
        $this->assertSame('posted_pending_settlement', $detail['case']['posting_progress']['state']);
        $export = $this->actingAs($this->reviewer)->get(route('settlements.late.export', ['period_end' => '2026-07-31']));
        $export->assertOk();
        $this->assertStringContainsString(__('settlements.late.posting_progress.revision.posted_pending_settlement'), $export->streamedContent());

        // Every late write path is closed with the same explicit error.
        $disabled = __('settlements.late.errors.disabled');
        $cases = [
            fn () => $this->late()->submitCase($candidateOrder, '关闭时提交', '2026-07-31'),
            fn () => $this->late()->approveForTarget($pendingCase->id),
            fn () => $this->late()->returnCase($pendingCase->id, '关闭时退回'),
            fn () => $this->late()->confirmOfflinePaid($pendingCase->id, [
                'payment_date' => '2026-07-31', 'currency' => 'KRW', 'amount' => 30_000, 'payee' => '二期补结代理商',
                'payee_matches_agent' => true, 'evidence_reference' => 'bank',
            ]),
            fn () => $this->late()->resubmitCase($returnedCase->id, '关闭时重提'),
            fn () => $this->late()->selectTarget($awaitingCase->id, (int) $target->id),
            fn () => $this->late()->previewTargetPost($awaitingCase->id, (int) $target->id),
            fn () => $this->late()->previewRevision($postedCase->id, 600_000, 60_000, 1),
            fn () => $this->late()->previewReversal($postedCase->id, 1),
            fn () => $this->late()->revisePosted($postedCase->id, 600_000, 60_000, '关闭时修订', 1, (string) Str::uuid(), $revisionPreview['preview_token']),
            fn () => $this->late()->reversePosted($postedCase->id, '关闭时冲正', 1, (string) Str::uuid(), $reversalPreview['preview_token']),
        ];
        foreach ($cases as $index => $write) {
            $this->assertThrowsMessage($write, [$disabled], 'Closed flag write path #'.$index.' must reject.');
        }
        $this->assertSame($caseCount, SettlementLateCase::query()->count());
        $this->assertSame($adjustmentCount, SettlementAdjustment::query()->count());
        $this->assertSame($requestCount, SettlementLateRequest::query()->count());
        $this->assertSame('pending_review', $pendingCase->fresh()->status);
        $this->assertSame('returned', $returnedCase->fresh()->status);
        $this->assertSame('awaiting_target', $awaitingCase->fresh()->status);
        $this->assertSame(1, (int) $postedCase->fresh()->revision);

        // Regular monthly settlement is unaffected by the late-write flag.
        CarbonImmutable::setTestNow('2026-10-05 09:00:00');
        $this->createOrder(400_000, '2026-09-10');
        $septRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-10-05 09:00:00'));
        $september = Settlement::query()->where('settlement_run_id', $septRun->id)->where('agent_id', $this->agent->id)->sole();
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($september->id, '200', $this->reviewer->id, null);
        $workflow->settle($september->id, $this->reviewer->id, null);
        $this->assertSame('settled', $september->fresh()->status);
        config(['settlements.late_write_enabled' => true]);
    }

    public function test_r15_legacy_previews_require_repreview(): void
    {
        [$postedCase, $target] = $this->postedCaseOnPendingAugust();
        $secondSource = $this->createOrder(300_000, '2026-07-16');
        Auth::login($this->submitter);
        $awaitingCase = $this->late()->submitCase($secondSource, '第二个漏单', '2026-07-31');
        Auth::login($this->reviewer);
        $this->late()->approveForTarget($awaitingCase->id, '未付款');
        $late = $this->late();

        $stale = __('settlements.late.errors.preview_stale');
        $invalid = __('settlements.reconciliation.errors.preview_invalid');
        $eventsBefore = SettlementLateCaseEvent::query()->where('late_case_id', $awaitingCase->id)->count();
        $adjustmentsBefore = SettlementAdjustment::query()->where('late_case_id', $awaitingCase->id)->count();

        // Legacy late_post preview: payload without preview_version / bound target fields.
        $legacyPostToken = bin2hex(random_bytes(32));
        SettlementUpdatePreview::query()->create([
            'token' => $legacyPostToken,
            'actor_id' => $this->reviewer->id,
            'action' => 'late_post',
            'period_start' => $target->period_start->toDateString(),
            'period_end' => $target->period_end->toDateString(),
            'agent_id' => $this->agent->id,
            'settlement_id' => $target->id,
            'settlement_run_id' => $target->settlement_run_id,
            'before_hash' => str_repeat('a', 64),
            'after_hash' => str_repeat('b', 64),
            'payload' => [
                'case_id' => $awaitingCase->id,
                'case_revision' => 1,
                'target_settlement_id' => $target->id,
                'target_input_hash' => 'legacy-input-hash',
            ],
            'expires_at' => now()->addMinutes(30),
        ]);
        $this->assertThrowsMessage(
            fn () => $late->postToTarget($awaitingCase->id, $legacyPostToken, '旧预览不得执行'),
            [$stale, $invalid],
        );
        $this->assertSame('awaiting_target', $awaitingCase->fresh()->status);
        $this->assertSame($adjustmentsBefore, SettlementAdjustment::query()->where('late_case_id', $awaitingCase->id)->count());
        $this->assertSame($eventsBefore, SettlementLateCaseEvent::query()->where('late_case_id', $awaitingCase->id)->count());
        $this->assertNull(SettlementUpdatePreview::query()->whereKey($legacyPostToken)->value('consumed_at'));

        // Legacy late_revise / late_reverse previews (missing version or missing bound fields).
        $legacyReviseToken = bin2hex(random_bytes(32));
        SettlementUpdatePreview::query()->create([
            'token' => $legacyReviseToken,
            'actor_id' => $this->reviewer->id,
            'action' => 'late_revise',
            'period_start' => $target->period_start->toDateString(),
            'period_end' => $target->period_end->toDateString(),
            'agent_id' => $this->agent->id,
            'settlement_id' => $target->id,
            'settlement_run_id' => $target->settlement_run_id,
            'before_hash' => str_repeat('c', 64),
            'after_hash' => str_repeat('d', 64),
            'payload' => ['case_id' => $postedCase->id, 'case_revision' => 1],
            'expires_at' => now()->addMinutes(30),
        ]);
        $legacyReverseToken = bin2hex(random_bytes(32));
        SettlementUpdatePreview::query()->create([
            'token' => $legacyReverseToken,
            'actor_id' => $this->reviewer->id,
            'action' => 'late_reverse',
            'period_start' => $target->period_start->toDateString(),
            'period_end' => $target->period_end->toDateString(),
            'agent_id' => $this->agent->id,
            'settlement_id' => $target->id,
            'settlement_run_id' => $target->settlement_run_id,
            'before_hash' => str_repeat('e', 64),
            'after_hash' => str_repeat('f', 64),
            'payload' => ['case_id' => $postedCase->id, 'case_revision' => 1],
            'expires_at' => now()->addMinutes(30),
        ]);
        $legacyReviseV2Token = bin2hex(random_bytes(32));
        SettlementUpdatePreview::query()->create([
            'token' => $legacyReviseV2Token,
            'actor_id' => $this->reviewer->id,
            'action' => 'late_revise',
            'period_start' => $target->period_start->toDateString(),
            'period_end' => $target->period_end->toDateString(),
            'agent_id' => $this->agent->id,
            'settlement_id' => $target->id,
            'settlement_run_id' => $target->settlement_run_id,
            'before_hash' => str_repeat('1', 64),
            'after_hash' => str_repeat('2', 64),
            'payload' => ['preview_version' => 2, 'action' => 'revise', 'case_id' => $postedCase->id, 'case_revision' => 1],
            'expires_at' => now()->addMinutes(30),
        ]);
        $postedResidue = $this->residueCounts($postedCase->id);
        foreach ([
            fn () => $late->revisePosted($postedCase->id, 600_000, 60_000, '旧修订预览', 1, (string) Str::uuid(), $legacyReviseToken),
            fn () => $late->revisePosted($postedCase->id, 600_000, 60_000, '缺绑定修订预览', 1, (string) Str::uuid(), $legacyReviseV2Token),
            fn () => $late->reversePosted($postedCase->id, '旧冲正预览', 1, (string) Str::uuid(), $legacyReverseToken),
        ] as $call) {
            $this->assertThrowsMessage($call, [$stale, $invalid], 'Legacy late revise/reverse preview must require re-preview.');
        }
        $this->assertSame($postedResidue, $this->residueCounts($postedCase->id));
        $this->assertSame(1, (int) SettlementLateCase::query()->findOrFail($postedCase->id)->revision);
        $this->assertNull(SettlementUpdatePreview::query()->whereKey($legacyReviseToken)->value('consumed_at'));
        $this->assertNull(SettlementUpdatePreview::query()->whereKey($legacyReverseToken)->value('consumed_at'));
        $this->assertSame(0, SettlementLateRequest::query()->where('case_id', $postedCase->id)->count());

        // A fresh preview issued by the new code works.
        $fresh = $late->previewRevision($postedCase->id, 600_000, 60_000, 1);
        $revised = $late->revisePosted($postedCase->id, 600_000, 60_000, '新预览生效', 1, (string) Str::uuid(), $fresh['preview_token']);
        $this->assertSame(2, (int) $revised->revision);
        $this->assertSame(600_000, (int) $revised->confirmed_consumption_krw);
    }

    public function test_r15_historical_reversed_case_without_request_rows_is_readable_and_malformed_is_blocked(): void
    {
        [$case, $target] = $this->postLateCaseWithAugustTarget(500_000);
        $this->reverse($case->id, '历史冲正');
        SettlementLateRequest::query()->where('case_id', $case->id)->delete();
        $this->assertSame(0, SettlementLateRequest::query()->where('case_id', $case->id)->count());

        $progress = $this->progress($case->id);
        $this->assertNotNull($progress);
        $this->assertTrue($progress['is_reversed']);
        $this->assertSame('posted_pending_settlement', $progress['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.posted_pending_settlement', $progress['label_key']);
        $this->actingAs($this->reviewer)->get(route('settlements.late.index', ['selectedPeriodEnd' => '2026-07-31']))
            ->assertOk()
            ->assertSee(__('settlements.late.posting_progress.reversal.posted_pending_settlement'));
        $this->actingAs($this->reviewer)->get(route('settlements.late.show', ['lateCase' => $case->id]))->assertOk();
        $this->actingAs($this->reviewer)->get(route('orders.show', (int) $case->source_order_id))
            ->assertOk()
            ->assertSee(__('settlements.late.posting_progress.reversal.posted_pending_settlement'));
        $export = $this->actingAs($this->reviewer)->get(route('settlements.late.export', ['period_end' => '2026-07-31']));
        $export->assertOk();
        $this->assertStringContainsString(__('settlements.late.posting_progress.reversal.posted_pending_settlement'), $export->streamedContent());
        $this->assertSame(0, SettlementLateRequest::query()->where('case_id', $case->id)->count(), 'Reads must not fabricate request rows.');

        Auth::login($this->reviewer);
        $this->assertThrowsMessage(fn () => $this->late()->previewReversal($case->id, 2), [__('settlements.late.errors.reverse_only_posted')]);
        $this->assertThrowsMessage(fn () => $this->late()->previewRevision($case->id, 600_000, 60_000, 2), [__('settlements.late.errors.revise_only_posted')]);

        // Malformed posted historical case: principal adjustment deleted directly.
        $source2 = $this->createOrder(400_000, '2026-07-17');
        Auth::login($this->submitter);
        $case2 = $this->late()->submitCase($source2, '第二个漏单', '2026-07-31', 'evidence-2');
        Auth::login($this->reviewer);
        $this->late()->approveForTarget($case2->id, '未付款');
        $preview = $this->late()->previewTargetPost($case2->id, (int) $target->id);
        $this->late()->postToTarget($case2->id, $preview['preview_token'], '补结入账');
        DB::table('settlement_adjustments')->where('adjustment_key', 'late:order:'.$source2.':principal')->delete();

        $malformed = $this->progress($case2->id);
        $this->assertNotNull($malformed);
        $this->assertSame('needs_review', $malformed['state']);
        $this->assertSame('settlements.late.posting_progress.needs_review', $malformed['label_key']);
        $codes = array_column($malformed['anomalies'], 'code');
        $this->assertContains('missing_adjustment', $codes);
        $this->assertContains('net_mismatch', $codes);
        $this->actingAs($this->reviewer)->get(route('settlements.late.show', ['lateCase' => $case2->id]))
            ->assertOk()
            ->assertSee(__('settlements.late.posting_progress.needs_review'));
        $this->actingAs($this->reviewer)->get(route('settlements.late.index', ['selectedPeriodEnd' => '2026-07-31']))->assertOk();
        $this->actingAs($this->reviewer)->get(route('orders.show', $source2))->assertOk();
        $export2 = $this->actingAs($this->reviewer)->get(route('settlements.late.export', ['period_end' => '2026-07-31']));
        $export2->assertOk();
        $this->assertStringContainsString('missing_adjustment', $export2->streamedContent());
        $this->assertSame(0, SettlementLateRequest::query()->where('case_id', $case2->id)->count());

        Auth::login($this->reviewer);
        $needsReview = __('settlements.late.errors.case_needs_review');
        $this->assertThrowsMessage(fn () => $this->late()->previewRevision($case2->id, 500_000, 50_000, 1), [$needsReview]);
        $this->assertThrowsMessage(fn () => $this->late()->previewReversal($case2->id, 1), [$needsReview]);
    }

    public function test_r15_late_export_csv_progress_columns_permissions_scope_and_flag_off(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        $headers = [
            'agent' => __('settlements.late.export.columns.agent'),
            'source_order_id' => __('settlements.late.export.columns.source_order_id'),
            'progress_label' => __('settlements.late.export.columns.progress_label'),
            'progress_state' => __('settlements.late.export.columns.progress_state'),
            'target_items' => __('settlements.late.export.columns.target_items'),
            'anomaly_codes' => __('settlements.late.export.columns.anomaly_codes'),
        ];

        $issueOrder = $this->createOrder(100_000, '2026-07-18');
        DB::table('order_commissions')->where('order_id', $issueOrder)->update(['amount_krw' => 1_234]);

        $this->actingAs($this->reviewer)->get(route('settlements.late.index', ['selectedPeriodEnd' => '2026-07-31']))
            ->assertOk()
            ->assertSee('data-test="late-export-link"', false)
            ->assertSee('data-test="late-case-progress-'.$case->source_order_id.'"', false)
            ->assertSee(__('settlements.late.posting_progress.revision.posted_pending_settlement'));
        $response = $this->actingAs($this->reviewer)->get(route('settlements.late.export', ['period_end' => '2026-07-31']));
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));
        $csv = $response->streamedContent();
        foreach ($headers as $header) {
            $this->assertStringContainsString($header, $csv);
        }
        $this->assertStringContainsString('P2-JG', $csv);
        $this->assertStringContainsString((string) $case->source_order_id, $csv);
        $this->assertStringContainsString((string) $case->id, $csv);
        $this->assertStringContainsString(__('settlements.late.posting_progress.revision.posted_pending_settlement'), $csv);
        $this->assertStringContainsString('posted_pending_settlement', $csv);
        $this->assertStringContainsString('2026-08-01~2026-08-31', $csv);
        $this->assertStringContainsString(__('settlements.late.posting_progress.revision.posted_pending_settlement'), $csv);
        $this->assertStringContainsString(__('settlements.late.coverage_issues.commission_amount_inconsistent'), $csv);
        $this->assertStringNotContainsString('commission_amount_inconsistent', $csv);

        // Classification filter keeps only matching rows.
        $filtered = $this->actingAs($this->reviewer)->get(route('settlements.late.export', ['period_end' => '2026-07-31', 'classification' => 'covered']));
        $filtered->assertOk();
        $filteredCsv = $filtered->streamedContent();
        $filteredLines = array_values(array_filter(preg_split('/\r?\n/', trim($filteredCsv)) ?: []));
        $filteredRows = array_map(static fn (string $line): array => str_getcsv($line), $filteredLines);
        $filteredHeader = array_shift($filteredRows);
        $this->assertIsArray($filteredHeader);
        $classificationIndex = array_search(__('settlements.late.export.columns.classification'), $filteredHeader, true);
        $caseIdIndex = array_search(__('settlements.late.export.columns.case_id'), $filteredHeader, true);
        $this->assertNotFalse($classificationIndex);
        $this->assertNotFalse($caseIdIndex);
        $this->assertNotEmpty($filteredRows);
        foreach ($filteredRows as $filteredRow) {
            $this->assertSame(__('settlements.late.classification.covered'), $filteredRow[$classificationIndex]);
            $this->assertSame('', $filteredRow[$caseIdIndex]);
        }
        $this->actingAs($this->reviewer)->get(route('settlements.late.export', ['period_end' => '2026-07-31', 'classification' => 'not-a-classification']))->assertStatus(422);

        // Export remains available with the late write flag off.
        config(['settlements.late_write_enabled' => false]);
        $off = $this->actingAs($this->reviewer)->get(route('settlements.late.export', ['period_end' => '2026-07-31']));
        $off->assertOk();
        $this->assertStringContainsString(__('settlements.late.posting_progress.revision.posted_pending_settlement'), $off->streamedContent());
        config(['settlements.late_write_enabled' => true]);

        // Viewer without the export permission is forbidden.
        $viewer = User::factory()->create(['invitation_status' => 'accepted']);
        $gateway = app(PermissionManagementGateway::class);
        $viewerRole = $gateway->saveRole(
            null,
            'late_viewer_'.substr((string) Str::uuid(), 0, 8),
            'Late Viewer',
            '',
            ['settlements.view' => ['group']],
            '只读岗位',
            $this->submitter->id,
        );
        $gateway->assignRoles($viewer->id, [$viewerRole], '只读岗位', $this->submitter->id, $viewer->fresh()->permission_version);
        $this->actingAs($viewer)->get(route('settlements.late.export', ['period_end' => '2026-07-31']))->assertForbidden();
        $this->actingAs($viewer)->get(route('settlements.late.index', ['selectedPeriodEnd' => '2026-07-31']))
            ->assertOk()
            ->assertDontSee('data-test="late-export-link"', false);

        // Scoped export role without any visible agent must not leak rows.
        $scoped = User::factory()->create(['invitation_status' => 'accepted']);
        $scopedRole = $gateway->saveRole(
            null,
            'late_export_'.substr((string) Str::uuid(), 0, 8),
            'Late Scoped Export',
            '',
            ['settlements.view' => ['group'], 'settlements.reconciliation.export' => ['group']],
            '限定范围导出岗位',
            $this->submitter->id,
        );
        $gateway->assignRoles($scoped->id, [$scopedRole], '限定范围导出岗位', $this->submitter->id, $scoped->fresh()->permission_version);
        $scopedExport = $this->actingAs($scoped)->get(route('settlements.late.export', ['period_end' => '2026-07-31']));
        $scopedExport->assertOk();
        $scopedCsv = $scopedExport->streamedContent();
        $this->assertStringNotContainsString('P2-JG', $scopedCsv);
        $this->assertStringNotContainsString((string) $case->source_order_id, $scopedCsv);
        $this->assertStringNotContainsString((string) $case->id, $scopedCsv);
    }

    // ---------------------------------------------------------------------
    // R16 - approved/locked targets, status change between preview and confirm
    // ---------------------------------------------------------------------

    public function test_r16_approved_target_blocks_revision_and_reversal_and_locked_target_preserves_totals(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($target->id, '200', $this->reviewer->id, null);

        $previewCount = SettlementUpdatePreview::query()->count();
        $residue = $this->residueCounts($case->id);
        $rollbackError = __('settlements.late.errors.target_requires_rollback');
        $this->assertThrowsMessage(fn () => $late->previewRevision($case->id, 600_000, 60_000, 1), [$rollbackError]);
        $this->assertThrowsMessage(fn () => $late->previewReversal($case->id, 1), [$rollbackError]);
        $this->assertSame($previewCount, SettlementUpdatePreview::query()->count());
        $this->assertSame($residue, $this->residueCounts($case->id));
        $this->assertSame(1, (int) SettlementLateCase::query()->findOrFail($case->id)->revision);

        // Controlled rollback, regenerate, approve and settle -> locked target.
        $workflow->correctStatus($target->id, 'pending_review', '退款重生成', $this->reviewer->id, null);
        app(SettlementGenerator::class)->regenerate($target->id);
        $target->refresh();
        $this->assertSame('generated', $target->generation_status);
        $this->assertSame('pending_review', $target->status);
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        $workflow->settle($target->id, $this->reviewer->id, null);
        $settledTarget = $this->targetState($target);
        $settledAdjustments = SettlementAdjustment::query()->where('target_settlement_id', $target->id)->orderBy('id')->get()->toArray();

        $preview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $this->assertSame('locked_target_next_period', $preview['target']['mode']);
        $this->assertSame('2026-09-01', $preview['pending']['eligible_period_start']);
        $this->assertNull($preview['downstream']);
        $this->assertSame($preview['target_before'], $preview['target_after']);
        $this->assertSame(['consumption_krw' => 100_000, 'commission_krw' => 10_000], $preview['delta']);
        $requestId = (string) Str::uuid();
        $revised = $late->revisePosted($case->id, 600_000, 60_000, '锁定目标修订', 1, $requestId, $preview['preview_token']);
        $this->assertSame(2, (int) $revised->revision);
        $revision = SettlementAdjustment::query()->where('adjustment_key', 'late:case:'.$case->id.':revision:2')->sole();
        $this->assertNull($revision->target_settlement_id);
        $this->assertNull($revision->reserved_target_settlement_id);
        $this->assertSame('2026-09-01', $revision->eligible_period_start->toDateString());
        $this->assertSame($settledTarget, $this->targetState($target));
        $this->assertSame($settledAdjustments, SettlementAdjustment::query()->where('target_settlement_id', $target->id)->orderBy('id')->get()->toArray());
        $progressAfterRevise = $this->progress($case->id);
        $this->assertSame('pending_posting', $progressAfterRevise['state']);
        $this->assertSame('settlements.late.posting_progress.revision.pending_posting', $progressAfterRevise['label_key']);

        $reversePreview = $late->previewReversal($case->id, 2);
        $this->assertSame('locked_target_next_period', $reversePreview['target']['mode']);
        $this->assertSame(['consumption_krw' => -600_000, 'commission_krw' => -60_000], $reversePreview['delta']);
        $this->assertSame(['consumption_krw' => 100_000, 'commission_krw' => 10_000], $reversePreview['pending']['existing_unposted_net']);
        $this->assertSame(['consumption_krw' => -500_000, 'commission_krw' => -50_000], $reversePreview['pending']['total_pending_after']);
        $reversed = $late->reversePosted($case->id, '锁定目标冲正', 2, (string) Str::uuid(), $reversePreview['preview_token']);
        $this->assertSame('reversed', $reversed->status);
        $this->assertSame(3, (int) $reversed->revision);
        $this->assertSame($settledTarget, $this->targetState($target));
        $this->assertSame($settledAdjustments, SettlementAdjustment::query()->where('target_settlement_id', $target->id)->orderBy('id')->get()->toArray());
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('consumption_delta_krw'));
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('commission_delta_krw'));
    }

    public function test_r16_target_status_change_between_preview_and_confirm_requires_repreview(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $workflow = app(SettlementWorkflow::class);
        $beforeTarget = $this->targetState($target);
        $beforeResidue = $this->residueCounts($case->id);
        $revisePreview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $reversePreview = $late->previewReversal($case->id, 1);

        // Target becomes approved after preview: old preview must be stale, never auto-switch modes.
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        $approvedTarget = $this->targetState($target);
        $this->assertThrowsMessage(
            fn () => $late->revisePosted($case->id, 600_000, 60_000, '旧预览不能自动切换', 1, (string) Str::uuid(), $revisePreview['preview_token']),
            [__('settlements.late.errors.preview_stale')],
        );
        $this->assertThrowsMessage(
            fn () => $late->reversePosted($case->id, '旧预览不能自动切换', 1, (string) Str::uuid(), $reversePreview['preview_token']),
            [__('settlements.late.errors.preview_stale')],
        );
        $this->assertSame($approvedTarget, $this->targetState($target));
        $this->assertSame($beforeResidue, $this->residueCounts($case->id));
        $this->assertSame(1, (int) SettlementLateCase::query()->findOrFail($case->id)->revision);
        $this->assertNull(SettlementUpdatePreview::query()->whereKey($revisePreview['preview_token'])->value('consumed_at'));
        $this->assertNull(SettlementUpdatePreview::query()->whereKey($reversePreview['preview_token'])->value('consumed_at'));

        $rollbackError = __('settlements.late.errors.target_requires_rollback');
        $this->assertThrowsMessage(fn () => $late->previewRevision($case->id, 600_000, 60_000, 1), [$rollbackError]);
        $this->assertThrowsMessage(fn () => $late->previewReversal($case->id, 1), [$rollbackError]);

        // Roll back, regenerate, approve and settle: after settle the same action becomes a locked-target append.
        $workflow->correctStatus($target->id, 'pending_review', '重新生成', $this->reviewer->id, null);
        app(SettlementGenerator::class)->regenerate($target->id);
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        $workflow->settle($target->id, $this->reviewer->id, null);
        $settledTarget = $this->targetState($target);
        $lockedPreview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $this->assertSame('locked_target_next_period', $lockedPreview['target']['mode']);
        $revised = $late->revisePosted($case->id, 600_000, 60_000, '结算后重新预览追加', 1, (string) Str::uuid(), $lockedPreview['preview_token']);
        $this->assertSame(2, (int) $revised->revision);
        $this->assertSame($settledTarget, $this->targetState($target));
    }

    public function test_r16_rejected_target_preview_mode_and_confirm(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $workflow = app(SettlementWorkflow::class);
        $beforeTarget = $this->targetState($target);
        $preview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $this->assertSame('refresh_target', $preview['target']['mode']);

        $workflow->reject($target->id, '暂不通过', $this->reviewer->id, null);
        $this->assertSame('rejected', $target->fresh()->status);
        $this->assertSame($beforeTarget['total_consumption_krw'], (int) $target->fresh()->total_consumption_krw);
        $residue = $this->residueCounts($case->id);
        $this->assertThrowsMessage(
            fn () => $late->revisePosted($case->id, 600_000, 60_000, '旧预览状态已变化', 1, (string) Str::uuid(), $preview['preview_token']),
            [__('settlements.late.errors.preview_stale')],
        );
        $this->assertSame($residue, $this->residueCounts($case->id));
        $this->assertSame(1, (int) SettlementLateCase::query()->findOrFail($case->id)->revision);
        $this->assertNull(SettlementUpdatePreview::query()->whereKey($preview['preview_token'])->value('consumed_at'));

        $freshPreview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $this->assertSame('refresh_target', $freshPreview['target']['mode']);
        $this->assertSame('rejected', $freshPreview['target']['status']);
        $revised = $late->revisePosted($case->id, 600_000, 60_000, '驳回状态刷新修订', 1, (string) Str::uuid(), $freshPreview['preview_token']);
        $this->assertSame(2, (int) $revised->revision);
        $target->refresh();
        $this->assertSame('rejected', $target->status);
        $this->assertSame($beforeTarget['total_consumption_krw'] + 100_000, (int) $target->total_consumption_krw);
        $this->assertSame($beforeTarget['total_commission_krw'] + 10_000, (int) $target->total_commission_krw);
    }

    public function test_r16_missing_or_mismatched_target_is_rejected_without_auto_replacement(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $late = $this->late();
        $previewCount = SettlementUpdatePreview::query()->count();
        $adjustmentCount = SettlementAdjustment::query()->count();
        $notAvailable = __('settlements.late.errors.target_not_available');

        // Target belongs to another agent.
        $system = PolicySystem::query()->firstOrFail();
        $grade2 = PolicyGrade::query()->create([
            'policy_system_id' => $system->id,
            'name' => '其他等级',
            'sort_order' => 20,
            'is_active' => true,
        ]);
        $otherAgent = Agent::query()->create([
            'agent_type_code_id' => $this->type->id,
            'code' => 'P2-OTHER',
            'name' => '其他代理商',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        AgentGradeAssignment::query()->create([
            'agent_id' => $otherAgent->id,
            'policy_grade_id' => $grade2->id,
            'effective_month' => '2026-01-01',
            'approved_by' => $this->submitter->id,
            'reason' => '测试',
        ]);
        $otherSettlement = Settlement::query()->create([
            'agent_id' => $otherAgent->id,
            'period_start' => '2026-08-01',
            'period_end' => '2026-08-31',
            'status' => 'pending_review',
            'generation_status' => 'generated',
            'generated_at' => now(),
            'total_consumption_krw' => 0,
            'total_commission_krw' => 0,
            'payout_amount_cny_fen' => 0,
            'item_count' => 0,
            'snapshot' => ['source' => 'phase_five_generation', 'adjustment_count' => 0, 'adjustments' => []],
        ]);
        DB::table('settlement_late_cases')->where('id', $case->id)->update(['target_settlement_id' => $otherSettlement->id]);
        $this->assertThrowsMessage(fn () => $late->previewRevision($case->id, 600_000, 60_000, 1), [$notAvailable]);
        $this->assertThrowsMessage(fn () => $late->previewReversal($case->id, 1), [$notAvailable]);

        // Target period is not strictly later than the source period.
        $julySettlement = Settlement::query()->where('agent_id', $this->agent->id)->whereDate('period_start', '2026-07-01')->sole();
        DB::table('settlement_late_cases')->where('id', $case->id)->update(['target_settlement_id' => $julySettlement->id]);
        $this->assertThrowsMessage(fn () => $late->previewRevision($case->id, 600_000, 60_000, 1), [$notAvailable]);
        $this->assertThrowsMessage(fn () => $late->previewReversal($case->id, 1), [$notAvailable]);

        $this->assertSame($previewCount, SettlementUpdatePreview::query()->count());
        $this->assertSame($adjustmentCount, SettlementAdjustment::query()->count());
        $this->assertSame(0, SettlementLateRequest::query()->where('case_id', $case->id)->count());
    }

    public function test_r16_livewire_preview_first_flow_request_ids_and_strict_input(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $component = Livewire::actingAs($this->reviewer)->test(SettlementLateDetail::class, ['lateCase' => $case->id]);
        $component->assertSet('expectedRevision', 1)
            ->assertSee('data-test="late-case-progress"', false)
            ->assertSee('data-test="late-preview-revise-button"', false)
            ->assertSee('data-test="late-preview-reverse-button"', false);

        $previewCountBefore = SettlementUpdatePreview::query()->where('action', 'late_revise')->count();
        // Strict integer parsing: decimals / negatives / exponents are rejected without creating previews.
        foreach (['80000.5', '-100', '1e3', 'abc', ''] as $invalid) {
            $component->set('newConsumption', $invalid)
                ->set('newCommission', '60000')
                ->set('revisionReason', '非法输入')
                ->call('previewRevise')
                ->assertSet('revisionPreview', null)
                ->assertSet('revisionRequestId', null);
        }
        $this->assertSame($previewCountBefore, SettlementUpdatePreview::query()->where('action', 'late_revise')->count());

        $component->set('newConsumption', '600000')
            ->set('newCommission', '60000')
            ->set('revisionReason', '界面修订')
            ->call('previewRevise')
            ->assertSee('data-test="late-revision-preview"', false)
            ->assertSee('data-test="late-confirm-revise"', false)
            ->assertSee('data-test="late-cancel-revise"', false)
            ->assertSee('2026-07');
        $preview = $component->get('revisionPreview');
        $this->assertIsArray($preview);
        $this->assertSame('revise', $preview['action']);
        $this->assertSame('refresh_target', $preview['target']['mode']);
        $this->assertSame(['consumption_krw' => 100_000, 'commission_krw' => 10_000], $preview['delta']);
        $requestId1 = (string) $component->get('revisionRequestId');
        $this->assertTrue(Str::isUuid($requestId1));

        // Changing the reason is part of the request hash and regenerates the UUID.
        $component->set('revisionReason', '界面修订-原因变化');
        $requestId2 = (string) $component->get('revisionRequestId');
        $this->assertTrue(Str::isUuid($requestId2));
        $this->assertNotSame($requestId1, $requestId2);

        // Changing an amount invalidates the preview and requires a fresh preview + UUID.
        $component->set('newConsumption', '610000')
            ->assertSet('revisionPreview', null)
            ->assertSet('revisionRequestId', null);
        $component->set('newConsumption', '600000')
            ->set('revisionReason', '界面确认修订')
            ->call('previewRevise');
        $requestId3 = (string) $component->get('revisionRequestId');
        $this->assertTrue(Str::isUuid($requestId3));
        $token3 = (string) $component->get('revisionPreview')['preview_token'];
        $component->call('confirmRevise')
            ->assertSet('revisionPreview', null)
            ->assertSet('revisionRequestId', null);
        $revised = SettlementLateCase::query()->findOrFail($case->id);
        $this->assertSame(2, (int) $revised->revision);
        $this->assertSame(600_000, (int) $revised->confirmed_consumption_krw);
        $this->assertSame(60_000, (int) $revised->confirmed_commission_krw);
        $request = SettlementLateRequest::query()->where('request_id', $requestId3)->sole();
        $this->assertSame('revise', $request->action);
        $this->assertNotNull(SettlementUpdatePreview::query()->whereKey($token3)->value('consumed_at'));

        // Reverse preview-first flow with UUID lifecycle and confirmation checkbox.
        $component->set('reverseReason', '界面冲正')
            ->call('previewReverse')
            ->assertSee('data-test="late-reversal-preview"', false)
            ->assertSee('data-test="late-confirm-reverse"', false)
            ->assertSee('data-test="late-cancel-reverse"', false);
        $reversalPreview = $component->get('reversalPreview');
        $this->assertIsArray($reversalPreview);
        $this->assertSame('reverse', $reversalPreview['action']);
        $reverseRequest1 = (string) $component->get('reversalRequestId');
        $this->assertTrue(Str::isUuid($reverseRequest1));
        $component->set('reverseReason', '界面冲正-原因变化');
        $reverseRequest2 = (string) $component->get('reversalRequestId');
        $this->assertNotSame($reverseRequest1, $reverseRequest2);
        $this->assertTrue(Str::isUuid($reverseRequest2));

        // Checkbox is required.
        $component->set('reverseConfirmed', false)->call('confirmReverse');
        $this->assertSame('posted', SettlementLateCase::query()->findOrFail($case->id)->status);
        $this->assertSame(0, SettlementLateRequest::query()->where('action', 'reverse')->count());

        $component->set('reverseConfirmed', true)->call('confirmReverse')
            ->assertSet('reversalPreview', null)
            ->assertSet('reversalRequestId', null)
            ->assertSet('reverseReason', '')
            ->assertSet('reverseConfirmed', false);
        $final = SettlementLateCase::query()->findOrFail($case->id);
        $this->assertSame('reversed', $final->status);
        $this->assertSame(3, (int) $final->revision);
        $this->assertSame(1, SettlementLateRequest::query()->where('action', 'reverse')->count());
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('consumption_delta_krw'));
    }

    public function test_r16_livewire_stale_conflict_clears_preview_without_auto_retry(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $component = Livewire::actingAs($this->reviewer)->test(SettlementLateDetail::class, ['lateCase' => $case->id]);
        $component->set('newConsumption', '600000')
            ->set('newCommission', '60000')
            ->set('revisionReason', '页面旧版本修订')
            ->call('previewRevise');
        $staleRequestId = (string) $component->get('revisionRequestId');
        $stalePreview = $component->get('revisionPreview');
        $this->assertIsArray($stalePreview);

        // Another actor changes the case while this page holds revision 1.
        $otherRevision = $this->revise($case->id, 700_000, 70_000, '其他人先修订');
        $this->assertSame(2, (int) $otherRevision['case']->revision);
        $requestsBefore = SettlementLateRequest::query()->where('case_id', $case->id)->count();
        $adjustmentsBefore = SettlementAdjustment::query()->where('late_case_id', $case->id)->count();

        $component->set('revisionReason', '页面旧版本修订-确认')->call('confirmRevise')
            ->assertSet('revisionPreview', null)
            ->assertSet('revisionRequestId', null)
            ->assertSet('expectedRevision', 1);
        $fresh = SettlementLateCase::query()->findOrFail($case->id);
        $this->assertSame(2, (int) $fresh->revision);
        $this->assertSame(700_000, (int) $fresh->confirmed_consumption_krw);
        $this->assertSame($requestsBefore, SettlementLateRequest::query()->where('case_id', $case->id)->count());
        $this->assertSame(0, SettlementLateRequest::query()->where('request_id', $staleRequestId)->count());
        $this->assertSame($adjustmentsBefore, SettlementAdjustment::query()->where('late_case_id', $case->id)->count());
        $this->assertNull(SettlementUpdatePreview::query()->whereKey($stalePreview['preview_token'])->value('consumed_at'));
        $component->assertSee('700,000');
    }

    public function test_r07_validated_refresh_rejects_unexpected_item_change_and_rolls_back(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $refresh = app(SettlementRefreshService::class);
        $beforeFacts = $refresh->captureLateRefreshFacts($target);
        $beforeTarget = $this->targetState($target);
        $beforeResidue = $this->residueCounts($case->id);
        $this->createOrder(123_456, '2026-08-21');

        $caught = null;
        try {
            DB::transaction(function () use ($case, $target, $refresh, $beforeFacts): void {
                $adjustment = SettlementAdjustment::query()->create([
                    'agent_id' => $this->agent->id,
                    'source_order_id' => null,
                    'order_commission_id' => null,
                    'original_settlement_id' => null,
                    'target_settlement_id' => $target->id,
                    'reserved_target_settlement_id' => $target->id,
                    'adjustment_key' => 'test:direct-refresh-guard:'.$case->id,
                    'kind' => 'late_order',
                    'eligible_period_start' => '2026-08-01',
                    'consumption_delta_krw' => 1_000,
                    'commission_delta_krw' => 100,
                    'reason' => '刷新守卫测试',
                    'created_by' => $this->reviewer->id,
                    'snapshot' => ['source' => 'test'],
                ]);
                $refresh->refreshLockedForLateAdjustment($target, $adjustment, $beforeFacts, '守卫测试', (int) $this->reviewer->id, null);
            });
        } catch (DomainException $exception) {
            $caught = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caught, 'Validated refresh must reject an unexpected new order.');
        $this->assertSame(__('settlements.late.errors.refresh_unexpected_change'), $caught->getMessage());
        $this->assertSame(0, SettlementAdjustment::query()->where('adjustment_key', 'test:direct-refresh-guard:'.$case->id)->count());
        $this->assertSame($beforeResidue, $this->residueCounts($case->id));
        $this->assertSame($beforeTarget, $this->targetState($target), 'Rolled-back refresh must leave target rows and snapshot unchanged.');
    }

    public function test_r09_late_request_migration_constraints_and_down_refusal(): void
    {
        [$case] = $this->postedCaseOnPendingAugust();
        Auth::login($this->reviewer);
        $preview = $this->late()->previewRevision($case->id, 600_000, 60_000, 1);
        $requestId = (string) Str::uuid();
        $revised = $this->late()->revisePosted($case->id, 600_000, 60_000, '迁移约束测试', 1, $requestId, $preview['preview_token']);
        $this->assertSame(2, (int) $revised->revision);
        $row = SettlementLateRequest::query()->where('request_id', $requestId)->sole();
        $this->assertSame(2, (int) $row->result_revision);
        $this->assertSame('posted', $row->result_status);
        $this->assertNotNull($row->result_event_id);
        $this->assertNotNull($row->result_adjustment_id);
        $this->assertSame('late:case:'.$case->id.':revision:2', $row->result_adjustment_key);
        $this->assertSame(2, (int) data_get($row->result_snapshot, 'result_revision'));

        $constraints = collect(DB::select("select conname, contype, pg_get_constraintdef(oid) as def from pg_constraint where conrelid = 'settlement_late_requests'::regclass"))
            ->keyBy('conname');
        $this->assertTrue($constraints->has('settlement_late_requests_action_check'));
        $this->assertStringContainsString("'revise'", (string) $constraints->get('settlement_late_requests_action_check')->def);
        $this->assertStringContainsString("'reverse'", (string) $constraints->get('settlement_late_requests_action_check')->def);
        $this->assertTrue($constraints->has('settlement_late_requests_result_status_check'));
        $this->assertTrue($constraints->has('settlement_late_requests_expected_revision_check'));
        $this->assertTrue($constraints->has('settlement_late_requests_result_revision_check'));
        $this->assertTrue($constraints->has('settlement_late_requests_actor_request_unique'));

        // Unique (actor_id, request_id) is enforced by the database.
        $uniqueViolation = null;
        try {
            DB::transaction(function () use ($row): void {
                DB::table('settlement_late_requests')->insert([
                    'actor_id' => $row->actor_id,
                    'request_id' => $row->request_id,
                    'case_id' => $row->case_id,
                    'action' => 'revise',
                    'payload_hash' => str_repeat('a', 64),
                    'preview_token' => str_repeat('b', 64),
                    'expected_revision' => 1,
                    'result_revision' => 1,
                    'result_status' => 'posted',
                    'result_snapshot' => '{}',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (QueryException $exception) {
            $uniqueViolation = $exception;
        }
        $this->assertInstanceOf(QueryException::class, $uniqueViolation);

        $migration = require base_path('database/migrations/2026_12_29_000100_create_settlement_late_requests_table.php');
        $refusal = null;
        try {
            $migration->down();
        } catch (RuntimeException $exception) {
            $refusal = $exception;
        }
        $this->assertInstanceOf(RuntimeException::class, $refusal);
        $this->assertStringContainsString('禁止直接回滚', $refusal->getMessage());
        $this->assertSame(1, SettlementLateRequest::query()->where('case_id', $case->id)->count());
        $this->assertTrue(Schema::hasTable('settlement_late_requests'));
    }

    public function test_m2_legacy_target_only_adjustment_reserved_fill_allowed_for_post_and_revision(): void
    {
        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        $sourceOrder = $this->createOrder(500_000, '2026-07-11');
        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        $legacy = SettlementAdjustment::query()->create([
            'agent_id' => $this->agent->id,
            'source_order_id' => null,
            'order_commission_id' => null,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'reserved_target_settlement_id' => null,
            'adjustment_key' => 'legacy:target-only:'.$this->agent->id,
            'kind' => 'paid_order_correction',
            'eligible_period_start' => '2026-08-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => 5_000,
            'reason' => '历史预存调整',
            'created_by' => $this->reviewer->id,
            'snapshot' => ['source' => 'legacy'],
        ]);
        $this->createOrder(300_000, '2026-08-10');
        $augRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $target = Settlement::query()->where('settlement_run_id', $augRun->id)->where('agent_id', $this->agent->id)->sole();
        $this->assertSame((int) $target->id, (int) $legacy->fresh()->target_settlement_id);
        $this->assertSame((int) $target->id, (int) $legacy->fresh()->reserved_target_settlement_id);
        $this->assertSame(35_000, (int) $target->total_commission_krw);

        // Simulate a pre-migration target-only adjustment: target filled, reservation null.
        DB::table('settlement_adjustments')->where('id', $legacy->id)->update(['reserved_target_settlement_id' => null]);

        Auth::login($this->submitter);
        $case = $this->late()->submitCase($sourceOrder, '补录漏单', '2026-07-31', 'evidence-legacy');
        Auth::login($this->reviewer);
        $this->late()->approveForTarget($case->id, '未付款');
        $preview = $this->late()->previewTargetPost($case->id, (int) $target->id);
        $posted = $this->late()->postToTarget($case->id, $preview['preview_token'], '目标含历史仅目标调整时补结');
        $this->assertSame('posted', $posted->status);
        $this->assertSame((int) $target->id, (int) $legacy->fresh()->reserved_target_settlement_id);
        $target->refresh();
        $this->assertSame(800_000, (int) $target->total_consumption_krw);
        $this->assertSame(85_000, (int) $target->total_commission_krw);
        $this->assertSame(3, (int) $target->item_count);

        // Same legacy state must also be accepted by the revision refresh guard.
        DB::table('settlement_adjustments')->where('id', $legacy->id)->update(['reserved_target_settlement_id' => null]);
        $revisePreview = $this->late()->previewRevision($case->id, 600_000, 60_000, 1);
        $revised = $this->late()->revisePosted($case->id, 600_000, 60_000, '历史仅目标调整下修订', 1, (string) Str::uuid(), $revisePreview['preview_token']);
        $this->assertSame(2, (int) $revised->revision);
        $this->assertSame((int) $target->id, (int) $legacy->fresh()->reserved_target_settlement_id);
        $target->refresh();
        $this->assertSame(900_000, (int) $target->total_consumption_krw);
        $this->assertSame(95_000, (int) $target->total_commission_krw);
    }

    public function test_m3_rolled_back_carry_target_stays_pending_without_anomaly(): void
    {
        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        SettlementAdjustment::query()->create([
            'agent_id' => $this->agent->id,
            'source_order_id' => null,
            'order_commission_id' => null,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'reserved_target_settlement_id' => null,
            'adjustment_key' => 'test:m3-negative-commission:'.$this->agent->id,
            'kind' => 'paid_order_correction',
            'eligible_period_start' => '2026-08-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => -150_000,
            'reason' => '负推广费调整',
            'created_by' => $this->reviewer->id,
            'snapshot' => ['source' => 'test'],
        ]);
        $this->createOrder(100_000, '2026-08-10');
        $augRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $august = Settlement::query()->where('settlement_run_id', $augRun->id)->where('agent_id', $this->agent->id)->sole();
        $sourceOrder = $this->createOrder(500_000, '2026-07-11');
        Auth::login($this->submitter);
        $case = $this->late()->submitCase($sourceOrder, '补录漏单', '2026-07-31', 'evidence-m3');
        Auth::login($this->reviewer);
        $this->late()->approveForTarget($case->id, '未付款');
        $preview = $this->late()->previewTargetPost($case->id, (int) $august->id);
        $this->late()->postToTarget($case->id, $preview['preview_token'], '补结入账');
        $carryAugust = SettlementAdjustment::query()->where('adjustment_key', 'carry:settlement:'.$august->id)->sole();
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($august->id, '200', $this->reviewer->id, null);
        $workflow->settle($august->id, $this->reviewer->id, null);
        $this->reverse($case->id, '冲正进入后续月份');

        CarbonImmutable::setTestNow('2026-10-05 09:00:00');
        $this->createOrder(100_000, '2026-09-10');
        $septRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-10-05 09:00:00'));
        $september = Settlement::query()->where('settlement_run_id', $septRun->id)->where('agent_id', $this->agent->id)->sole();
        $this->assertSame((int) $september->id, (int) $carryAugust->fresh()->target_settlement_id);
        $workflow->approve($september->id, '200', $this->reviewer->id, null);
        $workflow->correctStatus($september->id, 'pending_review', '退回重生成以验证结转链', $this->reviewer->id, null);
        $september->refresh();
        $this->assertSame('pending_review', $september->status);
        $this->assertSame('pending', $september->generation_status);
        $this->assertSame(0, (int) $september->item_count);
        $this->assertNull($september->generated_at);

        $progress = $this->progress($case->id);
        $this->assertNotNull($progress);
        $this->assertSame([], $progress['anomalies'], 'Rolled-back carry target must be pending, not needs_review.');
        $this->assertSame('pending_posting', $progress['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.pending_posting', $progress['label_key']);
        $carryEntry = collect($progress['carry'])->firstWhere('source_settlement_id', (int) $august->id);
        $this->assertNotNull($carryEntry);
        $this->assertSame('pending_unsettled', $carryEntry['state']);
    }

    public function test_low1_reason_and_coverage_issue_labels_exist_in_both_locales(): void
    {
        $previous = app()->getLocale();
        try {
            $labelsByLocale = [];
            foreach (['zh_CN', 'ko_KR'] as $locale) {
                app()->setLocale($locale);
                foreach (['target_reference_invalid', 'target_status_invalid', 'target_detail_mismatch', 'unassigned', 'reserved_only', 'target_rolled_back'] as $code) {
                    $key = 'settlements.late.posting_progress.reason_codes.'.$code;
                    $label = __($key);
                    $this->assertNotSame($key, $label, 'Missing reason label for '.$code.' in '.$locale);
                    $labelsByLocale[$code][$locale] = $label;
                }
                foreach ([
                    'order_missing_from_commission_chain',
                    'untrusted_terminal_bill',
                    'header_items_mismatch',
                    'commission_amount_inconsistent',
                ] as $code) {
                    $key = 'settlements.late.coverage_issues.'.$code;
                    $label = __($key);
                    $this->assertNotSame($key, $label, 'Missing coverage issue label for '.$code.' in '.$locale);
                }
            }
            foreach ($labelsByLocale as $code => $labels) {
                $this->assertNotSame($labels['zh_CN'], $labels['ko_KR'], 'Locale labels should differ for '.$code);
            }
        } finally {
            app()->setLocale($previous);
        }
    }

    public function test_low4_progress_flags_invalid_case_target_status(): void
    {
        [$case, $target] = $this->postedCaseOnPendingAugust();
        DB::table('settlements')->where('id', $target->id)->update(['status' => 'draft']);
        $progress = $this->progress($case->id);
        $this->assertNotNull($progress);
        $this->assertSame('needs_review', $progress['state']);
        $this->assertSame('settlements.late.posting_progress.needs_review', $progress['label_key']);
        $codes = array_column($progress['anomalies'], 'code');
        $this->assertContains('case_target_invalid', $codes);
        $this->assertContains('target_status_invalid', $codes);
    }

    public function test_low4_progress_flags_carry_agent_mismatch(): void
    {
        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        SettlementAdjustment::query()->create([
            'agent_id' => $this->agent->id,
            'source_order_id' => null,
            'order_commission_id' => null,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'reserved_target_settlement_id' => null,
            'adjustment_key' => 'test:low4-negative:'.$this->agent->id,
            'kind' => 'paid_order_correction',
            'eligible_period_start' => '2026-08-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => -150_000,
            'reason' => '负推广费调整',
            'created_by' => $this->reviewer->id,
            'snapshot' => ['source' => 'test'],
        ]);
        $this->createOrder(100_000, '2026-08-10');
        $augRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $august = Settlement::query()->where('settlement_run_id', $augRun->id)->where('agent_id', $this->agent->id)->sole();
        $sourceOrder = $this->createOrder(500_000, '2026-07-11');
        Auth::login($this->submitter);
        $case = $this->late()->submitCase($sourceOrder, '补录漏单', '2026-07-31', 'evidence-low4');
        Auth::login($this->reviewer);
        $this->late()->approveForTarget($case->id, '未付款');
        $preview = $this->late()->previewTargetPost($case->id, (int) $august->id);
        $this->late()->postToTarget($case->id, $preview['preview_token'], '补结入账');
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($august->id, '200', $this->reviewer->id, null);
        $workflow->settle($august->id, $this->reviewer->id, null);
        $carryAugust = SettlementAdjustment::query()->where('adjustment_key', 'carry:settlement:'.$august->id)->sole();
        $beforeTamper = $this->progress($case->id);
        $this->assertSame([], $beforeTamper['anomalies']);
        $this->assertSame('posted_pending_settlement', $beforeTamper['state']);

        $otherAgent = Agent::query()->create([
            'agent_type_code_id' => $this->type->id,
            'code' => 'P2-OTHER-CARRY',
            'name' => '其他结转代理商',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        DB::table('settlement_adjustments')->where('id', $carryAugust->id)->update(['agent_id' => $otherAgent->id]);

        $carryProgress = $this->progress($case->id);
        $this->assertNotNull($carryProgress);
        $this->assertSame('needs_review', $carryProgress['state']);
        $this->assertContains('carry_invalid', array_column($carryProgress['anomalies'], 'code'));
    }

    public function test_low4_refresh_guard_rejects_carry_field_mutation_and_retry_succeeds(): void
    {
        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        SettlementAdjustment::query()->create([
            'agent_id' => $this->agent->id,
            'source_order_id' => null,
            'order_commission_id' => null,
            'original_settlement_id' => null,
            'target_settlement_id' => null,
            'reserved_target_settlement_id' => null,
            'adjustment_key' => 'test:low4-refresh-negative:'.$this->agent->id,
            'kind' => 'paid_order_correction',
            'eligible_period_start' => '2026-08-01',
            'consumption_delta_krw' => 0,
            'commission_delta_krw' => -150_000,
            'reason' => '负推广费调整',
            'created_by' => $this->reviewer->id,
            'snapshot' => ['source' => 'test'],
        ]);
        $this->createOrder(100_000, '2026-08-10');
        $augRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $august = Settlement::query()->where('settlement_run_id', $augRun->id)->where('agent_id', $this->agent->id)->sole();
        $carryAugust = SettlementAdjustment::query()->where('adjustment_key', 'carry:settlement:'.$august->id)->sole();
        $originalReason = (string) $carryAugust->reason;
        $sourceOrder = $this->createOrder(500_000, '2026-07-11');
        Auth::login($this->submitter);
        $case = $this->late()->submitCase($sourceOrder, '补录漏单', '2026-07-31', 'evidence-low4');
        Auth::login($this->reviewer);
        $this->late()->approveForTarget($case->id, '未付款');
        $preview = $this->late()->previewTargetPost($case->id, (int) $august->id);
        $beforeTarget = $this->targetState($august);

        $inject = false;
        DB::listen(function (QueryExecuted $query) use (&$inject, $carryAugust): void {
            if ($inject && str_contains(strtolower($query->sql), 'insert into "settlement_adjustments"')) {
                $inject = false;
                DB::table('settlement_adjustments')->where('id', $carryAugust->id)->update(['reason' => 'tampered carry reason']);
            }
        });
        $inject = true;
        $caught = null;
        try {
            $this->late()->postToTarget($case->id, $preview['preview_token'], '补结入账');
        } catch (DomainException $exception) {
            $caught = $exception;
        } finally {
            $inject = false;
        }
        $this->assertInstanceOf(DomainException::class, $caught);
        $this->assertSame(__('settlements.late.errors.refresh_unexpected_change'), $caught->getMessage());
        $this->assertSame($originalReason, (string) $carryAugust->fresh()->reason);
        $this->assertSame($beforeTarget, $this->targetState($august));
        $this->assertSame(2, SettlementAdjustment::query()->where('agent_id', $this->agent->id)->count());
        $this->assertSame('awaiting_target', SettlementLateCase::query()->findOrFail($case->id)->status);
        $this->assertNull(SettlementUpdatePreview::query()->whereKey($preview['preview_token'])->value('consumed_at'));

        $posted = $this->late()->postToTarget($case->id, $preview['preview_token'], '补结入账');
        $this->assertSame('posted', $posted->status);
        $this->assertSame(3, SettlementAdjustment::query()->where('agent_id', $this->agent->id)->count());
    }

    // ---------------------------------------------------------------------
    // Committed-database concurrency helpers (R08/R09)
    // ---------------------------------------------------------------------

    private function runCommitted(\Closure $callback): void
    {
        $base = (array) config('database.connections.pgsql');
        $this->assertMatchesRegularExpression('/(?:^gn_system_test$|_test$|_testing$)/', (string) ($base['database'] ?? ''));
        config()->set('database.connections.pgsql_committed', [
            ...$base,
            'name' => 'pgsql_committed',
        ]);
        DB::purge('pgsql_committed');
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_committed');
        $referenceSnapshot = $this->referenceTableSnapshot();
        try {
            $this->seed(PhaseTwoReferenceDataSeeder::class);
            SettlementConfiguration::query()->updateOrCreate(
                ['effective_from' => '2026-01-01'],
                [
                    'boundary_day' => 1,
                    'generation_day' => 5,
                    'trigger_time' => '09:00:00',
                    'timezone' => 'Asia/Shanghai',
                    'created_by' => null,
                ],
            );
            $callback();
        } finally {
            Auth::logout();
            try {
                $this->restoreReferenceTableSnapshot($referenceSnapshot);
            } finally {
                DB::setDefaultConnection($previous);
                DB::purge('pgsql_committed');
            }
        }
    }

    /** @return list<string> */
    private function committedReferenceTables(): array
    {
        return [
            'direct_customer_channels',
            'agent_type_codes',
            'customer_lifecycle_stages',
            'institutions',
            'settlement_configurations',
            'institution_aliases',
            'customer_statuses',
            'customer_status_transitions',
        ];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function referenceTableSnapshot(): array
    {
        $snapshot = [];
        foreach ($this->committedReferenceTables() as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()
                ->map(static fn (object $row): array => (array) $row)
                ->all();
        }

        return $snapshot;
    }

    /** @param array<string, list<array<string, mixed>>> $snapshot */
    private function restoreReferenceTableSnapshot(array $snapshot): void
    {
        foreach (array_reverse($this->committedReferenceTables()) as $table) {
            if (! isset($snapshot[$table])) {
                continue;
            }
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $snapshot[$table]);
            $query = DB::table($table);
            if ($ids === []) {
                $query->delete();
            } else {
                $query->whereNotIn('id', $ids)->delete();
            }
        }
        foreach ($this->committedReferenceTables() as $table) {
            if (! isset($snapshot[$table])) {
                continue;
            }
            foreach ($snapshot[$table] as $row) {
                $id = (int) $row['id'];
                if (DB::table($table)->where('id', $id)->exists()) {
                    DB::table($table)->where('id', $id)->update($row);
                } else {
                    DB::table($table)->insert($row);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $tracked
     */
    private function committedSecondReviewer(array &$tracked): User
    {
        $user = User::factory()->superAdmin()->withTwoFactor()->create([
            'email' => 'late-conc-rev2-'.Str::lower(Str::random(10)).'@example.invalid',
        ]);
        $tracked['user_ids'][] = $user->id;

        return $user;
    }

    /**
     * @param  array<string, mixed>  $tracked
     * @return array{0: SettlementLateCase, 1: Settlement}
     */
    private function committedPostedCase(array &$tracked): array
    {
        $tracked = [
            'user_ids' => [],
            'preview_tokens' => [],
            'agent_id' => null,
            'customer_id' => null,
            'rule_id' => null,
            'grade_id' => null,
            'system_id' => null,
        ];
        CarbonImmutable::setTestNow('2026-08-01 09:00:00');
        config(['settlements.late_write_enabled' => true]);
        $this->institution = Institution::query()->firstOrFail();
        $this->submitter = User::factory()->superAdmin()->withTwoFactor()->create(['email' => 'late-conc-sub-'.Str::lower(Str::random(10)).'@example.invalid']);
        $this->reviewer = User::factory()->superAdmin()->withTwoFactor()->create(['email' => 'late-conc-rev-'.Str::lower(Str::random(10)).'@example.invalid']);
        $tracked['user_ids'] = [$this->submitter->id, $this->reviewer->id];
        $this->type = AgentTypeCode::query()->where('code', 'JG')->firstOrFail();
        $system = PolicySystem::query()->create(['name' => '并发政策-'.Str::lower(Str::random(8)), 'is_active' => true]);
        $tracked['system_id'] = $system->id;
        $this->grade = PolicyGrade::query()->create([
            'policy_system_id' => $system->id,
            'name' => '并发标准级',
            'sort_order' => 10,
            'is_active' => true,
        ]);
        $tracked['grade_id'] = $this->grade->id;
        $rule = CommissionRule::query()->create([
            'policy_grade_id' => $this->grade->id,
            'institution_id' => $this->institution->id,
            'rate_bps' => 1000,
            'effective_month' => '2026-01-01',
            'is_active' => true,
        ]);
        $tracked['rule_id'] = $rule->id;
        $this->agent = Agent::query()->create([
            'agent_type_code_id' => $this->type->id,
            'code' => 'LATE-CONC-'.Str::upper(Str::random(8)),
            'name' => '并发补结代理商',
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        $tracked['agent_id'] = $this->agent->id;
        AgentGradeAssignment::query()->create([
            'agent_id' => $this->agent->id,
            'policy_grade_id' => $this->grade->id,
            'effective_month' => '2026-01-01',
            'approved_by' => $this->submitter->id,
            'reason' => '并发测试',
        ]);
        $this->customer = Customer::query()->create([
            'code' => 'LATE-CONC-C-'.Str::upper(Str::random(8)),
            'name' => '并发补结客户',
            'source_agent_id' => $this->agent->id,
            'owner_id' => $this->submitter->id,
        ]);
        $tracked['customer_id'] = $this->customer->id;
        Auth::login($this->submitter);

        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        $sourceOrder = $this->createOrder(500_000, '2026-07-11');
        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        $this->createOrder(300_000, '2026-08-10');
        $run = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $target = Settlement::query()->where('settlement_run_id', $run->id)->where('agent_id', $this->agent->id)->sole();
        Auth::login($this->submitter);
        $case = $this->late()->submitCase($sourceOrder, '并发补录漏单', '2026-07-31', 'evidence-conc');
        Auth::login($this->reviewer);
        $late = $this->late();
        $late->approveForTarget($case->id, '未付款');
        $preview = $late->previewTargetPost($case->id, (int) $target->id);
        $posted = $late->postToTarget($case->id, $preview['preview_token'], '并发补结入账');
        $tracked['preview_tokens'][] = $preview['preview_token'];

        return [$posted->fresh(), $target->fresh()];
    }

    /**
     * @param  list<array{action: string, actor_id: int, args: array<string, mixed>}>  $jobs
     * @return list<array{exit: int, result: array<string, mixed>|null, output: string, error: string}>
     */
    private function runLateWorkers(array $jobs): array
    {
        $database = (array) config('database.connections.pgsql');
        $barrier = sys_get_temp_dir().'/late-worker-barrier-'.Str::uuid().'.flag';
        $processes = [];
        foreach ($jobs as $job) {
            $payload = [
                ...$job,
                'database' => [
                    'driver' => 'pgsql',
                    'host' => (string) $database['host'],
                    'port' => (string) $database['port'],
                    'database' => (string) $database['database'],
                    'username' => (string) $database['username'],
                    'password' => (string) ($database['password'] ?? ''),
                    'charset' => (string) ($database['charset'] ?? 'utf8'),
                    'prefix' => '',
                    'schema' => (string) ($database['schema'] ?? 'public'),
                    'sslmode' => (string) ($database['sslmode'] ?? 'prefer'),
                ],
                'app_key' => (string) config('app.key'),
                'test_now' => CarbonImmutable::now()->toDateTimeString(),
                'late_write_enabled' => (bool) config('settlements.late_write_enabled', true),
                'barrier_file' => $barrier,
            ];
            $process = new Process([PHP_BINARY, base_path('tests/Support/settlement_late_worker.php')]);
            $process->setTimeout(90);
            $process->setInput(json_encode($payload, JSON_THROW_ON_ERROR)."\n");
            $process->start();
            $processes[] = $process;
        }
        $results = [];
        try {
            foreach ($processes as $process) {
                $ready = $process->waitUntil(static fn (): bool => str_contains($process->getOutput().$process->getErrorOutput(), 'READY'));
                if (! $ready) {
                    $this->fail('Late worker did not become ready: '.$process->getErrorOutput().$process->getOutput());
                }
            }
            touch($barrier);
            foreach ($processes as $process) {
                $exit = $process->wait();
                $output = $process->getOutput();
                $parsed = null;
                foreach (preg_split('/\r?\n/', $output) ?: [] as $line) {
                    $trimmed = trim($line);
                    if (str_starts_with($trimmed, 'RESULT:')) {
                        $decoded = json_decode(substr($trimmed, 7), true);
                        $parsed = is_array($decoded) ? $decoded : null;
                    }
                }
                $results[] = [
                    'exit' => $exit,
                    'result' => $parsed,
                    'output' => $output,
                    'error' => $process->getErrorOutput(),
                ];
            }
        } finally {
            if (is_file($barrier)) {
                @unlink($barrier);
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(0.5);
                }
            }
        }

        return $results;
    }

    /** @param array<string, mixed> $tracked */
    private function cleanupCommitted(array &$tracked): void
    {
        Auth::logout();
        $agentId = isset($tracked['agent_id']) ? (int) $tracked['agent_id'] : null;
        $userIds = array_values(array_map('intval', (array) ($tracked['user_ids'] ?? [])));
        $previewTokens = (array) ($tracked['preview_tokens'] ?? []);
        try {
            if ($agentId !== null) {
                $settlementIds = DB::table('settlements')->where('agent_id', $agentId)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
                $caseIds = DB::table('settlement_late_cases')->where('agent_id', $agentId)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
                $runIds = DB::table('settlement_run_members')->where('agent_id', $agentId)->pluck('settlement_run_id')->all();
                if ($settlementIds !== []) {
                    $runIds = array_merge($runIds, DB::table('settlements')->whereIn('id', $settlementIds)->whereNotNull('settlement_run_id')->pluck('settlement_run_id')->all());
                }
                if ($caseIds !== []) {
                    if (Schema::hasTable('settlement_late_requests')) {
                        DB::table('settlement_late_requests')->whereIn('case_id', $caseIds)->delete();
                    }
                    DB::table('settlement_late_case_events')->whereIn('late_case_id', $caseIds)->delete();
                }
                if ($previewTokens !== []) {
                    DB::table('settlement_update_previews')->whereIn('token', $previewTokens)->delete();
                }
                if ($userIds !== []) {
                    DB::table('settlement_update_previews')->whereIn('actor_id', $userIds)->delete();
                }
                if ($caseIds !== [] || $settlementIds !== []) {
                    DB::table('activity_log')->where(function ($query) use ($caseIds, $settlementIds): void {
                        $query->where(function ($inner) use ($caseIds): void {
                            $inner->where('subject_type', 'like', '%SettlementLateCase%')->whereIn('subject_id', $caseIds);
                        })->orWhere(function ($inner) use ($settlementIds): void {
                            $inner->where('subject_type', 'like', '%Settlement%')->whereIn('subject_id', $settlementIds);
                            $inner->orWhere('subject_type', 'like', '%SettlementUpdatePreview%')->whereIn('subject_id', array_merge($settlementIds, [0]));
                        });
                    })->delete();
                }
                DB::table('settlement_adjustments')->where('agent_id', $agentId)->delete();
                DB::table('settlement_late_cases')->where('agent_id', $agentId)->delete();
                if ($settlementIds !== []) {
                    DB::table('settlement_items')->whereIn('settlement_id', $settlementIds)->delete();
                    DB::table('settlement_documents')->whereIn('settlement_id', $settlementIds)->delete();
                }
                DB::table('settlement_run_members')->where('agent_id', $agentId)->delete();
                if ($settlementIds !== []) {
                    DB::table('settlements')->whereIn('id', $settlementIds)->delete();
                }
                if ($runIds !== []) {
                    DB::table('settlement_runs')->whereIn('id', array_values(array_unique($runIds)))->delete();
                }
                DB::table('order_commissions')->where('agent_id', $agentId)->delete();
                DB::table('orders')->where('agent_id', $agentId)->delete();
                DB::table('agent_grade_assignments')->where('agent_id', $agentId)->delete();
            }
            if ($previewTokens !== []) {
                DB::table('settlement_update_previews')->whereIn('token', $previewTokens)->delete();
            }
            if ($userIds !== []) {
                DB::table('settlement_update_previews')->whereIn('actor_id', $userIds)->delete();
                DB::table('activity_log')->whereIn('causer_id', $userIds)->delete();
            }
            if (isset($tracked['customer_id'])) {
                DB::table('customers')->where('id', (int) $tracked['customer_id'])->delete();
            }
            if (isset($tracked['rule_id'])) {
                DB::table('commission_rules')->where('id', (int) $tracked['rule_id'])->delete();
            }
            if ($agentId !== null) {
                DB::table('agents')->where('id', $agentId)->delete();
            }
            if (isset($tracked['grade_id'])) {
                DB::table('policy_grades')->where('id', (int) $tracked['grade_id'])->delete();
            }
            if (isset($tracked['system_id'])) {
                DB::table('policy_systems')->where('id', (int) $tracked['system_id'])->delete();
            }
            if ($userIds !== []) {
                DB::table('users')->whereIn('id', $userIds)->delete();
            }
        } finally {
            $tracked = [];
        }
    }
}
