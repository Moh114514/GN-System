<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\BusinessGroupManagementGateway;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Application\Services\PermissionCatalog;
use App\Modules\Auth\Application\Services\UserImpersonationService;
use App\Modules\Auth\Domain\UserRole;
use App\Modules\Auth\Presentation\Livewire\RolePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class RolePermissionsFrontendTest extends TestCase
{
    use RefreshDatabase;

    public function test_permissions_page_contains_no_mixed_chinese_and_korean_strings_in_both_locales(): void
    {
        $adminZh = User::factory()->superAdmin()->withTwoFactor()->create([
            'name' => 'AdminZH',
            'preferred_locale' => 'zh_CN',
        ]);
        $staff = User::factory()->create([
            'name' => 'StaffAlpha',
            'email' => 'staff-alpha@example.test',
            'role' => UserRole::CustomerService,
        ]);

        $manager = app(PermissionManagementGateway::class);
        $manager->setOverride(
            userId: $staff->id,
            permission: 'offline.customers.view',
            effect: 'grant',
            scopes: ['own', 'group'],
            reason: 'Audit reason text',
            actorId: $adminZh->id,
            expectedVersion: (int) $staff->fresh()->permission_version,
        );

        foreach (['roles', 'catalog', 'users', 'changes'] as $tab) {
            $query = ['tab' => $tab];
            if ($tab === 'users') {
                $query['userId'] = $staff->id;
            }
            $zhHtml = $this->actingAs($adminZh)
                ->get(route('configuration.roles', $query))
                ->assertOk()
                ->getContent();
            preg_match('/<main\b[^>]*>(?<main>.*?)<\/main>/s', $zhHtml, $zhMain);
            preg_match('/<nav class="crm-nav">(?<nav>.*?)<\/nav>/s', $zhHtml, $zhNav);
            $zhTarget = ($zhMain['main'] ?? $zhHtml).($zhNav['nav'] ?? '');
            $this->assertDoesNotMatchRegularExpression('/[\x{AC00}-\x{D7AF}]/u', $zhTarget, "Found Hangul in zh_CN {$tab} tab");
        }

        $adminKo = User::factory()->superAdmin()->withTwoFactor()->create([
            'name' => 'AdminKO',
            'preferred_locale' => 'ko_KR',
        ]);
        $this->actingAs($adminKo);
        App::setLocale('ko_KR');

        foreach (['roles', 'catalog', 'users', 'changes'] as $tab) {
            $query = ['tab' => $tab];
            if ($tab === 'users') {
                $query['userId'] = $staff->id;
            }
            $koHtml = $this->actingAs($adminKo)
                ->get(route('configuration.roles', $query))
                ->assertOk()
                ->getContent();
            preg_match('/<main\b[^>]*>(?<main>.*?)<\/main>/s', $koHtml, $koMain);
            preg_match('/<nav class="crm-nav">(?<nav>.*?)<\/nav>/s', $koHtml, $koNav);
            $koTarget = ($koMain['main'] ?? $koHtml).($koNav['nav'] ?? '');
            $this->assertDoesNotMatchRegularExpression('/[\x{4E00}-\x{9FFF}]/u', $koTarget, "Found Han characters in ko_KR {$tab} tab");
        }
    }

    public function test_access_context_fingerprint_is_invariant_to_locale_switching(): void
    {
        $user = User::factory()->create(['role' => UserRole::CustomerService]);
        $resolver = app(AccessContextResolver::class);

        App::setLocale('zh_CN');
        $zhFingerprint = $resolver->forUser($user)->fingerprint;

        App::setLocale('ko_KR');
        $koFingerprint = $resolver->forUser($user)->fingerprint;

        $this->assertNotSame('', $zhFingerprint);
        $this->assertSame($zhFingerprint, $koFingerprint);
    }

    public function test_employee_authorization_redesign_deep_link_diagnosis_and_changes_table(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create(['name' => '超级主管']);
        $employee = User::factory()->create([
            'name' => '张小美',
            'email' => 'mei@example.test',
            'role' => UserRole::CustomerService,
        ]);

        $group = app(BusinessGroupManagementGateway::class)->create('GRP-A', '华北一组', $admin->id, null);
        app(BusinessGroupManagementGateway::class)->assignMember(
            businessGroupId: $group['id'],
            userId: $employee->id,
            effectiveFrom: '2026-01-01',
            effectiveUntil: null,
            reason: '入组分配',
            actorId: $admin->id,
            ipAddress: null,
        );

        $this->actingAs($admin);

        // Default users tab shows empty state and tablist before loading an employee.
        $this->get(route('configuration.roles', ['tab' => 'users']))
            ->assertOk()
            ->assertSee('role="tablist"', false)
            ->assertSee('data-test="employee-permissions-empty"', false);

        // Deep link ?tab=users&userId=X auto-loads employee summary and active membership badge.
        $this->get(route('configuration.roles', ['tab' => 'users', 'userId' => $employee->id]))
            ->assertOk()
            ->assertSee('data-test="employee-summary-card"', false)
            ->assertSee('张小美')
            ->assertSee('华北一组')
            ->assertSee('data-test="employee-manage-membership"', false)
            ->assertSee(route('configuration.users-and-notifications'), false);

        $component = Livewire::actingAs($admin)->test(RolePermissions::class, ['tab' => 'users', 'userId' => $employee->id])
            ->assertSet('loadedUserId', $employee->id)
            ->set('overridePermission', 'offline.customers.view')
            ->assertSet('overrideScopes', ['own'])
            ->set('overridePermission', 'config.users.invite')
            ->assertSet('overrideScopes', ['none'])
            ->set('overridePermission', 'offline.orders.update')
            ->set('overrideEffect', 'grant')
            ->set('overrideScopes', ['own'])
            ->set('reason', '临时授权编辑本人订单')
            ->call('saveOverride')
            ->assertHasNoErrors();

        $component->call('prefillInheritOverride', 'offline.orders.update')
            ->assertSet('overridePermission', 'offline.orders.update')
            ->assertSet('overrideEffect', 'inherit')
            ->set('reason', '收回临时订单编辑权限')
            ->call('saveOverride')
            ->assertHasNoErrors();

        // Effective permissions & single-point diagnosis sub-section renders human role labels (no raw role:id).
        $component->set('userSection', 'effective')
            ->assertSee('客服')
            ->assertDontSee('role:')
            ->set('diagnosisPermission', 'offline.customers.view')
            ->assertSee('data-test="permission-diagnosis"', false)
            ->assertSee(__('permissions.diagnosis.allowed'))
            ->set('diagnosisPermission', 'settlements.approve')
            ->assertSee(__('permissions.diagnosis.denied'));

        // Delegation sub-section saves boundary.
        $component->set('userSection', 'delegation')
            ->set('delegateGroupIds', [$group['id']])
            ->set('delegatePermissions', ['offline.customers.view'])
            ->set('delegatePermissionScopes', ['offline__customers__view' => ['own', 'group']])
            ->set('reason', '配置组长委托范围')
            ->call('saveDelegation')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('permission_delegations', ['user_id' => $employee->id]);

        // Changes tab renders structured actor name and localized event label.
        $this->get(route('configuration.roles', ['tab' => 'changes']))
            ->assertOk()
            ->assertSee('超级主管')
            ->assertSee(__('permissions.events.permission_override'))
            ->assertSee(__('permissions.events.delegation_changed'));
    }

    public function test_permission_management_mutations_are_blocked_during_impersonation(): void
    {
        config()->set('app.impersonation_enabled', true);

        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $target = User::factory()->create(['role' => UserRole::CustomerService]);
        $roleId = (int) DB::table('business_roles')->where('key', 'customer_service')->value('id');

        $this->actingAs($admin)->get(route('dashboard'))->assertOk();
        app(UserImpersonationService::class)->start($target, '127.0.0.1');

        $manager = app(PermissionManagementGateway::class);

        $this->assertThrows(function () use ($manager, $target, $admin, $roleId): void {
            $manager->assignRoles($target->id, [$roleId], 'Blocked', $admin->id, (int) $target->permission_version);
        }, HttpException::class);

        $this->assertThrows(function () use ($manager, $target, $admin): void {
            $manager->setOverride($target->id, 'offline.customers.view', 'grant', ['own'], 'Blocked', $admin->id, (int) $target->permission_version);
        }, HttpException::class);

        $this->assertThrows(function () use ($manager, $target, $admin): void {
            $manager->setDelegation($target->id, ['permission_scopes' => [], 'business_group_ids' => [], 'user_ids' => [], 'role_ids' => []], 'Blocked', $admin->id, (int) $target->permission_version);
        }, HttpException::class);

        app(UserImpersonationService::class)->stop();
    }

    public function test_permission_catalog_and_ui_render_human_readable_labels_instead_of_technical_keys(): void
    {
        foreach (['zh_CN', 'ko_KR'] as $locale) {
            App::setLocale($locale);
            $localized = PermissionCatalog::localized();
            $this->assertCount(count(PermissionCatalog::all()), $localized);
            foreach ($localized as $key => $definition) {
                $this->assertNotSame($key, $definition['label'], "Untranslated permission label for {$key} in {$locale}");
                $this->assertStringNotContainsString('permissions.', $definition['label'], "Leaked translation key in label for {$key} in {$locale}");
                $this->assertNotSame($definition['module'], $definition['module_label'], "Untranslated module label for {$definition['module']} in {$locale}");
                $this->assertStringNotContainsString('permissions.', $definition['module_label'], "Leaked translation key in module for {$definition['module']} in {$locale}");
            }
        }

        $adminZh = User::factory()->superAdmin()->withTwoFactor()->create(['preferred_locale' => 'zh_CN']);
        App::setLocale('zh_CN');
        $zhRoles = $this->actingAs($adminZh)->get(route('configuration.roles', ['tab' => 'roles']))->assertOk()->getContent();
        $this->assertStringContainsString('查看总览', $zhRoles);
        $this->assertStringContainsString('线上团队', $zhRoles);
        $this->assertStringContainsString('查看线上团队', $zhRoles);
        $this->assertStringContainsString('线下团队', $zhRoles);
        $this->assertStringContainsString('查看客户', $zhRoles);
        $this->assertStringNotContainsString('>direct.team<', $zhRoles);
        $this->assertStringNotContainsString('>offline.team<', $zhRoles);
        $this->assertStringNotContainsString('>dashboard.view<', $zhRoles);
        $this->assertStringNotContainsString('>search.global.use<', $zhRoles);

        $zhCatalog = $this->actingAs($adminZh)->get(route('configuration.roles', ['tab' => 'catalog']))->assertOk()->getContent();
        $this->assertStringContainsString('查看总览', $zhCatalog);
        $this->assertStringContainsString('线上团队', $zhCatalog);
        $this->assertStringNotContainsString('>direct.team<', $zhCatalog);
        $this->assertStringNotContainsString('>dashboard.view<', $zhCatalog);

        $adminKo = User::factory()->superAdmin()->withTwoFactor()->create(['preferred_locale' => 'ko_KR']);
        App::setLocale('ko_KR');
        $koRoles = $this->actingAs($adminKo)->get(route('configuration.roles', ['tab' => 'roles']))->assertOk()->getContent();
        $this->assertStringContainsString('대시보드 보기', $koRoles);
        $this->assertStringContainsString('온라인 팀', $koRoles);
        $this->assertStringContainsString('오프라인 팀', $koRoles);
        $this->assertStringNotContainsString('>direct.team<', $koRoles);
        $this->assertStringNotContainsString('>dashboard.view<', $koRoles);
    }
}
