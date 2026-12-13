<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Infrastructure\Models\BusinessRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class PermissionDelegationBoundaryTest extends TestCase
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

    public function test_delegated_manager_cannot_edit_a_role_assigned_to_the_manager(): void
    {
        $managerRole = $this->role('delegated_role_manager', [
            'auth.roles.view' => ['none'],
            'auth.roles.manage' => ['none'],
        ]);
        $manager = User::factory()->create();
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色模板管理能力', $this->admin->id, $manager->fresh()->permission_version);
        $this->delegate($manager, ['offline.customers.view' => ['own']], roleIds: [$managerRole]);

        $this->assertForbidden(function () use ($manager, $managerRole): void {
            $this->permissions->saveRole($managerRole, 'delegated_role_manager', 'delegated_role_manager', '', [
                'auth.roles.manage' => ['none'],
            ], '尝试修改自己的角色模板', $manager->id, (int) BusinessRole::query()->findOrFail($managerRole)->version);
        });
    }

    public function test_delegated_manager_cannot_assign_a_role_containing_a_high_risk_permission(): void
    {
        $managerRole = $this->role('delegated_role_assigner', [
            'auth.roles.view' => ['none'],
            'auth.roles.assign' => ['none'],
            'config.users.view' => ['none'],
        ]);
        $highRiskRole = $this->role('sensitive_customer_reader', [
            'offline.customers.sensitive.download' => ['own'],
        ]);
        $manager = User::factory()->create();
        $target = User::factory()->create();
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色分配能力', $this->admin->id, $manager->fresh()->permission_version);
        $this->delegate($manager, [], userIds: [$target->id], roleIds: [$highRiskRole]);

        $this->assertForbidden(function () use ($highRiskRole, $manager, $target): void {
            $this->permissions->assignRoles($target->id, [$highRiskRole], '尝试分配高风险角色', $manager->id, $target->fresh()->permission_version);
        });
    }

    public function test_delegated_manager_can_only_assign_roles_to_users_in_the_delegated_target_boundary(): void
    {
        $managerRole = $this->role('delegated_target_manager', [
            'auth.roles.view' => ['none'],
            'auth.roles.assign' => ['none'],
            'config.users.view' => ['none'],
        ]);
        $targetRole = $this->role('delegated_target_reader', [
            'offline.customers.view' => ['own'],
        ]);
        $manager = User::factory()->create();
        $inside = User::factory()->create();
        $outside = User::factory()->create();
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色分配能力', $this->admin->id, $manager->fresh()->permission_version);
        $this->delegate($manager, ['offline.customers.view' => ['own']], userIds: [$inside->id], roleIds: [$targetRole]);

        $this->assertForbidden(function () use ($manager, $outside, $targetRole): void {
            $this->permissions->assignRoles($outside->id, [$targetRole], '尝试越过用户边界分配角色', $manager->id, $outside->fresh()->permission_version);
        });
    }

    public function test_assigning_a_read_dependency_cannot_reactivate_a_non_delegated_write_permission(): void
    {
        $managerRole = $this->role('dependency_assign_manager', [
            'auth.roles.view' => ['none'],
            'auth.roles.assign' => ['none'],
            'config.users.view' => ['none'],
            'auth.scopes.assign' => ['none'],
        ]);
        $updateRole = $this->role('customer_update_only', ['offline.customers.update' => ['own']]);
        $viewRole = $this->role('customer_view_only', ['offline.customers.view' => ['own']]);
        $manager = User::factory()->create();
        $target = User::factory()->create();
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色分配能力', $this->admin->id, $manager->fresh()->permission_version);
        $this->permissions->assignRoles($target->id, [$updateRole], '准备仅编辑权限', $this->admin->id, $target->fresh()->permission_version);
        $this->delegate($manager, ['offline.customers.view' => ['own']], userIds: [$target->id], roleIds: [$viewRole]);

        $version = $target->fresh()->permission_version;
        $this->assertFalse($target->fresh()->hasPermission('offline.customers.update'));
        $this->assertForbidden(function () use ($manager, $target, $updateRole, $viewRole): void {
            $this->permissions->assignRoles($target->id, [$updateRole, $viewRole], '读取依赖会激活未委托的编辑权限', $manager->id, $target->fresh()->permission_version);
        });
        $this->assertSame($version, $target->fresh()->permission_version);
        $this->assertSame(['customer_update_only'], $target->fresh()->businessRoleKeys());
        $this->assertFalse($target->fresh()->hasPermission('offline.customers.update'));
        $this->assertFalse($target->fresh()->hasPermission('offline.customers.view'));

        $this->delegate($manager, ['offline.customers.view' => ['own'], 'offline.customers.update' => ['own']], userIds: [$target->id], roleIds: [$viewRole]);
        $this->permissions->assignRoles($target->id, [$updateRole, $viewRole], '边界覆盖编辑后添加读取', $manager->id, $target->fresh()->permission_version);

        $this->assertSame(['customer_update_only', 'customer_view_only'], $target->fresh()->businessRoleKeys());
        $this->assertTrue($target->fresh()->hasPermission('offline.customers.update'));
    }

    public function test_roles_manage_does_not_imply_roles_assign(): void
    {
        $managerRole = $this->role('template_only_manager', [
            'auth.roles.manage' => ['none'],
        ]);
        $targetRole = $this->role('template_only_reader', [
            'offline.customers.view' => ['own'],
        ]);
        $manager = User::factory()->create();
        $target = User::factory()->create();
        $this->permissions->assignRoles($manager->id, [$managerRole], '仅授予模板管理能力', $this->admin->id, $manager->fresh()->permission_version);
        $this->delegate($manager, ['offline.customers.view' => ['own']], userIds: [$target->id], roleIds: [$targetRole]);

        $this->expectException(AuthorizationException::class);
        $this->permissions->assignRoles($target->id, [$targetRole], '无角色分配权限', $manager->id, $target->fresh()->permission_version);
    }

    public function test_scope_expansion_requires_auth_scopes_assign(): void
    {
        $managerRole = $this->role('scope_limited_manager', [
            'auth.roles.view' => ['none'],
            'auth.roles.manage' => ['none'],
        ]);
        $targetRole = $this->role('scope_limited_reader', [
            'offline.customers.view' => ['own'],
        ]);
        $manager = User::factory()->create();
        $target = User::factory()->create();
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色模板管理能力', $this->admin->id, $manager->fresh()->permission_version);
        $this->permissions->assignRoles($target->id, [$targetRole], '建立待调整角色', $this->admin->id, $target->fresh()->permission_version);
        $this->delegate($manager, ['offline.customers.view' => ['own', 'group']], userIds: [$target->id], roleIds: [$targetRole]);

        $this->expectException(AuthorizationException::class);
        $this->permissions->saveRole($targetRole, 'scope_limited_reader', 'scope_limited_reader', '', [
            'offline.customers.view' => ['group'],
        ], '尝试扩大数据范围', $manager->id, (int) BusinessRole::query()->findOrFail($targetRole)->version);
    }

    public function test_scope_outside_delegation_boundary_is_rejected(): void
    {
        $managerRole = $this->role('scope_boundary_manager', [
            'auth.roles.view' => ['none'],
            'auth.roles.manage' => ['none'],
        ]);
        $targetRole = $this->role('scope_boundary_reader', [
            'offline.customers.view' => ['own'],
        ]);
        $manager = User::factory()->create();
        $target = User::factory()->create();
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色模板管理能力', $this->admin->id, $manager->fresh()->permission_version);
        $this->permissions->assignRoles($target->id, [$targetRole], '建立待调整角色', $this->admin->id, $target->fresh()->permission_version);
        $this->delegate($manager, ['offline.customers.view' => ['own']], userIds: [$target->id], roleIds: [$targetRole]);

        $this->assertForbidden(function () use ($manager, $targetRole): void {
            $this->permissions->saveRole($targetRole, 'scope_boundary_reader', 'scope_boundary_reader', '', [
                'offline.customers.view' => ['group'],
            ], '尝试使用未委托范围', $manager->id, (int) BusinessRole::query()->findOrFail($targetRole)->version);
        });
    }

    public function test_editing_a_shared_template_cannot_reactivate_a_non_delegated_write_for_its_other_holder(): void
    {
        $managerRole = $this->role('shared_template_manager', [
            'auth.roles.view' => ['none'],
            'auth.roles.manage' => ['none'],
            'auth.scopes.assign' => ['none'],
        ]);
        $sharedRole = $this->role('shared_customer_template', ['dashboard.view' => ['own']]);
        $updateRole = $this->role('shared_update_only', ['offline.customers.update' => ['own']]);
        $manager = User::factory()->create();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予模板管理能力', $this->admin->id, $manager->fresh()->permission_version);
        $this->permissions->assignRoles($first->id, [$sharedRole], '建立共享模板持有人一', $this->admin->id, $first->fresh()->permission_version);
        $this->permissions->assignRoles($second->id, [$sharedRole, $updateRole], '建立共享模板持有人二', $this->admin->id, $second->fresh()->permission_version);
        $this->delegate($manager, ['offline.customers.view' => ['own']], userIds: [$first->id, $second->id], roleIds: [$sharedRole]);

        $roleVersion = (int) BusinessRole::query()->findOrFail($sharedRole)->version;
        $firstVersion = $first->fresh()->permission_version;
        $secondVersion = $second->fresh()->permission_version;
        $this->assertFalse($second->fresh()->hasPermission('offline.customers.update'));

        $this->assertForbidden(function () use ($manager, $sharedRole, $roleVersion): void {
            $this->permissions->saveRole($sharedRole, 'shared_customer_template', 'shared_customer_template', '', [
                'dashboard.view' => ['own'],
                'offline.customers.view' => ['own'],
            ], '共享模板加入读取依赖', $manager->id, $roleVersion);
        });

        $this->assertSame($roleVersion, (int) BusinessRole::query()->findOrFail($sharedRole)->version);
        $this->assertSame(
            ['dashboard.view' => ['own']],
            DB::table('role_permissions')->where('role_id', $sharedRole)->orderBy('permission_key')->get()
                ->mapWithKeys(fn ($row): array => [$row->permission_key => json_decode($row->scope_keys, true, 512, JSON_THROW_ON_ERROR)])->all(),
        );
        $this->assertSame($firstVersion, $first->fresh()->permission_version);
        $this->assertSame($secondVersion, $second->fresh()->permission_version);
        $this->assertSame(['shared_customer_template'], $first->fresh()->businessRoleKeys());
        $this->assertSame(['shared_customer_template', 'shared_update_only'], $second->fresh()->businessRoleKeys());
        $this->assertFalse($first->fresh()->hasPermission('offline.customers.view'));
        $this->assertFalse($second->fresh()->hasPermission('offline.customers.view'));
        $this->assertFalse($second->fresh()->hasPermission('offline.customers.update'));

        $this->delegate($manager, ['offline.customers.view' => ['own'], 'offline.customers.update' => ['own']], userIds: [$first->id, $second->id], roleIds: [$sharedRole]);
        $this->permissions->saveRole($sharedRole, 'shared_customer_template', 'shared_customer_template', '', [
            'dashboard.view' => ['own'],
            'offline.customers.view' => ['own'],
        ], '确认覆盖所有持有人后新增读取', $manager->id, $roleVersion);
        $this->assertTrue($first->fresh()->hasPermission('offline.customers.view'));
        $this->assertFalse($first->fresh()->hasPermission('offline.customers.update'));
        $this->assertTrue($second->fresh()->hasPermission('offline.customers.update'));
    }

    public function test_copying_a_role_checks_its_holders_without_modifying_the_source(): void
    {
        $managerRole = $this->role('copy_manager', ['auth.roles.view' => ['none'], 'auth.roles.manage' => ['none'], 'auth.scopes.assign' => ['none']]);
        $grants = ['offline.customers.view' => ['own']];
        $source = $this->role('copy_source', $grants);
        $manager = User::factory()->create();
        $holder = User::factory()->create();
        $this->permissions->assignRoles($manager->id, [$managerRole], '管理模板', $this->admin->id, $manager->fresh()->permission_version);
        $this->permissions->assignRoles($holder->id, [$source], '分配原模板', $this->admin->id, $holder->fresh()->permission_version);
        $this->delegate($manager, $grants, roleIds: [$source]);
        $copy = fn () => $this->permissions->copyRole($source, 'copy_destination', '副本', '复制模板', $manager->id);
        $this->assertForbidden($copy);
        $this->assertDatabaseMissing('business_roles', ['key' => 'copy_destination']);

        $this->delegate($manager, $grants, userIds: [$holder->id], roleIds: [$source]);
        $newRole = $copy();
        $this->assertNotSame($source, $newRole);
        $this->assertDatabaseHas('role_permissions', ['role_id' => $newRole, 'permission_key' => 'offline.customers.view']);
        $this->assertDatabaseHas('business_roles', ['id' => $source, 'version' => 1]);
        $this->assertSame(['copy_source'], $holder->fresh()->businessRoleKeys());
    }

    public function test_new_role_scope_grant_requires_auth_scopes_assign(): void
    {
        $managerRole = $this->role('new_scope_manager', [
            'auth.roles.view' => ['none'],
            'auth.roles.manage' => ['none'],
        ]);
        $manager = User::factory()->create();
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色模板管理能力', $this->admin->id, $manager->fresh()->permission_version);
        $this->delegate($manager, ['offline.customers.view' => ['group']], roleIds: []);

        $this->expectException(AuthorizationException::class);
        $this->permissions->saveRole(null, 'new_group_reader', 'new_group_reader', '', [
            'offline.customers.view' => ['group'],
        ], '新建角色并扩大数据范围', $manager->id);
    }

    public function test_super_admin_cannot_receive_a_personal_deny(): void
    {
        $this->expectException(\DomainException::class);
        $this->permissions->setOverride($this->admin->id, 'offline.customers.view', 'deny', [], '禁止撤销超级管理员能力', $this->admin->id, $this->admin->fresh()->permission_version);
    }

    public function test_operations_director_cannot_receive_a_personal_deny(): void
    {
        $director = User::factory()->create(['role' => 'operations_director']);

        $this->expectException(\DomainException::class);
        $this->permissions->setOverride($director->id, 'offline.customers.view', 'deny', [], '禁止撤销运营总监固定能力', $this->admin->id, $director->fresh()->permission_version);
    }

    public function test_in_use_custom_role_cannot_be_disabled(): void
    {
        $role = $this->role('in_use_role_disable', ['offline.customers.view' => ['own']]);
        $target = User::factory()->create();
        $this->permissions->assignRoles($target->id, [$role], '使用自定义角色', $this->admin->id, $target->fresh()->permission_version);

        $this->expectException(\DomainException::class);
        $this->permissions->retireRole($role, false, '禁止停用使用中的角色', $this->admin->id, (int) BusinessRole::query()->findOrFail($role)->version);
    }

    public function test_in_use_custom_role_cannot_be_deleted(): void
    {
        $role = $this->role('in_use_role_delete', ['offline.customers.view' => ['own']]);
        $target = User::factory()->create();
        $this->permissions->assignRoles($target->id, [$role], '使用自定义角色', $this->admin->id, $target->fresh()->permission_version);

        $this->expectException(\DomainException::class);
        $this->permissions->retireRole($role, true, '禁止删除使用中的角色', $this->admin->id, (int) BusinessRole::query()->findOrFail($role)->version);
    }

    /** @param array<string, list<string>> $permissions */
    private function role(string $key, array $permissions): int
    {
        return $this->permissions->saveRole(null, $key, $key, '', $permissions, '测试权限边界', $this->admin->id);
    }

    /** @param array<string, list<string>> $permissionScopes */
    private function delegate(User $manager, array $permissionScopes, array $userIds = [], array $roleIds = []): void
    {
        $this->permissions->setDelegation($manager->id, [
            'permission_scopes' => $permissionScopes,
            'business_group_ids' => [],
            'user_ids' => $userIds,
            'role_ids' => $roleIds,
        ], '测试有限委托边界', $this->admin->id, $manager->fresh()->permission_version);
    }

    private function assertForbidden(\Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Expected a forbidden operation.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
