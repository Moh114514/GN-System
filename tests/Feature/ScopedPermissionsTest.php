<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\BusinessGroupManagementGateway;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Infrastructure\Models\BusinessRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ScopedPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PermissionManagementGateway $permissions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->permissions = app(PermissionManagementGateway::class);
    }

    public function test_multiple_roles_do_not_combine_read_scope_with_write_scope(): void
    {
        $user = User::factory()->create();
        $read = $this->role('group_reader', ['offline.customers.view' => ['group']]);
        $write = $this->role('own_editor', ['offline.customers.view' => ['own'], 'offline.customers.update' => ['own']]);
        $this->permissions->assignRoles($user->id, [$read, $write], '两个业务岗位', $this->admin->id, $user->fresh()->permission_version);
        $context = app(AccessContextResolver::class)->forUser($user);
        $this->assertCount(2, $context->businessRoles);
        $this->assertTrue($context->canAccess('offline.customers.update', $user->id));
        $this->assertFalse($context->canAccess('offline.customers.update', $this->admin->id));
        $this->assertSame(['own'], $context->scopesFor('offline.customers.update'));
        $this->assertContains('group', $context->scopesFor('offline.customers.view'));
    }

    public function test_personal_deny_wins_and_inherit_restores_live_template(): void
    {
        $user = User::factory()->create();
        $role = $this->role('reader', ['offline.customers.view' => ['own']]);
        $this->permissions->assignRoles($user->id, [$role], '岗位分配', $this->admin->id, $user->fresh()->permission_version);
        $resolver = app(AccessContextResolver::class);
        $before = $resolver->forUser($user);
        $this->permissions->setOverride($user->id, 'offline.customers.view', 'deny', [], '暂时撤销', $this->admin->id, $user->fresh()->permission_version);
        $this->assertFalse($resolver->forUser($user)->allows('offline.customers.view'));
        $this->assertNotSame($before->fingerprint, $resolver->forUser($user)->fingerprint);
        $this->permissions->setOverride($user->id, 'offline.customers.view', 'inherit', [], '恢复岗位权限', $this->admin->id, $user->fresh()->permission_version);
        $this->assertTrue($resolver->forUser($user)->allows('offline.customers.view'));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'permissions', 'event' => 'permission_override']);
    }

    public function test_template_changes_revoke_old_snapshots_without_relogin(): void
    {
        $user = User::factory()->create();
        $id = $this->role('temporary_reader', ['offline.customers.view' => ['own']]);
        $this->permissions->assignRoles($user->id, [$id], '读取岗位', $this->admin->id, $user->fresh()->permission_version);
        $resolver = app(AccessContextResolver::class);
        $snapshot = $resolver->forUser($user)->toSnapshot();
        $this->permissions->saveRole($id, 'temporary_reader', 'temporary_reader', '', [], '撤销模板读取', $this->admin->id, (int) BusinessRole::query()->findOrFail($id)->version);
        $this->assertFalse($resolver->forUser($user)->allows('offline.customers.view'));
        $this->expectException(AuthorizationException::class);
        $resolver->fromSnapshot($snapshot);
    }

    public function test_disabled_and_unaccepted_accounts_have_no_authority_even_when_system_admin(): void
    {
        $resolver = app(AccessContextResolver::class);
        $this->admin->update(['is_active' => false]);
        $this->assertFalse($resolver->forUser($this->admin)->isSuperAdmin());
        $pending = User::factory()->create(['role' => 'operations_director', 'invitation_status' => 'sent']);
        $this->assertFalse($resolver->forUser($pending)->allows('direct.customers.view'));
        $this->assertFalse($resolver->current()->authenticated);
    }

    public function test_custom_only_employee_can_join_group_without_becoming_bd_or_customer_service(): void
    {
        $user = User::factory()->create();
        $role = $this->role('finance_reader', ['offline.customers.view' => ['group']]);
        $this->permissions->assignRoles($user->id, [$role], '财务岗位', $this->admin->id, $user->fresh()->permission_version);
        $groups = app(BusinessGroupManagementGateway::class);
        $group = $groups->create('FINANCE', '财务业务组', $this->admin->id, null);
        $groups->assignMember($group['id'], $user->id, '2026-01-01', null, '普通成员', $this->admin->id, null);
        $this->assertFalse($user->isBdManager());
        $this->assertFalse($user->isCustomerService());
        $this->assertDatabaseCount('business_group_membership_roles', 0);
        $this->assertSame([$group['id']], app(AccessContextResolver::class)->forUser($user)->businessGroupIds);
    }

    public function test_replacing_bd_preserves_the_same_employees_customer_service_position(): void
    {
        $user = User::factory()->create(['role' => 'bd_manager']);
        $ids = BusinessRole::query()->whereIn('key', ['bd_manager', 'customer_service'])->pluck('id')->all();
        $this->permissions->assignRoles($user->id, $ids, '兼任岗位', $this->admin->id, $user->fresh()->permission_version);
        $newBd = User::factory()->create(['role' => 'bd_manager']);
        $groups = app(BusinessGroupManagementGateway::class);
        $group = $groups->create('DUAL', '兼任业务组', $this->admin->id, null);
        $groups->assignMember($group['id'], $user->id, '2026-01-01', null, '兼任', $this->admin->id, null);
        $groups->replaceBd($group['id'], $newBd->id, '2026-02-01', '交接BD岗位', $this->admin->id, null);
        $this->assertDatabaseHas('business_group_memberships', ['user_id' => $user->id, 'effective_until' => null]);
        $membershipId = DB::table('business_group_memberships')->where('user_id', $user->id)->value('id');
        $this->assertDatabaseHas('business_group_membership_roles', ['membership_id' => $membershipId, 'role_key' => 'customer_service', 'effective_until' => null]);
        $this->assertDatabaseHas('business_group_membership_roles', ['membership_id' => $membershipId, 'role_key' => 'bd_manager', 'effective_until' => '2026-01-31']);
    }

    public function test_operations_director_fixed_permissions_cannot_be_denied(): void
    {
        $director = User::factory()->create(['role' => 'operations_director']);
        $this->expectException(\DomainException::class);
        $this->permissions->setOverride($director->id, 'offline.customers.view', 'deny', [], '不能撤销系统身份', $this->admin->id, $director->fresh()->permission_version);
    }

    public function test_non_admin_cannot_grant_high_risk_even_with_management_permission(): void
    {
        $manager = User::factory()->create();
        $target = User::factory()->create();
        $this->permissions->setOverride($manager->id, 'auth.permissions.assign', 'grant', ['none'], '委托授权管理', $this->admin->id, $manager->fresh()->permission_version);
        $this->permissions->setOverride($manager->id, 'config.users.view', 'grant', ['none'], '限定可管理员工', $this->admin->id, $manager->fresh()->permission_version);
        $this->permissions->setDelegation($manager->id, ['permission_scopes' => [
            'offline.customers.view' => ['own'], 'config.users.view' => ['none'],
        ],
            'business_group_ids' => [], 'user_ids' => [$target->id], 'role_ids' => []], '仅委托普通读取', $this->admin->id, $manager->fresh()->permission_version);
        $this->expectException(HttpException::class);
        $this->permissions->setOverride($target->id, 'offline.customers.sensitive.download', 'grant', ['own'], '禁止间接转授', $manager->id, $target->fresh()->permission_version);
    }

    public function test_unknown_or_company_write_scope_is_rejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->role('invalid_writer', ['offline.customers.update' => ['organization_read']]);
    }

    public function test_business_role_keys_cannot_impersonate_system_identities(): void
    {
        foreach (['super_admin', 'operations_director', 'employee', 'system', 'unauthorized'] as $key) {
            try {
                $this->permissions->saveRole(null, $key, 'Reserved identity', '', [], 'Invalid business identity', $this->admin->id);
                $this->fail('A system identity key was accepted as a business role.');
            } catch (\DomainException $exception) {
                $this->assertStringContainsString('System identity keys', $exception->getMessage());
            }
        }
        $user = User::factory()->create();
        $this->assertSame('employee', app(AccessContextResolver::class)->forUser($user)->role);
        $this->assertFalse(app(AccessContextResolver::class)->forUser($user)->isSuperAdmin());
    }

    private function role(string $key, array $grants): int
    {
        return $this->permissions->saveRole(null, $key, $key, '', $grants, '测试岗位配置', $this->admin->id);
    }
}
