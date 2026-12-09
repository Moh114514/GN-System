<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色模板管理能力', $this->admin->id);
        $this->delegate($manager, ['offline.customers.view' => ['own']], roleIds: [$managerRole]);

        $this->assertForbidden(function () use ($manager, $managerRole): void {
            $this->permissions->saveRole($managerRole, 'delegated_role_manager', 'delegated_role_manager', '', [
                'auth.roles.manage' => ['none'],
            ], '尝试修改自己的角色模板', $manager->id);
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
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色分配能力', $this->admin->id);
        $this->delegate($manager, [], userIds: [$target->id], roleIds: [$highRiskRole]);

        $this->assertForbidden(function () use ($highRiskRole, $manager, $target): void {
            $this->permissions->assignRoles($target->id, [$highRiskRole], '尝试分配高风险角色', $manager->id);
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
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色分配能力', $this->admin->id);
        $this->delegate($manager, ['offline.customers.view' => ['own']], userIds: [$inside->id], roleIds: [$targetRole]);

        $this->assertForbidden(function () use ($manager, $outside, $targetRole): void {
            $this->permissions->assignRoles($outside->id, [$targetRole], '尝试越过用户边界分配角色', $manager->id);
        });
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
        $this->permissions->assignRoles($manager->id, [$managerRole], '仅授予模板管理能力', $this->admin->id);
        $this->delegate($manager, ['offline.customers.view' => ['own']], userIds: [$target->id], roleIds: [$targetRole]);

        $this->expectException(AuthorizationException::class);
        $this->permissions->assignRoles($target->id, [$targetRole], '无角色分配权限', $manager->id);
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
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色模板管理能力', $this->admin->id);
        $this->permissions->assignRoles($target->id, [$targetRole], '建立待调整角色', $this->admin->id);
        $this->delegate($manager, ['offline.customers.view' => ['own', 'group']], userIds: [$target->id], roleIds: [$targetRole]);

        $this->expectException(AuthorizationException::class);
        $this->permissions->saveRole($targetRole, 'scope_limited_reader', 'scope_limited_reader', '', [
            'offline.customers.view' => ['group'],
        ], '尝试扩大数据范围', $manager->id);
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
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色模板管理能力', $this->admin->id);
        $this->permissions->assignRoles($target->id, [$targetRole], '建立待调整角色', $this->admin->id);
        $this->delegate($manager, ['offline.customers.view' => ['own']], userIds: [$target->id], roleIds: [$targetRole]);

        $this->assertForbidden(function () use ($manager, $targetRole): void {
            $this->permissions->saveRole($targetRole, 'scope_boundary_reader', 'scope_boundary_reader', '', [
                'offline.customers.view' => ['group'],
            ], '尝试使用未委托范围', $manager->id);
        });
    }

    public function test_new_role_scope_grant_requires_auth_scopes_assign(): void
    {
        $managerRole = $this->role('new_scope_manager', [
            'auth.roles.view' => ['none'],
            'auth.roles.manage' => ['none'],
        ]);
        $manager = User::factory()->create();
        $this->permissions->assignRoles($manager->id, [$managerRole], '授予角色模板管理能力', $this->admin->id);
        $this->delegate($manager, ['offline.customers.view' => ['group']], roleIds: []);

        $this->expectException(AuthorizationException::class);
        $this->permissions->saveRole(null, 'new_group_reader', 'new_group_reader', '', [
            'offline.customers.view' => ['group'],
        ], '新建角色并扩大数据范围', $manager->id);
    }

    public function test_super_admin_cannot_receive_a_personal_deny(): void
    {
        $this->expectException(\DomainException::class);
        $this->permissions->setOverride($this->admin->id, 'offline.customers.view', 'deny', [], '禁止撤销超级管理员能力', $this->admin->id);
    }

    public function test_operations_director_cannot_receive_a_personal_deny(): void
    {
        $director = User::factory()->create(['role' => 'operations_director']);

        $this->expectException(\DomainException::class);
        $this->permissions->setOverride($director->id, 'offline.customers.view', 'deny', [], '禁止撤销运营总监固定能力', $this->admin->id);
    }

    public function test_in_use_custom_role_cannot_be_disabled(): void
    {
        $role = $this->role('in_use_role_disable', ['offline.customers.view' => ['own']]);
        $target = User::factory()->create();
        $this->permissions->assignRoles($target->id, [$role], '使用自定义角色', $this->admin->id);

        $this->expectException(\DomainException::class);
        $this->permissions->retireRole($role, false, '禁止停用使用中的角色', $this->admin->id);
    }

    public function test_in_use_custom_role_cannot_be_deleted(): void
    {
        $role = $this->role('in_use_role_delete', ['offline.customers.view' => ['own']]);
        $target = User::factory()->create();
        $this->permissions->assignRoles($target->id, [$role], '使用自定义角色', $this->admin->id);

        $this->expectException(\DomainException::class);
        $this->permissions->retireRole($role, true, '禁止删除使用中的角色', $this->admin->id);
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
        ], '测试有限委托边界', $this->admin->id);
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
