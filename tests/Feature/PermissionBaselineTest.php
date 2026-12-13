<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Services\PermissionCatalog;
use App\Modules\Auth\Http\Middleware\EnsurePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PermissionBaselineTest extends TestCase
{
    use RefreshDatabase;

    public function test_code_inventory_keeps_initial_grants_separate_from_route_guards_and_runtime_permissions(): void
    {
        DB::enableQueryLog();
        $report = $this->baseline();
        $this->assertSame([], DB::getQueryLog());
        $this->assertEquals(PermissionCatalog::all(), $report['catalog']);
        $this->assertSame('super_admin', $report['catalog_bypass']);
        $this->assertArrayNotHasKey('super_admin', $report['initial_grants']);
        $this->assertSame(['own', 'group'], $report['initial_grants']['customer_service']['offline.customers.view']);
        $this->assertSame(['group'], $report['initial_grants']['bd_manager']['offline.customers.view']);
        $this->assertSame(['own'], $report['initial_grants']['direct_customer_manager']['direct.customers.view']);
        $this->assertSame(['none'], $report['initial_grants']['operations_director']['config.users.view']);
        $this->assertArrayNotHasKey('stored_comparison', $report);
        $routes = collect($report['routes'])->keyBy('name');
        $this->assertSame([['direct.orders.view', 'offline.orders.view']], $routes['orders.index']['permission_groups']);
        $this->assertSame([], $routes['access.index']['permission_groups']);
        $this->assertTrue($routes['access.index']['auth']);
        $this->assertContains('EnsureConfigurationAccess', $routes['configuration.index']['auth_middleware']);
        $this->assertContains('EnsureSuperAdmin', $routes['configuration.data-maintenance']['auth_middleware']);
        $this->assertFalse($routes->has('account.invitation'));
        $this->assertSame($report, $this->baseline());
    }

    public function test_unregistered_keys_fail_even_inside_a_group_or_on_a_route_without_auth_middleware(): void
    {
        Route::middlewareGroup('baseline.guards', ['auth:web', 'permission:dashboard.view,missing.key']);
        Route::get('/baseline-group', fn () => null)->middleware(['baseline.guards', 'permission:reports.query'])->name('baseline.group');
        Route::get('/baseline-direct', fn () => null)->middleware(EnsurePermission::class.':missing.direct')->name('baseline.direct');
        Route::get('/baseline-excluded', fn () => null)->middleware(['auth', 'permission:missing.excluded'])->withoutMiddleware(EnsurePermission::class.':missing.excluded');

        $report = $this->baseline([], 1);
        $routes = collect($report['routes'])->keyBy('name');
        $this->assertSame(['missing.direct', 'missing.key'], $report['unknown_route_keys']);
        $this->assertTrue($routes['baseline.group']['auth']);
        $this->assertSame([['dashboard.view', 'missing.key'], ['reports.query']], $routes['baseline.group']['permission_groups']);
        $this->assertFalse($routes['baseline.direct']['auth']);
        $summary = $this->baseline(['--summary' => true], 1);
        $this->assertArrayNotHasKey('routes', $summary);
        $this->assertSame($report['unknown_route_keys'], $summary['unknown_route_keys']);
    }

    public function test_stored_comparison_preserves_customized_templates_and_excludes_unrelated_roles(): void
    {
        $role = DB::table('business_roles')->where('key', 'customer_service')->value('id');
        $grants = DB::table('role_permissions')->where('role_id', $role);
        (clone $grants)->where('permission_key', 'offline.customers.view')->update(['scope_keys' => '["group"]']);
        (clone $grants)->where('permission_key', 'dashboard.export')->delete();
        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_key' => 'direct.customers.view', 'scope_keys' => '["own"]']);
        DB::table('business_roles')->insert(['key' => 'private_role', 'name' => 'PRIVATE-NAME']);
        $before = $grants->orderBy('id')->get();

        $report = $this->baseline(['--stored' => true]);
        $this->assertSame(['own', 'group'], $report['initial_grants']['customer_service']['offline.customers.view']);
        $this->assertSame(['bd_manager', 'customer_service', 'direct_customer_manager'], array_keys($report['stored_comparison']));
        $this->assertSame([
            'status' => 'active', 'invalid_grants' => 0, 'added' => ['direct.customers.view'],
            'removed' => ['dashboard.export'], 'changed_scopes' => ['offline.customers.view'],
        ], $report['stored_comparison']['customer_service']);
        $this->assertStringNotContainsString('PRIVATE-NAME', json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertEquals($before, $grants->get());
    }

    public function test_invalid_stored_grants_and_missing_builtins_are_detected_without_dumping_raw_values(): void
    {
        DB::table('business_roles')->where('key', 'direct_customer_manager')->update(['key' => 'renamed_role']);
        $role = DB::table('business_roles')->where('key', 'customer_service')->value('id');
        foreach (['db_only_key' => '["own"]', 'settlements.generate' => '["group"]', 'direct.customers.view' => '["group"]', 'auth.roles.view' => '{"private":"none"}'] as $key => $json) {
            DB::table('role_permissions')->insert(['role_id' => $role, 'permission_key' => $key, 'scope_keys' => $json]);
        }
        $report = $this->baseline(['--stored' => true, '--summary' => true], 1);
        $this->assertSame(4, $report['stored_comparison']['customer_service']['invalid_grants']);
        $this->assertSame('missing', $report['stored_comparison']['direct_customer_manager']['status']);
        $this->assertStringNotContainsString('db_only_key', json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('private', json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function test_stored_inventory_refuses_authenticated_contexts_without_a_partial_report(): void
    {
        $this->actingAs(User::factory()->create());
        $this->assertSame(['errors' => ['stored_comparison_failed' => 1]], $this->baseline(['--stored' => true], 1));
    }

    private function baseline(array $options = [], int $exit = 0): array
    {
        $this->assertSame($exit, Artisan::call('app:permission-baseline', $options));

        return json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    }
}
