<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentBusinessGroupAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Domain\UserRole;
use App\Modules\Auth\Infrastructure\Models\BusinessGroup;
use App\Modules\Auth\Infrastructure\Models\BusinessGroupMembership;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Reminder\Application\Services\ReminderWorkspace;
use App\Modules\Reminder\Infrastructure\Models\Reminder;
use App\Modules\Report\Application\Services\TeamOverviewService;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamOverviewDrilldownTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_team_overview_links_preserve_completed_status_business_group_and_month(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-15 10:00:00', 'Asia/Shanghai'));
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $group = BusinessGroup::query()->create([
            'code' => 'DRILL-GRP',
            'name' => '下钻测试组',
            'is_active' => true,
            'created_by' => $admin->id,
        ]);
        $agent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'DRILL-AGT',
            'name' => '下钻代理商',
            'cooperation_status' => 'active',
        ]);
        AgentBusinessGroupAssignment::query()->create([
            'agent_id' => $agent->id,
            'business_group_id' => $group->id,
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'assigned_by' => $admin->id,
            'reason' => 'drilldown test',
        ]);

        $this->actingAs($admin)->get(route('team-overview.index', ['month' => '2026-08']))
            ->assertOk()
            ->assertSee('href="'.e(route('team-overview.index', ['groupId' => $group->id, 'month' => '2026-08'])).'"', false);

        $this->actingAs($admin)->get(route('team-overview.index', ['groupId' => $group->id, 'month' => '2026-08']))
            ->assertOk()
            ->assertSee('href="'.e(route('orders.index', [
                'agentFilter' => $agent->id,
                'sourceTypeFilter' => 'agent',
                'statusFilter' => 'completed',
                'dateField' => 'occurred_on',
                'dateFrom' => '2026-08-01',
                'dateTo' => '2026-08-31',
                'businessGroupFilter' => $group->id,
            ])).'"', false);
    }

    public function test_direct_team_overview_order_link_includes_completed_status(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-30 12:00:00', 'Asia/Shanghai'));
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $manager = User::factory()->create(['role' => UserRole::DirectCustomerManager, 'name' => '直客下钻负责人']);
        $group = BusinessGroup::query()->create([
            'code' => 'DIRECT-DRILL',
            'name' => '直客组',
            'is_active' => true,
            'created_by' => $admin->id,
        ]);
        BusinessGroupMembership::query()->create([
            'business_group_id' => $group->id,
            'user_id' => $manager->id,
            'member_role' => 'customer_service',
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'assigned_by' => $admin->id,
            'reason' => 'direct drilldown test',
        ]);

        $this->actingAs($admin)->get(route('direct-team-overview.index', ['month' => '2026-09']))
            ->assertOk()
            ->assertSee('href="'.e(route('orders.index', [
                'sourceTypeFilter' => 'direct',
                'ownerIdFilter' => $manager->id,
                'statusFilter' => 'completed',
                'dateField' => 'occurred_on',
                'dateFrom' => '2026-09-01',
                'dateTo' => '2026-09-30',
            ])).'"', false);
    }

    public function test_team_overviews_hide_order_customer_and_reminder_links_without_target_permissions(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-30 12:00:00', 'Asia/Shanghai'));
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $group = BusinessGroup::query()->create([
            'code' => 'NO-PERM-GRP',
            'name' => '受限权限组',
            'is_active' => true,
            'created_by' => $admin->id,
        ]);
        $agent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'NO-PERM-AGT',
            'name' => '受限权限代理',
            'cooperation_status' => 'active',
        ]);
        AgentBusinessGroupAssignment::query()->create([
            'agent_id' => $agent->id,
            'business_group_id' => $group->id,
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'assigned_by' => $admin->id,
            'reason' => 'permission test',
        ]);
        $manager = User::factory()->create(['role' => UserRole::DirectCustomerManager, 'name' => '受限直客负责人']);
        BusinessGroupMembership::query()->create([
            'business_group_id' => $group->id,
            'user_id' => $manager->id,
            'member_role' => 'customer_service',
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'assigned_by' => $admin->id,
            'reason' => 'permission test',
        ]);

        $permissions = app(PermissionManagementGateway::class);
        $roleId = $permissions->saveRole(
            null,
            'team_overview_ro',
            '团队概览只读',
            '',
            [
                'offline.team.view' => ['organization_read'],
                'offline.agents.view' => ['organization_read'],
                'direct.team.view' => ['organization_read'],
            ],
            '无订单/客户/提醒权',
            $admin->id,
        );
        $viewer = User::factory()->create();
        $permissions->assignRoles($viewer->id, [$roleId], '授予团队概览只读', $admin->id, $viewer->fresh()->permission_version);

        $this->actingAs($viewer)->get(route('team-overview.index', ['groupId' => $group->id, 'month' => '2026-09']))
            ->assertOk()
            ->assertSee('受限权限代理')
            ->assertDontSee(__('team.view_orders'))
            ->assertDontSee(__('team.view_all_customers'))
            ->assertDontSee(route('orders.index'), false)
            ->assertDontSee(route('customers.index'), false)
            ->assertDontSee('href="'.e(route('reminders.index', ['businessGroupId' => $group->id, 'overdue' => 1])).'"', false);

        $this->actingAs($viewer)->get(route('direct-team-overview.index', ['month' => '2026-09']))
            ->assertOk()
            ->assertSee('受限直客负责人')
            ->assertDontSee(__('direct_team.view_orders'))
            ->assertDontSee(route('orders.index'), false);
    }

    public function test_gn_89_team_overview_gates_agent_customer_and_order_links_by_scope(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-30 12:00:00', 'Asia/Shanghai'));
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $groupA = BusinessGroup::query()->create(['code' => 'TEAM-SCOPE-A', 'name' => '范围组A', 'is_active' => true, 'created_by' => $admin->id]);
        $groupB = BusinessGroup::query()->create(['code' => 'TEAM-SCOPE-B', 'name' => '范围组B', 'is_active' => true, 'created_by' => $admin->id]);

        $sameGroupAgent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'SAME-GRP-AGT',
            'name' => '同组代理商',
            'cooperation_status' => 'active',
        ]);
        AgentBusinessGroupAssignment::query()->create([
            'agent_id' => $sameGroupAgent->id,
            'business_group_id' => $groupA->id,
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'assigned_by' => $admin->id,
            'reason' => 'same group test',
        ]);

        // Historical agent that belonged to Group A in August, moved to Group B in September.
        $movedAgent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'MOVED-GRP-AGT',
            'name' => '跨组历史代理',
            'cooperation_status' => 'active',
        ]);
        AgentBusinessGroupAssignment::query()->create([
            'agent_id' => $movedAgent->id,
            'business_group_id' => $groupA->id,
            'effective_from' => '2026-01-01',
            'effective_until' => '2026-08-31',
            'assigned_by' => $admin->id,
            'reason' => 'moved historical',
        ]);
        AgentBusinessGroupAssignment::query()->create([
            'agent_id' => $movedAgent->id,
            'business_group_id' => $groupB->id,
            'effective_from' => '2026-09-01',
            'effective_until' => null,
            'assigned_by' => $admin->id,
            'reason' => 'moved current',
        ]);

        $permissions = app(PermissionManagementGateway::class);
        $makeGroupUser = function (string $key, array $grants) use ($permissions, $groupA, $admin): User {
            $roleId = $permissions->saveRole(null, $key, $key, '', $grants, 'team scope test', $admin->id);
            $user = User::factory()->create();
            $permissions->assignRoles($user->id, [$roleId], 'test', $admin->id, $user->fresh()->permission_version);
            BusinessGroupMembership::query()->create([
                'business_group_id' => $groupA->id,
                'user_id' => $user->id,
                'member_role' => 'customer_service',
                'effective_from' => '2026-01-01',
                'effective_until' => null,
                'assigned_by' => $admin->id,
                'reason' => 'team scope test',
            ]);

            return $user;
        };

        // Create a customer under sameGroupAgent so customer-scoped readers see its label via visibleAgentIds().
        Customer::query()->create([
            'code' => 'SAME-GRP-CUST',
            'name' => '同组代理客户',
            'source_type' => 'agent',
            'source_agent_id' => $sameGroupAgent->id,
            'owner_id' => $admin->id,
        ]);

        // 1. Same group WITHOUT offline.agents.view, WITH customers/orders view.
        $noAgentView = $makeGroupUser('team_no_agent_view', [
            'offline.team.view' => ['group'],
            'offline.customers.view' => ['group'],
            'offline.orders.view' => ['group'],
        ]);
        $this->actingAs($noAgentView)->get(route('agents.show', $sameGroupAgent->id))->assertForbidden();
        $this->actingAs($noAgentView)->get(route('team-overview.index', ['groupId' => $groupA->id, 'month' => '2026-09']))
            ->assertOk()
            ->assertSee('同组代理商')
            ->assertDontSee('href="'.e(route('agents.show', $sameGroupAgent->id)).'"', false)
            ->assertSee('href="'.e(route('customers.index', ['businessGroupId' => $groupA->id, 'agentId' => $sameGroupAgent->id])).'"', false)
            ->assertSee(__('team.view_orders'));

        // 1b. Same group with ONLY offline.team.view (no agent/customer/order view).
        $teamOnly = $makeGroupUser('team_only_view', [
            'offline.team.view' => ['group'],
        ]);
        $this->actingAs($teamOnly)->get(route('team-overview.index', ['groupId' => $groupA->id, 'month' => '2026-09']))
            ->assertOk()
            ->assertSee(__('customers.fallback.unknown_agent'))
            ->assertDontSee('同组代理商')
            ->assertDontSee('href="'.e(route('agents.show', $sameGroupAgent->id)).'"', false)
            ->assertDontSee(__('team.view_orders'))
            ->assertDontSee(route('customers.index'), false);

        // 2. Same group WITH offline.agents.view AND 3. Cross-group moved agent in August snapshot.
        $withAgentView = $makeGroupUser('team_with_agent_view', [
            'offline.team.view' => ['group'],
            'offline.agents.view' => ['group'],
            'offline.customers.view' => ['group'],
            'offline.orders.view' => ['group'],
        ]);
        $this->actingAs($withAgentView)->get(route('team-overview.index', ['groupId' => $groupA->id, 'month' => '2026-08']))
            ->assertOk()
            ->assertSee('href="'.e(route('agents.show', $sameGroupAgent->id)).'"', false)
            ->assertSee('跨组历史代理')
            ->assertDontSee('href="'.e(route('agents.show', $movedAgent->id)).'"', false)
            ->assertDontSee('href="'.e(route('customers.index', ['businessGroupId' => $groupA->id, 'agentId' => $movedAgent->id])).'"', false);

        $snapshot = app(TeamOverviewService::class)->snapshot($groupA->id, '2026-08');
        $movedRow = collect($snapshot['selected_group']['agent_performance'])->firstWhere('id', $movedAgent->id);
        $this->assertNotNull($movedRow);
        $this->assertFalse($movedRow['can_view_agent']);
        $this->assertFalse($movedRow['can_view_customers']);
        $this->assertFalse($movedRow['can_view_orders']);
    }

    public function test_team_overview_overdue_count_matches_reminder_center_across_months_and_cs_transfer(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-30 12:00:00', 'Asia/Shanghai'));
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $groupA = BusinessGroup::query()->create(['code' => 'OVD-GRP-A', 'name' => '逾期组A', 'is_active' => true, 'created_by' => $admin->id]);
        $groupB = BusinessGroup::query()->create(['code' => 'OVD-GRP-B', 'name' => '逾期组B', 'is_active' => true, 'created_by' => $admin->id]);

        $agentA = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->firstOrFail()->id,
            'code' => 'OVD-AGT-A',
            'name' => '逾期测试代理A',
            'cooperation_status' => 'active',
        ]);
        AgentBusinessGroupAssignment::query()->create([
            'agent_id' => $agentA->id,
            'business_group_id' => $groupA->id,
            'effective_from' => '2026-01-01',
            'effective_until' => null,
            'assigned_by' => $admin->id,
            'reason' => 'overdue test',
        ]);

        $cs = User::factory()->create(['role' => UserRole::CustomerService, 'name' => '转组客服']);
        BusinessGroupMembership::query()->create([
            'business_group_id' => $groupA->id,
            'user_id' => $cs->id,
            'member_role' => 'customer_service',
            'effective_from' => '2026-01-01',
            'effective_until' => '2026-12-09',
            'assigned_by' => $admin->id,
            'reason' => 'before transfer',
        ]);
        BusinessGroupMembership::query()->create([
            'business_group_id' => $groupB->id,
            'user_id' => $cs->id,
            'member_role' => 'customer_service',
            'effective_from' => '2026-12-10',
            'effective_until' => null,
            'assigned_by' => $admin->id,
            'reason' => 'after transfer',
        ]);

        $customer = Customer::query()->create([
            'code' => 'OVD-CUST-1',
            'name' => '逾期测试客户',
            'source_type' => 'agent',
            'source_agent_id' => $agentA->id,
            'owner_id' => $cs->id,
        ]);

        $novReminder = Reminder::query()->create([
            'customer_id' => $customer->id,
            'assigned_to' => $cs->id,
            'created_by' => $admin->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => '11月到期未处理',
            'due_at' => CarbonImmutable::parse('2026-11-25 10:00:00', 'Asia/Shanghai'),
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'ovd-nov'),
        ]);
        $decReminder = Reminder::query()->create([
            'customer_id' => $customer->id,
            'assigned_to' => $cs->id,
            'created_by' => $admin->id,
            'source_type' => 'custom',
            'reminder_type' => 'custom',
            'title' => '12月到期未处理',
            'due_at' => CarbonImmutable::parse('2026-12-05 10:00:00', 'Asia/Shanghai'),
            'status' => 'pending',
            'notification_status' => 'pending',
            'dedupe_key' => hash('sha256', 'ovd-dec'),
        ]);

        $this->actingAs($admin);
        $expectedIds = [$novReminder->id, $decReminder->id];

        $teamNovA = app(TeamOverviewService::class)->snapshot($groupA->id, '2026-11')['selected_group'];
        $teamDecA = app(TeamOverviewService::class)->snapshot($groupA->id, '2026-12')['selected_group'];
        $teamDecB = app(TeamOverviewService::class)->snapshot($groupB->id, '2026-12')['selected_group'];

        $listA = app(ReminderWorkspace::class)->paginate($admin, false, null, true, $groupA->id);
        $listB = app(ReminderWorkspace::class)->paginate($admin, false, null, true, $groupB->id);

        $this->assertSame($expectedIds, $listA->getCollection()->pluck('id')->all());
        $this->assertSame([], $listB->getCollection()->pluck('id')->all());
        $this->assertSame(2, $teamNovA['overdue_reminders']);
        $this->assertSame(2, $teamDecA['overdue_reminders']);
        $this->assertSame(0, $teamDecB['overdue_reminders']);

        $this->actingAs($admin)->get(route('team-overview.index', ['groupId' => $groupA->id, 'month' => '2026-11']))
            ->assertOk()
            ->assertSee(__('team.metrics.overdue_reminders'))
            ->assertSee(__('team.attention.overdue'));
    }
}
