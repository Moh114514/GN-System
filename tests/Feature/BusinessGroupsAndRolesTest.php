<?php

namespace Tests\Feature;

use App\Infrastructure\Time\BusinessClock;
use App\Models\User;
use App\Modules\Agent\Application\Contracts\AgentBusinessGroupAssignmentGateway;
use App\Modules\Agent\Infrastructure\Models\Agent;
use App\Modules\Agent\Infrastructure\Models\AgentBusinessGroupAssignment;
use App\Modules\Agent\Infrastructure\Models\AgentTypeCode;
use App\Modules\Audit\Application\Contracts\AuditRecorder;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\BusinessGroupManagementGateway;
use App\Modules\Auth\Application\Contracts\BusinessGroupMembershipReader;
use App\Modules\Auth\Application\Contracts\InternalUserReferenceReader;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Application\Contracts\UserManagementGateway;
use App\Modules\Auth\Domain\UserRole;
use App\Modules\Auth\Infrastructure\Models\BusinessGroupMembership;
use App\Modules\Config\Application\Services\ConfigurationUserCoordinator;
use App\Modules\Config\Infrastructure\Models\Institution;
use App\Modules\Config\Presentation\Livewire\UserManagement;
use App\Modules\Customer\Infrastructure\Models\Customer;
use App\Modules\Order\Infrastructure\Models\Order;
use Carbon\CarbonImmutable;
use Database\Seeders\PhaseTwoReferenceDataSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class BusinessGroupsAndRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_role_compatibility_backfills_and_keeps_super_admin_semantics(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $customerService = User::factory()->create();

        $this->assertSame(UserRole::SuperAdmin, $admin->fresh()->roleValue());
        $this->assertTrue($admin->fresh()->isSuperAdmin());
        $this->assertSame(UserRole::CustomerService, $customerService->fresh()->roleValue());
        $this->assertFalse($customerService->fresh()->canManageConfiguration());
    }

    public function test_system_identity_changes_are_restricted_to_super_admins(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $employee = User::factory()->create(['role' => UserRole::CustomerService]);
        $users = app(UserManagementGateway::class);

        $users->setSystemIdentity($employee->id, 'operations_director', $admin->id, null);

        $this->assertSame('operations_director', $employee->fresh()->system_role);
        $this->assertDatabaseMissing('user_business_roles', ['user_id' => $employee->id]);

        $director = User::factory()->create(['role' => UserRole::OperationsDirector]);
        try {
            $users->setSystemIdentity($director->id, null, $director->id, null);
            $this->fail('A non-super administrator must not modify their own system identity.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        try {
            $users->setSystemIdentity($director->id, null, $employee->id, null);
            $this->fail('An operations director must not modify another operations director system identity.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame('operations_director', $director->fresh()->system_role);
    }

    public function test_business_group_memberships_enforce_one_bd_per_group_and_one_group_per_user(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $firstBd = User::factory()->create(['role' => UserRole::BdManager]);
        $secondBd = User::factory()->create(['role' => UserRole::BdManager]);
        $group = app(BusinessGroupManagementGateway::class)->create('NORTH', '北区业务组', $admin->id, null);
        $gateway = app(BusinessGroupManagementGateway::class);

        $gateway->assignMember($group['id'], $firstBd->id, '2026-08-01', null, '初始配置', $admin->id, null);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('同一业务组的有效 BD 经理期间不能重叠。');
        $gateway->assignMember($group['id'], $secondBd->id, '2026-08-15', null, '重复配置', $admin->id, null);
    }

    public function test_business_group_membership_rejects_overlapping_group_for_same_user_and_inactive_user(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $user = User::factory()->create();
        $inactive = User::factory()->create(['is_active' => false]);
        $this->actingAs($admin);
        $gateway = app(BusinessGroupManagementGateway::class);
        $first = $gateway->create('NORTH', '北区业务组', $admin->id, null);
        $second = $gateway->create('SOUTH', '南区业务组', $admin->id, null);

        $gateway->assignMember($first['id'], $user->id, '2026-08-01', '2026-09-01', '初始配置', $admin->id, null);

        try {
            $gateway->assignMember($second['id'], $user->id, '2026-09-01', null, '重复配置', $admin->id, null);
            $this->fail('Expected overlapping user membership to be rejected.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('同一用户的有效业务组期间不能重叠。', $exception->getMessage());
            foreach ([$user->name, '北区业务组', __('config.user_management.roles.customer_service'), '2026-08-01', '2026-09-01', '2026-09-02'] as $detail) {
                $this->assertStringContainsString($detail, $exception->getMessage());
            }
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('停用用户不能成为新成员。');
        $gateway->assignMember($second['id'], $inactive->id, '2026-08-01', null, '停用账号', $admin->id, null);
    }

    public function test_membership_role_is_derived_and_pending_invitation_can_be_preconfigured(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $pending = User::factory()->create([
            'name' => '待接受客服',
            'role' => UserRole::CustomerService,
            'invitation_status' => 'sent',
        ]);
        $group = app(BusinessGroupManagementGateway::class)->create('PRECONFIG', '预配置业务组', $admin->id, null);
        $gateway = app(BusinessGroupManagementGateway::class);

        $gateway->assignMember($group['id'], $pending->id, '2026-08-24', null, '邀请发送后提前配置', $admin->id, null);

        $this->assertDatabaseHas('business_group_memberships', [
            'business_group_id' => $group['id'],
            'user_id' => $pending->id,
        ]);
        $this->assertDatabaseHas('business_group_membership_roles', ['business_group_id' => $group['id'], 'role_key' => 'customer_service']);
        $this->assertEmpty(array_filter(
            app(InternalUserReferenceReader::class)->eligibleUsers(),
            static fn (array $user): bool => (int) $user['id'] === (int) $pending->id,
        ));
        $this->assertNotContains(
            $pending->id,
            app(BusinessGroupMembershipReader::class)->activeCustomerServiceUserIds([$group['id']], '2026-08-24'),
        );
        $context = app(AccessContextResolver::class)->forUser($pending);
        $this->assertSame([], $context->businessGroupIds);
        $this->assertSame([], $context->agentIds);

        $pending->update(['invitation_status' => 'accepted']);
        $this->assertContains(
            $pending->id,
            array_column(app(InternalUserReferenceReader::class)->eligibleUsers(), 'id'),
        );
        $this->assertContains(
            $pending->id,
            app(BusinessGroupMembershipReader::class)->activeCustomerServiceUserIds([$group['id']], '2026-08-24'),
        );
    }

    public function test_membership_form_hides_redundant_user_role_control_and_shows_pending_configuration_candidate(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $pending = User::factory()->create([
            'name' => '待接受 BD',
            'role' => UserRole::BdManager,
            'invitation_status' => 'sent',
        ]);

        $this->actingAs($admin)
            ->get(route('configuration.users-and-notifications'))
            ->assertOk()
            ->assertSee($pending->name)
            ->assertDontSee('当前角色');
    }

    public function test_member_candidates_include_current_users_and_configuration_uses_business_clock(): void
    {
        config([
            'app.deployment_environment' => 'testing',
            'app.time_travel_enabled' => true,
        ]);
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $user = User::factory()->create(['name' => '当前组内客服']);
        $group = app(BusinessGroupManagementGateway::class)->create('NORTH', '北区业务组', $admin->id, null);
        app(BusinessGroupManagementGateway::class)->assignMember(
            $group['id'],
            $user->id,
            '2026-08-01',
            null,
            '初始配置',
            $admin->id,
            null,
        );
        $type = AgentTypeCode::query()->create(['code' => 'CLK', 'name' => '时钟测试代理', 'is_system' => false, 'is_active' => true]);
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'CLK-001',
            'name' => '时钟测试代理商',
            'cooperation_status' => 'active',
        ]);
        app(AgentBusinessGroupAssignmentGateway::class)->assign(
            $agent->id,
            $group['id'],
            '2026-08-01',
            '2026-09-30',
            '时钟测试',
            $admin->id,
            null,
        );

        app(BusinessClock::class)->set(CarbonImmutable::parse('2026-10-01 09:00:00', 'Asia/Shanghai'), $admin->id);

        $candidates = app(BusinessGroupManagementGateway::class)->memberCandidates();
        $candidate = collect($candidates)->firstWhere('id', $user->id);

        $this->assertNotNull($candidate);
        $this->assertSame('NORTH', $candidate['current_group_code']);
        $this->assertCount(0, app(BusinessGroupManagementGateway::class)->unassignedUsers());
        $this->assertCount(1, app(AgentBusinessGroupAssignmentGateway::class)->unassignedAgents());

        $this->actingAs($admin)
            ->get(route('configuration.users-and-notifications'))
            ->assertOk()
            ->assertSee('当前组内客服')
            ->assertSee('当前：NORTH');

        Livewire::test(UserManagement::class)
            ->assertSet('membershipEffectiveFrom', '2026-10-01')
            ->assertSet('assignmentEffectiveFrom', '2026-10-01');
    }

    public function test_configuration_can_end_open_membership_and_agent_assignment(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $user = User::factory()->create();
        $group = app(BusinessGroupManagementGateway::class)->create('NORTH', '北区业务组', $admin->id, null);
        app(BusinessGroupManagementGateway::class)->assignMember($group['id'], $user->id, '2026-08-01', null, '初始配置', $admin->id, null);
        $membership = BusinessGroupMembership::query()->where('user_id', $user->id)->firstOrFail();

        $type = AgentTypeCode::query()->create(['code' => 'END', 'name' => '结束测试代理', 'is_system' => false, 'is_active' => true]);
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'END-001',
            'name' => '结束测试代理商',
            'cooperation_status' => 'active',
        ]);
        app(AgentBusinessGroupAssignmentGateway::class)->assign($agent->id, $group['id'], '2026-08-01', null, '初始配置', $admin->id, null);
        $assignment = AgentBusinessGroupAssignment::query()->where('agent_id', $agent->id)->firstOrFail();

        $this->actingAs($admin);
        Livewire::test(UserManagement::class)
            ->assertSee(__('config.user_management.actions.end_membership'))
            ->assertSee(__('config.user_management.actions.end_assignment'))
            ->call('beginMembershipEnd', $membership->id)
            ->set('membershipEndDate', '2026-08-31')
            ->set('membershipEndReason', '转组')
            ->call('endMembership')
            ->assertHasNoErrors()
            ->call('beginAssignmentEnd', $assignment->id)
            ->set('assignmentEndDate', '2026-08-31')
            ->set('assignmentEndReason', '转组')
            ->call('endAssignment')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('business_group_memberships', [
            'id' => $membership->id,
            'effective_until' => '2026-08-31',
        ]);
        $this->assertDatabaseHas('agent_business_group_assignments', [
            'id' => $assignment->id,
            'effective_until' => '2026-08-31',
        ]);
    }

    public function test_agent_business_group_assignment_rejects_overlapping_periods_and_reports_unmapped_agents(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin);
        $type = AgentTypeCode::query()->create(['code' => 'UAT', 'name' => 'UAT代理', 'is_system' => false, 'is_active' => true]);
        $agent = Agent::query()->create([
            'agent_type_code_id' => $type->id,
            'code' => 'UAT-001',
            'name' => 'UAT代理商',
            'cooperation_status' => 'active',
        ]);
        $group = app(BusinessGroupManagementGateway::class)->create('NORTH', '北区业务组', $admin->id, null);
        $gateway = app(AgentBusinessGroupAssignmentGateway::class);

        $gateway->assign($agent->id, $group['id'], '2026-08-01', '2026-08-31', '初始配置', $admin->id, null);
        $this->assertCount(1, $gateway->unassignedAgents('2026-09-01'));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('同一代理商的有效业务组归属期间不能重叠。');
        $gateway->assign($agent->id, $group['id'], '2026-08-15', null, '重复配置', $admin->id, null);
    }

    public function test_business_group_can_be_renamed_viewed_and_have_bd_replaced_without_moving_other_members(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $oldBd = User::factory()->create(['name' => '原BD', 'role' => UserRole::BdManager]);
        $newBd = User::factory()->create(['name' => '新BD', 'role' => UserRole::BdManager]);
        $customerService = User::factory()->create(['name' => '组内客服', 'role' => UserRole::CustomerService]);
        $group = app(BusinessGroupManagementGateway::class)->create('NORTH', '北区业务组', $admin->id, null);
        $groups = app(BusinessGroupManagementGateway::class);
        $groups->assignMember($group['id'], $oldBd->id, '2026-08-01', null, '初始BD', $admin->id, null);
        $groups->assignMember($group['id'], $customerService->id, '2026-08-01', null, '初始客服', $admin->id, null);

        app(ConfigurationUserCoordinator::class)
            ->updateBusinessGroupName($group['id'], '北区重点业务组', $admin->id, null);
        $groups->replaceBd($group['id'], $newBd->id, '2026-09-01', '人员调整', $admin->id, null);

        $this->assertDatabaseHas('business_groups', ['id' => $group['id'], 'code' => 'NORTH', 'name' => '北区重点业务组']);
        $this->assertDatabaseHas('business_group_memberships', ['business_group_id' => $group['id'], 'user_id' => $oldBd->id, 'effective_until' => '2026-08-31']);
        $this->assertDatabaseHas('business_group_memberships', ['business_group_id' => $group['id'], 'user_id' => $newBd->id, 'effective_from' => '2026-09-01']);
        $this->assertDatabaseHas('business_group_memberships', ['business_group_id' => $group['id'], 'user_id' => $customerService->id, 'effective_until' => null]);

        $this->assertDatabaseHas('business_group_membership_roles', ['business_group_id' => $group['id'], 'role_key' => 'bd_manager', 'effective_from' => '2026-09-01']);
        $details = app(ConfigurationUserCoordinator::class)->businessGroupDetails($group['id']);
        $this->assertSame('北区重点业务组', $details['group']['name']);
        $this->assertCount(3, $details['memberships']);

        $this->actingAs($admin)
            ->get(route('configuration.users-and-notifications'))
            ->assertOk()
            ->assertSee('查看')
            ->assertSee('编辑名称')
            ->assertSee('更换BD')
            ->assertSee('停用/解散');
    }

    public function test_business_group_deactivation_requires_agents_to_be_handled_and_preserves_history(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $group = app(BusinessGroupManagementGateway::class)->create('CLOSE', '待停用业务组', $admin->id, null);
        $customerService = User::factory()->create(['role' => UserRole::CustomerService]);
        app(BusinessGroupManagementGateway::class)->assignMember($group['id'], $customerService->id, '2026-08-01', null, '初始客服', $admin->id, null);
        $type = AgentTypeCode::query()->create(['code' => 'CLS', 'name' => '停用测试代理', 'is_system' => false, 'is_active' => true]);
        $agent = Agent::query()->create(['agent_type_code_id' => $type->id, 'code' => 'CLS-001', 'name' => '待处理代理商', 'cooperation_status' => 'active']);
        $assignmentGateway = app(AgentBusinessGroupAssignmentGateway::class);
        $assignmentGateway->assign($agent->id, $group['id'], '2026-08-01', null, '初始归属', $admin->id, null);

        $coordinator = app(ConfigurationUserCoordinator::class);
        try {
            $coordinator->deactivateBusinessGroup($group['id'], '业务终止', $admin->id, null);
            $this->fail('A group with a current agent assignment must not be deactivated.');
        } catch (DomainException $exception) {
            $this->assertSame('该业务组仍有当前代理商归属，请先结束或转移代理商归属。', $exception->getMessage());
        }

        $assignment = AgentBusinessGroupAssignment::query()->where('agent_id', $agent->id)->firstOrFail();
        $endDate = CarbonImmutable::now()->subDay()->toDateString();
        $assignmentGateway->endAssignment($assignment->id, $endDate, '业务终止', $admin->id, null);
        $coordinator->deactivateBusinessGroup($group['id'], '业务终止', $admin->id, null);

        $this->assertDatabaseHas('business_groups', ['id' => $group['id'], 'is_active' => false]);
        $this->assertDatabaseHas('agent_business_group_assignments', ['id' => $assignment->id, 'effective_until' => $endDate]);
        $this->assertDatabaseHas('business_group_memberships', ['business_group_id' => $group['id'], 'user_id' => $customerService->id, 'effective_until' => $endDate]);
    }

    public function test_deactivation_previews_and_cancels_future_memberships_and_releases_today(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $groups = app(BusinessGroupManagementGateway::class);
        $source = $groups->create('OLD-G', '即将停用', $admin->id, null)['id'];
        $target = $groups->create('NEW-G', '接收成员', $admin->id, null)['id'];
        [$current, $sameDay, $future] = User::factory()->count(3)->create(['role' => UserRole::CustomerService])->all();
        foreach ([[$current, '2026-12-01'], [$sameDay, '2026-12-10'], [$future, '2026-12-11']] as [$user, $from]) {
            $groups->assignMember($source, $user->id, $from, null, '原归属', $admin->id, null);
        }
        $preview = $groups->deactivationPreview($source, $admin->id);
        $this->assertSame(2, $preview['service_count']);
        $this->assertSame($future->id, $preview['future_memberships'][0]['user_id']);
        try {
            $groups->deactivate($source, '停用原因', $admin->id, null);
            $this->fail('Expected confirmation requirement');
        } catch (DomainException $exception) {
            $this->assertSame(__('auth.errors.business_group_confirm_future'), $exception->getMessage());
        }
        $groups->deactivate($source, '确认停用', $admin->id, null, true);
        $this->assertDatabaseHas('business_group_memberships', ['user_id' => $current->id, 'business_group_id' => $source, 'effective_until' => '2026-12-09']);
        foreach ([$sameDay, $future] as $user) {
            $record = BusinessGroupMembership::withoutGlobalScope('not_cancelled')->where('user_id', $user->id)->sole();
            $this->assertNotNull($record->getAttribute('cancelled_at'));
            $this->assertDatabaseHas('business_group_membership_roles', ['membership_id' => $record->id, 'cancelled_by' => $admin->id]);
            $this->assertSame([], app(AccessContextResolver::class)->forUserId($user->id)->businessGroupIds);
        }
        $groups->assignMember($target, $sameDay->id, '2026-12-10', null, '立即重配', $admin->id, null);
        $this->assertSame([$target], app(AccessContextResolver::class)->forUserId($sameDay->id)->businessGroupIds);
    }

    public function test_future_membership_period_can_be_edited_and_cancelled_and_today_transfer_preserves_roles(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $groups = app(BusinessGroupManagementGateway::class);
        $source = $groups->create('TR-S', '原业务组', $admin->id, null)['id'];
        $target = $groups->create('TR-T', '新业务组', $admin->id, null)['id'];
        $user = User::factory()->create(['role' => UserRole::CustomerService]);
        $groups->assignMember($source, $user->id, '2026-12-15', null, '未来归属', $admin->id, null);
        $record = BusinessGroupMembership::query()->where('user_id', $user->id)->sole();
        $groups->updateMembershipPeriod($record->id, '2026-12-16', '2026-12-31', '编辑开始与结束', $admin->id, null);
        $this->assertDatabaseHas('business_group_membership_roles', ['membership_id' => $record->id, 'effective_from' => '2026-12-16', 'effective_until' => '2026-12-31']);
        $groups->cancelMembership($record->id, '撤销未来归属', $admin->id, null);
        $this->assertDatabaseHas('business_group_memberships', ['id' => $record->id, 'cancelled_by' => $admin->id]);
        $groups->assignMember($source, $user->id, '2026-12-10', null, '今日生效', $admin->id, null);
        $fresh = BusinessGroupMembership::query()->where('user_id', $user->id)->sole();
        $groups->transferMember($fresh->id, $target, '2026-12-10', '今日调动', $admin->id, null);
        $this->assertDatabaseHas('business_group_memberships', ['id' => $fresh->id, 'cancelled_by' => $admin->id]);
        $this->assertDatabaseHas('business_group_membership_roles', ['membership_id' => $fresh->id, 'cancelled_by' => $admin->id]);
        $this->assertSame([$target], app(AccessContextResolver::class)->forUserId($user->id)->businessGroupIds);
        $this->assertDatabaseHas('activity_log', ['event' => 'member_transferred', 'causer_id' => $admin->id]);
    }

    public function test_future_agent_assignment_blocks_deactivation_until_cancelled_and_can_be_reallocated(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $groups = app(BusinessGroupManagementGateway::class);
        $source = $groups->create('AG-S', '预约代理业务组', $admin->id, null)['id'];
        $target = $groups->create('AG-T', '接收代理业务组', $admin->id, null)['id'];
        $type = AgentTypeCode::query()->create(['code' => 'FTR', 'name' => '未来代理类型', 'is_active' => true]);
        $agent = Agent::query()->create(['agent_type_code_id' => $type->id, 'code' => 'FTR-001', 'name' => '未来待调动代理']);
        $assignments = app(AgentBusinessGroupAssignmentGateway::class);
        $assignments->assign($agent->id, $source, '2026-12-15', null, '未来分配', $admin->id, null);
        $assignment = AgentBusinessGroupAssignment::query()->where('agent_id', $agent->id)->sole();
        $this->assertSame($assignment->id, $groups->deactivationPreview($source, $admin->id)['future_assignments'][0]['id']);
        try {
            $groups->deactivate($source, '尝试停用', $admin->id, null);
            $this->fail('Future agent assignment must block deactivation');
        } catch (DomainException $exception) {
            $this->assertSame(__('auth.errors.business_group_agents_must_be_reassigned'), $exception->getMessage());
        }
        $assignments->cancelAssignment($assignment->id, '改配代理商', $admin->id, null);
        $assignments->assign($agent->id, $target, '2026-12-15', null, '转到新组', $admin->id, null);
        $groups->deactivate($source, '确认停用', $admin->id, null);
        $this->assertDatabaseHas('agent_business_group_assignments', ['id' => $assignment->id, 'cancelled_by' => $admin->id]);
        $this->assertSame($target, AgentBusinessGroupAssignment::query()->where('agent_id', $agent->id)->sole()->business_group_id);
    }

    public function test_historical_correction_requires_super_admin_and_preserves_attributed_order_snapshot(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->create();
        $director = User::factory()->create(['role' => UserRole::OperationsDirector]);
        $user = User::factory()->create(['role' => UserRole::CustomerService]);
        $this->actingAs($admin);
        $groups = app(BusinessGroupManagementGateway::class);
        $group = $groups->create('HIST', '历史业务组', $admin->id, null)['id'];
        $groups->assignMember($group, $user->id, '2026-11-01', '2026-11-20', '历史配置', $admin->id, null);
        $record = BusinessGroupMembership::query()->where('user_id', $user->id)->sole();
        try {
            $groups->updateMembershipPeriod($record->id, '2026-11-02', '2026-11-20', '历史纠错', $director->id, null);
            $this->fail('Director may not correct ended membership');
        } catch (DomainException $exception) {
            $this->assertSame(__('auth.errors.business_group_history_requires_super_admin'), $exception->getMessage());
        }
        $groups->updateMembershipPeriod($record->id, '2026-11-02', '2026-11-20', '授权纠错', $admin->id, null);
        $type = AgentTypeCode::query()->firstOrFail();
        $agent = Agent::query()->create(['agent_type_code_id' => $type->id, 'code' => 'HIST-AG', 'name' => '历史代理商']);
        $customer = Customer::query()->create(['name' => '历史归属客户', 'code' => 'HIST-001', 'source_agent_id' => $agent->id]);
        $institution = Institution::query()->firstOrFail();
        $snapshot = ['business_group' => ['business_group_id' => $group, 'bd_manager' => ['membership_id' => $record->id]]];
        $order = Order::query()->create([
            'customer_id' => $customer->id, 'institution_id' => $institution->id, 'agent_id' => $agent->id, 'project_name' => '历史订单', 'amount_krw' => 10000,
            'status' => 'completed', 'owner_id' => $user->id, 'occurred_on' => '2026-11-10', 'business_attribution_snapshot' => $snapshot,
        ]);
        $persistedSnapshot = $order->refresh()->business_attribution_snapshot;
        try {
            $groups->updateMembershipPeriod($record->id, '2026-11-11', '2026-11-20', '涉及历史订单', $admin->id, null);
            $this->fail('Historical snapshot must block the ordinary correction workflow');
        } catch (DomainException $exception) {
            $this->assertSame(__('auth.errors.business_group_history_locked'), $exception->getMessage());
        }
        $this->assertSame($persistedSnapshot, $order->fresh()->business_attribution_snapshot);
        $this->assertSame('2026-11-02', $record->fresh()->effective_from->toDateString());
    }

    public function test_transfer_truncates_source_and_fully_rolls_back_on_audit_failure(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin);
        $groups = app(BusinessGroupManagementGateway::class);
        $source = $groups->create('AF-S', '转出业务组', $admin->id, null)['id'];
        $target = $groups->create('AF-T', '转入业务组', $admin->id, null)['id'];
        $user = User::factory()->create(['role' => UserRole::CustomerService]);
        $groups->assignMember($source, $user->id, '2026-12-01', null, '原始归属', $admin->id, null);
        $record = BusinessGroupMembership::query()->where('user_id', $user->id)->sole();
        $audit = app(AuditRecorder::class);
        $this->mock(AuditRecorder::class, function ($mock): void {
            $mock->shouldReceive('record')->once()->andThrow(new \RuntimeException('audit unavailable'));
        });
        try {
            app(BusinessGroupManagementGateway::class)->transferMember($record->id, $target, '2026-12-10', '原子调动', $admin->id, null);
            $this->fail('Audit failure should abort transfer');
        } catch (\RuntimeException $exception) {
            $this->assertSame('audit unavailable', $exception->getMessage());
        }
        $this->assertNull($record->fresh()->effective_until);
        $this->assertNull($record->positions()->sole()->effective_until);
        $this->assertDatabaseMissing('business_group_memberships', ['business_group_id' => $target, 'user_id' => $user->id]);
        $this->app->instance(AuditRecorder::class, $audit);
        app(BusinessGroupManagementGateway::class)->transferMember($record->id, $target, '2026-12-10', '重新调动', $admin->id, null);
        $this->assertSame('2026-12-09', $record->fresh()->effective_until->toDateString());
        $this->assertSame('2026-12-09', $record->positions()->sole()->effective_until->toDateString());
        $this->assertSame([$target], app(AccessContextResolver::class)->forUserId($user->id)->businessGroupIds);
    }

    public function test_postgres_rejects_a_live_position_under_a_cancelled_membership(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
        $admin = User::factory()->superAdmin()->create();
        $user = User::factory()->create(['role' => UserRole::CustomerService]);
        $groups = app(BusinessGroupManagementGateway::class);
        $group = $groups->create('PG-C', '约束业务组', $admin->id, null)['id'];
        $groups->assignMember($group, $user->id, '2026-12-15', null, '初始配置', $admin->id, null);
        $record = BusinessGroupMembership::query()->where('user_id', $user->id)->sole();
        $groups->cancelMembership($record->id, '撤销测试', $admin->id, null);
        try {
            DB::transaction(function () use ($record, $group): void {
                $record->positions()->create(['business_group_id' => $group, 'role_key' => 'customer_service',
                    'effective_from' => '2026-12-15', 'reason' => '错误地重建岗位']);
                DB::statement('SET CONSTRAINTS membership_role_period_check IMMEDIATE');
            });
            $this->fail('A cancelled parent must reject a newly active child role.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->getCode());
        }
        $this->assertSame(0, $record->positions()->count());
    }

    public function test_operations_director_can_truncate_a_current_membership_to_yesterday_even_with_attributed_orders(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->create();
        $director = User::factory()->create(['role' => UserRole::OperationsDirector]);
        $user = User::factory()->create(['role' => UserRole::CustomerService]);
        $groups = app(BusinessGroupManagementGateway::class);
        $group = $groups->create('TRUNC', '截断业务组', $admin->id, null)['id'];
        $groups->assignMember($group, $user->id, '2026-12-01', null, '当前归属', $admin->id, null);
        $record = BusinessGroupMembership::query()->where('user_id', $user->id)->sole();
        $order = $this->attributedOrderForGroup($group, $user, '2026-12-05', $record->id);

        $groups->endMembership($record->id, '2026-12-09', '本月结束合作', $director->id, null);

        $this->assertSame('2026-12-09', $record->fresh()->effective_until?->toDateString());
        $this->assertSame('2026-12-09', $record->positions()->sole()->effective_until?->toDateString());
        $snapshot = $order->fresh()->business_attribution_snapshot;
        $this->assertSame($group, $snapshot['business_group']['business_group_id']);
        $this->assertSame($record->id, $snapshot['business_group']['bd_manager']['membership_id']);
    }

    public function test_history_lock_only_covers_the_changed_sub_interval(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
        $this->seed(PhaseTwoReferenceDataSeeder::class);
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin);
        $groups = app(BusinessGroupManagementGateway::class);

        $trimmedGroup = $groups->create('HIST-A', '裁切命中', $admin->id, null)['id'];
        $trimmedUser = User::factory()->create(['role' => UserRole::CustomerService]);
        $groups->assignMember($trimmedGroup, $trimmedUser->id, '2026-12-01', '2026-12-08', '历史归属', $admin->id, null);
        $trimmedRecord = BusinessGroupMembership::query()->where('user_id', $trimmedUser->id)->sole();
        $this->attributedOrderForGroup($trimmedGroup, $trimmedUser, '2026-12-06', $trimmedRecord->id);
        try {
            $groups->updateMembershipPeriod($trimmedRecord->id, '2026-12-01', '2026-12-04', '裁到晚一点之前', $admin->id, null);
            $this->fail('Trimming a sub-interval that contains attributed orders must be blocked.');
        } catch (DomainException $exception) {
            $this->assertSame(__('auth.errors.business_group_history_locked'), $exception->getMessage());
        }
        $this->assertSame('2026-12-08', $trimmedRecord->fresh()->effective_until?->toDateString());

        $untouchedGroup = $groups->create('HIST-B', '裁切未命中', $admin->id, null)['id'];
        $untouchedUser = User::factory()->create(['role' => UserRole::CustomerService]);
        $groups->assignMember($untouchedGroup, $untouchedUser->id, '2026-12-01', '2026-12-08', '历史归属', $admin->id, null);
        $untouchedRecord = BusinessGroupMembership::query()->where('user_id', $untouchedUser->id)->sole();
        $this->attributedOrderForGroup($untouchedGroup, $untouchedUser, '2026-12-06', $untouchedRecord->id);
        $groups->updateMembershipPeriod($untouchedRecord->id, '2026-12-02', '2026-12-08', '仅调整开始日期', $admin->id, null);

        $this->assertSame('2026-12-02', $untouchedRecord->fresh()->effective_from->toDateString());
        $this->assertSame('2026-12-08', $untouchedRecord->fresh()->effective_until?->toDateString());
    }

    public function test_group_member_lifecycle_actions_require_the_matching_permission(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
        $admin = User::factory()->superAdmin()->create();
        $groups = app(BusinessGroupManagementGateway::class);
        $group = $groups->create('PERM', '权限业务组', $admin->id, null)['id'];
        $user = User::factory()->create(['role' => UserRole::CustomerService]);
        $groups->assignMember($group, $user->id, '2026-12-20', null, '待生效归属', $admin->id, null);
        $record = BusinessGroupMembership::query()->where('user_id', $user->id)->sole();
        $type = AgentTypeCode::query()->create(['code' => 'PRM', 'name' => '权限测试代理', 'is_system' => false, 'is_active' => true]);
        $agent = Agent::query()->create(['agent_type_code_id' => $type->id, 'code' => 'PRM-001', 'name' => '权限测试代理商']);
        app(AgentBusinessGroupAssignmentGateway::class)->assign($agent->id, $group, '2026-12-20', null, '待生效代理商归属', $admin->id, null);
        $assignment = AgentBusinessGroupAssignment::query()->where('agent_id', $agent->id)->sole();
        $plain = User::factory()->create();

        $this->assertDenied(fn () => $groups->cancelMembership($record->id, '越权撤销', $plain->id, null));
        $this->assertDenied(fn () => $groups->updateMembershipPeriod($record->id, '2026-12-20', '2026-12-31', '越权编辑', $plain->id, null));
        $this->assertDenied(fn () => app(AgentBusinessGroupAssignmentGateway::class)->cancelAssignment($assignment->id, '越权撤销', $plain->id, null));

        $permissions = app(PermissionManagementGateway::class);
        $delegatedRole = $permissions->saveRole(
            null, 'delegated_group_viewer', 'delegated_group_viewer', '', ['config.business_groups.view' => ['none']], '仅授予查看能力', $admin->id,
        );
        $manager = User::factory()->create();
        $permissions->assignRoles($manager->id, [$delegatedRole], '授予业务组查看', $admin->id, $manager->fresh()->permission_version);
        $permissions->setDelegation($manager->id, [
            'permission_scopes' => ['config.business_groups.view' => ['none']],
            'business_group_ids' => [$group],
            'user_ids' => [$user->id],
            'role_ids' => [],
        ], '仅限本组查看', $admin->id, $manager->fresh()->permission_version);
        $this->assertDenied(fn () => $groups->transferMember($record->id, $group, '2026-12-20', '越权转组', $manager->id, null));
        $this->assertDenied(fn () => $groups->cancelMembership($record->id, '越权撤销', $manager->id, null));
    }

    public function test_user_management_lifecycle_panels_preview_confirm_and_execute_member_actions(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $groups = app(BusinessGroupManagementGateway::class);
        $source = $groups->create('UI-S', '界面原组', $admin->id, null)['id'];
        $target = $groups->create('UI-T', '界面目标组', $admin->id, null)['id'];
        $future = User::factory()->create(['role' => UserRole::CustomerService]);
        $current = User::factory()->create(['role' => UserRole::CustomerService]);
        $groups->assignMember($source, $future->id, '2026-12-20', null, '待生效归属', $admin->id, null);
        $groups->assignMember($target, $current->id, '2026-12-01', null, '当前归属', $admin->id, null);
        $futureRecord = BusinessGroupMembership::query()->where('user_id', $future->id)->sole();
        $currentRecord = BusinessGroupMembership::query()->where('user_id', $current->id)->sole();

        Livewire::test(UserManagement::class)
            ->assertSee(__('config.user_management.actions.deactivate_business_group'))
            ->call('beginBusinessGroupDeactivation', $source)
            ->assertSee($future->name)
            ->assertSee(__('config.user_management.lifecycle.confirm_future'))
            ->call('beginLifecycle', 'cancel_member', $futureRecord->id)
            ->assertSee($future->name)
            ->assertSee(__('config.user_management.lifecycle.cancel_member'))
            ->set('lifecycleReason', '界面撤销待生效归属')
            ->call('saveLifecycle')
            ->assertHasNoErrors();

        $this->assertNotNull($futureRecord->fresh()->getAttribute('cancelled_at'));

        Livewire::test(UserManagement::class)
            ->call('beginLifecycle', 'edit', $currentRecord->id)
            ->assertSee($current->name)
            ->set('lifecycleUntil', '2026-12-31')
            ->set('lifecycleReason', '调整结束日期')
            ->call('saveLifecycle')
            ->assertHasNoErrors();

        $this->assertSame('2026-12-31', $currentRecord->fresh()->effective_until?->toDateString());

        Livewire::test(UserManagement::class)
            ->call('beginLifecycle', 'transfer', $currentRecord->id)
            ->set('lifecycleTarget', (string) $source)
            ->set('lifecycleReason', '今日跨组转移')
            ->call('saveLifecycle')
            ->assertHasNoErrors();

        $this->assertSame(
            [$source],
            app(AccessContextResolver::class)->forUserId($current->id)->businessGroupIds,
        );
    }

    public function test_deactivation_button_is_hidden_without_the_deactivate_permission(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $groups = app(BusinessGroupManagementGateway::class);
        $group = $groups->create('BTN', '按钮业务组', $admin->id, null)['id'];
        $permissions = app(PermissionManagementGateway::class);
        $viewerRole = $permissions->saveRole(null, 'group_viewer_only', 'group_viewer_only', '', ['config.business_groups.view' => ['none']], '仅查看业务组', $admin->id);
        $viewer = User::factory()->withTwoFactor()->create();
        $permissions->assignRoles($viewer->id, [$viewerRole], '仅查看业务组', $admin->id, $viewer->fresh()->permission_version);
        $permissions->setDelegation($viewer->id, [
            'permission_scopes' => ['config.business_groups.view' => ['none']],
            'business_group_ids' => [$group],
            'user_ids' => [],
            'role_ids' => [],
        ], '仅限查看本组', $admin->id, $viewer->fresh()->permission_version);

        $this->actingAs($viewer);
        $this->assertFalse($viewer->fresh()->hasPermission('config.business_groups.deactivate'));
        $this->assertTrue($viewer->fresh()->hasPermission('config.business_groups.view'));
        Livewire::test(UserManagement::class)
            ->assertOk()
            ->assertSee(__('config.user_management.actions.view_business_group'))
            ->assertDontSee(__('config.user_management.actions.deactivate_business_group'));

        $component = Livewire::test(UserManagement::class);
        try {
            $component->call('beginBusinessGroupDeactivation', $group);
        } catch (AuthorizationException|HttpException $exception) {
            $this->assertInstanceOf(\Exception::class, $exception);

            return;
        }
        $this->assertNull($component->get('deactivatingBusinessGroupId'), 'Deactivation must not start without permission.');
    }

    private function attributedOrderForGroup(int $groupId, User $owner, string $occurredOn, int $membershipId): Order
    {
        $agent = Agent::query()->firstOrCreate(
            ['code' => 'HIST-'.$groupId],
            [
                'agent_type_code_id' => AgentTypeCode::query()->firstOrFail()->id,
                'name' => '历史归属代理商 '.$groupId,
                'cooperation_status' => 'active',
            ],
        );
        $customer = Customer::query()->create([
            'name' => '历史归属客户 '.$groupId,
            'code' => 'HIST-'.$groupId.'-'.str()->random(6),
            'source_agent_id' => $agent->id,
        ]);

        return Order::query()->create([
            'customer_id' => $customer->id,
            'institution_id' => Institution::query()->firstOrFail()->id,
            'agent_id' => $agent->id,
            'project_name' => '历史归属订单',
            'amount_krw' => 10000,
            'status' => 'completed',
            'owner_id' => $owner->id,
            'occurred_on' => $occurredOn,
            'business_attribution_snapshot' => ['business_group' => ['business_group_id' => $groupId, 'bd_manager' => ['membership_id' => $membershipId]]],
        ]);
    }

    private function assertDenied(\Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Expected the operation to be denied.');
        } catch (AuthorizationException|HttpException $exception) {
            $this->assertInstanceOf(\Exception::class, $exception);
        }
    }

    public function test_user_and_permission_page_renders_role_group_and_agent_mapping_controls_in_korean(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create(['preferred_locale' => 'ko_KR']);

        $this->actingAs($admin)
            ->get(route('configuration.users-and-notifications'))
            ->assertOk()
            ->assertSee('업무 그룹')
            ->assertSee('업무 그룹 구성원 이력')
            ->assertSee('에이전시 업무 그룹 소속')
            ->assertSee('매핑 무결성 검사')
            ->assertSee('슈퍼 관리자');
    }

    public function test_member_candidates_exclude_direct_customer_managers_and_assignment_explains_reason(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $groups = app(BusinessGroupManagementGateway::class);
        $permissions = app(PermissionManagementGateway::class);

        $groupId = $groups->create('EXCL', '互斥校验业务组', $admin->id, null)['id'];
        $hybrid = User::factory()->withTwoFactor()->create(['name' => '双角色员工']);
        $csRoleId = (int) DB::table('business_roles')->where('key', 'customer_service')->value('id');
        $dcRoleId = (int) DB::table('business_roles')->where('key', 'direct_customer_manager')->value('id');
        $permissions->assignRoles($hybrid->id, [$csRoleId, $dcRoleId], '测试双角色', $admin->id, $hybrid->fresh()->permission_version);

        $candidateIds = collect($groups->memberCandidates())->pluck('id')->all();
        $unassignedIds = collect($groups->unassignedUsers())->pluck('id')->all();
        $this->assertNotContains($hybrid->id, $candidateIds);
        $this->assertNotContains($hybrid->id, $unassignedIds);

        try {
            $groups->assignMember($groupId, $hybrid->id, '2026-12-10', null, '测试拦截', $admin->id, null);
            $this->fail('Expected direct customer manager exclusion exception.');
        } catch (DomainException $exception) {
            $this->assertSame(__('auth.errors.business_group_member_direct_manager_excluded'), $exception->getMessage());
        }
    }
}
