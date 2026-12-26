<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Infrastructure\Models\BusinessRole;
use App\Modules\Auth\Presentation\Livewire\RolePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

final class RolePermissionStatusComboTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const OFFLINE_KEYS = [
        'offline.orders.complete',
        'offline.orders.rollback_completed',
        'offline.orders.cancel',
        'offline.orders.reopen',
        'offline.orders.restore_completion',
    ];

    /** @var list<string> */
    private const DIRECT_KEYS = [
        'direct.orders.complete',
        'direct.orders.rollback_completed',
        'direct.orders.cancel',
        'direct.orders.reopen',
        'direct.orders.restore_completion',
    ];

    private User $admin;

    private PermissionManagementGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($this->admin);
        $this->gateway = app(PermissionManagementGateway::class);
    }

    protected function tearDown(): void
    {
        App::setLocale((string) config('app.locale'));
        parent::tearDown();
    }

    public function test_offline_combo_adds_and_removes_the_five_status_permissions(): void
    {
        $roleId = $this->gateway->saveRole(null, 'combo_offline_role', '补录角色', '', [
            'offline.orders.view' => ['own'],
            'offline.customers.view' => ['own'],
        ], '初始角色', $this->admin->id);

        $page = Livewire::test(RolePermissions::class)->call('editRole', $roleId);
        $page->assertSee(__('permissions.status_combos.title'))
            ->assertSee(__('permissions.status_combos.description'))
            ->assertSee(__('permissions.status_combos.scope_hint'))
            ->assertSee(__('permissions.status_combos.offline.label'))
            ->assertSee(__('permissions.status_combos.direct.label'))
            ->assertSeeHtml('data-test="status-combos"')
            ->assertSeeHtml('data-test="status-combo-offline"')
            ->assertSeeHtml('data-test="status-combo-direct"')
            ->assertSeeHtml('wire:click="toggleStatusCombo(\'offline\')"')
            ->assertSeeHtml('wire:click="toggleStatusCombo(\'direct\')"')
            ->assertDontSee(__('permissions.status_combos.unavailable'));
        $combos = $page->viewData('statusCombos');
        $this->assertFalse($combos['offline']['checked']);
        $this->assertTrue($combos['offline']['enabled']);
        $this->assertFalse($combos['direct']['checked']);
        $this->assertTrue($combos['direct']['enabled']);

        $page->call('toggleStatusCombo', 'offline')->assertHasNoErrors();
        $selected = $page->get('selectedPermissions');
        $this->assertCount(7, $selected);
        foreach (self::OFFLINE_KEYS as $key) {
            $this->assertContains($key, $selected);
            $this->assertSame(['own'], $page->get('scopeSelections.'.str_replace('.', '__', $key)));
        }
        $this->assertContains('offline.orders.view', $selected);
        $this->assertContains('offline.customers.view', $selected);
        $this->assertSame(['own'], $page->get('scopeSelections.offline__orders__view'));
        $this->assertSame(['own'], $page->get('scopeSelections.offline__customers__view'));
        $combos = $page->viewData('statusCombos');
        $this->assertTrue($combos['offline']['checked']);
        $this->assertFalse($combos['direct']['checked']);

        $page->set('reason', '按未结算订单状态组合授权')
            ->call('previewChanges')
            ->assertHasNoErrors()
            ->assertSee(__('permissions.preview_high_risk'));
        $preview = $page->get('preview');
        $this->assertIsString($preview['token'] ?? null);
        $this->assertCount(5, $preview['changes']);
        $this->assertEqualsCanonicalizing(self::OFFLINE_KEYS, array_column($preview['changes'], 'key'));
        $page->call('saveRole')->assertHasNoErrors();

        $this->assertSame($this->sortedGrants([
            'offline.orders.view' => ['own'],
            'offline.customers.view' => ['own'],
            ...array_fill_keys(self::OFFLINE_KEYS, ['own']),
        ]), $this->roleGrants($roleId));

        // 再次取消勾选：只移除这 5 项，原有权限与范围保持
        $page->call('toggleStatusCombo', 'offline')->assertHasNoErrors();
        $selected = $page->get('selectedPermissions');
        $this->assertEqualsCanonicalizing(['offline.orders.view', 'offline.customers.view'], $selected);
        foreach (self::OFFLINE_KEYS as $key) {
            $this->assertNotContains($key, $selected);
            $this->assertNull($page->get('scopeSelections.'.str_replace('.', '__', $key)));
        }
        $this->assertSame(['own'], $page->get('scopeSelections.offline__orders__view'));
        $this->assertSame(['own'], $page->get('scopeSelections.offline__customers__view'));
        $this->assertFalse($page->viewData('statusCombos')['offline']['checked']);

        $page->set('reason', '撤销未结算订单状态组合')->call('previewChanges')->assertHasNoErrors();
        $preview = $page->get('preview');
        $this->assertCount(5, $preview['changes']);
        $this->assertEqualsCanonicalizing(self::OFFLINE_KEYS, array_column($preview['changes'], 'key'));
        $page->call('saveRole')->assertHasNoErrors();

        $this->assertSame($this->sortedGrants([
            'offline.orders.view' => ['own'],
            'offline.customers.view' => ['own'],
        ]), $this->roleGrants($roleId));
    }

    public function test_direct_combo_creates_then_clears_a_new_role_through_preview_and_save(): void
    {
        $page = Livewire::test(RolePermissions::class);
        $page->assertSee(__('permissions.status_combos.title'))
            ->assertSeeHtml('wire:click="toggleStatusCombo(\'direct\')"')
            ->assertDontSee(__('permissions.status_combos.unavailable'));
        $combos = $page->viewData('statusCombos');
        $this->assertTrue($combos['direct']['enabled']);
        $this->assertFalse($combos['direct']['checked']);

        $page->call('toggleStatusCombo', 'direct')->assertHasNoErrors();
        $selected = $page->get('selectedPermissions');
        $this->assertEqualsCanonicalizing(self::DIRECT_KEYS, $selected);
        foreach (self::DIRECT_KEYS as $key) {
            $this->assertSame(['own'], $page->get('scopeSelections.'.str_replace('.', '__', $key)));
        }
        $combos = $page->viewData('statusCombos');
        $this->assertTrue($combos['direct']['checked']);
        $this->assertFalse($combos['offline']['checked']);

        $page->set('key', 'combo_direct_new')
            ->set('name', '直客状态补录')
            ->set('reason', '新增直客快捷授权角色')
            ->call('previewChanges')
            ->assertHasNoErrors()
            ->assertSee(__('permissions.preview_high_risk'));
        $preview = $page->get('preview');
        $this->assertIsString($preview['token'] ?? null);
        $this->assertCount(5, $preview['changes']);
        $this->assertEqualsCanonicalizing(self::DIRECT_KEYS, array_column($preview['changes'], 'key'));
        $page->call('saveRole')->assertHasNoErrors();

        $roleId = (int) BusinessRole::query()->where('key', 'combo_direct_new')->value('id');
        $this->assertGreaterThan(0, $roleId);
        $this->assertSame(
            $this->sortedGrants(array_fill_keys(self::DIRECT_KEYS, ['own'])),
            $this->roleGrants($roleId),
        );

        // 再次取消勾选：只移除 5 项，保存后角色不再保留这些权限
        $page->call('toggleStatusCombo', 'direct')->assertHasNoErrors();
        $this->assertSame([], $page->get('selectedPermissions'));
        foreach (self::DIRECT_KEYS as $key) {
            $this->assertNull($page->get('scopeSelections.'.str_replace('.', '__', $key)));
        }
        $this->assertFalse($page->viewData('statusCombos')['direct']['checked']);

        $page->set('reason', '撤销直客快捷授权')->call('previewChanges')->assertHasNoErrors();
        $preview = $page->get('preview');
        $this->assertCount(5, $preview['changes']);
        $this->assertSame([], array_values(array_filter(array_column($preview['changes'], 'after'))));
        $page->call('saveRole')->assertHasNoErrors();
        $this->assertSame([], $this->roleGrants($roleId));
    }

    public function test_offline_combo_reuses_existing_group_scope_without_widening_other_grants(): void
    {
        $roleId = $this->gateway->saveRole(null, 'combo_scope_group', '组范围补录角色', '', [
            'offline.orders.view' => ['group'],
            'offline.orders.update' => ['group'],
            'offline.customers.view' => ['own'],
        ], '初始角色', $this->admin->id);

        $page = Livewire::test(RolePermissions::class)->call('editRole', $roleId)
            ->call('toggleStatusCombo', 'offline')->assertHasNoErrors();
        foreach (self::OFFLINE_KEYS as $key) {
            $this->assertSame(['group'], $page->get('scopeSelections.'.str_replace('.', '__', $key)));
        }
        $this->assertSame(['group'], $page->get('scopeSelections.offline__orders__view'));
        $this->assertSame(['group'], $page->get('scopeSelections.offline__orders__update'));
        $this->assertSame(['own'], $page->get('scopeSelections.offline__customers__view'));

        $page->set('reason', '按现有业务组范围快捷授权')->call('previewChanges')->assertHasNoErrors();
        $preview = $page->get('preview');
        $this->assertCount(5, $preview['changes']);
        foreach ($preview['changes'] as $change) {
            $this->assertSame(['group'], $change['after']);
        }
        $page->call('saveRole')->assertHasNoErrors();

        $grants = $this->roleGrants($roleId);
        foreach (self::OFFLINE_KEYS as $key) {
            $this->assertSame(['group'], $grants[$key]);
        }
        $this->assertSame(['group'], $grants['offline.orders.view']);
        $this->assertSame(['group'], $grants['offline.orders.update']);
        $this->assertSame(['own'], $grants['offline.customers.view']);
        foreach ($grants as $key => $scopes) {
            $this->assertNotContains('organization_read', $scopes, $key.' must not gain organization_read');
        }
    }

    public function test_offline_combo_keeps_existing_own_scope_and_falls_back_to_lowest_allowed_scope(): void
    {
        // 已有 own：保持 own（含已选中的 cancel 本身）
        $ownRole = $this->gateway->saveRole(null, 'combo_scope_own', '本人范围补录角色', '', [
            'offline.orders.view' => ['own'],
            'offline.orders.cancel' => ['own'],
        ], '初始角色', $this->admin->id);
        $ownPage = Livewire::test(RolePermissions::class)->call('editRole', $ownRole);
        $this->assertFalse($ownPage->viewData('statusCombos')['offline']['checked']);
        $ownPage->call('toggleStatusCombo', 'offline')->assertHasNoErrors();
        foreach (self::OFFLINE_KEYS as $key) {
            $this->assertSame(['own'], $ownPage->get('scopeSelections.'.str_replace('.', '__', $key)));
        }
        $ownPage->set('reason', '保持本人范围')->call('previewChanges')->assertHasNoErrors();
        $this->assertCount(4, $ownPage->get('preview')['changes']);
        $ownPage->call('saveRole')->assertHasNoErrors();
        $ownGrants = $this->roleGrants($ownRole);
        foreach (self::OFFLINE_KEYS as $key) {
            $this->assertSame(['own'], $ownGrants[$key]);
        }
        $this->assertSame(['own'], $ownGrants['offline.orders.view']);

        // 没有任何已选订单权限：使用最低范围 own，不跟随 customers 的 group
        $fallbackRole = $this->gateway->saveRole(null, 'combo_scope_fallback', '无订单权限角色', '', [
            'offline.customers.view' => ['group'],
        ], '初始角色', $this->admin->id);
        $fallbackPage = Livewire::test(RolePermissions::class)->call('editRole', $fallbackRole)
            ->call('toggleStatusCombo', 'offline')->assertHasNoErrors();
        foreach (self::OFFLINE_KEYS as $key) {
            $this->assertSame(['own'], $fallbackPage->get('scopeSelections.'.str_replace('.', '__', $key)));
        }
        $this->assertSame(['group'], $fallbackPage->get('scopeSelections.offline__customers__view'));
        $fallbackPage->set('reason', '最低范围授权')->call('previewChanges')->assertHasNoErrors();
        $fallbackPage->call('saveRole')->assertHasNoErrors();
        $fallbackGrants = $this->roleGrants($fallbackRole);
        foreach (self::OFFLINE_KEYS as $key) {
            $this->assertSame(['own'], $fallbackGrants[$key]);
        }
        $this->assertSame(['group'], $fallbackGrants['offline.customers.view']);

        // 仅有 orders.view 的公司级只读：新键不能复用 organization_read，回落到 own
        $readRole = $this->gateway->saveRole(null, 'combo_scope_org_read', '公司只读角色', '', [
            'offline.orders.view' => ['organization_read'],
        ], '初始角色', $this->admin->id);
        $readPage = Livewire::test(RolePermissions::class)->call('editRole', $readRole)
            ->call('toggleStatusCombo', 'offline')->assertHasNoErrors();
        foreach (self::OFFLINE_KEYS as $key) {
            $this->assertSame(['own'], $readPage->get('scopeSelections.'.str_replace('.', '__', $key)));
        }
        $this->assertSame(['organization_read'], $readPage->get('scopeSelections.offline__orders__view'));
        $readPage->set('reason', '公司只读订单视图的最小范围补录')->call('previewChanges')->assertHasNoErrors();
        $readPage->call('saveRole')->assertHasNoErrors();
        $readGrants = $this->roleGrants($readRole);
        foreach (self::OFFLINE_KEYS as $key) {
            $this->assertSame(['own'], $readGrants[$key]);
        }
        $this->assertSame(['organization_read'], $readGrants['offline.orders.view']);
    }

    public function test_direct_combo_never_widens_scope_beyond_allowed_and_keeps_existing_scopes(): void
    {
        $roleId = $this->gateway->saveRole(null, 'combo_direct_scope', '直客范围角色', '', [
            'direct.orders.view' => ['own', 'organization_read'],
            'direct.orders.cancel' => ['own'],
            'direct.customers.view' => ['organization_read'],
        ], '初始角色', $this->admin->id);

        $page = Livewire::test(RolePermissions::class)->call('editRole', $roleId);
        $this->assertFalse($page->viewData('statusCombos')['direct']['checked']);
        $page->call('toggleStatusCombo', 'direct')->assertHasNoErrors();
        foreach (self::DIRECT_KEYS as $key) {
            $this->assertSame(['own'], $page->get('scopeSelections.'.str_replace('.', '__', $key)));
        }
        $this->assertEqualsCanonicalizing(['own', 'organization_read'], $page->get('scopeSelections.direct__orders__view'));
        $this->assertSame(['own'], $page->get('scopeSelections.direct__orders__cancel'));
        $this->assertSame(['organization_read'], $page->get('scopeSelections.direct__customers__view'));

        $page->set('reason', '直客快捷授权')->call('previewChanges')->assertHasNoErrors();
        $this->assertCount(4, $page->get('preview')['changes']);
        $page->call('saveRole')->assertHasNoErrors();

        $grants = $this->roleGrants($roleId);
        foreach (self::DIRECT_KEYS as $key) {
            $this->assertSame(['own'], $grants[$key]);
        }
        $this->assertSame(['organization_read', 'own'], $grants['direct.orders.view']);
        $this->assertSame(['organization_read'], $grants['direct.customers.view']);

        // 取消勾选：只移除 5 键，既有范围与其它权限保持不变
        $page->call('toggleStatusCombo', 'direct')->assertHasNoErrors();
        $selected = $page->get('selectedPermissions');
        $this->assertEqualsCanonicalizing(['direct.orders.view', 'direct.customers.view'], $selected);
        foreach (self::DIRECT_KEYS as $key) {
            $this->assertNotContains($key, $selected);
            $this->assertNull($page->get('scopeSelections.'.str_replace('.', '__', $key)));
        }
        $this->assertEqualsCanonicalizing(['own', 'organization_read'], $page->get('scopeSelections.direct__orders__view'));
        $this->assertSame(['organization_read'], $page->get('scopeSelections.direct__customers__view'));
        $page->set('reason', '撤销直客快捷授权')->call('previewChanges')->assertHasNoErrors();
        $page->call('saveRole')->assertHasNoErrors();
        $this->assertSame($this->sortedGrants([
            'direct.orders.view' => ['own', 'organization_read'],
            'direct.customers.view' => ['organization_read'],
        ]), $this->roleGrants($roleId));
    }

    public function test_offline_combo_reuses_order_scopes_from_existing_order_grants_and_keeps_selected_ones(): void
    {
        // 未选 orders.view 但已有 cancel（group）：新键复用已有订单权限的 group 范围
        $cancelRole = $this->gateway->saveRole(null, 'combo_cancel_group', '取消组范围角色', '', [
            'offline.orders.cancel' => ['group'],
        ], '初始角色', $this->admin->id);
        $cancelPage = Livewire::test(RolePermissions::class)->call('editRole', $cancelRole)
            ->call('toggleStatusCombo', 'offline')->assertHasNoErrors();
        foreach (self::OFFLINE_KEYS as $key) {
            $this->assertSame(['group'], $cancelPage->get('scopeSelections.'.str_replace('.', '__', $key)));
        }

        // orders.view=group 与已选 cancel=own 混合：cancel 保持 own，其余新键复用 orders.view 的 group
        $mixedRole = $this->gateway->saveRole(null, 'combo_mixed_scope', '混合范围角色', '', [
            'offline.orders.view' => ['group'],
            'offline.orders.cancel' => ['own'],
        ], '初始角色', $this->admin->id);
        $mixedPage = Livewire::test(RolePermissions::class)->call('editRole', $mixedRole);
        $this->assertFalse($mixedPage->viewData('statusCombos')['offline']['checked']);
        $mixedPage->call('toggleStatusCombo', 'offline')->assertHasNoErrors();
        $this->assertSame(['own'], $mixedPage->get('scopeSelections.offline__orders__cancel'));
        $this->assertSame(['group'], $mixedPage->get('scopeSelections.offline__orders__view'));
        foreach (['offline.orders.complete', 'offline.orders.rollback_completed', 'offline.orders.reopen', 'offline.orders.restore_completion'] as $key) {
            $this->assertSame(['group'], $mixedPage->get('scopeSelections.'.str_replace('.', '__', $key)));
        }

        $mixedPage->set('reason', '混合范围快捷授权')->call('previewChanges')->assertHasNoErrors();
        $this->assertCount(4, $mixedPage->get('preview')['changes']);
        $mixedPage->call('saveRole')->assertHasNoErrors();

        $grants = $this->roleGrants($mixedRole);
        $this->assertSame(['group'], $grants['offline.orders.view']);
        $this->assertSame(['own'], $grants['offline.orders.cancel']);
        foreach (['offline.orders.complete', 'offline.orders.rollback_completed', 'offline.orders.reopen', 'offline.orders.restore_completion'] as $key) {
            $this->assertSame(['group'], $grants[$key]);
        }
    }

    public function test_toggling_the_combo_clears_the_preview_and_save_requires_a_fresh_preview(): void
    {
        $page = Livewire::test(RolePermissions::class);
        $page->call('toggleStatusCombo', 'offline')->assertHasNoErrors();
        $page->set('key', 'combo_preview_guard')
            ->set('name', '预览校验角色')
            ->set('reason', '校验快捷组合预览')
            ->call('previewChanges')
            ->assertHasNoErrors();
        $preview = $page->get('preview');
        $this->assertIsString($preview['token'] ?? null);
        $this->assertCount(5, $preview['changes']);

        // 取消勾选后旧预览失效；未重新预览直接保存必须被拒绝
        $page->call('toggleStatusCombo', 'offline')->assertHasNoErrors();
        $this->assertSame([], $page->get('preview'));
        $page->call('saveRole')->assertHasErrors('preview');
        $this->assertDatabaseMissing('business_roles', ['key' => 'combo_preview_guard']);

        // 重新预览后可正常保存
        $page->call('previewChanges')->assertHasNoErrors();
        $preview = $page->get('preview');
        $this->assertIsString($preview['token'] ?? null);
        $this->assertSame([], $preview['changes']);
        $page->call('saveRole')->assertHasNoErrors();
        $roleId = (int) BusinessRole::query()->where('key', 'combo_preview_guard')->value('id');
        $this->assertGreaterThan(0, $roleId);
        $this->assertSame([], $this->roleGrants($roleId));
    }

    public function test_status_combos_only_render_on_the_roles_tab_and_reject_unknown_prefixes(): void
    {
        $page = Livewire::test(RolePermissions::class)->set('tab', 'catalog');
        $page->assertDontSeeHtml('data-test="status-combos"')
            ->assertDontSee(__('permissions.status_combos.title'));
        $this->assertSame([], $page->viewData('statusCombos'));

        $page->set('tab', 'roles')->assertSeeHtml('data-test="status-combos"');
        $page->call('toggleStatusCombo', 'offline.orders')->assertHasErrors('preview');
        $this->assertSame([], $page->get('selectedPermissions'));
        $this->assertSame([], $page->get('scopeSelections'));
    }

    public function test_view_only_user_cannot_see_or_trigger_status_combos(): void
    {
        $viewerRole = $this->gateway->saveRole(null, 'combo_viewer_role', '查看角色', '', [
            'auth.roles.view' => ['none'],
        ], '初始角色', $this->admin->id);
        $viewer = User::factory()->create();
        $this->gateway->assignRoles($viewer->id, [$viewerRole], 'test', $this->admin->id, $viewer->fresh()->permission_version);
        $roleCount = DB::table('business_roles')->count();
        $this->actingAs($viewer);

        $page = Livewire::test(RolePermissions::class);
        $page->assertSee(__('permissions.title'))
            ->assertDontSeeHtml('data-test="status-combos"')
            ->assertDontSeeHtml('wire:click="toggleStatusCombo(')
            ->assertDontSee(__('permissions.status_combos.title'));
        $this->assertSame([], $page->viewData('statusCombos'));
        Livewire::test(RolePermissions::class)->call('toggleStatusCombo', 'offline')->assertForbidden();
        Livewire::test(RolePermissions::class)->call('toggleStatusCombo', 'direct')->assertForbidden();
        $this->assertSame($roleCount, DB::table('business_roles')->count());
        $this->assertSame(1, DB::table('role_permissions')->where('role_id', $viewerRole)->count());
    }

    public function test_delegated_manager_cannot_grant_or_remove_high_risk_status_permissions_with_the_combo(): void
    {
        $manager = $this->manager();
        $this->delegate($manager, [
            'offline.orders.cancel' => ['own'],
            'offline.orders.reopen' => ['own'],
            'direct.orders.cancel' => ['own'],
            'direct.orders.reopen' => ['own'],
        ]);

        $page = Livewire::test(RolePermissions::class);
        $combos = $page->viewData('statusCombos');
        $this->assertFalse($combos['offline']['enabled']);
        $this->assertFalse($combos['offline']['checked']);
        $this->assertFalse($combos['direct']['enabled']);
        $this->assertFalse($combos['direct']['checked']);
        $page->assertSee(__('permissions.status_combos.unavailable'))
            ->assertSeeHtml('data-test="status-combo-offline"')
            ->assertSeeHtml('data-test="status-combo-direct"')
            ->assertDontSeeHtml('wire:click="toggleStatusCombo(\'offline\')"')
            ->assertDontSeeHtml('wire:click="toggleStatusCombo(\'direct\')"');

        Livewire::test(RolePermissions::class)->call('toggleStatusCombo', 'offline')->assertForbidden();
        Livewire::test(RolePermissions::class)->call('toggleStatusCombo', 'direct')->assertForbidden();
        $freshPage = Livewire::test(RolePermissions::class);
        $this->assertSame([], $freshPage->get('selectedPermissions'));
        $this->assertSame([], $freshPage->get('scopeSelections'));
        $this->assertDatabaseMissing('business_roles', ['key' => 'combo_manager_forged']);

        // 已包含 5 项高风险权限的角色：勾选态可见但禁用，直接调用也不能移除
        $this->actingAs($this->admin);
        $roleId = $this->gateway->saveRole(null, 'combo_existing_high', '已含高风险角色', '', [
            'offline.orders.complete' => ['own'],
            'offline.orders.rollback_completed' => ['own'],
            'offline.orders.cancel' => ['own'],
            'offline.orders.reopen' => ['own'],
            'offline.orders.restore_completion' => ['own'],
        ], '初始角色', $this->admin->id);
        $this->delegate($manager, [
            'offline.orders.cancel' => ['own'],
            'offline.orders.reopen' => ['own'],
        ], [$roleId]);

        $rolePage = Livewire::test(RolePermissions::class)->call('editRole', $roleId);
        $combos = $rolePage->viewData('statusCombos');
        $this->assertTrue($combos['offline']['checked']);
        $this->assertFalse($combos['offline']['enabled']);
        $rolePage->assertSee(__('permissions.status_combos.unavailable'))
            ->assertDontSeeHtml('wire:click="toggleStatusCombo(\'offline\')"');
        $rolePage->call('toggleStatusCombo', 'offline')->assertForbidden();
        $this->assertSame(
            $this->sortedGrants(array_fill_keys(self::OFFLINE_KEYS, ['own'])),
            $this->roleGrants($roleId),
        );
    }

    public function test_status_combo_labels_are_localized_in_both_locales_without_raw_keys(): void
    {
        App::setLocale('zh_CN');
        $zh = Livewire::test(RolePermissions::class);
        $zh->assertSee('未结算订单状态管理')
            ->assertSee(__('permissions.status_combos.description'))
            ->assertSee(__('permissions.status_combos.scope_hint'))
            ->assertSee('线下订单（offline）')
            ->assertSee('直客订单（direct）')
            ->assertSee('批量选择确认完成、回退已完成、取消（作废）、重新打开、恢复原完成状态 5 项权限。')
            ->assertDontSee('permissions.status_combos.')
            ->assertDontSee('미정산');

        App::setLocale('ko_KR');
        $ko = Livewire::test(RolePermissions::class);
        $ko->assertSee('미정산 주문 상태 관리')
            ->assertSee(__('permissions.status_combos.description'))
            ->assertSee(__('permissions.status_combos.scope_hint'))
            ->assertSee('오프라인 주문(offline)')
            ->assertSee('직접 고객 주문(direct)')
            ->assertSee(__('permissions.status_combos.offline.description'))
            ->assertDontSee('permissions.status_combos.')
            ->assertDontSee('未结算');
    }

    private function manager(): User
    {
        $role = $this->gateway->saveRole(null, 'status_combo_manager', 'manager', '', [
            'auth.roles.view' => ['none'],
            'auth.roles.manage' => ['none'],
            'auth.scopes.assign' => ['none'],
        ], 'test', $this->admin->id);
        $user = User::factory()->create();
        $this->gateway->assignRoles($user->id, [$role], 'test', $this->admin->id, $user->fresh()->permission_version);

        return $user;
    }

    /**
     * @param  array<string, list<string>>  $grants
     * @param  list<int>  $roles
     */
    private function delegate(User $user, array $grants, array $roles = []): void
    {
        $this->actingAs($this->admin);
        $this->gateway->setDelegation($user->id, [
            'permission_scopes' => $grants,
            'role_ids' => $roles,
            'user_ids' => [],
            'business_group_ids' => [],
        ], 'test', $this->admin->id, $user->fresh()->permission_version);
        $this->actingAs($user);
    }

    /** @return array<string, list<string>> */
    private function roleGrants(int $roleId): array
    {
        $grants = [];
        foreach (DB::table('role_permissions')->where('role_id', $roleId)->orderBy('permission_key')->get() as $row) {
            $decoded = json_decode((string) $row->scope_keys, true, 512, JSON_THROW_ON_ERROR);
            $scopes = [];
            foreach (is_array($decoded) ? $decoded : [] as $scope) {
                if (is_string($scope)) {
                    $scopes[] = $scope;
                }
            }
            sort($scopes);
            $grants[(string) $row->permission_key] = $scopes;
        }
        ksort($grants);

        return $grants;
    }

    /**
     * @param  array<string, list<string>>  $grants
     * @return array<string, list<string>>
     */
    private function sortedGrants(array $grants): array
    {
        foreach ($grants as &$scopes) {
            sort($scopes);
        }
        unset($scopes);
        ksort($grants);

        return $grants;
    }
}
