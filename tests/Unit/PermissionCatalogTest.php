<?php

namespace Tests\Unit;

use App\Modules\Auth\Application\Services\LegacyPermissionTemplates;
use App\Modules\Auth\Application\Services\PermissionCatalog;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PermissionCatalogTest extends TestCase
{
    public function test_catalog_contains_module_permissions_with_safe_metadata(): void
    {
        $catalog = PermissionCatalog::all();

        self::assertNotEmpty($catalog);
        self::assertArrayHasKey('dashboard.view', $catalog);
        self::assertArrayHasKey('offline.orders.rollback_completed', $catalog);
        self::assertArrayHasKey('auth.permissions.assign', $catalog);
        self::assertSame(['own', 'organization_read'], $catalog['direct.customers.view']['scopes']);
        self::assertSame(['own', 'group', 'organization_read'], $catalog['offline.customers.view']['scopes']);
        self::assertContains('offline.customers.view', $catalog['offline.customers.sensitive.view']['requires']);
        self::assertSame('sensitive', $catalog['offline.order_evidence.download']['risk']);
        self::assertTrue($catalog['settlements.generate']['system_only']);

        foreach ($catalog as $permission => $definition) {
            self::assertNotSame('', $definition['label'], $permission);
            self::assertNotSame('', $definition['module'], $permission);
            self::assertContains($definition['risk'], ['normal', 'sensitive', 'high']);
            self::assertNotEmpty($definition['scopes']);
            self::assertSame([], array_values(array_diff($definition['scopes'], ['own', 'group', 'organization_read', 'none'])));
            foreach ($definition['requires'] as $required) {
                self::assertArrayHasKey($required, $catalog, "{$permission} requires an unknown permission");
            }
        }
    }

    public function test_unknown_permissions_are_rejected(): void
    {
        self::assertTrue(PermissionCatalog::has('dashboard.view'));
        self::assertFalse(PermissionCatalog::has('dashboard.nope'));
        $this->expectException(InvalidArgumentException::class);
        PermissionCatalog::definition('dashboard.nope');
    }

    public function test_legacy_templates_are_role_specific_and_super_admin_is_complete(): void
    {
        $superAdmin = LegacyPermissionTemplates::forRole('super_admin');
        self::assertCount(count(PermissionCatalog::all()), $superAdmin);
        self::assertArrayNotHasKey('auth.roles.manage', LegacyPermissionTemplates::forRole('operations_director'));
        self::assertArrayHasKey('settlements.view', LegacyPermissionTemplates::forRole('bd_manager'));
        self::assertArrayNotHasKey('institutions.sales.view', LegacyPermissionTemplates::forRole('bd_manager'));
        self::assertArrayNotHasKey('offline.orders.update', LegacyPermissionTemplates::forRole('customer_service'));
        self::assertArrayHasKey('direct.customers.view', LegacyPermissionTemplates::forRole('direct_customer_manager'));
    }

    public function test_unknown_legacy_roles_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LegacyPermissionTemplates::forRole('finance_staff');
    }
}
