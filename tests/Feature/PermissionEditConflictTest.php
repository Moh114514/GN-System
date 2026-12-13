<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Presentation\Livewire\RolePermissions;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

final class PermissionEditConflictTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PermissionManagementGateway $permissions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($this->admin);
        $this->permissions = app(PermissionManagementGateway::class);
    }

    public function test_stale_role_edit_and_missing_expected_version_are_rejected(): void
    {
        $roleId = $this->createRole('concurrent_role_edit', '并发编辑角色');
        $staleVersion = $this->roleVersion($roleId);
        $this->assertSame(1, $staleVersion);

        $this->permissions->saveRole($roleId, 'concurrent_role_edit', '并发编辑角色', '第一位编辑者提交的描述', ['offline.customers.view' => ['group']], '第一位编辑者提交', $this->admin->id, $staleVersion);
        $audits = $this->auditCount('role_saved');

        $this->assertVersionConflict(fn () => $this->permissions->saveRole($roleId, 'concurrent_role_edit', '并发编辑角色', '第二位编辑者提交的描述', ['offline.customers.update' => ['own']], '第二位编辑者提交', $this->admin->id, $staleVersion));
        $this->assertVersionConflict(fn () => $this->permissions->saveRole($roleId, 'concurrent_role_edit', '并发编辑角色', '缺失版本提交', ['offline.customers.view' => ['own']], '缺失版本提交', $this->admin->id));

        $role = $this->roleRow($roleId);
        $this->assertSame('第一位编辑者提交的描述', $role->description);
        $this->assertSame($staleVersion + 1, (int) $role->version);
        $this->assertSame(['group'], $this->roleScopes($roleId));
        $this->assertDatabaseMissing('role_permissions', ['role_id' => $roleId, 'permission_key' => 'offline.customers.update']);
        $this->assertSame($audits, $this->auditCount('role_saved'));
    }

    public function test_stale_role_retirement_and_stale_save_after_retirement_are_rejected(): void
    {
        $roleId = $this->createRole('concurrent_role_retire', '并发停用角色');
        $staleVersion = $this->roleVersion($roleId);

        $this->permissions->saveRole($roleId, 'concurrent_role_retire', '并发停用角色', '编辑后准备停用', ['offline.customers.view' => ['own']], '第一位编辑者提交', $this->admin->id, $staleVersion);
        $savedAudits = $this->auditCount('role_saved');
        $freshVersion = $this->roleVersion($roleId);
        $this->assertSame($staleVersion + 1, $freshVersion);

        $this->assertVersionConflict(fn () => $this->permissions->retireRole($roleId, false, '过期的停用提交', $this->admin->id, $staleVersion));
        $role = $this->roleRow($roleId);
        $this->assertTrue((bool) $role->is_active);
        $this->assertSame('编辑后准备停用', $role->description);
        $this->assertSame($freshVersion, (int) $role->version);
        $this->assertSame(0, $this->auditCount('role_disabled'));

        $this->permissions->retireRole($roleId, false, '确认停用', $this->admin->id, $freshVersion);
        $this->assertSame(1, $this->auditCount('role_disabled'));
        $this->assertSame($freshVersion + 1, $this->roleVersion($roleId));

        $this->assertVersionConflict(fn () => $this->permissions->saveRole($roleId, 'concurrent_role_retire', '并发停用角色', '停用后试图修改', ['offline.customers.view' => ['own']], '停用后的过期保存', $this->admin->id, $staleVersion));
        $role = $this->roleRow($roleId);
        $this->assertFalse((bool) $role->is_active);
        $this->assertSame('编辑后准备停用', $role->description);
        $this->assertSame($freshVersion + 1, (int) $role->version);
        $this->assertSame($savedAudits, $this->auditCount('role_saved'));
        $this->assertSame(1, $this->auditCount('role_disabled'));
    }

    public function test_stale_personal_override_cannot_replace_the_committed_override(): void
    {
        $target = User::factory()->create();
        $staleVersion = $this->userVersion($target->id);
        $this->permissions->setOverride($target->id, 'offline.customers.view', 'deny', [], '第一位管理员撤销', $this->admin->id, $staleVersion);
        $committedVersion = $this->userVersion($target->id);
        $this->assertSame($staleVersion + 1, $committedVersion);
        $committed = DB::table('user_permission_overrides')->where('user_id', $target->id)->sole();
        $audits = $this->auditCount('permission_override');

        $this->assertVersionConflict(fn () => $this->permissions->setOverride($target->id, 'offline.customers.view', 'grant', ['own'], '过期管理员授权', $this->admin->id, $staleVersion));

        $unchanged = DB::table('user_permission_overrides')->where('user_id', $target->id)->sole();
        $this->assertSame((int) $committed->id, (int) $unchanged->id);
        $this->assertSame('deny', $unchanged->effect);
        $this->assertSame('第一位管理员撤销', $unchanged->reason);
        $this->assertSame($committedVersion, $this->userVersion($target->id));
        $this->assertSame($audits, $this->auditCount('permission_override'));
    }

    public function test_inheriting_an_already_inherited_permission_does_not_invalidate_another_editor(): void
    {
        $target = User::factory()->create();
        $version = $this->userVersion($target->id);
        $this->permissions->setOverride($target->id, 'offline.customers.view', 'inherit', [], '已经继承角色权限', $this->admin->id, $version);
        $this->assertSame($version, $this->userVersion($target->id));
        $this->assertSame(0, $this->auditCount('permission_override'));
        $this->permissions->setOverride($target->id, 'offline.customers.view', 'deny', [], '仍可保存撤销', $this->admin->id, $version);
        $this->assertVersionConflict(fn () => $this->permissions->setOverride($target->id, 'offline.customers.update', 'inherit', [], '过期的空操作', $this->admin->id, $version));
    }

    public function test_stale_assignment_and_delegation_cannot_cross_table_overwrite(): void
    {
        $target = User::factory()->create();
        $firstRole = $this->createRole('concurrent_assignment_a', '并发分配角色A');
        $secondRole = $this->createRole('concurrent_assignment_b', '并发分配角色B');

        $staleVersion = $this->userVersion($target->id);
        $this->permissions->assignRoles($target->id, [$firstRole], '第一位管理员分配角色A', $this->admin->id, $staleVersion);
        $committedVersion = $this->userVersion($target->id);
        $this->assertSame($staleVersion + 1, $committedVersion);
        $assignAudits = $this->auditCount('roles_assigned');

        $this->assertVersionConflict(fn () => $this->permissions->assignRoles($target->id, [$secondRole], '过期管理员分配角色B', $this->admin->id, $staleVersion));
        $this->assertSame([$firstRole], $this->assignedRoleIds($target->id));
        $this->assertSame($committedVersion, $this->userVersion($target->id));
        $this->assertSame($assignAudits, $this->auditCount('roles_assigned'));

        $boundary = ['permission_scopes' => ['offline.customers.view' => ['own']], 'business_group_ids' => [], 'user_ids' => [], 'role_ids' => [$firstRole]];
        $this->permissions->setDelegation($target->id, $boundary, '第一位管理员委托', $this->admin->id, $committedVersion);
        $delegatedVersion = $this->userVersion($target->id);
        $this->assertSame($committedVersion + 1, $delegatedVersion);
        $delegationAudits = $this->auditCount('delegation_changed');

        $this->permissions->assignRoles($target->id, [$firstRole, $secondRole], '第二位管理员分配角色B', $this->admin->id, $delegatedVersion);
        $this->assertSame($delegatedVersion + 1, $this->userVersion($target->id));

        $this->assertVersionConflict(fn () => $this->permissions->setDelegation($target->id, ['permission_scopes' => ['offline.customers.update' => ['own']], 'business_group_ids' => [], 'user_ids' => [], 'role_ids' => [$secondRole]], '过期管理员委托', $this->admin->id, $committedVersion));

        $delegation = DB::table('permission_delegations')->where('user_id', $target->id)->sole();
        $this->assertSame('第一位管理员委托', $delegation->reason);
        $this->assertSame($boundary['permission_scopes'], json_decode($delegation->permission_scopes, true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame($delegatedVersion + 1, $this->userVersion($target->id));
        $this->assertSame($delegationAudits, $this->auditCount('delegation_changed'));
    }

    public function test_livewire_role_editor_recovers_after_a_version_conflict(): void
    {
        $roleId = $this->createRole('livewire_role_conflict', '界面并发角色');
        $component = Livewire::test(RolePermissions::class)->set('tab', 'roles')->call('editRole', $roleId)
            ->set('name', '界面过期的名称')->set('reason', '界面并发提交')->call('previewChanges')->assertHasNoErrors();
        $staleVersion = $this->roleVersion($roleId);
        $this->permissions->saveRole($roleId, 'livewire_role_conflict', '界面并发角色', '另一位管理员的描述', ['offline.customers.view' => ['group']], '另一位管理员先行保存', $this->admin->id, $staleVersion);
        $audits = $this->auditCount('role_saved');

        $component->call('saveRole')
            ->assertHasErrors(['version'])->assertSee(__('permissions.version_conflict'))->assertSee(__('permissions.reload'));

        $role = $this->roleRow($roleId);
        $this->assertSame('界面并发角色', $role->name);
        $this->assertSame('另一位管理员的描述', $role->description);
        $this->assertSame($staleVersion + 1, (int) $role->version);
        $this->assertSame($audits, $this->auditCount('role_saved'));

        $component->assertSet('name', '界面过期的名称')
            ->call('retireRole', $roleId, false, $staleVersion + 1)->assertHasErrors(['version']);
        $this->assertTrue((bool) $this->roleRow($roleId)->is_active);
        $component->call('reloadAfterConflict')->assertSet('description', '另一位管理员的描述')
            ->set('name', '界面重载后的名称')->set('reason', '重载后重新提交')->call('previewChanges')->assertHasNoErrors()
            ->call('saveRole')->assertHasNoErrors();

        $role = $this->roleRow($roleId);
        $this->assertSame('界面重载后的名称', $role->name);
        $this->assertSame($staleVersion + 2, (int) $role->version);
        $this->assertSame($audits + 1, $this->auditCount('role_saved'));
    }

    public function test_livewire_override_editor_recovers_after_a_version_conflict(): void
    {
        $target = User::factory()->create();
        $component = Livewire::test(RolePermissions::class)->set('tab', 'users')->set('selectedUserId', $target->id)->call('loadUser');
        $staleVersion = $this->userVersion($target->id);
        $this->permissions->setOverride($target->id, 'offline.customers.view', 'deny', [], '另一位管理员先撤销', $this->admin->id, $staleVersion);
        $committedVersion = $this->userVersion($target->id);
        $audits = $this->auditCount('permission_override');

        $component->set('overridePermission', 'offline.customers.view')->set('overrideEffect', 'grant')->set('overrideScopes', ['own'])->set('reason', '界面过期的授权')->call('saveOverride')
            ->assertHasErrors(['version'])->assertSee(__('permissions.version_conflict'))->assertSee(__('permissions.reload'));

        $override = DB::table('user_permission_overrides')->where('user_id', $target->id)->sole();
        $this->assertSame('deny', $override->effect);
        $this->assertSame($committedVersion, $this->userVersion($target->id));
        $this->assertSame($audits, $this->auditCount('permission_override'));

        $component->assertSet('reason', '界面过期的授权')->call('reloadAfterConflict')
            ->assertSet('overridePermission', '')->assertSet('reason', '')
            ->set('overridePermission', 'offline.customers.view')->set('overrideEffect', 'grant')->set('overrideScopes', ['own'])->set('reason', '重载后的授权')->call('saveOverride')->assertHasNoErrors();

        $override = DB::table('user_permission_overrides')->where('user_id', $target->id)->sole();
        $this->assertSame('grant', $override->effect);
        $this->assertSame('重载后的授权', $override->reason);
        $this->assertSame($committedVersion + 1, $this->userVersion($target->id));
        $this->assertSame($audits + 1, $this->auditCount('permission_override'));
    }

    public function test_employee_editor_refreshes_the_shared_version_after_each_successful_save(): void
    {
        $target = User::factory()->create();
        $role = $this->createRole('employee_editor_role', '员工编辑角色');
        $version = $this->userVersion($target->id);
        Livewire::test(RolePermissions::class)->set('tab', 'users')->set('selectedUserId', $target->id)->call('loadUser')
            ->set('userRoleIds', [$role])->set('reason', '分配角色')->call('saveUserRoles')->assertHasNoErrors()
            ->set('delegateRoleIds', [$role])->set('reason', '保存可管理角色')->call('saveDelegation')->assertHasNoErrors()
            ->set('overridePermission', 'offline.customers.view')->set('overrideEffect', 'deny')->set('reason', '明确撤销')
            ->call('saveOverride')->assertHasNoErrors();
        $this->assertSame($version + 3, $this->userVersion($target->id));
        $this->assertSame([$role], $this->assignedRoleIds($target->id));
        $this->assertDatabaseHas('permission_delegations', ['user_id' => $target->id, 'reason' => '保存可管理角色']);
        $this->assertDatabaseHas('user_permission_overrides', ['user_id' => $target->id, 'effect' => 'deny']);
    }

    public function test_switching_user_without_reloading_cannot_submit_an_override(): void
    {
        $loaded = User::factory()->create();
        $switched = User::factory()->create();
        $component = Livewire::test(RolePermissions::class)->set('tab', 'users')->set('selectedUserId', $loaded->id)->call('loadUser');

        $component->set('selectedUserId', $switched->id)->set('overridePermission', 'offline.customers.view')->set('overrideEffect', 'grant')->set('overrideScopes', ['own'])->set('reason', '切换用户后未重新加载')->call('saveOverride')
            ->assertHasErrors(['selectedUserId'])->assertSee(__('permissions.load_required'));

        $this->assertDatabaseMissing('user_permission_overrides', ['user_id' => $switched->id]);
        $this->assertSame(1, $this->userVersion($switched->id));
    }

    private function assertVersionConflict(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Expected a version conflict.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('version', $exception->errors());
        }
    }

    private function createRole(string $key, string $name): int
    {
        return $this->permissions->saveRole(null, $key, $name, '', ['offline.customers.view' => ['own']], '创建并发冲突测试角色', $this->admin->id);
    }

    private function roleVersion(int $roleId): int
    {
        $role = collect($this->permissions->roles())->firstWhere('id', $roleId);
        $this->assertIsArray($role);
        $this->assertArrayHasKey('version', $role);

        return (int) $role['version'];
    }

    private function roleRow(int $roleId): object
    {
        $role = DB::table('business_roles')->where('id', $roleId)->first();
        $this->assertNotNull($role);

        return $role;
    }

    /** @return list<string> */
    private function roleScopes(int $roleId, string $permission = 'offline.customers.view'): array
    {
        $scopes = DB::table('role_permissions')->where('role_id', $roleId)->where('permission_key', $permission)->value('scope_keys');
        $this->assertIsString($scopes);

        return json_decode($scopes, true, 512, JSON_THROW_ON_ERROR);
    }

    private function userVersion(int $userId): int
    {
        $access = $this->permissions->userAccess($userId);
        $this->assertArrayHasKey('permission_version', $access);

        return (int) $access['permission_version'];
    }

    /** @return list<int> */
    private function assignedRoleIds(int $userId): array
    {
        return DB::table('user_business_roles')->where('user_id', $userId)->orderBy('role_id')->pluck('role_id')->map(static fn ($id): int => (int) $id)->all();
    }

    private function auditCount(string $event): int
    {
        return DB::table('activity_log')->where('log_name', 'permissions')->where('event', $event)->count();
    }
}
