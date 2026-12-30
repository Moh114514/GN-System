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
use App\Modules\Settlement\Application\Services\SettlementRunFailureReader;
use App\Modules\Settlement\Application\Services\SettlementRunManager;
use App\Modules\Settlement\Infrastructure\Models\CommissionRule;
use App\Modules\Settlement\Infrastructure\Models\SettlementConfiguration;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use App\Modules\Settlement\Infrastructure\Models\SettlementRunMember;
use App\Modules\Settlement\Presentation\Livewire\SettlementCenter;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

final class Worker2SettlementRegressionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Institution $institution;

    private PolicyGrade $grade;

    private AgentTypeCode $type;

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
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $system = PolicySystem::query()->create(['name' => '回归政策', 'is_active' => true]);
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

    public function test_f1_22_unknown_failure_message_key_returns_legacy_unknown_and_renders_200(): void
    {
        $agent = $this->createAgent('AGT-F122');
        $run = SettlementRun::query()->create([
            'id' => (string) Str::uuid(),
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'trigger_source' => 'manual',
            'status' => 'partial_failed',
            'total_agents' => 1,
            'processed_agents' => 0,
            'existing_agents' => 0,
            'failed_agents' => 1,
            'notification_status' => 'disabled',
        ]);
        SettlementRunMember::query()->create([
            'settlement_run_id' => $run->id,
            'agent_id' => $agent->id,
            'outcome' => 'failed',
            'error_message_key' => 'settlements.failure_reasons.unknown_custom_key',
            'error_parameters' => ['foo' => 'bar'],
        ]);

        $failures = app(SettlementRunFailureReader::class)->read($run);
        $this->assertCount(1, $failures);
        $this->assertSame(__('settlements.failure_reasons.legacy_unknown'), $failures[0]->reason);

        $this->get(route('settlements.runs.failures', $run->id))
            ->assertOk()
            ->assertSee(__('settlements.failure_reasons.legacy_unknown'));
    }

    public function test_f1_17_failure_detail_guards_download_and_retry_buttons_by_permission(): void
    {
        $agent = $this->createAgent('AGT-F117');
        $run = SettlementRun::query()->create([
            'id' => (string) Str::uuid(),
            'period_start' => '2026-07-01',
            'period_end' => '2026-07-31',
            'trigger_source' => 'manual',
            'status' => 'partial_failed',
            'total_agents' => 1,
            'processed_agents' => 0,
            'existing_agents' => 0,
            'failed_agents' => 1,
            'notification_status' => 'disabled',
        ]);
        SettlementRunMember::query()->create([
            'settlement_run_id' => $run->id,
            'agent_id' => $agent->id,
            'outcome' => 'failed',
            'error_message_key' => 'settlements.failure_reasons.agent_policy_missing',
        ]);

        $permissions = app(PermissionManagementGateway::class);
        $viewerRoleId = $permissions->saveRole(
            null,
            'settlement_failure_viewer',
            '异常只读角色',
            '',
            [
                'settlements.view' => ['organization_read'],
                'settlements.exceptions.view' => ['organization_read'],
            ],
            '仅查看失败明细',
            $this->admin->id,
        );
        $viewer = User::factory()->create();
        $permissions->assignRoles($viewer->id, [$viewerRoleId], '测试', $this->admin->id, $viewer->fresh()->permission_version);

        $this->actingAs($viewer)
            ->get(route('settlements.runs.failures', $run->id))
            ->assertOk()
            ->assertDontSee(__('settlements.failure.download_report'))
            ->assertDontSee(__('settlements.failure.retry_all'));

        $this->actingAs($this->admin)
            ->get(route('settlements.runs.failures', $run->id))
            ->assertOk()
            ->assertSee(__('settlements.failure.download_report'))
            ->assertSee(__('settlements.failure.retry_all'));
    }

    public function test_f1_10_and_title_settlement_center_shows_unavailable_notice_without_switching_period(): void
    {
        $agent = $this->createAgent('AGT-F110');
        $this->createCompletedOrder($agent, '2026-07-10', 100000);
        app(SettlementRunManager::class)->startWithResult('manual', $this->admin->id);

        $this->get(route('settlements.index', ['selectedPeriodEnd' => '2026-05-31']))
            ->assertOk()
            ->assertSee(__('settlements.titles.center').' - '.config('app.name', 'Laravel'))
            ->assertSee('data-test="settlement-period-unavailable-notice"', false);

        Livewire::withQueryParams(['selectedPeriodEnd' => '2026-05-31'])
            ->test(SettlementCenter::class)
            ->assertSet('selectedPeriodEnd', '2026-05-31')
            ->assertSet('periodUnavailableNotice', true);
    }

    public function test_f1_14_settlement_center_invalidates_normal_preview_when_selection_changes(): void
    {
        $agentA = $this->createAgent('AGT-F114A');
        $agentB = $this->createAgent('AGT-F114B');
        $this->createCompletedOrder($agentA, '2026-07-10', 100000);
        $this->createCompletedOrder($agentB, '2026-07-11', 200000);
        $result = app(SettlementRunManager::class)->startWithResult('manual', $this->admin->id);
        $this->assertNotNull($result->run);

        $this->createCompletedOrder($agentA, '2026-07-15', 50000);
        $this->createCompletedOrder($agentB, '2026-07-16', 50000);

        $component = Livewire::withQueryParams(['selectedPeriodEnd' => '2026-07-31'])
            ->test(SettlementCenter::class)
            ->call('inspect')
            ->set('selectedAgents', [$agentA->id])
            ->call('openPreview', 'refresh');

        $this->assertNotNull($component->get('pendingPreview'));
        $component->assertSee('2026-07-31');

        // Changing selection invalidates the normal preview and raises the notice.
        $component->set('selectedAgents', [$agentA->id, $agentB->id])
            ->assertSet('pendingPreview', null)
            ->assertSet('selectionChangedNotice', true)
            ->assertSee('data-test="settlement-selection-changed-notice"', false);

        // Re-open preview and confirm clearSelection invalidates it as well.
        $component->set('selectedAgents', [$agentA->id])
            ->call('openPreview', 'refresh')
            ->assertSet('selectionChangedNotice', false);
        $this->assertNotNull($component->get('pendingPreview'));

        $component->call('clearSelection')
            ->assertSet('pendingPreview', null)
            ->assertSet('selectionChangedNotice', true);
    }

    public function test_gn_35_inspection_and_batch_links_both_preserve_selected_period_end(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-15 10:00:00', 'Asia/Shanghai'));
        $agent = $this->createAgent('AGT-GN35');
        $this->createCompletedOrder($agent, '2026-08-12', 100000);
        $this->createCompletedOrder($agent, '2026-09-12', 150000);

        $manager = app(SettlementRunManager::class);
        $runAug = $manager->startHistorical('2026-08-31', $this->admin->id);
        $runSep = $manager->startWithResult('manual', $this->admin->id)->run;
        $augSettlementId = (int) SettlementRunMember::query()->where('settlement_run_id', $runAug->id)->value('settlement_id');
        $sepSettlementId = (int) SettlementRunMember::query()->where('settlement_run_id', $runSep->id)->value('settlement_id');

        foreach ([
            ['2026-08-31', $augSettlementId],
            ['2026-09-30', $sepSettlementId],
        ] as [$periodEnd, $settlementId]) {
            $expectedHref = 'href="'.e(route('settlements.show', ['settlement' => $settlementId, 'selectedPeriodEnd' => $periodEnd])).'"';

            Livewire::withQueryParams(['selectedPeriodEnd' => $periodEnd])
                ->test(SettlementCenter::class)
                ->assertSee($expectedHref, false)
                ->call('inspect')
                ->tap(function ($component) use ($expectedHref): void {
                    $this->assertGreaterThanOrEqual(
                        2,
                        substr_count($component->html(), $expectedHref),
                        'Both regular batch and inspection rows must preserve selectedPeriodEnd.',
                    );
                });

            $this->actingAs($this->admin)
                ->get(route('settlements.show', ['settlement' => $settlementId, 'selectedPeriodEnd' => $periodEnd]))
                ->assertOk()
                ->assertSee('href="'.e(route('settlements.index', ['selectedPeriodEnd' => $periodEnd])).'"', false);
        }
    }

    private function createAgent(string $code): Agent
    {
        $agent = Agent::query()->create([
            'agent_type_code_id' => $this->type->id,
            'code' => $code,
            'name' => '代理'.$code,
            'cooperation_status' => 'active',
            'cooperation_started_on' => '2026-01-01',
        ]);
        $group = BusinessGroup::query()->firstOrCreate(
            ['code' => 'GRP-W2-SHARED'],
            ['name' => '回归测试组', 'is_active' => true],
        );
        if (! BusinessGroupMembership::query()->where('business_group_id', $group->id)->where('user_id', $this->admin->id)->exists()) {
            BusinessGroupMembership::query()->create([
                'business_group_id' => $group->id,
                'user_id' => $this->admin->id,
                'effective_from' => '2026-01-01',
                'assigned_by' => $this->admin->id,
                'reason' => '测试成员关系',
            ]);
        }
        AgentBusinessGroupAssignment::query()->create([
            'agent_id' => $agent->id,
            'business_group_id' => $group->id,
            'effective_from' => '2026-01-01',
            'assigned_by' => $this->admin->id,
            'reason' => '测试代理商归属',
        ]);
        AgentGradeAssignment::query()->create([
            'agent_id' => $agent->id,
            'policy_grade_id' => $this->grade->id,
            'effective_month' => '2026-01-01',
            'approved_by' => $this->admin->id,
        ]);

        return $agent;
    }

    private function createCompletedOrder(Agent $agent, string $occurredOn, int $amountKrw): int
    {
        $customer = Customer::query()->create([
            'code' => 'CUS-'.Str::random(6),
            'name' => '测试客户',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $this->admin->id,
        ]);

        return app(DailyOrderGateway::class)->create(new DailyOrderData(
            customerId: $customer->id,
            institutionId: $this->institution->id,
            agentId: $agent->id,
            projectName: '皮肤护理',
            amountKrw: $amountKrw,
            status: 'completed',
            completedOn: CarbonImmutable::parse($occurredOn),
            translatorName: null,
            notes: null,
            ownerId: $this->admin->id,
            ipAddress: '127.0.0.1',
        ));
    }
}
