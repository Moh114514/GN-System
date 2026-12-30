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
}
