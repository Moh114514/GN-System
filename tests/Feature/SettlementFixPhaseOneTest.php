<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentBusinessGroupAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentGradeAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Agent\Infrastructure\Models\PolicyGrade;
use App\Modules\Agent\Infrastructure\Models\PolicySystem;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Infrastructure\Models\BusinessGroup;
use App\Modules\Auth\Infrastructure\Models\BusinessGroupMembership;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Order\Application\Contracts\DailyOrderGateway;
use App\Modules\Order\Application\Data\DailyOrderData;
use App\Modules\Settlement\Application\Services\SettlementFactHasher;
use App\Modules\Settlement\Application\Services\SettlementReconciliationService;
use App\Modules\Settlement\Application\Services\SettlementRowInspector;
use App\Modules\Settlement\Application\Services\SettlementRunManager;
use App\Modules\Settlement\Application\Services\SettlementUpdateOperationExecutor;
use App\Modules\Settlement\Application\Services\SettlementUpdateOperationService;
use App\Modules\Settlement\Application\Services\SettlementUpdatePreviewService;
use App\Modules\Settlement\Application\Services\SettlementWorkflow;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use App\Modules\Settlement\Infrastructure\Models\Settlement;
use App\Modules\Settlement\Infrastructure\Models\SettlementAdjustment;
use App\Modules\Settlement\Infrastructure\Models\SettlementConfiguration;
use App\Modules\Settlement\Infrastructure\Models\SettlementDocument;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use App\Modules\Settlement\Infrastructure\Models\SettlementUpdateItem;
use App\Modules\Settlement\Infrastructure\Models\SettlementUpdateOperation;
use App\Modules\Settlement\Infrastructure\Models\SettlementUpdatePreview;
use App\Modules\Settlement\Jobs\SendSettlementNotification;
use App\Modules\Settlement\Presentation\Livewire\SettlementCenter;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Phase 1 regression coverage (R01-R06, R11, R12, R15 old preview).
 */
class SettlementFixPhaseOneTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $admin;

    private Institution $institution;

    private PolicyGrade $grade;

    private AgentTypeCode $type;

    /** @var array<string, Agent> */
    private array $agents = [];

    /** @var array<string, Customer> */
    private array $customers = [];

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-08-01 09:00:00');
        config([
            'queue.default' => 'sync',
            'dingtalk.enabled' => false,
            'services.settlement_exchange_rate.enabled' => false,
            'settlements.late_write_enabled' => false,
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
        $this->user = User::factory()->create();
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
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
        Auth::login($this->admin);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** R01: one supplement preview, batched C/D/E executed out of preview order. */
    public function test_r01_batch_supplement_succeeds_regardless_of_execution_order(): void
    {
        foreach (['A', 'B'] as $code) {
            $this->makeAgent($code);
        }
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $this->createOrderFor('B', 200_000, '2026-07-06');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $this->assertSame(2, Settlement::query()->where('settlement_run_id', $run->id)->count());
        $run->update(['notification_status' => 'sent', 'notified_at' => now()]);
        foreach (['C', 'D', 'E'] as $code) {
            $this->makeAgent($code);
        }
        $this->createOrderFor('C', 300_000, '2026-07-10');
        $this->createOrderFor('D', 400_000, '2026-07-11');
        $this->createOrderFor('E', 500_000, '2026-07-12');

        $preview = app(SettlementUpdatePreviewService::class)->previewSelection(
            '2026-07-31',
            $run->id,
            [$this->agents['C']->id, $this->agents['D']->id, $this->agents['E']->id],
            'supplement',
        );
        $this->assertCount(3, $preview['rows']);
        $this->assertSame(
            ['supplement', 'supplement', 'supplement'],
            array_column(array_column($preview['rows'], 'row'), 'action'),
        );

        Queue::fake();
        $submitted = app(SettlementUpdateOperationService::class)->submit(
            'r01-supplement',
            array_column($preview['rows'], 'token'),
            '批量补生成测试',
            false,
        );
        $items = collect($submitted['items'])->keyBy('agent_id');
        $executor = app(SettlementUpdateOperationExecutor::class);
        // Execute deliberately E -> C -> D, not the preview order.
        foreach (['E', 'C', 'D'] as $code) {
            $executor->execute((int) $items[$this->agents[$code]->id]['id']);
        }

        $result = app(SettlementUpdateOperationService::class)->results((int) $submitted['operation']['id']);
        $this->assertSame('completed', $result['operation']['status']);
        $this->assertSame(3, $result['operation']['counts']['succeeded']);
        $this->assertSame(0, $result['operation']['counts']['stale']);
        $this->assertSame(0, $result['operation']['counts']['failed']);

        $this->assertSame(1, SettlementRun::query()->count());
        $this->assertSame(5, SettlementRunMember::query()->where('settlement_run_id', $run->id)->count());
        $this->assertSame(5, Settlement::query()->where('settlement_run_id', $run->id)->count());
        foreach (['C' => 300_000, 'D' => 400_000, 'E' => 500_000] as $code => $amount) {
            $settlement = Settlement::query()
                ->where('settlement_run_id', $run->id)
                ->where('agent_id', $this->agents[$code]->id)
                ->sole();
            $this->assertSame('pending_review', $settlement->status);
            $this->assertSame('generated', $settlement->generation_status);
            $this->assertSame($amount, (int) $settlement->total_consumption_krw);
            $this->assertSame(intdiv($amount, 10), (int) $settlement->total_commission_krw);
            $member = SettlementRunMember::query()
                ->where('settlement_run_id', $run->id)
                ->where('agent_id', $this->agents[$code]->id)
                ->sole();
            $this->assertSame('generated', $member->outcome);
            $this->assertSame((int) $settlement->id, (int) $member->settlement_id);
        }
        $run->refresh();
        $this->assertSame('completed', $run->status);
        $this->assertSame(5, (int) $run->total_agents);
        $this->assertSame(5, (int) $run->processed_agents);
        $this->assertSame(0, (int) $run->existing_agents);
        $this->assertSame('sent', $run->notification_status);
        $this->assertSame(
            (int) (300_000 + 400_000 + 500_000 + 100_000 + 200_000),
            (int) $run->total_consumption_krw,
        );
        $this->assertSame(intdiv(1_500_000, 10), (int) $run->total_commission_krw);
        Queue::assertNotPushed(SendSettlementNotification::class);
        $this->assertDatabaseCount('settlements', 5);
        $this->assertDatabaseCount('settlement_run_members', 5);
    }

    /** R02: batch link stays valid when only the run notification status changes. */
    public function test_r02_batch_link_succeeds_when_only_run_notification_status_changes(): void
    {
        $this->makeAgent('A');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $run->update(['notification_status' => 'sent', 'notified_at' => now()]);

        $bills = [];
        foreach (['B' => 200_000, 'C' => 300_000, 'D' => 400_000] as $code => $amount) {
            $bills[$code] = $this->createIndependentPaidBill($code, $amount, '2026-07-15');
        }
        $preview = app(SettlementUpdatePreviewService::class)->previewSelection(
            '2026-07-31',
            $run->id,
            [$this->agents['B']->id, $this->agents['C']->id, $this->agents['D']->id],
            'link',
        );
        $this->assertCount(3, $preview['rows']);
        $this->assertSame(['link', 'link', 'link'], array_column(array_column($preview['rows'], 'row'), 'action'));

        // Only the global notification status changes between preview and execution.
        $run->update(['notification_status' => 'failed']);

        Queue::fake();
        $submitted = app(SettlementUpdateOperationService::class)->submit(
            'r02-link',
            array_column($preview['rows'], 'token'),
            '批量补关联测试',
            false,
        );
        $items = collect($submitted['items'])->keyBy('agent_id');
        $executor = app(SettlementUpdateOperationExecutor::class);
        foreach (['D', 'B', 'C'] as $code) {
            $executor->execute((int) $items[$this->agents[$code]->id]['id']);
        }

        $result = app(SettlementUpdateOperationService::class)->results((int) $submitted['operation']['id']);
        $this->assertSame('completed', $result['operation']['status']);
        $this->assertSame(3, $result['operation']['counts']['succeeded']);

        foreach ($bills as $code => $entry) {
            $bill = $entry['bill'];
            $fresh = $bill->fresh();
            $this->assertSame('paid', $fresh->status);
            $this->assertSame('not_applicable', $fresh->generation_status);
            $this->assertSame((int) $bill->total_consumption_krw, (int) $fresh->total_consumption_krw);
            $this->assertSame((int) $bill->total_commission_krw, (int) $fresh->total_commission_krw);
            $this->assertSame((int) $bill->item_count, (int) $fresh->item_count);
            $this->assertSame((string) $bill->import_batch_id, (string) $fresh->import_batch_id);
            $this->assertEquals($bill->snapshot, $fresh->snapshot);
            $this->assertSame(1, DB::table('settlement_items')->where('settlement_id', $bill->id)->count());
            $member = SettlementRunMember::query()
                ->where('settlement_run_id', $run->id)
                ->where('agent_id', $this->agents[$code]->id)
                ->sole();
            $this->assertSame('existing', $member->outcome);
            $this->assertSame((int) $bill->id, (int) $member->settlement_id);
        }

        $run->refresh();
        $this->assertSame('completed', $run->status);
        $this->assertSame(4, (int) $run->total_agents);
        $this->assertSame(1, (int) $run->processed_agents);
        $this->assertSame(3, (int) $run->existing_agents);
        $this->assertSame('failed', $run->notification_status);
        $expectedConsumption = 100_000 + 200_000 + 300_000 + 400_000;
        $expectedCommission = intdiv($expectedConsumption, 10);
        $this->assertSame($expectedConsumption, (int) $run->total_consumption_krw);
        $this->assertSame($expectedCommission, (int) $run->total_commission_krw);
        Queue::assertNotPushed(SendSettlementNotification::class);
    }

    /** R03: only the agent whose order changed goes stale; re-preview completes it. */
    public function test_r03_only_changed_agent_goes_stale_and_succeeded_redelivery_is_noop(): void
    {
        foreach (['A', 'B'] as $code) {
            $this->makeAgent($code);
        }
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $this->createOrderFor('B', 200_000, '2026-07-06');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $run->update(['notification_status' => 'sent', 'notified_at' => now()]);
        foreach (['C', 'D', 'E'] as $code) {
            $this->makeAgent($code);
        }
        $this->createOrderFor('C', 300_000, '2026-07-10');
        $this->createOrderFor('D', 400_000, '2026-07-11');
        $this->createOrderFor('E', 500_000, '2026-07-12');

        $preview = app(SettlementUpdatePreviewService::class)->previewSelection(
            '2026-07-31',
            $run->id,
            [$this->agents['C']->id, $this->agents['D']->id, $this->agents['E']->id],
            'supplement',
        );
        // Only D receives another order after the shared preview.
        $this->createOrderFor('D', 50_000, '2026-07-25');

        Queue::fake();
        $submitted = app(SettlementUpdateOperationService::class)->submit(
            'r03-supplement',
            array_column($preview['rows'], 'token'),
            '单项过期测试',
            false,
        );
        $items = collect($submitted['items'])->keyBy('agent_id');
        $executor = app(SettlementUpdateOperationExecutor::class);
        foreach (['E', 'D', 'C'] as $code) {
            $executor->execute((int) $items[$this->agents[$code]->id]['id']);
        }

        $result = app(SettlementUpdateOperationService::class)->results((int) $submitted['operation']['id']);
        $this->assertSame('partial_success', $result['operation']['status']);
        $this->assertSame(2, $result['operation']['counts']['succeeded']);
        $this->assertSame(1, $result['operation']['counts']['stale']);
        $byAgent = collect($result['items'])->keyBy('agent_id');
        $this->assertSame('succeeded', $byAgent[$this->agents['C']->id]['status']);
        $this->assertSame('succeeded', $byAgent[$this->agents['E']->id]['status']);
        $this->assertSame('stale', $byAgent[$this->agents['D']->id]['status']);
        $this->assertSame('preview_stale', $byAgent[$this->agents['D']->id]['outcome_code']);
        $this->assertNull(Settlement::query()->where('agent_id', $this->agents['D']->id)->first());
        $this->assertSame(4, SettlementRunMember::query()->where('settlement_run_id', $run->id)->count());

        // Duplicate delivery of already succeeded items must not add any facts.
        $auditBefore = DB::table('activity_log')->where('event', 'supplemented')->count();
        $executor->execute((int) $items[$this->agents['C']->id]['id']);
        $executor->execute((int) $items[$this->agents['E']->id]['id']);
        $this->assertSame(4, SettlementRunMember::query()->where('settlement_run_id', $run->id)->count());
        $this->assertSame(4, Settlement::query()->where('settlement_run_id', $run->id)->count());
        $this->assertSame($auditBefore, DB::table('activity_log')->where('event', 'supplemented')->count());

        // Re-previewing D now succeeds and produces exactly one bill for all its orders.
        $rePreview = app(SettlementUpdatePreviewService::class)->previewSelection(
            '2026-07-31',
            $run->id,
            [$this->agents['D']->id],
            'supplement',
        );
        $reSubmitted = app(SettlementUpdateOperationService::class)->submit(
            'r03-supplement-d',
            [$rePreview['rows'][0]['token']],
            'D重新补生成',
            false,
        );
        $executor->execute((int) $reSubmitted['items'][0]['id']);
        $reResult = app(SettlementUpdateOperationService::class)->results((int) $reSubmitted['operation']['id']);
        $this->assertSame('completed', $reResult['operation']['status']);
        $this->assertSame(1, $reResult['operation']['counts']['succeeded']);
        $settlementD = Settlement::query()->where('agent_id', $this->agents['D']->id)->sole();
        $this->assertSame(450_000, (int) $settlementD->total_consumption_krw);
        $this->assertSame(45_000, (int) $settlementD->total_commission_krw);
        $this->assertSame(5, SettlementRunMember::query()->where('settlement_run_id', $run->id)->count());
        $this->assertSame(1, SettlementRun::query()->count());
        $this->assertSame(
            [1],
            Settlement::query()->selectRaw('count(*) as aggregate')->groupBy('agent_id')->pluck('aggregate')->map(static fn ($v): int => (int) $v)->unique()->values()->all(),
        );
    }

    /** R04: header-only tampering blocks KRW and CNY approval with the inspection issue. */
    public function test_r04_header_tampering_blocks_krw_and_cny_approval_with_same_issue(): void
    {
        $cases = [
            ['code' => 'K1', 'currency' => 'KRW', 'column' => 'total_consumption_krw', 'delta' => 50_000],
            ['code' => 'K2', 'currency' => 'KRW', 'column' => 'total_commission_krw', 'delta' => 5_000],
            ['code' => 'K3', 'currency' => 'KRW', 'column' => 'item_count', 'delta' => 1],
            ['code' => 'C1', 'currency' => 'CNY', 'column' => 'total_consumption_krw', 'delta' => 50_000],
            ['code' => 'C2', 'currency' => 'CNY', 'column' => 'total_commission_krw', 'delta' => 5_000],
            ['code' => 'C3', 'currency' => 'CNY', 'column' => 'item_count', 'delta' => 1],
        ];
        foreach ($cases as $case) {
            $this->makeAgent($case['code']);
            $this->createOrderFor($case['code'], 1_000_000, '2026-07-05');
        }
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $workflow = app(SettlementWorkflow::class);

        foreach ($cases as $case) {
            $agent = $this->agents[$case['code']];
            $settlement = Settlement::query()
                ->where('settlement_run_id', $run->id)
                ->where('agent_id', $agent->id)
                ->sole();
            $originalHeader = [
                'total_consumption_krw' => (int) $settlement->total_consumption_krw,
                'total_commission_krw' => (int) $settlement->total_commission_krw,
                'item_count' => (int) $settlement->item_count,
            ];
            $tamperedValue = $originalHeader[$case['column']] + $case['delta'];
            $settlement->update([$case['column'] => $tamperedValue]);

            $inspection = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31', $run->id);
            $row = collect($inspection['rows'])->firstWhere('agent_id', $agent->id);
            $this->assertNotNull($row);
            $this->assertSame('review', $row['action']);
            $issue = collect($row['issues'])->firstWhere('code', 'header_items_mismatch');
            $this->assertNotNull($issue, 'Inspection must report header_items_mismatch for '.$case['code']);
            $this->assertSame((int) $settlement->id, (int) $issue['parameters']['settlement_id']);
            $this->assertSame(
                $case['column'] === 'total_consumption_krw' ? $tamperedValue : $originalHeader['total_consumption_krw'],
                (int) $issue['parameters']['header_consumption_krw'],
            );
            $this->assertSame($originalHeader['total_consumption_krw'], (int) $issue['parameters']['computed_consumption_krw']);
            $this->assertSame(
                $case['column'] === 'total_commission_krw' ? $tamperedValue : $originalHeader['total_commission_krw'],
                (int) $issue['parameters']['header_commission_krw'],
            );
            $this->assertSame($originalHeader['total_commission_krw'], (int) $issue['parameters']['computed_commission_krw']);
            $this->assertSame(
                $case['column'] === 'item_count' ? $tamperedValue : $originalHeader['item_count'],
                (int) $issue['parameters']['header_item_count'],
            );
            $this->assertSame($originalHeader['item_count'], (int) $issue['parameters']['computed_item_count']);

            $documentsBefore = SettlementDocument::query()->where('settlement_id', $settlement->id)->count();
            $auditBefore = DB::table('activity_log')->where('log_name', 'settlement')->where('subject_id', $settlement->id)->count();
            $caught = null;
            try {
                $workflow->approve($settlement->id, '200', $this->admin->id, null, $case['currency']);
            } catch (DomainException $exception) {
                $caught = $exception;
            }
            $this->assertInstanceOf(DomainException::class, $caught, 'Header tampering must block '.$case['currency'].' approval.');
            $this->assertSame(
                __($issue['message_key'], $issue['parameters']),
                $caught->getMessage(),
                'Approval must surface the same header issue as inspection.',
            );
            $fresh = $settlement->fresh();
            $this->assertSame('pending_review', $fresh->status);
            $this->assertSame('generated', $fresh->generation_status);
            $this->assertSame($documentsBefore, SettlementDocument::query()->where('settlement_id', $settlement->id)->count());
            $this->assertSame($auditBefore, DB::table('activity_log')->where('log_name', 'settlement')->where('subject_id', $settlement->id)->count());
            $this->assertSame(0, (int) $fresh->payout_amount_cny_fen);
            $this->assertNull($fresh->reviewed_by);
            $this->assertNull($fresh->reviewed_at);
        }
    }

    /** R05: after approval, header-only tampering blocks settle and corrective settlement. */
    public function test_r05_header_tampering_after_approval_blocks_settle_and_correction(): void
    {
        $this->makeAgent('A');
        $this->makeAgent('B');
        $this->createOrderFor('A', 1_000_000, '2026-07-05');
        $this->createOrderFor('B', 1_000_000, '2026-07-06');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $workflow = app(SettlementWorkflow::class);
        $settlementA = Settlement::query()->where('settlement_run_id', $run->id)->where('agent_id', $this->agents['A']->id)->sole();
        $settlementB = Settlement::query()->where('settlement_run_id', $run->id)->where('agent_id', $this->agents['B']->id)->sole();
        $workflow->approve($settlementA->id, '200', $this->admin->id, null);
        $workflow->approve($settlementB->id, '200', $this->admin->id, null);

        $settlementA->update(['total_commission_krw' => (int) $settlementA->total_commission_krw + 5_000]);
        $settlementB->update(['total_consumption_krw' => (int) $settlementB->total_consumption_krw + 10_000]);

        $snapshotA = $this->settlementStateSnapshot($settlementA->fresh(), $run->id);
        $snapshotB = $this->settlementStateSnapshot($settlementB->fresh(), $run->id);

        $inspection = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31', $run->id);
        $rowA = collect($inspection['rows'])->firstWhere('agent_id', $this->agents['A']->id);
        $issueA = collect($rowA['issues'])->firstWhere('code', 'header_items_mismatch');
        $rowB = collect($inspection['rows'])->firstWhere('agent_id', $this->agents['B']->id);
        $issueB = collect($rowB['issues'])->firstWhere('code', 'header_items_mismatch');
        $this->assertNotNull($issueA);
        $this->assertNotNull($issueB);

        $caughtSettle = null;
        try {
            $workflow->settle($settlementA->id, $this->admin->id, '127.0.0.1');
        } catch (DomainException $exception) {
            $caughtSettle = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caughtSettle);
        $this->assertSame(__($issueA['message_key'], $issueA['parameters']), $caughtSettle->getMessage());
        $this->assertSame($snapshotA, $this->settlementStateSnapshot($settlementA->fresh(), $run->id));
        $this->assertDatabaseMissing('activity_log', [
            'log_name' => 'settlement',
            'subject_id' => $settlementA->id,
            'event' => 'settled',
        ]);
        foreach (SettlementDocument::query()->where('settlement_id', $settlementA->id)->get() as $document) {
            Storage::disk('local')->assertExists($document->path);
        }

        $caughtCorrect = null;
        try {
            $workflow->correctStatus($settlementB->id, 'settled', '纠正结算应被阻断', $this->admin->id, '127.0.0.1');
        } catch (DomainException $exception) {
            $caughtCorrect = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caughtCorrect);
        $this->assertSame(__($issueB['message_key'], $issueB['parameters']), $caughtCorrect->getMessage());
        $this->assertSame($snapshotB, $this->settlementStateSnapshot($settlementB->fresh(), $run->id));
        $this->assertDatabaseMissing('activity_log', [
            'log_name' => 'settlement',
            'subject_id' => $settlementB->id,
            'event' => 'status_corrected',
        ]);
    }

    /** R06: upstream pending/rejected/unverified blocks forward finalization; legal rollback remains. */
    public function test_r06_upstream_dependencies_block_forward_finalization_and_restore(): void
    {
        foreach (['A', 'B', 'C', 'D'] as $code) {
            $this->makeAgent($code);
            $this->createOrderFor($code, 100_000, '2026-07-05');
            SettlementAdjustment::query()->create([
                'agent_id' => $this->agents[$code]->id,
                'adjustment_key' => 'test:r06-negative-'.$code,
                'eligible_period_start' => '2026-07-01',
                'consumption_delta_krw' => 0,
                'commission_delta_krw' => -20_000,
                'reason' => 'R06 负余额',
                'snapshot' => [],
            ]);
        }
        $julyRun = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        CarbonImmutable::setTestNow('2026-09-05 09:00:00');
        $augustRun = app(SettlementRunManager::class)->startIfDue(CarbonImmutable::parse('2026-09-05 09:00:00'));
        $this->assertNotNull($augustRun);
        $july = Settlement::query()->where('settlement_run_id', $julyRun->id)->get()
            ->keyBy(static fn (Settlement $s): int => (int) $s->agent_id);
        $august = Settlement::query()->where('settlement_run_id', $augustRun->id)->get()
            ->keyBy(static fn (Settlement $s): int => (int) $s->agent_id);
        $workflow = app(SettlementWorkflow::class);

        // A: pending upstream blocks approve; approving upstream lets it pass.
        $julyA = $july[$this->agents['A']->id];
        $augustA = $august[$this->agents['A']->id];
        $this->assertSame(-10_000, (int) $julyA->total_commission_krw);
        $this->assertSame(-10_000, (int) $augustA->total_commission_krw);
        $this->assertUpstreamBlocked(fn () => $workflow->approve($augustA->id, '200', $this->admin->id, null), (int) $julyA->id);
        $workflow->approve($julyA->id, '200', $this->admin->id, null);
        $workflow->approve($augustA->id, '200', $this->admin->id, null);
        $this->assertSame('approved', $augustA->fresh()->status);

        // B: rejected upstream blocks both settle and corrective settlement; restoring allows pass.
        $julyB = $july[$this->agents['B']->id];
        $augustB = $august[$this->agents['B']->id];
        $workflow->approve($julyB->id, '200', $this->admin->id, null);
        $workflow->approve($augustB->id, '200', $this->admin->id, null);
        $augustB->update(['total_commission_krw' => (int) $augustB->total_commission_krw]); // no-op touch
        $julyB->update(['status' => 'rejected']);
        $snapshotB = $this->settlementStateSnapshot($augustB->fresh(), $augustRun->id);
        $this->assertUpstreamBlocked(fn () => $workflow->settle($augustB->id, $this->admin->id, '127.0.0.1'), (int) $julyB->id);
        $this->assertUpstreamBlocked(fn () => $workflow->correctStatus($augustB->id, 'settled', '上游退回时纠正结算', $this->admin->id, '127.0.0.1'), (int) $julyB->id);
        $this->assertSame($snapshotB, $this->settlementStateSnapshot($augustB->fresh(), $augustRun->id));
        $this->assertDatabaseMissing('activity_log', [
            'log_name' => 'settlement',
            'subject_id' => $augustB->id,
            'event' => 'settled',
        ]);
        $this->assertDatabaseMissing('activity_log', [
            'log_name' => 'settlement',
            'subject_id' => $augustB->id,
            'event' => 'status_corrected',
        ]);
        $julyB->update(['status' => 'approved', 'generation_status' => 'generated']);
        $workflow->correctStatus($augustB->id, 'settled', '上游恢复后纠正结算', $this->admin->id, '127.0.0.1');
        $this->assertSame('settled', $augustB->fresh()->status);

        // C: unverified upstream blocks approve and settle; restoring allows pass.
        $julyC = $july[$this->agents['C']->id];
        $augustC = $august[$this->agents['C']->id];
        $workflow->approve($julyC->id, '200', $this->admin->id, null);
        $julyC->update(['generation_status' => 'unverified']);
        $this->assertUpstreamBlocked(fn () => $workflow->approve($augustC->id, '200', $this->admin->id, null), (int) $julyC->id);
        $julyC->update(['generation_status' => 'generated']);
        $workflow->approve($augustC->id, '200', $this->admin->id, null);
        $this->assertSame('approved', $augustC->fresh()->status);
        $julyC->update(['generation_status' => 'unverified']);
        $this->assertUpstreamBlocked(fn () => $workflow->settle($augustC->id, $this->admin->id, null), (int) $julyC->id);
        $julyC->update(['generation_status' => 'generated']);
        $workflow->settle($augustC->id, $this->admin->id, null);
        $this->assertSame('settled', $augustC->fresh()->status);

        // D: legal approved -> pending_review rollback is not blocked by upstream state.
        $julyD = $july[$this->agents['D']->id];
        $augustD = $august[$this->agents['D']->id];
        $workflow->approve($julyD->id, '200', $this->admin->id, null);
        $workflow->approve($augustD->id, '200', $this->admin->id, null);
        $julyD->update(['status' => 'rejected']);
        $workflow->correctStatus($augustD->id, 'pending_review', '合法退回', $this->admin->id, '127.0.0.1');
        $freshD = $augustD->fresh();
        $this->assertSame('pending_review', $freshD->status);
        $this->assertSame('pending', $freshD->generation_status);
        $this->assertSame(0, (int) $freshD->item_count);
        $this->assertSame(0, DB::table('settlement_items')->where('settlement_id', $augustD->id)->count());
        $this->assertSame(0, SettlementDocument::query()->where('settlement_id', $augustD->id)->count());
        $carry = SettlementAdjustment::query()->where('adjustment_key', 'carry:settlement:'.$julyD->id)->sole();
        $this->assertSame((int) $augustD->id, (int) $carry->reserved_target_settlement_id);
    }

    /** R15 (phase 1 part): previews issued by an older fingerprint version require re-preview. */
    public function test_r15_old_preview_version_is_rejected_requiring_re_preview(): void
    {
        $this->makeAgent('A');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $this->createOrderFor('A', 50_000, '2026-07-10');
        $settlement = Settlement::query()->where('settlement_run_id', $run->id)->sole();

        $preview = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['A']->id], 'refresh');
        $token = (string) $preview['rows'][0]['token'];
        $stored = SettlementUpdatePreview::query()->findOrFail($token);
        $payload = $stored->payload;
        unset($payload['fingerprint_version']);
        $stored->update(['payload' => $payload]);

        $caught = null;
        try {
            app(SettlementUpdateOperationService::class)->submit('r15-old-preview', [$token], '旧版预览', false);
        } catch (DomainException $exception) {
            $caught = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caught);
        $this->assertSame(__('settlements.reconciliation.errors.preview_version_outdated'), $caught->getMessage());
        $this->assertDatabaseCount('settlement_update_operations', 0);
        $this->assertDatabaseCount('settlement_update_items', 0);
        $this->assertNull($stored->fresh()->consumed_at);
        $this->assertSame(1, (int) $settlement->fresh()->item_count);

        // A queued item whose preview predates the current fingerprint version is stale.
        $preview2 = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['A']->id], 'refresh');
        $token2 = (string) $preview2['rows'][0]['token'];
        Queue::fake();
        $submitted = app(SettlementUpdateOperationService::class)->submit('r15-queued-preview', [$token2], '旧版排队预览', false);
        $itemId = (int) $submitted['items'][0]['id'];
        $stored2 = SettlementUpdatePreview::query()->findOrFail($token2);
        $payload2 = $stored2->payload;
        unset($payload2['fingerprint_version']);
        $stored2->update(['payload' => $payload2]);
        app(SettlementUpdateOperationExecutor::class)->execute($itemId);
        $stale = SettlementUpdateItem::query()->findOrFail($itemId);
        $this->assertSame('stale', $stale->status);
        $this->assertSame('preview_version_outdated', $stale->outcome_code);
        $this->assertSame(1, (int) $settlement->fresh()->item_count);
        $this->assertSame(100_000, (int) $settlement->fresh()->total_consumption_krw);
    }

    /** R11: current permission/scope is rechecked for query, replay and retry; super admin may read. */
    public function test_r11_scope_and_permission_revocation_rejects_results_replay_and_retry(): void
    {
        $this->makeAgent('A');
        $this->makeAgent('B');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $this->createOrderFor('B', 200_000, '2026-07-06');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $operator = $this->createScopedOperator(['A', 'B']);
        $this->createOrderFor('A', 10_000, '2026-07-10');
        $this->createOrderFor('B', 20_000, '2026-07-11');
        $this->actingAs($operator);

        $preview = app(SettlementUpdatePreviewService::class)->previewSelection(
            '2026-07-31',
            $run->id,
            [$this->agents['A']->id, $this->agents['B']->id],
            'refresh',
        );
        $tokens = array_column($preview['rows'], 'token');
        $submitted = app(SettlementUpdateOperationService::class)->submit('r11-refresh', $tokens, '权限范围测试', false);
        $operationId = (int) $submitted['operation']['id'];
        $this->assertSame('completed', $submitted['operation']['status'], 'Scoped refresh must succeed before permission revocation.');
        $this->assertSame(2, $submitted['operation']['counts']['succeeded']);
        $itemIds = array_map(static fn (array $item): int => (int) $item['id'], $submitted['items']);

        // Prepare an unconsumed preview before scope revocation; a fresh submit
        // must be rejected without persisting an operation or exposing facts.
        $this->actingAs($this->admin);
        $this->createOrderFor('A', 1_000, '2026-07-12');
        $this->createOrderFor('B', 2_000, '2026-07-13');
        $this->actingAs($operator);
        $pendingPreview = app(SettlementUpdatePreviewService::class)->previewSelection(
            '2026-07-31',
            $run->id,
            [$this->agents['A']->id, $this->agents['B']->id],
            'refresh',
        );
        $pendingTokens = array_column($pendingPreview['rows'], 'token');
        $operationsBeforeRevocation = SettlementUpdateOperation::query()->count();

        // Transfer agent B out of the operator's visible group scope.
        AgentBusinessGroupAssignment::query()
            ->where('agent_id', $this->agents['B']->id)
            ->update(['effective_until' => '2026-07-31']);

        $caughtNewSubmit = null;
        try {
            app(SettlementUpdateOperationService::class)->submit('r11-new-submit', $pendingTokens, '撤权后新提交', false);
        } catch (DomainException $exception) {
            $caughtNewSubmit = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caughtNewSubmit);
        $this->assertSame(__('settlements.reconciliation.errors.scope_changed'), $caughtNewSubmit->getMessage());
        $this->assertSame($operationsBeforeRevocation, SettlementUpdateOperation::query()->count());
        $this->assertSame(0, SettlementUpdatePreview::query()->whereIn('token', $pendingTokens)->whereNotNull('consumed_at')->count());

        $caughtResults = null;
        try {
            app(SettlementUpdateOperationService::class)->results($operationId);
        } catch (DomainException $exception) {
            $caughtResults = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caughtResults);
        $this->assertSame(__('settlements.reconciliation.errors.scope_changed'), $caughtResults->getMessage());

        $caughtReplay = null;
        try {
            app(SettlementUpdateOperationService::class)->submit('r11-refresh', $tokens, '权限范围测试', false);
        } catch (DomainException $exception) {
            $caughtReplay = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caughtReplay);
        $this->assertSame(__('settlements.reconciliation.errors.scope_changed'), $caughtReplay->getMessage());

        $caughtRetry = null;
        try {
            app(SettlementUpdateOperationService::class)->retryFailedItems('r11-retry', $operationId, $itemIds, $tokens, '重试越权', false);
        } catch (DomainException $exception) {
            $caughtRetry = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caughtRetry);
        $this->assertSame(__('settlements.reconciliation.errors.scope_changed'), $caughtRetry->getMessage());

        // The operator can still read an operation once the agent is restored,
        // but losing the action permission also denies access.
        AgentBusinessGroupAssignment::query()
            ->where('agent_id', $this->agents['B']->id)
            ->update(['effective_until' => null]);
        $this->assertSame(2, app(SettlementUpdateOperationService::class)->results($operationId)['operation']['counts']['total']);
        app(PermissionManagementGateway::class)->setOverride(
            $operator->id,
            'settlements.refresh',
            'deny',
            [],
            '撤销刷新权限',
            $this->admin->id,
            (int) $operator->fresh()->permission_version,
        );
        $caughtPermission = null;
        try {
            app(SettlementUpdateOperationService::class)->results($operationId);
        } catch (DomainException $exception) {
            $caughtPermission = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caughtPermission);
        $this->assertSame(__('settlements.reconciliation.errors.scope_changed'), $caughtPermission->getMessage());

        // Super administrators retain read access.
        Auth::login($this->admin);
        $superResult = app(SettlementUpdateOperationService::class)->results($operationId);
        $this->assertSame($operationId, (int) $superResult['operation']['id']);
        $this->assertCount(2, $superResult['items']);
    }

    /** R11: Livewire clears mounted results/selection/preview after scope loss and stops polling. */
    public function test_r11_livewire_clears_mounted_state_and_revalidates_after_scope_loss(): void
    {
        $this->makeAgent('A');
        $this->makeAgent('B');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $this->createOrderFor('B', 200_000, '2026-07-06');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $operator = $this->createScopedOperator(['A', 'B']);
        $this->createOrderFor('A', 10_000, '2026-07-10');
        $this->createOrderFor('B', 20_000, '2026-07-11');

        $component = Livewire::actingAs($operator)
            ->test(SettlementCenter::class)
            ->set('selectedPeriodEnd', '2026-07-31')
            ->call('inspect')
            ->call('selectAction', 'refresh')
            ->call('openPreview', 'refresh')
            ->assertSet('pendingAction', 'refresh');
        $this->assertNotNull($component->get('pendingPreview'));
        $component->set('operationReason', '权限后清空测试')->call('confirmSubmit');
        $this->assertNotNull($component->get('operationId'));
        $this->assertNotEmpty($component->get('operationResult'));
        $this->assertSame([], $component->get('selectedAgents'));

        AgentBusinessGroupAssignment::query()
            ->where('agent_id', $this->agents['B']->id)
            ->update(['effective_until' => '2026-07-31']);

        $component->call('refreshOperationResult');
        $this->assertNull($component->get('operationId'));
        $this->assertSame([], $component->get('operationResult'));
        $this->assertNull($component->get('pendingPreview'));
        $this->assertNull($component->get('pendingAction'));
        $this->assertSame([], $component->get('selectedAgents'));
        $this->assertSame([], $component->get('inspection'));
        $component->assertDontSee('data-test="settlement-operation-result"', false);
        $component->assertDontSee('测试代理商 B');
    }

    /** R11: a pending preview clears when submission is rejected by a scope change. */
    public function test_r11_livewire_clears_pending_preview_when_submit_scope_changes(): void
    {
        $this->makeAgent('A');
        $this->makeAgent('B');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $this->createOrderFor('B', 200_000, '2026-07-06');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $operator = $this->createScopedOperator(['A', 'B']);
        $this->createOrderFor('A', 11_000, '2026-07-12');
        $this->createOrderFor('B', 21_000, '2026-07-13');
        $beforeOperations = SettlementUpdateOperation::query()->count();
        $component = Livewire::actingAs($operator)
            ->test(SettlementCenter::class)
            ->set('selectedPeriodEnd', '2026-07-31')
            ->call('inspect')
            ->call('selectAction', 'refresh')
            ->call('openPreview', 'refresh')
            ->set('operationReason', '提交前权限变化');
        $this->assertNotNull($component->get('pendingPreview'));
        $operatorGroupId = (int) DB::table('business_group_memberships')->where('user_id', $operator->id)->value('business_group_id');
        AgentBusinessGroupAssignment::query()
            ->where('agent_id', $this->agents['B']->id)
            ->where('business_group_id', $operatorGroupId)
            ->update(['effective_until' => '2026-07-31']);
        $component->call('confirmSubmit');
        $this->assertSame($beforeOperations, SettlementUpdateOperation::query()->count());
        $this->assertNull($component->get('pendingPreview'));
        $this->assertNull($component->get('pendingAction'));
        $this->assertSame([], $component->get('selectedAgents'));
        $this->assertSame([], $component->get('operationResult'));
        $component->assertDontSee('测试代理商 B');
    }

    /** R12: batch retry validates per-item links, records retry sources and rejects forged IDs. */
    public function test_r12_batch_retry_links_failed_items_and_rejects_forged_requests(): void
    {
        foreach (['A', 'B', 'C'] as $code) {
            $this->makeAgent($code);
            $this->createOrderFor($code, 100_000, '2026-07-05');
        }
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $this->createOrderFor('A', 10_000, '2026-07-10');
        $this->createOrderFor('B', 20_000, '2026-07-11');
        $this->createOrderFor('C', 30_000, '2026-07-12');
        $preview = app(SettlementUpdatePreviewService::class)->previewSelection(
            '2026-07-31',
            $run->id,
            [$this->agents['A']->id, $this->agents['B']->id, $this->agents['C']->id],
            'refresh',
        );
        // A and C change between preview and execution; B succeeds.
        $this->createOrderFor('A', 11_000, '2026-07-20');
        $this->createOrderFor('C', 33_000, '2026-07-21');
        Queue::fake();
        $original = app(SettlementUpdateOperationService::class)->submit(
            'r12-original',
            array_column($preview['rows'], 'token'),
            'R12 原始批量刷新',
            false,
        );
        $originalItems = collect($original['items'])->keyBy('agent_id');
        $executor = app(SettlementUpdateOperationExecutor::class);
        foreach ($originalItems as $item) {
            $executor->execute((int) $item['id']);
        }
        $originalResult = app(SettlementUpdateOperationService::class)->results((int) $original['operation']['id']);
        $resultItems = collect($originalResult['items'])->keyBy('agent_id');
        $this->assertSame('stale', $resultItems[$this->agents['A']->id]['status']);
        $this->assertSame('succeeded', $resultItems[$this->agents['B']->id]['status']);
        $this->assertSame('stale', $resultItems[$this->agents['C']->id]['status']);

        // Create a second operation with its own stale A item for cross-operation tests.
        $previewOp2 = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['A']->id], 'refresh');
        $this->createOrderFor('A', 12_000, '2026-07-22');
        $op2 = app(SettlementUpdateOperationService::class)->submit('r12-op2', [$previewOp2['rows'][0]['token']], 'R12 第二任务', false);
        $op2ItemId = (int) $op2['items'][0]['id'];
        $executor->execute($op2ItemId);
        $op2Item = SettlementUpdateItem::query()->findOrFail($op2ItemId);
        $this->assertSame('stale', $op2Item->status);

        // Prepare valid re-previews for the two failed items and for the succeeded B item.
        $retryPreview = app(SettlementUpdatePreviewService::class)->previewSelection(
            '2026-07-31',
            $run->id,
            [$this->agents['A']->id, $this->agents['C']->id],
            'refresh',
        );
        $retryTokens = array_column($retryPreview['rows'], 'token');
        $tokenByAgent = [];
        foreach ($retryPreview['rows'] as $index => $row) {
            $tokenByAgent[(int) $row['agent_id']] = $retryTokens[$index];
        }
        $this->createOrderFor('B', 21_000, '2026-07-23');
        $previewB = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['B']->id], 'refresh');
        $tokenB = (string) $previewB['rows'][0]['token'];

        $itemAId = (int) $resultItems[$this->agents['A']->id]['id'];
        $itemBId = (int) $resultItems[$this->agents['B']->id]['id'];
        $itemCId = (int) $resultItems[$this->agents['C']->id]['id'];
        $operationId = (int) $original['operation']['id'];
        $operationsBefore = SettlementUpdateOperation::query()->count();
        $itemsBefore = SettlementUpdateItem::query()->count();

        // Duplicate preview tokens must be rejected rather than silently deduplicated.
        $caughtDuplicateSubmit = null;
        try {
            app(SettlementUpdateOperationService::class)->submit(
                'r12-dup-submit',
                [$tokenByAgent[$this->agents['A']->id], $tokenByAgent[$this->agents['A']->id]],
                '重复预览令牌',
                false,
            );
        } catch (DomainException $exception) {
            $caughtDuplicateSubmit = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caughtDuplicateSubmit);
        $this->assertSame(__('settlements.reconciliation.errors.duplicate_preview'), $caughtDuplicateSubmit->getMessage());
        $caughtDuplicateRetry = null;
        try {
            app(SettlementUpdateOperationService::class)->retryFailedItems(
                'r12-dup-retry',
                $operationId,
                [$itemAId],
                [$tokenByAgent[$this->agents['A']->id], $tokenByAgent[$this->agents['A']->id]],
                '重复预览令牌',
                false,
            );
        } catch (DomainException $exception) {
            $caughtDuplicateRetry = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caughtDuplicateRetry);
        $this->assertSame(__('settlements.reconciliation.errors.duplicate_preview'), $caughtDuplicateRetry->getMessage());

        $invalidRequests = [
            'cross-operation item' => [$op2ItemId, $itemCId],
            'cross-agent mapping' => [$itemAId],
            'succeeded item' => [$itemBId],
            'duplicate item ids' => [$itemAId, $itemAId],
            'missing item id' => [$itemAId, 999_999],
            'missing selected item' => [$itemAId],
        ];
        $invalidTokens = [
            'cross-operation item' => [$tokenByAgent[$this->agents['A']->id], $tokenByAgent[$this->agents['C']->id]],
            'cross-agent mapping' => [$tokenByAgent[$this->agents['C']->id]],
            'succeeded item' => [$tokenB],
            'duplicate item ids' => [$tokenByAgent[$this->agents['A']->id], $tokenByAgent[$this->agents['C']->id]],
            'missing item id' => [$tokenByAgent[$this->agents['A']->id], $tokenByAgent[$this->agents['C']->id]],
            'missing selected item' => [$tokenByAgent[$this->agents['A']->id], $tokenByAgent[$this->agents['C']->id]],
        ];
        foreach ($invalidRequests as $label => $ids) {
            $caught = null;
            try {
                app(SettlementUpdateOperationService::class)->retryFailedItems(
                    'r12-invalid-'.md5($label),
                    $operationId,
                    $ids,
                    $invalidTokens[$label],
                    '非法重试应被拒绝',
                    false,
                );
            } catch (DomainException $exception) {
                $caught = $exception;
            }
            $this->assertInstanceOf(DomainException::class, $caught, 'Invalid retry must be rejected: '.$label);
            $this->assertSame(__('settlements.reconciliation.errors.retry_link_invalid'), $caught->getMessage(), $label);
        }
        $this->assertSame($operationsBefore, SettlementUpdateOperation::query()->count());
        $this->assertSame($itemsBefore, SettlementUpdateItem::query()->count());
        foreach ([$itemAId, $itemBId, $itemCId] as $id) {
            $this->assertNull(SettlementUpdateItem::query()->findOrFail($id)->retry_of_item_id);
            $this->assertContains(SettlementUpdateItem::query()->findOrFail($id)->status, ['stale', 'succeeded']);
        }
        $this->assertNull(SettlementUpdatePreview::query()->findOrFail($tokenByAgent[$this->agents['A']->id])->consumed_at);
        $this->assertNull(SettlementUpdatePreview::query()->findOrFail($tokenByAgent[$this->agents['C']->id])->consumed_at);

        // Valid multi-item retry links each new item to its own original item.
        $retried = app(SettlementUpdateOperationService::class)->retryFailedItems(
            'r12-retry-valid',
            $operationId,
            [$itemAId, $itemCId],
            $retryTokens,
            'R12 合法批量重试',
            false,
        );
        $newOperationId = (int) $retried['operation']['id'];
        foreach ($retried['items'] as $item) {
            $executor->execute((int) $item['id']);
        }
        $retriedResult = app(SettlementUpdateOperationService::class)->results($newOperationId);
        $this->assertSame('completed', $retriedResult['operation']['status']);
        $this->assertSame(2, $retriedResult['operation']['counts']['succeeded']);
        $newItems = SettlementUpdateItem::query()->where('operation_id', $newOperationId)->get()->keyBy('agent_id');
        $this->assertSame($itemAId, (int) $newItems[$this->agents['A']->id]->retry_of_item_id);
        $this->assertSame($itemCId, (int) $newItems[$this->agents['C']->id]->retry_of_item_id);
        foreach ([$itemAId, $itemCId] as $originalId) {
            $originalItem = SettlementUpdateItem::query()->findOrFail($originalId);
            $this->assertSame('stale', $originalItem->status);
            $this->assertNull($originalItem->retry_of_item_id);
        }
        $storedOperation = SettlementUpdateOperation::query()->findOrFail($newOperationId);
        $expectedMap = [$this->agents['A']->id => $itemAId, $this->agents['C']->id => $itemCId];
        ksort($expectedMap);
        $sortedTokens = $retryTokens;
        sort($sortedTokens);
        $this->assertSame(
            SettlementFactHasher::hash([
                'actor_id' => $this->admin->id,
                'original_operation_id' => (int) $original['operation']['id'],
                'tokens' => $sortedTokens,
                'reason' => 'R12 合法批量重试',
                'confirmed' => false,
                'retry_of_item_id' => null,
                'retry_map' => $expectedMap,
            ]),
            $storedOperation->request_hash,
        );

        // Normalized map order is stable: replay with reversed input returns the same result.
        $replay = app(SettlementUpdateOperationService::class)->retryFailedItems(
            'r12-retry-valid',
            $operationId,
            [$itemCId, $itemAId],
            array_reverse($retryTokens),
            'R12 合法批量重试',
            false,
        );
        $this->assertTrue($replay['replayed']);
        $this->assertSame($newOperationId, (int) $replay['operation']['id']);

        // Same request ID with a different normalized map conflicts.
        $caughtConflict = null;
        try {
            app(SettlementUpdateOperationService::class)->retryFailedItems(
                'r12-retry-valid',
                (int) $op2['operation']['id'],
                [$op2ItemId, $itemCId],
                $retryTokens,
                'R12 合法批量重试',
                false,
            );
        } catch (DomainException $exception) {
            $caughtConflict = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caughtConflict);
        $this->assertSame(__('settlements.reconciliation.errors.idempotency_conflict'), $caughtConflict->getMessage());

        // Existing single-item submit retry compatibility remains.
        $this->createOrderFor('A', 13_000, '2026-07-24');
        $singlePreview = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['A']->id], 'refresh');
        $single = app(SettlementUpdateOperationService::class)->submit(
            'r12-single-retry',
            [$singlePreview['rows'][0]['token']],
            'R12 单项兼容重试',
            false,
            $op2ItemId,
        );
        $singleItem = SettlementUpdateItem::query()->findOrFail((int) $single['items'][0]['id']);
        $this->assertSame($op2ItemId, (int) $singleItem->retry_of_item_id);
    }

    /** R12 (Livewire): retry sends original operation + failed item ids and renders counts. */
    public function test_r12_livewire_retry_links_failed_items_and_renders_counts(): void
    {
        $this->makeAgent('A');
        $this->makeAgent('B');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $this->createOrderFor('B', 200_000, '2026-07-06');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $this->createOrderFor('A', 10_000, '2026-07-10');
        $this->createOrderFor('B', 20_000, '2026-07-11');
        $preview = app(SettlementUpdatePreviewService::class)->previewSelection(
            '2026-07-31',
            $run->id,
            [$this->agents['A']->id, $this->agents['B']->id],
            'refresh',
        );
        $this->createOrderFor('A', 11_000, '2026-07-12');
        Queue::fake();
        $original = app(SettlementUpdateOperationService::class)->submit(
            'r12-livewire-original',
            array_column($preview['rows'], 'token'),
            'R12 原任务',
            false,
        );
        $executor = app(SettlementUpdateOperationExecutor::class);
        foreach ($original['items'] as $item) {
            $executor->execute((int) $item['id']);
        }
        $originalResult = app(SettlementUpdateOperationService::class)->results((int) $original['operation']['id']);
        $byAgent = collect($originalResult['items'])->keyBy('agent_id');
        $staleA = $byAgent[$this->agents['A']->id];
        $this->assertSame('stale', $staleA['status']);
        $this->assertSame('succeeded', $byAgent[$this->agents['B']->id]['status']);

        $component = Livewire::actingAs($this->admin)
            ->test(SettlementCenter::class)
            ->set('selectedPeriodEnd', '2026-07-31')
            ->set('operationId', (int) $original['operation']['id'])
            ->call('retryFailedItems');
        $this->assertNotNull($component->get('pendingPreview'));
        $this->assertSame([(int) $staleA['id']], $component->get('operationRetryItemIds'));
        $this->assertSame((int) $original['operation']['id'], $component->get('operationRetryOriginalOperationId'));
        $component->set('operationReason', 'R12 界面重试')->call('confirmSubmit');
        $newOperationId = $component->get('operationId');
        $this->assertNotNull($newOperationId);
        $newItems = SettlementUpdateItem::query()->where('operation_id', $newOperationId)->get();
        $this->assertCount(1, $newItems);
        $this->assertSame((int) $staleA['id'], (int) $newItems[0]->retry_of_item_id);
        $executor->execute((int) $newItems[0]->id);
        $component->call('refreshOperationResult');
        $this->assertSame(1, $component->get('operationResult')['operation']['counts']['succeeded']);
        $component->assertSee('data-test="operation-counts"', false);
        $this->assertSame('stale', SettlementUpdateItem::query()->findOrFail((int) $staleA['id'])->status);
    }

    private function assertUpstreamBlocked(callable $action, int $upstreamId): void
    {
        $caught = null;
        try {
            $action();
        } catch (DomainException $exception) {
            $caught = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caught, 'Upstream dependency must block forward finalization.');
        $this->assertSame(
            __('settlements.errors.upstream_settlement_pending', ['id' => $upstreamId, 'settlement_id' => $upstreamId]),
            $caught->getMessage(),
        );
    }

    /** @return array<string, mixed> */
    private function settlementStateSnapshot(Settlement $settlement, string $runId): array
    {
        $documents = SettlementDocument::query()->where('settlement_id', $settlement->id)->orderBy('id')->get()
            ->map(static fn (SettlementDocument $document): array => [
                'id' => (int) $document->id,
                'format' => (string) $document->format,
                'path' => (string) $document->path,
                'sha256' => (string) $document->sha256,
            ])->all();

        return [
            'status' => (string) $settlement->status,
            'settled_on' => $settlement->settled_on?->toDateString(),
            'settled_by' => $settlement->settled_by === null ? null : (int) $settlement->settled_by,
            'confirmed_at' => $settlement->confirmed_at?->toIso8601String(),
            'reviewed_by' => $settlement->reviewed_by === null ? null : (int) $settlement->reviewed_by,
            'reviewed_at' => $settlement->reviewed_at?->toIso8601String(),
            'payout_amount_cny_fen' => (int) $settlement->payout_amount_cny_fen,
            'exchange_rate' => $settlement->exchange_rate === null ? null : (string) $settlement->exchange_rate,
            'total_consumption_krw' => (int) $settlement->total_consumption_krw,
            'total_commission_krw' => (int) $settlement->total_commission_krw,
            'item_count' => (int) $settlement->item_count,
            'documents' => $documents,
            'items' => DB::table('settlement_items')->where('settlement_id', $settlement->id)->orderBy('id')
                ->get(['id', 'order_commission_id', 'consumption_krw', 'commission_krw'])->map(static fn ($i): array => (array) $i)->all(),
            'audit_count' => DB::table('activity_log')->where('log_name', 'settlement')->where('subject_id', $settlement->id)->count(),
            'run_status' => (string) SettlementRun::query()->findOrFail($runId)->status,
        ];
    }

    /**
     * Create a scoped operator. Agents must already exist.
     *
     * @param  list<string>  $agentCodes
     */

    /** R12 follow-up: legacy scalar retry validates original operation/period/run and blocks forged sources. */
    public function test_r12_legacy_single_retry_rejects_foreign_operation_period_and_empty_selection(): void
    {
        $this->makeAgent('A');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $this->createOrderFor('A', 10_000, '2026-07-10');
        $preview = app(SettlementUpdatePreviewService::class)->previewSelection('2026-07-31', $run->id, [$this->agents['A']->id], 'refresh');
        $foreignOperation = SettlementUpdateOperation::query()->create([
            'period_start' => '2026-06-01',
            'period_end' => '2026-06-30',
            'settlement_run_id' => null,
            'action' => 'refresh',
            'actor_id' => $this->admin->id,
            'request_id' => 'r12-foreign-period',
            'request_hash' => str_repeat('a', 64),
            'reason' => 'foreign operation period',
            'status' => 'partial_success',
            'total_items' => 1,
            'stale_items' => 1,
        ]);
        $foreignItem = SettlementUpdateItem::query()->create([
            'operation_id' => $foreignOperation->id,
            'agent_id' => $this->agents['A']->id,
            'action' => 'refresh',
            'status' => 'stale',
            'outcome_code' => 'preview_stale',
            'created_by' => $this->admin->id,
        ]);
        $this->assertNull($foreignItem->retry_of_item_id);
        $operationsBefore = SettlementUpdateOperation::query()->count();
        $caught = null;
        try {
            app(SettlementUpdateOperationService::class)->submit(
                'r12-legacy-foreign-period',
                [$preview['rows'][0]['token']],
                'legacy foreign operation must be rejected',
                false,
                (int) $foreignItem->id,
            );
        } catch (DomainException $exception) {
            $caught = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caught);
        $this->assertSame(__('settlements.reconciliation.errors.retry_link_invalid'), $caught->getMessage());
        $this->assertSame($operationsBefore, SettlementUpdateOperation::query()->count());
        $this->assertNull(SettlementUpdatePreview::query()->whereKey($preview['rows'][0]['token'])->value('consumed_at'));
        $this->assertNull($foreignItem->fresh()->retry_of_item_id);

        $caughtEmpty = null;
        try {
            app(SettlementUpdateOperationService::class)->retryFailedItems(
                'r12-empty-selection',
                (int) $foreignOperation->id,
                [],
                [],
                'empty retry selection',
                false,
            );
        } catch (DomainException $exception) {
            $caughtEmpty = $exception;
        }
        $this->assertInstanceOf(DomainException::class, $caughtEmpty);
        $this->assertSame(__('settlements.reconciliation.errors.selection_empty'), $caughtEmpty->getMessage());
        $this->assertSame($operationsBefore, SettlementUpdateOperation::query()->count());
    }

    /** R11 follow-up: permission failure clears formal previewResults and nonexistent operation ids fail closed. */
    public function test_r11_livewire_clears_preview_results_and_rejects_nonexistent_operation_id(): void
    {
        $this->makeAgent('A');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $this->createOrderFor('A', 10_000, '2026-07-10');

        $component = Livewire::actingAs($this->admin)
            ->test(SettlementCenter::class)
            ->set('selectedPeriodEnd', '2026-07-31')
            ->call('preview');
        $this->assertNotEmpty($component->get('previewResults'), 'Formal preview must populate previewResults before clearing.');
        $component->assertSee(__('settlements.center.preview_title'));

        $component->set('operationId', 999_999_999)->call('refreshOperationResult');
        $this->assertSame([], $component->get('previewResults'));
        $this->assertSame([], $component->get('operationResult'));
        $this->assertNull($component->get('operationId'));
        $this->assertSame([], $component->get('selectedAgents'));
        $component->assertDontSee(__('settlements.center.preview_title'));
    }

    /** R11 follow-up: input fingerprint includes the persisted settlement id. */
    public function test_r11_input_fingerprint_includes_persisted_settlement_id(): void
    {
        $this->makeAgent('A');
        $this->createOrderFor('A', 100_000, '2026-07-05');
        $run = app(SettlementRunManager::class)->start('manual', $this->admin->id);
        $inspection = app(SettlementReconciliationService::class)->inspectPeriod('2026-07-31', $run->id);
        $row = collect($inspection['rows'])->firstWhere('agent_id', $this->agents['A']->id);
        $this->assertNotNull($row);
        $this->assertNotNull($row['settlement']['id']);
        $inspector = app(SettlementRowInspector::class);
        $method = new \ReflectionMethod($inspector, 'inputHash');
        $method->setAccessible(true);
        $baseRow = $row;
        $changedRow = $row;
        $changedRow['settlement']['id'] = (int) $row['settlement']['id'] + 1000;
        $this->assertNotSame($method->invoke($inspector, $baseRow), $method->invoke($inspector, $changedRow));
    }

    private function createScopedOperator(array $agentCodes, string $keySuffix = 'operator'): User
    {
        $operator = User::factory()->create([
            'name' => '范围操作员 '.$keySuffix,
            'invitation_status' => 'accepted',
        ]);
        $group = BusinessGroup::query()->create([
            'code' => 'PHASE1-'.strtoupper($keySuffix).'-'.substr(md5((string) $operator->id), 0, 6),
            'name' => '范围组 '.$keySuffix,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        BusinessGroupMembership::query()->create([
            'business_group_id' => $group->id,
            'user_id' => $operator->id,
            'member_role' => null,
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'assigned_by' => $this->admin->id,
            'reason' => '阶段一范围测试',
        ]);
        foreach ($agentCodes as $code) {
            $agent = $this->agents[$code];
            AgentBusinessGroupAssignment::query()->create([
                'agent_id' => $agent->id,
                'business_group_id' => $group->id,
                'effective_from' => '2026-01-01',
                'effective_until' => null,
                'assigned_by' => $this->admin->id,
                'reason' => '阶段一范围测试',
            ]);
        }
        $roleKey = 'p1_'.strtolower($keySuffix).'_'.substr(md5($group->code), 0, 6);
        $roleId = app(PermissionManagementGateway::class)->saveRole(
            null,
            $roleKey,
            '阶段一操作员 '.$keySuffix,
            '',
            [
                'settlements.view' => ['group'],
                'settlements.refresh' => ['group'],
                'settlements.refresh.batch' => ['group'],
                'offline.agents.view' => ['group'],
            ],
            '阶段一范围测试岗位',
            $this->admin->id,
        );
        app(PermissionManagementGateway::class)->assignRoles(
            $operator->id,
            [$roleId],
            '阶段一范围测试岗位分配',
            $this->admin->id,
            (int) $operator->fresh()->permission_version,
        );

        return $operator;
    }

    /** @return array{agent: Agent, order_id: int, bill: Settlement} */
    private function createIndependentPaidBill(string $code, int $amount, string $occurredOn): array
    {
        $agent = $this->makeAgent($code);
        $orderId = $this->createOrderFor($code, $amount, $occurredOn);
        $commission = DB::table('order_commissions')->where('order_id', $orderId)->first();
        $order = DB::table('orders')->where('id', $orderId)->first();
        $commissionSnapshot = json_decode((string) $commission->rule_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $batchId = (string) Str::uuid();
        $bill = Settlement::query()->create([
            'agent_id' => $agent->id,
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'status' => 'paid',
            'generation_status' => 'not_applicable',
            'total_consumption_krw' => $amount,
            'total_commission_krw' => intdiv($amount, 10),
            'payout_amount_cny_fen' => 0,
            'item_count' => 1,
            'import_batch_id' => $batchId,
            'snapshot' => ['source' => 'historical_import', 'agent' => ['id' => $agent->id, 'name' => '测试代理商 '.$code]],
        ]);
        DB::table('settlement_items')->insert([
            'settlement_id' => $bill->id,
            'order_commission_id' => $commission->id,
            'consumption_krw' => $amount,
            'commission_krw' => intdiv($amount, 10),
            'rule_snapshot' => json_encode([
                ...$commissionSnapshot,
                'source' => 'historical_import',
                'order' => [
                    'id' => $orderId,
                    'customer_id' => (int) $order->customer_id,
                    'project_name' => (string) $order->project_name,
                    'occurred_on' => $occurredOn,
                    'completed_on' => $occurredOn,
                ],
            ], JSON_THROW_ON_ERROR),
            'import_batch_id' => $batchId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['agent' => $agent, 'order_id' => $orderId, 'bill' => $bill];
    }

    private function user(): User
    {
        return $this->user;
    }

    private function makeAgent(string $code): Agent
    {
        if (isset($this->agents[$code])) {
            return $this->agents[$code];
        }
        $agent = Agent::query()->create([
            'agent_type_code_id' => $this->type->id,
            'code' => 'FIX1-'.$code,
            'name' => '测试代理商 '.$code,
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        AgentGradeAssignment::query()->create([
            'agent_id' => $agent->id,
            'policy_grade_id' => $this->grade->id,
            'effective_month' => '2026-01-01',
            'approved_by' => $this->admin->id,
            'reason' => '测试',
        ]);
        $customer = Customer::query()->create([
            'code' => 'FIX1-CUST-'.$code,
            'name' => '客户 '.$code,
            'source_agent_id' => $agent->id,
            'owner_id' => $this->user->id,
        ]);
        $this->agents[$code] = $agent;
        $this->customers[$code] = $customer;

        return $agent;
    }

    private function createOrderFor(string $code, int $amount, string $occurredOn): int
    {
        if (! isset($this->agents[$code])) {
            $this->makeAgent($code);
        }

        return app(DailyOrderGateway::class)->create(new DailyOrderData(
            customerId: $this->customers[$code]->id,
            institutionId: $this->institution->id,
            agentId: $this->agents[$code]->id,
            projectName: '项目 '.$code,
            amountKrw: $amount,
            status: 'completed',
            completedOn: CarbonImmutable::parse($occurredOn),
            translatorName: null,
            notes: null,
            ownerId: $this->user->id,
            ipAddress: '127.0.0.1',
        ));
    }
}
