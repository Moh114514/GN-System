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
use App\Modules\Order\Application\Services\OrderStatusGuard;
use App\Modules\Order\Infrastructure\Models\Order;
use App\Modules\Settlement\Application\Contracts\OrderFinancialReader;
use App\Modules\Settlement\Application\Contracts\PaidOrderCorrectionGateway;
use App\Modules\Settlement\Application\Data\PaidOrderCorrectionData;
use App\Modules\Settlement\Application\Services\SettlementCoverageReader;
use App\Modules\Settlement\Application\Services\SettlementGenerator;
use App\Modules\Settlement\Application\Services\SettlementLateProgressService;
use App\Modules\Settlement\Application\Services\SettlementLateService;
use App\Modules\Settlement\Application\Services\SettlementRunManager;
use App\Modules\Settlement\Application\Services\SettlementWorkflow;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementConfiguration;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateCase;
use App\Modules\Settlement\Infrastructure\Models\SettlementLateCaseEvent;
use App\Modules\Settlement\Presentation\Livewire\SettlementCenter;
use App\Modules\Settlement\Presentation\Livewire\SettlementLateCenter;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SettlementLateSettlementTest extends TestCase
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
        $this->submitter = User::factory()->superAdmin()->withTwoFactor()->create(['email' => 'submitter@example.invalid']);
        $this->reviewer = User::factory()->superAdmin()->withTwoFactor()->create(['email' => 'reviewer@example.invalid']);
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
            'code' => 'LATE-JG',
            'name' => '漏单测试代理商',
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
            'code' => 'LATE-CUST-1',
            'name' => '漏单客户',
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

    public function test_late_case_review_offline_paid_rejection_and_feature_flag(): void
    {
        $coveredOrder = $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        $lateOrder = $this->createOrder(500_000, '2026-07-11');
        $offlineOrder = $this->createOrder(400_000, '2026-07-12');

        $coverage = app(SettlementCoverageReader::class)->inspectPeriod('2026-07-31');
        $rows = collect($coverage['rows'])->keyBy('order_id');
        $this->assertSame('covered', $rows[$coveredOrder]['classification']);
        $this->assertSame('uncovered_candidate', $rows[$lateOrder]['classification']);
        $this->assertTrue($rows[$lateOrder]['selectable']);
        $this->assertSame(1, $coverage['summary']['covered_count']);
        $this->assertSame(2, $coverage['summary']['candidate_count']);

        // Feature flag default off blocks writes but not read-only coverage.
        config(['settlements.late_write_enabled' => false]);
        try {
            app(SettlementLateService::class)->submitCase($lateOrder, '漏单核查', '2026-07-31', 'ref-1');
            $this->fail('Late writes must be disabled by default.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.late.errors.disabled'), $exception->getMessage());
        }
        $this->assertDatabaseCount('settlement_late_cases', 0);
        config(['settlements.late_write_enabled' => true]);

        $case = app(SettlementLateService::class)->submitCase($lateOrder, '补录漏单', '2026-07-31', 'evidence-1');
        $this->assertSame('pending_review', $case->status);
        $this->assertSame(500_000, (int) $case->source_consumption_krw);
        $this->assertSame(50_000, (int) $case->source_commission_krw);
        try {
            app(SettlementLateService::class)->submitCase($lateOrder, '重复提交', '2026-07-31');
            $this->fail('Duplicate active case must be rejected.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString((string) $case->id, $exception->getMessage());
        }
        $coverageAfter = app(SettlementCoverageReader::class)->inspectPeriod('2026-07-31');
        $lateRow = collect($coverageAfter['rows'])->firstWhere('order_id', $lateOrder);
        $this->assertSame('case_exists', $lateRow['classification']);
        $this->assertFalse($lateRow['selectable']);
        $this->assertSame((int) $case->id, (int) $lateRow['case']['id']);

        // Submitter cannot review own case.
        try {
            app(SettlementLateService::class)->approveForTarget($case->id, '自审');
            $this->fail('Self review must be blocked.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.late.errors.self_review_forbidden'), $exception->getMessage());
        }
        Auth::login($this->reviewer);
        app(SettlementLateService::class)->returnCase($case->id, '资料需补充');
        $this->assertSame('returned', $case->fresh()->status);
        Auth::login($this->submitter);
        $resubmitted = app(SettlementLateService::class)->resubmitCase($case->id, '已补充说明', 'evidence-2');
        $this->assertSame('pending_review', $resubmitted->status);
        $this->assertStringContainsString('evidence-2', (string) $resubmitted->evidence_reference);

        // Offline paid requires full exact amount, matching payee and evidence.
        $offlineCase = app(SettlementLateService::class)->submitCase($offlineOrder, '线下付款核查', '2026-07-31', 'offline-ref');
        Auth::login($this->reviewer);
        $late = app(SettlementLateService::class);
        foreach ([
            'partial' => [['payment_date' => '2026-07-31', 'currency' => 'KRW', 'amount' => 20_000, 'payee' => '漏单测试代理商', 'payee_matches_agent' => true, 'evidence_reference' => 'bank-1'], 'payment_not_full'],
            'payee' => [['payment_date' => '2026-07-31', 'currency' => 'KRW', 'amount' => 40_000, 'payee' => '其他收款方', 'payee_matches_agent' => false, 'evidence_reference' => 'bank-1'], 'payment_payee_mismatch'],
            'evidence' => [['payment_date' => '2026-07-31', 'currency' => 'KRW', 'amount' => 40_000, 'payee' => '漏单测试代理商', 'payee_matches_agent' => true, 'evidence_reference' => ''], 'payment_evidence_required'],
        ] as $label => [$payment, $key]) {
            try {
                $late->confirmOfflinePaid($offlineCase->id, $payment);
                $this->fail('Offline payment validation should block '.$label);
            } catch (DomainException $exception) {
                $this->assertSame(__('settlements.late.errors.'.$key), $exception->getMessage());
            }
            $this->assertSame('pending_review', $offlineCase->fresh()->status);
        }
        $paid = $late->confirmOfflinePaid($offlineCase->id, [
            'payment_date' => '2026-07-31',
            'currency' => 'KRW',
            'amount' => 40_000,
            'payee' => '漏单测试代理商',
            'payee_matches_agent' => true,
            'evidence_reference' => 'bank-transfer-20260731',
        ], '已核对银行流水');
        $this->assertSame('offline_paid', $paid->status);
        $this->assertDatabaseCount('settlement_adjustments', 0);
        $coverageOffline = app(SettlementCoverageReader::class)->inspectPeriod('2026-07-31');
        $offlineRow = collect($coverageOffline['rows'])->firstWhere('order_id', $offlineOrder);
        $this->assertSame('offline_paid', $offlineRow['classification']);
        $this->assertFalse($offlineRow['selectable']);
        $this->assertDatabaseHas('settlement_late_case_events', ['late_case_id' => $offlineCase->id, 'event' => 'offline_paid']);
    }

    public function test_posted_late_case_revisions_reversal_reservation_and_dual_trace(): void
    {
        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        $sourceOrder = $this->createOrder(500_000, '2026-07-11');

        // August target bill, generated after July was settled.
        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        $normalOrder = $this->createOrder(300_000, '2026-08-10');
        $augustRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $this->assertNotNull($augustRun);
        $target = Settlement::query()->where('settlement_run_id', $augustRun->id)->where('agent_id', $this->agent->id)->sole();
        $originalTargetConsumption = (int) $target->total_consumption_krw;
        $originalTargetCommission = (int) $target->total_commission_krw;
        $originalTargetItems = DB::table('settlement_items')->where('settlement_id', $target->id)->count();

        Auth::login($this->submitter);
        $case = app(SettlementLateService::class)->submitCase($sourceOrder, '补录漏单', '2026-07-31', 'evidence-1');
        Auth::login($this->reviewer);
        $late = app(SettlementLateService::class);
        $late->approveForTarget($case->id, '未付款，金额准确');
        $this->assertSame('awaiting_target', $case->fresh()->status);
        $candidates = $late->targetCandidates($case->fresh());
        $this->assertCount(1, $candidates);
        $this->assertSame((int) $target->id, $candidates[0]['settlement_id']);
        $this->assertTrue($candidates[0]['is_earliest']);

        $preview = $late->previewTargetPost($case->id, (int) $target->id);
        $this->assertSame($originalTargetCommission + 50_000, $preview['after']['commission_krw']);
        $this->assertSame($originalTargetConsumption + 500_000, $preview['after']['consumption_krw']);
        $this->assertSame('late:order:'.$sourceOrder.':principal', $preview['new_adjustment']['key']);

        // Target approved before posting should stale-preview; case stays awaiting and does not auto-switch.
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        try {
            $late->postToTarget($case->id, $preview['preview_token'], '写入八月账单');
            $this->fail('Stale target must not be posted.');
        } catch (DomainException) {
            $this->assertSame('awaiting_target', $case->fresh()->status);
        }
        $this->assertDatabaseMissing('settlement_adjustments', ['late_case_id' => $case->id]);
        $this->assertSame((int) $target->id, (int) $case->fresh()->target_settlement_id);

        // Controlled rollback then explicit re-preview and post.
        $workflow->correctStatus($target->id, 'pending_review', '目标先被审核，回退后重新补结', $this->reviewer->id, null);
        app(SettlementGenerator::class)->regenerate($target->id);
        $preview = $late->previewTargetPost($case->id);
        $posted = $late->postToTarget($case->id, $preview['preview_token'], '当月补结写入');
        $this->assertSame('posted', $posted->status);
        $target->refresh();
        $this->assertSame($originalTargetConsumption + 500_000, (int) $target->total_consumption_krw);
        $this->assertSame($originalTargetCommission + 50_000, (int) $target->total_commission_krw);
        $this->assertSame($originalTargetItems, DB::table('settlement_items')->where('settlement_id', $target->id)->count());
        $principal = SettlementAdjustment::query()->where('adjustment_key', 'late:order:'.$sourceOrder.':principal')->sole();
        $this->assertSame('late_order', $principal->kind);
        $this->assertSame($case->id, (int) $principal->late_case_id);
        $this->assertSame(1, (int) $principal->revision);
        $this->assertNull($principal->original_settlement_id);
        $this->assertSame((int) $target->id, (int) $principal->target_settlement_id);
        $this->assertSame((int) $target->id, (int) $principal->reserved_target_settlement_id);
        $this->assertSame($sourceOrder, (int) $principal->source_order_id);
        // Original July bill remains untouched; the late order never becomes a normal item.
        $this->assertSame(0, DB::table('settlement_items')
            ->join('order_commissions', 'order_commissions.id', '=', 'settlement_items.order_commission_id')
            ->where('order_commissions.order_id', $sourceOrder)->count());
        $july = Settlement::query()->whereDate('period_start', '2026-07-01')->where('agent_id', $this->agent->id)->sole();
        $this->assertSame(1_000_000, (int) $july->total_consumption_krw);
        $this->assertSame(100_000, (int) $july->total_commission_krw);
        // Repeated submit of same preview cannot duplicate.
        try {
            $late->postToTarget($case->id, $preview['preview_token'], '重复写入');
            $this->fail('Consumed preview must not post twice.');
        } catch (DomainException) {
            $this->assertDatabaseCount('settlement_adjustments', 1);
        }

        // Revision 120,000/12,000 then 90,000/9,000: append deltas, cumulative equals latest confirmed.
        $preview1 = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $rev1 = $late->revisePosted($case->id, 600_000, 60_000, '订单金额更正为60万', 1, (string) Str::uuid(), $preview1['preview_token']);
        $this->assertSame(2, $rev1->revision);
        $preview2 = $late->previewRevision($case->id, 450_000, 45_000, 2);
        $rev2 = $late->revisePosted($case->id, 450_000, 45_000, '订单金额更正为45万', 2, (string) Str::uuid(), $preview2['preview_token']);
        $this->assertSame(3, $rev2->revision);
        $adjustments = SettlementAdjustment::query()->where('late_case_id', $case->id)->orderBy('id')->get();
        $this->assertCount(3, $adjustments);
        $this->assertSame('late:case:'.$case->id.':revision:2', $adjustments[1]->adjustment_key);
        $this->assertSame(100_000, (int) $adjustments[1]->consumption_delta_krw);
        $this->assertSame(10_000, (int) $adjustments[1]->commission_delta_krw);
        $this->assertSame('late:case:'.$case->id.':revision:3', $adjustments[2]->adjustment_key);
        $this->assertSame(-150_000, (int) $adjustments[2]->consumption_delta_krw);
        $this->assertSame(-15_000, (int) $adjustments[2]->commission_delta_krw);
        $this->assertSame(450_000, (int) $adjustments->sum('consumption_delta_krw'));
        $this->assertSame(45_000, (int) $adjustments->sum('commission_delta_krw'));
        $target->refresh();
        $this->assertSame($originalTargetConsumption + 450_000, (int) $target->total_consumption_krw);
        $this->assertSame($originalTargetCommission + 45_000, (int) $target->total_commission_krw);
        // Zero-delta revision stores a request without adding a version or event.
        $eventsBefore = SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count();
        $samePreview = $late->previewRevision($case->id, 450_000, 45_000, 3);
        $this->assertTrue($samePreview['no_change']);
        $same = $late->revisePosted($case->id, 450_000, 45_000, '重复修订', 3, (string) Str::uuid(), $samePreview['preview_token']);
        $this->assertSame(3, $same->revision);
        $this->assertSame($eventsBefore, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count());

        // Approved target blocks reversal until controlled rollback; reservation survives rollback.
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        try {
            $late->previewReversal($case->id, 3);
            $this->fail('Approved target requires controlled rollback before reversal.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.late.errors.target_requires_rollback'), $exception->getMessage());
        }
        $workflow->correctStatus($target->id, 'pending_review', '冲正前回退', $this->reviewer->id, null);
        $this->assertSame(3, SettlementAdjustment::query()->where('late_case_id', $case->id)->where('target_settlement_id', $target->id)->count());
        $this->assertSame(3, SettlementAdjustment::query()->where('late_case_id', $case->id)->where('reserved_target_settlement_id', $target->id)->count());
        app(SettlementGenerator::class)->regenerate($target->id);
        $target->refresh();
        $this->assertSame($originalTargetConsumption + 450_000, (int) $target->total_consumption_krw);
        $this->assertSame($originalTargetCommission + 45_000, (int) $target->total_commission_krw);
        $this->assertSame($target->id, SettlementAdjustment::query()->where('late_case_id', $case->id)->first()->target_settlement_id);

        $reversePreview = $late->previewReversal($case->id, 3);
        $reverseRequest = (string) Str::uuid();
        $reversed = $late->reversePosted($case->id, '确认冲正', 3, $reverseRequest, $reversePreview['preview_token']);
        $this->assertSame('reversed', $reversed->status);
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('commission_delta_krw'));
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('consumption_delta_krw'));
        $target->refresh();
        $this->assertSame($originalTargetConsumption, (int) $target->total_consumption_krw);
        $this->assertSame($originalTargetCommission, (int) $target->total_commission_krw);
        $progress = app(SettlementLateProgressService::class)->forCase(SettlementLateCase::query()->findOrFail($case->id));
        $this->assertNotNull($progress);
        $this->assertTrue($progress['is_reversed']);
        $this->assertSame('posted_pending_settlement', $progress['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.posted_pending_settlement', $progress['label_key']);
        $this->assertSame([], $progress['anomalies']);
        $eventsAfterReverse = SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count();
        $replayed = $late->reversePosted($case->id, '确认冲正', 3, $reverseRequest, $reversePreview['preview_token']);
        $this->assertSame('reversed', $replayed->status);
        $this->assertSame(4, (int) $replayed->revision);
        $this->assertSame($eventsAfterReverse, SettlementLateCaseEvent::query()->where('late_case_id', $case->id)->count());
        try {
            $late->previewReversal($case->id, 4);
            $this->fail('A new reversal request on a reversed case must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.late.errors.reverse_only_posted'), $exception->getMessage());
        }
        $this->assertSame(4, SettlementLateCase::query()->findOrFail($case->id)->revision);
    }

    public function test_revision_and_reversal_after_target_settled_append_future_adjustments_only(): void
    {
        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        $sourceOrder = $this->createOrder(500_000, '2026-07-11');

        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        $this->createOrder(300_000, '2026-08-10');
        $augustRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $target = Settlement::query()->where('settlement_run_id', $augustRun->id)->where('agent_id', $this->agent->id)->sole();
        Auth::login($this->submitter);
        $case = app(SettlementLateService::class)->submitCase($sourceOrder, '补录漏单', '2026-07-31');
        Auth::login($this->reviewer);
        $late = app(SettlementLateService::class);
        $late->approveForTarget($case->id);
        $preview = $late->previewTargetPost($case->id, (int) $target->id);
        $late->postToTarget($case->id, $preview['preview_token'], '补结入账');
        $workflow = app(SettlementWorkflow::class);
        $workflow->approve($target->id, '200', $this->reviewer->id, null);
        $workflow->settle($target->id, $this->reviewer->id, null);
        $this->assertSame('settled', $target->fresh()->status);
        $settledTotals = $target->fresh()->only(['total_consumption_krw', 'total_commission_krw', 'item_count']);

        $settledPreview = $late->previewRevision($case->id, 600_000, 60_000, 1);
        $revised = $late->revisePosted($case->id, 600_000, 60_000, '结清后追加更正', 1, (string) Str::uuid(), $settledPreview['preview_token']);
        $this->assertSame(2, $revised->revision);
        $this->assertSame($settledTotals, $target->fresh()->only(['total_consumption_krw', 'total_commission_krw', 'item_count']));
        $revisionAdjustment = SettlementAdjustment::query()->where('adjustment_key', 'late:case:'.$case->id.':revision:2')->sole();
        $this->assertNull($revisionAdjustment->target_settlement_id);
        $this->assertSame('2026-09-01', $revisionAdjustment->eligible_period_start->toDateString());
        $this->assertSame(100_000, (int) $revisionAdjustment->consumption_delta_krw);
        $this->assertSame(10_000, (int) $revisionAdjustment->commission_delta_krw);
        $this->assertSame('late_order', $revisionAdjustment->kind);

        $settledReversePreview = $late->previewReversal($case->id, 2);
        $reversed = $late->reversePosted($case->id, '结清目标只追加后续反向', 2, (string) Str::uuid(), $settledReversePreview['preview_token']);
        $this->assertSame('reversed', $reversed->status);
        $this->assertSame($settledTotals, $target->fresh()->only(['total_consumption_krw', 'total_commission_krw', 'item_count']));
        $reversalAdjustment = SettlementAdjustment::query()->where('adjustment_key', 'late:case:'.$case->id.':revision:3')->sole();
        $this->assertNull($reversalAdjustment->target_settlement_id);
        $this->assertSame('late_reversal', $reversalAdjustment->kind);
        $this->assertSame(-600_000, (int) $reversalAdjustment->consumption_delta_krw);
        $this->assertSame(-60_000, (int) $reversalAdjustment->commission_delta_krw);
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('consumption_delta_krw'));
        $this->assertSame(0, (int) SettlementAdjustment::query()->where('late_case_id', $case->id)->sum('commission_delta_krw'));
        $progressBeforeClaim = app(SettlementLateProgressService::class)->forCase(SettlementLateCase::query()->findOrFail($case->id));
        $this->assertSame('pending_posting', $progressBeforeClaim['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.pending_posting', $progressBeforeClaim['label_key']);

        // Future bill picks up unassigned late adjustments once and net zero.
        CarbonImmutable::setTestNow('2026-10-05 09:00:00');
        $this->createOrder(700_000, '2026-09-10');
        $septRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-10-05 09:00:00'));
        $sept = Settlement::query()->where('settlement_run_id', $septRun->id)->where('agent_id', $this->agent->id)->sole();
        // September includes +100,000 revision and -600,000 reversal adjustments from the closed target.
        $this->assertSame(200_000, (int) $sept->total_consumption_krw);
        $this->assertSame(20_000, (int) $sept->total_commission_krw);
        $this->assertSame((int) $sept->id, (int) $revisionAdjustment->fresh()->target_settlement_id);
        $this->assertSame((int) $sept->id, (int) $reversalAdjustment->fresh()->target_settlement_id);
        $this->assertSame(3, (int) $sept->item_count);
        $progressAfterClaim = app(SettlementLateProgressService::class)->forCase(SettlementLateCase::query()->findOrFail($case->id));
        $this->assertSame('posted_pending_settlement', $progressAfterClaim['state']);
        $this->assertSame('settlements.late.posting_progress.reversal.posted_pending_settlement', $progressAfterClaim['label_key']);
        $this->assertSame((int) $sept->id, collect($progressAfterClaim['items'])->firstWhere('revision', 3)['target_settlement_id']);
        $this->assertSame('posted_pending_settlement', collect($progressAfterClaim['targets'])->firstWhere('settlement_id', $sept->id)['state']);
    }

    public function test_paid_order_correction_is_covered_corrected_and_separate_from_late_order(): void
    {
        $correctedOrder = $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        $order = DB::table('orders')->where('id', $correctedOrder)->first();
        DB::table('orders')->where('id', $correctedOrder)->update([
            'amount_krw' => 1_200_000,
            'occurred_on' => '2026-07-15',
            'completed_on' => '2026-07-15',
            'settlement_excluded' => true,
        ]);
        app(PaidOrderCorrectionGateway::class)->record(new PaidOrderCorrectionData(
            orderId: $correctedOrder,
            sourceType: (string) $order->source_type,
            customerOwnerId: $this->customer->owner_id,
            agentId: $this->agent->id,
            orderCommissionId: (int) DB::table('order_commissions')->where('order_id', $correctedOrder)->value('id'),
            originalSettlementId: (int) Settlement::query()->whereDate('period_start', '2026-07-01')->where('agent_id', $this->agent->id)->value('id'),
            oldAmountKrw: 1_000_000,
            oldCommissionKrw: 100_000,
            oldRateBps: 1000,
            oldOccurredOn: CarbonImmutable::parse('2026-07-10'),
            newAmountKrw: 1_200_000,
            newCommissionKrw: 120_000,
            newRateBps: 1000,
            newOccurredOn: CarbonImmutable::parse('2026-07-15'),
            reason: '已付款订单改价',
            actorId: $this->submitter->id,
            correctionKey: 'paid-correction-'.$correctedOrder,
            newRuleSource: 'grade_institution_rule',
            newRuleId: 1,
            newEffectiveMonth: '2026-01-01',
            oldRuleSource: 'grade_institution_rule',
            oldRuleId: 1,
            oldEffectiveMonth: '2026-01-01',
        ));
        $financial = app(OrderFinancialReader::class)->forOrder($correctedOrder, $this->customer->id, 1_200_000);
        $this->assertCount(1, $financial['corrections']);
        $this->assertSame(120_000, (int) $financial['commission']['amount_krw']);
        $adjustment = SettlementAdjustment::query()->where('adjustment_key', 'paid-correction-'.$correctedOrder)->sole();
        $this->assertSame('paid_order_correction', $adjustment->kind);

        $lateOrder = $this->createOrder(500_000, '2026-07-16');
        $coverage = app(SettlementCoverageReader::class)->inspectPeriod('2026-07-31');
        $rows = collect($coverage['rows'])->keyBy('order_id');
        $this->assertSame('covered_corrected', $rows[$correctedOrder]['classification']);
        $this->assertFalse($rows[$correctedOrder]['selectable']);
        $this->assertSame(200_000, (int) $rows[$correctedOrder]['delta_consumption_krw']);
        $this->assertSame(20_000, (int) $rows[$correctedOrder]['delta_commission_krw']);
        $this->assertSame('uncovered_candidate', $rows[$lateOrder]['classification']);
        $this->assertTrue($rows[$lateOrder]['selectable']);

        // Paid correction adjustment must not become the previousCorrection baseline for a full late principal.
        $case = app(SettlementLateService::class)->submitCase($lateOrder, '独立漏单补结', '2026-07-31');
        $this->assertSame(500_000, (int) $case->source_consumption_krw);
        $this->assertSame(50_000, (int) $case->source_commission_krw);
        $this->assertSame(1, SettlementAdjustment::query()->where('source_order_id', $correctedOrder)->count());
    }

    public function test_coverage_blocks_source_conflicts_reverse_anomalies_and_untrusted_terminal_bills(): void
    {
        $duplicatedOrder = $this->createOrder(100_000, '2026-07-10');
        $deletedOrder = $this->createOrder(200_000, '2026-07-11');
        $julyBill = $this->startAndSettleJuly();
        $duplicatedCommission = (int) DB::table('order_commissions')->where('order_id', $duplicatedOrder)->value('id');
        $julyItem = DB::table('settlement_items')->where('settlement_id', $julyBill->id)->where('order_commission_id', $duplicatedCommission)->first();
        $juneBill = Settlement::query()->create([
            'agent_id' => $this->agent->id,
            'period_start' => '2026-06-01',
            'period_end' => '2026-06-30',
            'status' => 'paid',
            'generation_status' => 'not_applicable',
            'total_consumption_krw' => 100_000,
            'total_commission_krw' => 10_000,
            'item_count' => 1,
            'snapshot' => ['source' => 'historical_import'],
        ]);
        DB::table('settlement_items')->insert([
            'settlement_id' => $juneBill->id,
            'order_commission_id' => $duplicatedCommission,
            'consumption_krw' => 100_000,
            'commission_krw' => 10_000,
            'rule_snapshot' => $julyItem->rule_snapshot,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('orders')->where('id', $deletedOrder)->update(['deleted_at' => now()]);
        $lateAfterUnknown = $this->createOrder(300_000, '2026-07-12');
        SettlementAdjustment::query()->create([
            'agent_id' => $this->agent->id,
            'adjustment_key' => 'legacy:unknown-target',
            'eligible_period_start' => '2026-07-01',
            'target_settlement_id' => $julyBill->id,
            'commission_delta_krw' => 100,
            'reason' => '类型不明旧调整',
            'snapshot' => [],
        ]);

        $coverage = app(SettlementCoverageReader::class)->inspectPeriod('2026-07-31');
        $rows = collect($coverage['rows'])->keyBy('order_id');
        $this->assertSame('source_conflict', $rows[$duplicatedOrder]['classification']);
        $this->assertFalse($rows[$duplicatedOrder]['selectable']);
        $this->assertContains('order_in_multiple_settlements', $rows[$duplicatedOrder]['issues']);
        $this->assertSame('reverse_anomaly', $rows[$deletedOrder]['classification']);
        $this->assertFalse($rows[$deletedOrder]['selectable']);
        $this->assertSame('manual_review', $rows[$lateAfterUnknown]['classification']);
        $this->assertFalse($rows[$lateAfterUnknown]['selectable']);
        $this->assertContains('untrusted_terminal_bill', $rows[$lateAfterUnknown]['issues']);
        $this->assertContains('unrecognized_targeted_adjustment', $rows[$lateAfterUnknown]['issues']);
        $this->assertSame(1, $coverage['summary']['conflict_count']);
        $this->assertSame(1, $coverage['summary']['reverse_count']);
        $this->assertGreaterThanOrEqual(1, $coverage['summary']['manual_review_count']);
        try {
            app(SettlementLateService::class)->submitCase($lateAfterUnknown, '尝试提交未核实来源', '2026-07-31');
            $this->fail('Manual review order must not be submitted as a candidate.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.late.errors.not_candidate'), $exception->getMessage());
        }
        $this->assertDatabaseCount('settlement_late_cases', 0);
    }

    public function test_target_missing_or_approved_keeps_awaiting_and_requires_explicit_reselection(): void
    {
        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        $sourceOrder = $this->createOrder(500_000, '2026-07-11');
        Auth::login($this->submitter);
        $case = app(SettlementLateService::class)->submitCase($sourceOrder, '补录漏单', '2026-07-31');
        Auth::login($this->reviewer);
        $late = app(SettlementLateService::class);
        $late->approveForTarget($case->id);
        $this->assertSame([], $late->targetCandidates($case->fresh()));
        try {
            $late->previewTargetPost($case->id);
            $this->fail('Missing target must stay pending.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.late.errors.target_not_selected'), $exception->getMessage());
        }
        $this->assertSame('awaiting_target', $case->fresh()->status);

        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        $this->createOrder(300_000, '2026-08-10');
        $augRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $augTarget = Settlement::query()->where('settlement_run_id', $augRun->id)->where('agent_id', $this->agent->id)->sole();
        $augPreview = $late->previewTargetPost($case->id, (int) $augTarget->id);
        $augBeforePost = $augTarget->fresh()->only(['status', 'total_consumption_krw', 'total_commission_krw', 'item_count']);
        app(SettlementWorkflow::class)->approve($augTarget->id, '200', $this->reviewer->id, null);
        try {
            $late->postToTarget($case->id, $augPreview['preview_token'], '目标已审核时必须阻断');
            $this->fail('Approved target must not be posted.');
        } catch (DomainException) {
            $this->assertSame('awaiting_target', $case->fresh()->status);
            $this->assertSame((int) $augTarget->id, (int) $case->fresh()->target_settlement_id);
        }
        $this->assertSame($augBeforePost['total_commission_krw'], (int) $augTarget->fresh()->total_commission_krw);

        CarbonImmutable::setTestNow('2026-10-05 09:00:00');
        $this->createOrder(700_000, '2026-09-10');
        $sepRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-10-05 09:00:00'));
        $sepTarget = Settlement::query()->where('settlement_run_id', $sepRun->id)->where('agent_id', $this->agent->id)->sole();
        try {
            $late->previewTargetPost($case->id);
            $this->fail('Approved target must not auto-switch to September.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.late.errors.target_not_available'), $exception->getMessage());
            $this->assertSame((int) $augTarget->id, (int) $case->fresh()->target_settlement_id);
        }
        $late->selectTarget($case->id, (int) $sepTarget->id, '八月账单已审核不适用');
        $sepPreview = $late->previewTargetPost($case->id);
        $posted = $late->postToTarget($case->id, $sepPreview['preview_token'], '改选九月账单补结');
        $this->assertSame((int) $sepTarget->id, (int) $posted->target_settlement_id);
        $this->assertSame('posted', $posted->status);
        $this->assertSame(700_000 + 500_000, (int) $sepTarget->fresh()->total_consumption_krw);
        $this->assertSame(70_000 + 50_000, (int) $sepTarget->fresh()->total_commission_krw);
        $this->assertSame(0, SettlementAdjustment::query()->where('target_settlement_id', $augTarget->id)->count());
        $this->assertDatabaseHas('settlement_adjustments', ['target_settlement_id' => $sepTarget->id, 'late_case_id' => $case->id, 'kind' => 'late_order']);
    }

    public function test_late_pages_ui_export_feature_switch_and_read_only_scope_are_enforced(): void
    {
        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        $lateOrder = $this->createOrder(500_000, '2026-07-11');

        $this->actingAs($this->submitter)->get(route('settlements.late.index'))
            ->assertOk()
            ->assertSee(__('settlements.late.title'))
            ->assertSee(__('settlements.late.back'))
            ->assertSee('href="'.route('settlements.index').'"', false)
            ->assertSee('data-test="late-row-'.$lateOrder.'"', false);

        Livewire::actingAs($this->submitter)
            ->test(SettlementLateCenter::class)
            ->set('selectedPeriodEnd', '2026-07-31')
            ->call('inspect')
            ->call('openSubmit', $lateOrder)
            ->set('submitReason', '界面提交漏单')
            ->set('submitEvidence', 'ui-evidence')
            ->call('confirmSubmit');
        $case = SettlementLateCase::query()->where('source_order_id', $lateOrder)->sole();
        $this->assertSame('pending_review', $case->status);

        $this->actingAs($this->reviewer)->get(route('settlements.late.show', ['lateCase' => $case->id]))
            ->assertOk()
            ->assertSee(__('settlements.late.detail.back'))
            ->assertSee(__('settlements.late.actions.approve'))
            ->assertSee('data-test="late-review-panel"', false);

        $export = $this->actingAs($this->submitter)->get(route('settlements.reconciliation.export', ['period_end' => '2026-07-31']));
        $export->assertOk();
        $this->assertStringContainsString('text/csv', (string) $export->headers->get('content-type'));
        $csv = $export->streamedContent();
        $this->assertStringContainsString('LATE-JG', $csv);
        $this->assertStringContainsString((string) $lateOrder, $csv);

        // Feature flag closed keeps reads available but blocks writes.
        config(['settlements.late_write_enabled' => false]);
        $this->actingAs($this->reviewer)->get(route('settlements.late.show', ['lateCase' => $case->id]))
            ->assertOk()
            ->assertSee('data-test="late-write-disabled"', false);
        try {
            app(SettlementLateService::class)->approveForTarget($case->id);
            $this->fail('Closed feature flag must block review writes.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.late.errors.disabled'), $exception->getMessage());
        }
        $this->assertSame('pending_review', $case->fresh()->status);
        $coverage = app(SettlementCoverageReader::class)->inspectPeriod('2026-07-31');
        $this->assertSame('case_exists', collect($coverage['rows'])->firstWhere('order_id', $lateOrder)['classification']);
        config(['settlements.late_write_enabled' => true]);

        // Read-only viewer without detail/export/write permission only sees nothing outside scope.
        $viewer = User::factory()->create(['invitation_status' => 'accepted']);
        $roleId = app(PermissionManagementGateway::class)->saveRole(
            null,
            'settlement_viewer_'.substr((string) $viewer->id, 0, 6),
            'Viewer',
            '',
            ['settlements.view' => ['group']],
            '只读岗位',
            $this->submitter->id,
        );
        app(PermissionManagementGateway::class)->assignRoles($viewer->id, [$roleId], '只读岗位', $this->submitter->id, $viewer->fresh()->permission_version);
        $this->actingAs($viewer);
        $this->get(route('settlements.late.index'))->assertOk()->assertDontSee('漏单测试代理商');
        $this->get(route('settlements.late.show', ['lateCase' => $case->id]))->assertForbidden();
        $this->get(route('settlements.reconciliation.export', ['period_end' => '2026-07-31']))->assertForbidden();
        Livewire::actingAs($viewer)->test(SettlementCenter::class)->set('selectedPeriodEnd', '2026-07-31')->call('inspect')->assertDontSee('漏单测试代理商');
        try {
            app(SettlementLateService::class)->approveForTarget($case->id);
            $this->fail('Viewer must not review cases.');
        } catch (AuthorizationException) {
            $this->assertSame('pending_review', $case->fresh()->status);
        }
    }

    public function test_late_case_allows_review_edits_but_locks_order_after_approval(): void
    {
        $this->createOrder(1_000_000, '2026-07-10');
        $this->startAndSettleJuly();
        $sourceOrderId = $this->createOrder(500_000, '2026-07-11');
        $case = app(SettlementLateService::class)->submitCase($sourceOrderId, '提交核查', '2026-07-31');
        $facts = app(OrderFinancialReader::class)->lifecycleLockFacts($sourceOrderId);
        $this->assertFalse($facts['late_locked']);
        $this->assertCount(1, $facts['late_cases']);
        $this->assertSame([], array_values(array_filter(
            app(OrderStatusGuard::class)->blockers(Order::query()->findOrFail($sourceOrderId)),
            static fn (array $b): bool => $b['code'] === 'late_settlement_locked',
        )));

        Auth::login($this->reviewer);
        app(SettlementLateService::class)->approveForTarget($case->id);
        $factsAfter = app(OrderFinancialReader::class)->lifecycleLockFacts($sourceOrderId);
        $this->assertTrue($factsAfter['late_locked']);
        $blockers = app(OrderStatusGuard::class)->blockers(Order::query()->findOrFail($sourceOrderId));
        $this->assertContains('late_settlement_locked', array_column($blockers, 'code'));
        try {
            app(OrderStatusGuard::class)->assertUnsettled(Order::query()->findOrFail($sourceOrderId));
            $this->fail('Approved late case must lock ordinary order state transitions.');
        } catch (DomainException $exception) {
            $this->assertSame(__('settlements.late.errors.order_locked'), $exception->getMessage());
        }
        $financial = app(OrderFinancialReader::class)->forOrder($sourceOrderId, $this->customer->id, 500_000);
        $this->assertTrue($financial['late_locked']);
        $this->assertSame('awaiting_target', $financial['late_cases'][0]['derived_status']);
        $this->actingAs($this->reviewer)->get(route('orders.show', $sourceOrderId))
            ->assertOk()
            ->assertSee('data-test="late-case-notice"', false)
            ->assertSee(__('orders.detail.late_case_notice_title'));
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

    private function createOrder(int $amount, string $occurredOn): int
    {
        return app(DailyOrderGateway::class)->create(new DailyOrderData(
            customerId: $this->customer->id,
            institutionId: $this->institution->id,
            agentId: $this->agent->id,
            projectName: '漏单项目',
            amountKrw: $amount,
            status: 'completed',
            completedOn: CarbonImmutable::parse($occurredOn),
            translatorName: null,
            notes: null,
            ownerId: $this->submitter->id,
            ipAddress: '127.0.0.1',
        ));
    }
}
