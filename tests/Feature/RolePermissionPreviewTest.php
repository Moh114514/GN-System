<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Infrastructure\Models\BusinessRole;
use App\Modules\Auth\Presentation\Livewire\RolePermissions;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class RolePermissionPreviewTest extends TestCase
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

    public function test_new_role_preview_returns_only_sorted_changed_scopes_without_writing_and_saves_with_token(): void
    {
        $permissions = [
            'offline.customers.view' => ['own', 'group'],
            'offline.customers.sensitive.view' => ['own'],
            'offline.transfers.execute' => ['own'],
        ];
        $roleCount = DB::table('business_roles')->count();
        $audits = $this->auditCount('role_saved');

        $preview = $this->permissions->previewRole(null, $permissions, $this->admin->id, null);

        $this->assertSame($roleCount, DB::table('business_roles')->count());
        $this->assertSame($audits, $this->auditCount('role_saved'));
        $this->assertDatabaseMissing('business_roles', ['key' => 'preview_new_role']);
        $this->assertSame(0, $preview['holder_count']);
        $this->assertSame(0, $preview['affected_count']);
        $this->assertSame(0, $preview['inactive_count']);
        $this->assertIsBool($preview['indirect_risk']);
        $this->assertIsString($preview['token']);
        $this->assertNotSame('', $preview['token']);
        $this->assertCount(3, $preview['changes']);

        $changes = collect($preview['changes'])->keyBy('key');
        $this->assertSame([], $changes['offline.customers.view']['before']);
        $this->assertSame(['group', 'own'], $changes['offline.customers.view']['after']);
        $this->assertSame('normal', $changes['offline.customers.view']['risk']);
        $this->assertSame(['own'], $changes['offline.customers.sensitive.view']['after']);
        $this->assertSame('sensitive', $changes['offline.customers.sensitive.view']['risk']);
        $this->assertSame(['own'], $changes['offline.transfers.execute']['after']);
        $this->assertSame('high', $changes['offline.transfers.execute']['risk']);

        $roleId = $this->permissions->saveRole(null, 'preview_new_role', '预览新角色', '', $permissions, '预览后创建', $this->admin->id, null, expectedPreview: $preview['token']);

        $this->assertDatabaseHas('business_roles', ['id' => $roleId, 'key' => 'preview_new_role']);
        $this->assertSame(['group', 'own'], $this->roleScopes($roleId, 'offline.customers.view'));
        $this->assertSame($audits + 1, $this->auditCount('role_saved'));
    }

    public function test_preview_counts_only_effective_holder_changes_and_includes_pending_and_disabled_holders(): void
    {
        $roleId = $this->createRole('preview_effect_role', ['dashboard.view' => ['own'], 'offline.customers.sensitive.view' => ['own']]);
        $baseRole = $this->createRole('preview_effect_duplicate', ['offline.customers.view' => ['own']]);
        $plain = User::factory()->create();
        $denied = User::factory()->create();
        $duplicate = User::factory()->create();
        $pending = User::factory()->create(['invitation_status' => 'sent']);
        $disabled = User::factory()->create(['is_active' => false]);
        $this->assign($plain, [$roleId]);
        $this->assign($denied, [$roleId]);
        $this->assign($duplicate, [$roleId, $baseRole]);
        $this->assign($pending, [$roleId]);
        $this->assign($disabled, [$roleId]);
        $this->permissions->setOverride($denied->id, 'offline.customers.view', 'deny', [], '预览排除个人拒绝', $this->admin->id, $denied->fresh()->permission_version);
        $this->assertFalse($plain->fresh()->hasPermission('offline.customers.sensitive.view'));

        $version = $this->roleVersion($roleId);
        $before = $this->rolePermissions($roleId);
        $audits = $this->auditCount('role_saved');
        $proposed = ['dashboard.view' => ['own'], 'offline.customers.sensitive.view' => ['own'], 'offline.customers.view' => ['own']];

        $preview = $this->permissions->previewRole($roleId, $proposed, $this->admin->id, $version);

        $this->assertSame(5, $preview['holder_count']);
        $this->assertSame(3, $preview['affected_count']);
        $this->assertSame(2, $preview['inactive_count']);
        $this->assertTrue($preview['indirect_risk']);
        $this->assertSame(['offline.customers.view'], collect($preview['changes'])->pluck('key')->all());
        $this->assertSame([], $preview['changes'][0]['before']);
        $this->assertSame(['own'], $preview['changes'][0]['after']);
        $this->assertSame('normal', $preview['changes'][0]['risk']);
        $this->assertSame($before, $this->rolePermissions($roleId));
        $this->assertSame($version, $this->roleVersion($roleId));
        $this->assertSame($audits, $this->auditCount('role_saved'));
        $this->assertFalse($plain->fresh()->hasPermission('offline.customers.sensitive.view'));

        $this->permissions->saveRole($roleId, 'preview_effect_role', 'preview_effect_role', '', $proposed, '预览后保存', $this->admin->id, $version, expectedPreview: $preview['token']);

        $this->assertSame(['dashboard.view' => ['own'], 'offline.customers.sensitive.view' => ['own'], 'offline.customers.view' => ['own']], $this->rolePermissions($roleId));
        $this->assertTrue($plain->fresh()->hasPermission('offline.customers.sensitive.view'));
        $this->assertSame($audits + 1, $this->auditCount('role_saved'));
    }

    public function test_preview_is_stale_after_holder_replacement_even_when_holder_count_is_unchanged(): void
    {
        $roleId = $this->createRole('preview_holder_change', ['dashboard.view' => ['own']]);
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->assign($first, [$roleId]);
        $version = $this->roleVersion($roleId);
        $proposed = ['offline.customers.view' => ['own']];

        $preview = $this->permissions->previewRole($roleId, $proposed, $this->admin->id, $version);
        $this->assertSame(1, $preview['holder_count']);
        $this->assertSame(1, $preview['affected_count']);
        $this->assertCount(2, $preview['changes']);
        $changes = collect($preview['changes'])->keyBy('key');
        $this->assertSame(['own'], $changes['dashboard.view']['before']);
        $this->assertSame([], $changes['dashboard.view']['after']);
        $this->assertSame([], $changes['offline.customers.view']['before']);
        $this->assertSame(['own'], $changes['offline.customers.view']['after']);
        $audits = $this->auditCount('role_saved');

        $this->assign($second, [$roleId]);
        $this->assign($first, []);
        $this->assertSame(1, DB::table('user_business_roles')->where('role_id', $roleId)->count());

        $this->assertPreviewConflict(fn () => $this->permissions->saveRole($roleId, 'preview_holder_change', 'preview_holder_change', '', $proposed, '持有人已变化', $this->admin->id, $version, expectedPreview: $preview['token']));
        $this->assertSame(['dashboard.view' => ['own']], $this->rolePermissions($roleId));
        $this->assertSame($version, $this->roleVersion($roleId));
        $this->assertSame($audits, $this->auditCount('role_saved'));

        $retry = $this->permissions->previewRole($roleId, $proposed, $this->admin->id, $version);
        $this->assertSame(1, $retry['holder_count']);

        $this->permissions->saveRole($roleId, 'preview_holder_change', 'preview_holder_change', '', $proposed, '重新预览后保存', $this->admin->id, $version, expectedPreview: $retry['token']);

        $this->assertSame($proposed, $this->rolePermissions($roleId));
        $this->assertSame($audits + 1, $this->auditCount('role_saved'));
    }

    public function test_scope_change_detects_indirect_risk_and_requires_a_new_preview_after_a_personal_deny(): void
    {
        $role = $this->createRole('preview_scope', ['offline.customers.view' => ['own']]);
        $sensitive = $this->createRole('preview_sensitive', ['offline.customers.sensitive.view' => ['group']]);
        $holder = User::factory()->create();
        $this->assign($holder, [$role, $sensitive]);
        $editor = Livewire::test(RolePermissions::class)->call('editRole', $role)
            ->set('scopeSelections.offline__customers__view', ['group', 'own'])->set('reason', '扩大查看范围')
            ->call('previewChanges')->assertHasNoErrors()->assertSet('preview.affected_count', 1)
            ->assertSet('preview.indirect_risk', true)->assertSee(__('permissions.preview_indirect_risk'))
            ->assertSee(__('permissions.preview_adjusted'))->assertDontSee($holder->email);

        $this->permissions->setOverride($holder->id, 'offline.customers.view', 'deny', [], '停止访问', $this->admin->id, $holder->fresh()->permission_version);
        $audits = $this->auditCount('role_saved');
        $editor->call('saveRole')->assertHasErrors(['preview'])->assertSee(__('permissions.preview_stale'))
            ->assertSet('reason', '扩大查看范围')->assertSet('preview', []);
        $this->assertSame($audits, $this->auditCount('role_saved'));
        $this->assertSame(['own'], $this->roleScopes($role, 'offline.customers.view'));

        $editor->call('previewChanges')->assertHasNoErrors()->assertSet('preview.affected_count', 0)
            ->assertSet('preview.indirect_risk', false)->call('saveRole')->assertHasNoErrors();
        $this->assertFalse($holder->fresh()->hasPermission('offline.customers.view'));
        $this->assertSame(['group', 'own'], $this->roleScopes($role, 'offline.customers.view'));
    }

    public function test_preview_detects_contracted_sensitive_access_and_rechecks_other_roles_even_if_counts_match(): void
    {
        $role = $this->createRole('preview_contract', ['offline.customers.view' => ['own', 'group']]);
        $other = $this->createRole('preview_other', ['offline.customers.sensitive.view' => ['group']]);
        $holder = User::factory()->create();
        $this->assign($holder, [$role, $other]);
        $version = $this->roleVersion($role);
        $employeeVersion = $holder->fresh()->permission_version;
        $proposal = ['offline.customers.view' => ['own']];
        $preview = $this->permissions->previewRole($role, $proposal, $this->admin->id, $version);
        $this->assertSame(1, $preview['affected_count']);
        $this->assertTrue($preview['indirect_risk']);

        $this->permissions->saveRole($other, 'preview_other', 'preview_other', '', ['offline.transfers.execute' => ['group']], '修改另一角色', $this->admin->id, $this->roleVersion($other));
        $this->assertSame($employeeVersion, $holder->fresh()->permission_version);
        $this->assertSame($version, $this->roleVersion($role));
        $new = $this->permissions->previewRole($role, $proposal, $this->admin->id, $version);
        $this->assertSame($preview['affected_count'], $new['affected_count']);
        $this->assertTrue($new['indirect_risk']);
        $this->assertPreviewConflict(fn () => $this->permissions->saveRole($role, 'preview_contract', 'preview_contract', '', $proposal, '过期预览', $this->admin->id, $version, $preview['token']));
        $this->assertSame(['group', 'own'], $this->roleScopes($role, 'offline.customers.view'));
    }

    public function test_invalid_draft_or_unknown_stored_grant_never_silently_replaces_the_template(): void
    {
        $role = $this->createRole('preview_unknown', ['dashboard.view' => ['own']]);
        $version = $this->roleVersion($role);
        $preview = $this->permissions->previewRole($role, [], $this->admin->id, $version);
        $this->assertPreviewConflict(fn () => $this->permissions->saveRole($role, 'preview_unknown', 'preview_unknown', '', ['dashboard.view' => []], '非法范围', $this->admin->id, $version, $preview['token']));
        DB::table('role_permissions')->where('role_id', $role)->update(['permission_key' => 'retired.permission']);
        Livewire::test(RolePermissions::class)->call('editRole', $role)->call('previewChanges')
            ->assertHasErrors(['preview'])->assertSee(__('permissions.unknown_grant', ['key' => 'retired.permission']));
        $this->assertSame($version, $this->roleVersion($role));
        $this->assertSame(['retired.permission' => ['own']], $this->rolePermissions($role));
    }

    public function test_losing_employee_visibility_invalidates_the_open_preview_without_reusing_its_counts(): void
    {
        $managerRole = $this->createRole('preview_limited_manager', [
            'auth.roles.view' => ['none'], 'auth.roles.manage' => ['none'], 'config.users.view' => ['none'],
        ]);
        $role = $this->createRole('preview_restricted', ['dashboard.view' => ['own']]);
        $manager = User::factory()->withTwoFactor()->create();
        $holder = User::factory()->create();
        $this->assign($manager, [$managerRole]);
        $this->assign($holder, [$role]);
        $this->delegate($manager, ['dashboard.view' => ['own']], [$holder->id], [$role]);
        $this->actingAs($manager);
        $editor = Livewire::test(RolePermissions::class)->call('editRole', $role)->set('selectedPermissions', [])
            ->call('previewChanges')->assertSet('preview.affected_count', 1)->assertSee(__('permissions.preview_affected'));

        $this->permissions->setOverride($manager->id, 'config.users.view', 'deny', [], '撤销员工查看', $this->admin->id, $manager->fresh()->permission_version);
        $editor->call('$refresh')->assertDontSee(__('permissions.preview_affected'))->assertSet('preview', [])
            ->call('previewChanges')->assertSee(__('permissions.preview_limited_scope'))
            ->assertSet('preview.affected_count', null)->assertDontSee(__('permissions.preview_affected'));
    }

    public function test_stale_role_version_is_reported_as_version_for_preview_and_save(): void
    {
        $roleId = $this->createRole('preview_version_role', ['dashboard.view' => ['own']]);
        $version = $this->roleVersion($roleId);
        $proposed = ['dashboard.view' => ['own'], 'offline.customers.view' => ['own']];
        $preview = $this->permissions->previewRole($roleId, $proposed, $this->admin->id, $version);
        $audits = $this->auditCount('role_saved');

        $this->permissions->saveRole($roleId, 'preview_version_role', 'preview_version_role', '其他管理员先保存', ['dashboard.view' => ['own']], '其他管理员先保存', $this->admin->id, $version);
        $this->assertSame($version + 1, $this->roleVersion($roleId));

        $this->assertVersionConflict(fn () => $this->permissions->previewRole($roleId, $proposed, $this->admin->id, $version));
        $this->assertVersionConflict(fn () => $this->permissions->saveRole($roleId, 'preview_version_role', 'preview_version_role', '过期提交', $proposed, '过期提交', $this->admin->id, $version, expectedPreview: $preview['token']));

        $role = $this->roleRow($roleId);
        $this->assertSame('其他管理员先保存', $role->description);
        $this->assertSame($version + 1, (int) $role->version);
        $this->assertSame($audits + 1, $this->auditCount('role_saved'));
    }

    public function test_livewire_requires_and_renders_a_valid_preview_before_saving(): void
    {
        Livewire::test(RolePermissions::class)->set('tab', 'roles')->call('newRole')
            ->set('key', 'preview_livewire_valid')->set('name', '预览界面角色')->set('reason', '界面预览')
            ->set('selectedPermissions', ['offline.customers.view'])
            ->set('scopeSelections', ['offline__customers__view' => ['own', 'group']])
            ->call('previewChanges')
            ->assertSee(__('permissions.preview_title'))
            ->call('saveRole')
            ->assertHasNoErrors();
        $this->assertDatabaseHas('business_roles', ['key' => 'preview_livewire_valid']);

        Livewire::test(RolePermissions::class)->set('tab', 'roles')->call('newRole')
            ->set('key', 'preview_livewire_missing')->set('name', '未预览角色')->set('reason', '未预览')
            ->set('selectedPermissions', ['dashboard.view'])->set('scopeSelections', ['dashboard__view' => ['own']])
            ->call('saveRole')->assertHasErrors(['preview']);
        $this->assertDatabaseMissing('business_roles', ['key' => 'preview_livewire_missing']);

        Livewire::test(RolePermissions::class)->set('tab', 'roles')->call('newRole')
            ->set('key', 'preview_livewire_changed')->set('name', '变更勾选角色')->set('reason', '先预览')
            ->set('selectedPermissions', ['offline.customers.view'])->set('scopeSelections', ['offline__customers__view' => ['own']])
            ->call('previewChanges')
            ->set('selectedPermissions', ['offline.customers.view', 'dashboard.view'])
            ->set('scopeSelections', ['offline__customers__view' => ['own'], 'dashboard__view' => ['own']])
            ->call('saveRole')->assertHasErrors(['preview']);
        $this->assertDatabaseMissing('business_roles', ['key' => 'preview_livewire_changed']);

        Livewire::test(RolePermissions::class)->set('tab', 'roles')->call('newRole')
            ->set('key', 'preview_livewire_empty')->set('name', '空范围角色')->set('reason', '空范围')
            ->set('selectedPermissions', ['offline.customers.view'])->set('scopeSelections', ['offline__customers__view' => []])
            ->call('previewChanges')->assertHasErrors(['preview']);
        $this->assertDatabaseMissing('business_roles', ['key' => 'preview_livewire_empty']);

        Livewire::test(RolePermissions::class)->set('tab', 'roles')->call('newRole')
            ->set('key', 'preview_livewire_invalid')->set('name', '无效范围角色')->set('reason', '无效范围')
            ->set('selectedPermissions', ['offline.customers.view'])->set('scopeSelections', ['offline__customers__view' => ['bogus']])
            ->call('previewChanges')->assertHasErrors(['preview']);
        $this->assertDatabaseMissing('business_roles', ['key' => 'preview_livewire_invalid']);

        $component = Livewire::test(RolePermissions::class)->set('tab', 'roles')->call('newRole')
            ->set('key', 'preview_livewire_recovered')->set('name', '修正范围角色')->set('reason', '修正范围')
            ->set('selectedPermissions', ['offline.customers.view'])->set('scopeSelections', ['offline__customers__view' => ['own']]);
        $component->call('previewChanges')->call('saveRole');
        $this->assertDatabaseHas('business_roles', ['key' => 'preview_livewire_recovered']);

        $existingRole = $this->createRole('preview_livewire_existing', ['dashboard.view' => ['own']]);
        $component = Livewire::test(RolePermissions::class)->set('tab', 'roles')->call('editRole', $existingRole);
        $component->set('name', '界面版本过期')->set('reason', '界面版本过期')->call('previewChanges');
        $this->permissions->saveRole($existingRole, 'preview_livewire_existing', 'preview_livewire_existing', '其他管理员修改', ['dashboard.view' => ['own']], '其他管理员修改', $this->admin->id, $this->roleVersion($existingRole));
        $component->call('saveRole')->assertHasErrors(['version']);
        $this->assertSame('其他管理员修改', $this->roleRow($existingRole)->description);
    }

    public function test_delegated_manager_cannot_preview_a_role_held_outside_the_delegation_boundary(): void
    {
        $managerRole = $this->createRole('preview_boundary_manager', ['auth.roles.view' => ['none'], 'auth.roles.manage' => ['none']]);
        $targetRole = $this->createRole('preview_boundary_target', ['offline.customers.view' => ['own']]);
        $manager = User::factory()->create();
        $holder = User::factory()->create();
        $this->assign($manager, [$managerRole]);
        $this->assign($holder, [$targetRole]);
        $version = $this->roleVersion($targetRole);

        $this->delegate($manager, ['offline.customers.view' => ['own']], [], [$targetRole]);
        $this->assertForbidden(fn () => $this->permissions->previewRole($targetRole, ['offline.customers.view' => ['own']], $manager->id, $version));

        $this->actingAs($manager);
        Livewire::test(RolePermissions::class)->call('editRole', $targetRole)->call('previewChanges')
            ->assertHasErrors(['preview'])->assertSee(__('permissions.preview_forbidden'))->assertSet('preview', []);
        $this->actingAs($this->admin);
        $this->delegate($manager, ['offline.customers.view' => ['own']], [$holder->id], [$targetRole]);
        $preview = $this->permissions->previewRole($targetRole, ['offline.customers.view' => ['own']], $manager->id, $version);
        $this->assertSame(1, $preview['holder_count']);
        $this->assertSame([], $preview['changes']);
        $this->assertNull($preview['affected_count']);
        $this->assertNull($preview['inactive_count']);
        $this->assertNull($preview['indirect_risk']);
    }

    private function createRole(string $key, array $permissions): int
    {
        return $this->permissions->saveRole(null, $key, $key, '', $permissions, '创建预览测试角色', $this->admin->id);
    }

    private function assign(User $user, array $roleIds): void
    {
        $this->permissions->assignRoles($user->id, $roleIds, '测试预览持有人', $this->admin->id, (int) $user->fresh()->permission_version);
    }

    private function delegate(User $manager, array $scopes, array $userIds, array $roleIds): void
    {
        $this->permissions->setDelegation($manager->id, [
            'permission_scopes' => $scopes,
            'business_group_ids' => [],
            'user_ids' => $userIds,
            'role_ids' => $roleIds,
        ], '测试预览委托边界', $this->admin->id, $manager->fresh()->permission_version);
    }

    private function roleVersion(int $roleId): int
    {
        return (int) BusinessRole::query()->findOrFail($roleId)->version;
    }

    private function roleRow(int $roleId): object
    {
        $role = DB::table('business_roles')->where('id', $roleId)->first();
        $this->assertNotNull($role);

        return $role;
    }

    /** @return array<string, list<string>> */
    private function rolePermissions(int $roleId): array
    {
        return DB::table('role_permissions')->where('role_id', $roleId)->orderBy('permission_key')->get()
            ->mapWithKeys(fn ($row): array => [$row->permission_key => json_decode($row->scope_keys, true, 512, JSON_THROW_ON_ERROR)])->all();
    }

    /** @return list<string> */
    private function roleScopes(int $roleId, string $permission): array
    {
        $scopes = DB::table('role_permissions')->where('role_id', $roleId)->where('permission_key', $permission)->value('scope_keys');
        $this->assertIsString($scopes);

        return json_decode($scopes, true, 512, JSON_THROW_ON_ERROR);
    }

    private function auditCount(string $event): int
    {
        return DB::table('activity_log')->where('log_name', 'permissions')->where('event', $event)->count();
    }

    private function assertPreviewConflict(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Expected a preview conflict.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('preview', $exception->errors());
        }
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

    private function assertForbidden(Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Expected the preview to be forbidden.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
