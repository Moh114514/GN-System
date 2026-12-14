<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Infrastructure\Models\BusinessRole;
use App\Modules\Auth\Presentation\Livewire\RolePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class RolePermissionSelectionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PermissionManagementGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($this->admin);
        $this->gateway = app(PermissionManagementGateway::class);
    }

    public function test_group_only_selection_excludes_personal_business_access_and_rechecks_revocation(): void
    {
        $manager = $this->manager();
        $this->delegate($manager, ['offline.customers.create' => ['group']]);
        $module = $this->gateway->catalog()['offline.customers.view']['module'];
        $page = Livewire::test(RolePermissions::class)
            ->assertSeeHtml('value="offline.customers.view" disabled')
            ->assertDontSeeHtml('value="offline.customers.create" disabled');
        $page->assertViewHas('selectionScopes', ['offline.customers.create' => ['group']]);
        $this->assertMatchesRegularExpression('/wire:model="scopeSelections.offline__customers__create"[^>]*value="own" disabled/', $page->html());
        $this->assertMatchesRegularExpression('/wire:model="scopeSelections.offline__customers__create"[^>]*value="group"\s*\/>/', $page->html());
        $page->call('selectModule', $module, true)->assertSet('selectedPermissions', ['offline.customers.create'])
            ->assertSet('scopeSelections.offline__customers__create', ['group'])
            ->call('previewChanges')->assertHasNoErrors()
            ->call('selectModule', $module, false)->assertSet('preview', [])->assertSet('selectedPermissions', [])
            ->call('selectModule', $module, true)->set('scopeSelections.offline__customers__create', ['own'])
            ->call('previewChanges')->assertHasErrors('preview')
            ->set('scopeSelections.offline__customers__create', ['group'])->call('previewChanges')->assertHasNoErrors();
        $token = $page->get('preview')['token'];
        $this->delegate($manager, ['offline.customers.create' => ['own']]);
        $page->call('previewChanges')->assertHasErrors('preview')->assertSet('preview', []);
        $this->expectException(HttpException::class);
        $this->gateway->saveRole(null, 'expired_selection', 'expired', '', ['offline.customers.create' => ['group']], 'test', $manager->id, null, $token);
    }

    public function test_view_and_manage_are_both_required_even_with_explicit_delegation(): void
    {
        foreach (['auth.roles.view', 'auth.roles.manage'] as $index => $permission) {
            $this->actingAs($this->admin);
            $role = $this->gateway->saveRole(null, 'incomplete_'.$index, 'incomplete '.$index, '', [$permission => ['none']], 'test', $this->admin->id);
            $user = User::factory()->create();
            $this->gateway->assignRoles($user->id, [$role], 'test', $this->admin->id, $user->fresh()->permission_version);
            $this->delegate($user, ['config.users.view' => ['none']]);
            Livewire::test(RolePermissions::class)->assertDontSeeHtml('wire:click="selectModule(')
                ->call('selectModule', $this->gateway->catalog()['config.users.view']['module'], true)->assertForbidden();
        }
    }

    public function test_none_does_not_require_scope_assignment_but_new_data_access_does(): void
    {
        $manager = $this->manager(false);
        $this->delegate($manager, ['offline.customers.view' => ['group'], 'config.users.view' => ['none']]);
        $catalog = $this->gateway->catalog();
        $page = Livewire::test(RolePermissions::class);
        $page->assertViewHas('selectionScopes', ['config.users.view' => ['none']]);
        $page->call('selectModule', $catalog['offline.customers.view']['module'], true)->assertSet('selectedPermissions', [])
            ->call('selectModule', $catalog['config.users.view']['module'], true)->assertSet('scopeSelections.config__users__view', ['none'])
            ->set('key', 'none_selection')->set('name', 'None selection')->set('reason', 'test')
            ->call('previewChanges')->assertHasNoErrors()->call('saveRole')->assertHasNoErrors()
            ->assertSet('selectedPermissions', ['config.users.view'])
            ->set('selectedPermissions', ['offline.customers.view'])->set('scopeSelections.offline__customers__view', ['group'])
            ->call('previewChanges')->assertHasErrors('preview');
    }

    public function test_broader_stored_grant_is_preserved_and_cannot_be_forged_away(): void
    {
        $role = $this->gateway->saveRole(null, 'protected_scope', 'protected', '', ['offline.customers.view' => ['own', 'group']], 'test', $this->admin->id);
        $manager = $this->manager();
        $this->delegate($manager, ['offline.customers.view' => ['own'], 'offline.customers.create' => ['group']], [$role]);
        $module = $this->gateway->catalog()['offline.customers.view']['module'];
        Livewire::test(RolePermissions::class)->call('editRole', $role)
            ->assertSeeHtml('value="offline.customers.view" disabled')
            ->call('selectModule', $module, true)->assertSet('selectedPermissions', ['offline.customers.view', 'offline.customers.create'])
            ->call('selectModule', $module, false)->assertSet('selectedPermissions', ['offline.customers.view'])
            ->assertSet('scopeSelections.offline__customers__view', ['group', 'own'])
            ->call('previewChanges')->assertSet('preview.changes', [])
            ->set('scopeSelections.offline__customers__view', ['own'])->call('previewChanges')->assertHasErrors('preview')
            ->set('selectedPermissions', [])->call('previewChanges')->assertHasErrors('preview');
        $version = BusinessRole::query()->findOrFail($role)->version;
        $this->expectException(HttpException::class);
        $this->gateway->saveRole($role, 'protected_scope', 'protected', '', [], 'test', $manager->id, $version);
    }

    public function test_unmanaged_holder_blocks_controls_and_direct_action(): void
    {
        $role = $this->gateway->saveRole(null, 'shared_selection', 'shared', '', [], 'test', $this->admin->id);
        $holder = User::factory()->create();
        $this->gateway->assignRoles($holder->id, [$role], 'test', $this->admin->id, $holder->fresh()->permission_version);
        $manager = $this->manager();
        $this->delegate($manager, ['config.users.view' => ['none']], [$role]);
        $page = Livewire::test(RolePermissions::class)->call('editRole', $role);
        $page->assertViewHas('selectionScopes', []);
        $page->assertSee(__('permissions.selection_readonly'))->assertSee(__('permissions.preview_forbidden'))
            ->assertDontSee($holder->email)->assertDontSeeHtml('wire:click="selectModule(')
            ->call('selectModule', $this->gateway->catalog()['config.users.view']['module'], true)->assertForbidden();
    }

    public function test_super_admin_must_select_risky_keys_individually_and_cannot_grant_system_keys(): void
    {
        $catalog = $this->gateway->catalog();
        $module = $catalog['auth.roles.view']['module'];
        $page = Livewire::test(RolePermissions::class)->assertSeeHtml('value="imports.historical.commit" disabled')
            ->call('selectModule', $catalog['offline.customers.view']['module'], true)
            ->assertSet('selectedPermissions', ['offline.customers.view', 'offline.customers.create', 'offline.customers.update'])
            ->call('selectModule', $catalog['offline.customers.view']['module'], false)
            ->call('selectModule', $module, true)->assertSet('selectedPermissions', [])
            ->set('selectedPermissions', ['auth.roles.manage', 'auth.changes.view'])
            ->set('scopeSelections.auth__roles__manage', ['none'])->set('scopeSelections.auth__changes__view', ['none'])
            ->call('selectModule', $module, false)->assertSet('selectedPermissions', ['auth.roles.manage', 'auth.changes.view'])
            ->call('previewChanges')->assertHasNoErrors();
        $page->set('selectedPermissions', ['imports.historical.commit'])->set('scopeSelections.imports__historical__commit', ['none'])
            ->call('previewChanges')->assertHasErrors('preview');
    }

    public function test_missing_delegation_blocks_even_empty_creation_but_an_explicit_empty_boundary_allows_it(): void
    {
        $manager = $this->manager();
        $this->actingAs($manager);
        $this->assertDenied(fn () => $this->gateway->previewRole(null, [], $manager->id, null));
        $this->assertDenied(fn () => $this->gateway->saveRole(null, 'empty_role', 'empty', '', [], 'test', $manager->id));
        $this->assertDatabaseMissing('business_roles', ['key' => 'empty_role']);
        Livewire::test(RolePermissions::class)->assertSee(__('permissions.selection_readonly'))->assertSee(__('permissions.preview_forbidden'));

        $this->delegate($manager, []);
        $this->assertSame([], $this->gateway->roleSelectionScopes(null, null));
        $preview = $this->gateway->previewRole(null, [], $manager->id, null);
        $role = $this->gateway->saveRole(null, 'empty_role', 'empty', '', [], 'test', $manager->id, null, $preview['token']);
        $this->assertDatabaseHas('business_roles', ['id' => $role, 'created_by' => $manager->id]);
        Livewire::test(RolePermissions::class)->call('previewChanges')->assertSee(__('permissions.preview_no_changes'))
            ->assertDontSee(__('permissions.selection_readonly'));
    }

    public function test_search_explains_version_conflict_and_tab_return_explains_unknown_key(): void
    {
        $role = $this->gateway->saveRole(null, 'stale_options', 'stale', '', ['dashboard.view' => ['own']], 'test', $this->admin->id);
        $page = Livewire::test(RolePermissions::class)->call('editRole', $role)->call('previewChanges')->assertSee(__('permissions.preview_no_changes'));
        DB::table('business_roles')->where('id', $role)->increment('version');
        $page->set('search', 'dashboard')->assertSet('preview', [])->assertSee(__('permissions.selection_readonly'))
            ->assertSee(__('permissions.version_conflict'))->assertSeeHtml('wire:click="reloadAfterConflict"')
            ->call('reloadAfterConflict')->assertDontSee(__('permissions.selection_readonly'))->set('tab', 'catalog');
        DB::table('role_permissions')->where('role_id', $role)->update(['permission_key' => 'legacy.unknown']);
        $page->set('tab', 'roles')->assertSee(__('permissions.selection_readonly'))
            ->assertSee(__('permissions.unknown_grant', ['key' => 'legacy.unknown']))->assertDontSeeHtml('wire:click="selectModule(');
    }

    public function test_self_held_role_cannot_be_edited_even_with_explicit_role_and_user_delegation(): void
    {
        $manager = $this->manager();
        $role = BusinessRole::query()->where('key', 'selection_manager')->firstOrFail();
        $this->delegate($manager, ['config.users.view' => ['none']], [$role->id], [], [$manager->id]);
        $this->assertDenied(fn () => $this->gateway->roleSelectionScopes($role->id, $role->version));
    }

    public function test_holder_groups_are_checked_in_one_batch_and_explicit_targets_do_not_bypass_identity_checks(): void
    {
        $role = $this->gateway->saveRole(null, 'batch_options', 'batch', '', [], 'test', $this->admin->id);
        $version = BusinessRole::query()->findOrFail($role)->version;
        $manager = $this->manager();
        $north = DB::table('business_groups')->insertGetId(['code' => 'N', 'name' => 'North']);
        $south = DB::table('business_groups')->insertGetId(['code' => 'S', 'name' => 'South']);
        $holders = User::factory()->count(5)->create();
        foreach ($holders as $index => $holder) {
            $this->gateway->assignRoles($holder->id, [$role], 'test', $this->admin->id, $holder->fresh()->permission_version);
            if ($index !== 0) {
                DB::table('business_group_memberships')->insert(['user_id' => $holder->id, 'business_group_id' => $north, 'effective_from' => '2020-01-01', 'reason' => 'test']);
            }
        }
        $explicit = $holders->firstOrFail()->id;
        $grants = ['config.users.view' => ['none']];
        $this->delegate($manager, $grants, [$role], [$north]);
        $this->assertDenied(fn () => $this->gateway->roleSelectionScopes($role, $version));
        $this->delegate($manager, $grants, [$role], [$north], [$explicit]);
        DB::enableQueryLog();
        try {
            $this->assertSame($grants, $this->gateway->roleSelectionScopes($role, $version));
            $queries = collect(DB::getQueryLog())->pluck('query');
            $this->assertCount(1, $queries->filter(fn ($sql) => str_contains($sql, 'from "permission_delegations"')));
            $this->assertCount(1, $queries->filter(fn ($sql) => str_contains($sql, 'from "business_group_memberships"') && str_contains($sql, '"user_id" in (')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $mixed = $holders->last()->id;
        // Active periods for one employee cannot overlap; move one holder to a second group.
        DB::table('business_group_memberships')->where('user_id', $mixed)->update(['effective_until' => '2020-12-31']);
        DB::table('business_group_memberships')->insert(['user_id' => $mixed, 'business_group_id' => $south, 'effective_from' => '2021-01-01', 'reason' => 'test']);
        $this->assertDenied(fn () => $this->gateway->roleSelectionScopes($role, $version));
        $this->delegate($manager, $grants, [$role], [$north, $south], [$explicit]);
        $this->assertSame($grants, $this->gateway->roleSelectionScopes($role, $version));
        $this->delegate($manager, $grants, [$role], [$north], [$explicit, $mixed]);
        $this->assertSame($grants, $this->gateway->roleSelectionScopes($role, $version));
        DB::table('users')->where('id', $explicit)->update(['system_role' => 'operations_director']);
        $this->assertDenied(fn () => $this->gateway->roleSelectionScopes($role, $version));
    }

    private function assertDenied(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected a forbidden operation.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    private function manager(bool $scopes = true): User
    {
        $grants = ['auth.roles.view' => ['none'], 'auth.roles.manage' => ['none'], 'offline.customers.view' => ['own']];
        if ($scopes) {
            $grants['auth.scopes.assign'] = ['none'];
        }
        $role = $this->gateway->saveRole(null, 'selection_manager', 'manager', '', $grants, 'test', $this->admin->id);
        $user = User::factory()->create();
        $this->gateway->assignRoles($user->id, [$role], 'test', $this->admin->id, $user->fresh()->permission_version);

        return $user;
    }

    /**
     * @param  array<string, list<string>>  $grants
     * @param  list<int>  $roles
     * @param  list<int>  $groups
     * @param  list<int>  $users
     */
    private function delegate(User $user, array $grants, array $roles = [], array $groups = [], array $users = []): void
    {
        $this->actingAs($this->admin);
        $this->gateway->setDelegation($user->id, ['permission_scopes' => $grants, 'role_ids' => $roles, 'user_ids' => $users, 'business_group_ids' => $groups], 'test', $this->admin->id, $user->fresh()->permission_version);
        $this->actingAs($user);
    }
}
