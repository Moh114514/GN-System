<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Report\Application\Services\GlobalSearch;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PermissionSurfaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_employee_without_business_roles_is_redirected_to_access_and_can_reach_profile(): void
    {
        $user = User::factory()->create();
        DB::table('user_business_roles')->where('user_id', $user->id)->delete();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertRedirect(route('access.index'));

        $access = $this->actingAs($user)
            ->get(route('access.index'))
            ->assertOk()
            ->assertSee(__('permissions.no_access_title'))
            ->assertSee(__('permissions.account_settings'))
            ->assertSee('href="'.route('profile.edit').'"', false);

        $this->actingAs($user)
            ->get(route('profile.edit'))
            ->assertOk();

        $content = $access->getContent();
        foreach (['online-direct-nav-group', 'offline-channel-nav-group', 'institution-nav-group', 'configuration-nav-group', 'auxiliary-nav-group'] as $testId) {
            $this->assertStringNotContainsString('data-test="'.$testId.'"', $content);
        }
        $this->assertStringNotContainsString('href="'.route('customers.index').'"', $content);
        $this->assertStringNotContainsString('href="'.route('orders.index').'"', $content);
    }

    public function test_global_search_uses_customer_scope_without_granting_orders_or_agents(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $user = User::factory()->create();
        $other = User::factory()->create();
        $permissions = app(PermissionManagementGateway::class);
        $role = $permissions->saveRole(null, 'search_customer_reader', 'search_customer_reader', '', [
            'search.global.use' => ['own'],
            'offline.customers.view' => ['own'],
        ], '建立全局搜索测试角色', $admin->id);
        $permissions->assignRoles($user->id, [$role], '分配全局搜索测试角色', $admin->id, $user->fresh()->permission_version);
        $agent = Agent::query()->create([
            'agent_type_code_id' => AgentTypeCode::query()->value('id'),
            'code' => 'SEARCH-ALPHA-AGENT',
            'name' => '搜索测试代理商',
            'cooperation_status' => 'active',
        ]);

        $visible = Customer::query()->create([
            'code' => 'SEARCH-ALPHA-OWN',
            'name' => '搜索 ALPHA 本人客户',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $user->id,
        ]);
        Customer::query()->create([
            'code' => 'SEARCH-ALPHA-OTHER',
            'name' => '搜索 ALPHA 他人客户',
            'source_type' => 'agent',
            'source_agent_id' => $agent->id,
            'owner_id' => $other->id,
        ]);

        $this->assertTrue($user->hasPermission('search.global.use'));
        $this->assertTrue($user->hasPermission('offline.customers.view'));
        $this->assertFalse($user->hasPermission('reports.query'));

        $response = $this->actingAs($user)
            ->get(route('global-search', ['q' => 'ALPHA']))
            ->assertOk()
            ->assertSee($visible->name)
            ->assertDontSee('搜索 ALPHA 他人客户')
            ->assertDontSee('aria-label="'.__('search.aria.orders_table').'"', false)
            ->assertDontSee('aria-label="'.__('search.aria.agents_table').'"', false);

        $this->assertStringNotContainsString('SEARCH-ALPHA-OTHER', $response->getContent());
        $this->assertStringNotContainsString('data-test="auxiliary-nav-group"', $response->getContent());
        $this->assertNull(app(GlobalSearch::class)->search('ALPHA', false)['agents']);
    }

    public function test_non_admin_with_settlements_view_sees_auxiliary_settlements_navigation(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $user = User::factory()->create();
        $permissions = app(PermissionManagementGateway::class);
        $role = $permissions->saveRole(null, 'settlement_viewer', '月结查看角色', '', [
            'dashboard.view' => ['own'],
            'settlements.view' => ['organization_read'],
        ], '验证非超级管理员拥有结算查看权限时可见月结中心导航', $admin->id);
        $permissions->assignRoles($user->id, [$role], '分配月结查看角色', $admin->id, $user->fresh()->permission_version);

        $response = $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-test="auxiliary-nav-group"', false)
            ->assertSee('data-test="auxiliary-settlements"', false)
            ->assertDontSee('data-test="auxiliary-reminders"', false)
            ->assertDontSee('data-test="auxiliary-reports"', false);

        $this->assertStringContainsString('href="'.route('settlements.index').'"', $response->getContent());
    }

    public function test_super_admin_can_render_role_permissions_with_configuration_back_link(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();

        $this->actingAs($admin)
            ->get(route('configuration.roles'))
            ->assertOk()
            ->assertSee(__('permissions.title'))
            ->assertSee(__('permissions.back'))
            ->assertSee('href="'.route('configuration.index').'"', false)
            ->assertSee('wire:navigate', false);
    }

    public function test_independent_permission_administrator_can_open_auth_page_without_role_template_view(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $user = User::factory()->create();
        $permissions = app(PermissionManagementGateway::class);
        $role = $permissions->saveRole(null, 'personal_permission_manager', '个人授权管理员', '', [
            'auth.permissions.assign' => ['none'],
            'config.users.view' => ['none'],
        ], '验证个人授权管理不继承角色模板查看', $admin->id);
        $permissions->assignRoles($user->id, [$role], '授予个人授权管理能力', $admin->id, $user->fresh()->permission_version);

        $this->actingAs($user)->get(route('configuration.roles'))
            ->assertOk()
            ->assertSee(__('permissions.catalog'))
            ->assertSee(__('permissions.users'))
            ->assertDontSee('wire:click="$set(\'tab\', \'roles\')"', false);
    }

    public function test_agent_and_reminder_configuration_pages_only_render_the_granted_domain(): void
    {
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $user = User::factory()->create();
        $permissions = app(PermissionManagementGateway::class);
        $role = $permissions->saveRole(null, 'limited_configuration_manager', '限定配置管理员', '', [
            'config.agent_special_rates.manage' => ['none'],
            'config.reminder_templates.manage' => ['none'],
        ], '验证配置页面按具体配置域隔离', $admin->id);
        $permissions->assignRoles($user->id, [$role], '授予有限配置能力', $admin->id, $user->fresh()->permission_version);

        $context = app(AccessContextResolver::class)->forUser($user);
        $this->assertTrue($context->allows('config.agent_special_rates.manage'));
        $this->assertFalse($context->allows('config.agent_commission_rates.manage'));

        $agentResponse = $this->actingAs($user)->get(route('agent-configuration.index'))
            ->assertOk()
            ->assertSee(__('config.agent.override_heading'));
        $this->assertStringNotContainsString(
            '<h3 class="font-semibold">'.e(__('config.agent.rate_heading')).'</h3>',
            $agentResponse->getContent(),
        );
        $agentResponse->assertDontSee(__('config.agent.type_heading'));

        $this->actingAs($user)->get(route('reminder-configuration.index'))
            ->assertOk()
            ->assertSee(__('reminders.configuration.global_templates'))
            ->assertDontSee(__('reminders.configuration.new_rule'))
            ->assertDontSee(__('reminders.configuration.configured_rules'));
    }
}
