<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * S05 regression: lifting a personal deny must not widen a delegated manager's
 * authority beyond the delegation boundary, including data scopes and the
 * dependencies that become usable again with the restored permission.
 */
final class DelegatedOverrideRestorationTest extends TestCase
{
    use RefreshDatabase;

    private const VIEW = 'offline.customers.view';

    private const UPDATE = 'offline.customers.update';

    private User $admin;

    private PermissionManagementGateway $permissions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->permissions = app(PermissionManagementGateway::class);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function denyLiftingEffects(): iterable
    {
        yield 'restore inherit' => ['inherit', []];
        yield 'replace with own grant' => ['grant', ['own']];
    }

    /** @param list<string> $scopes */
    #[DataProvider('denyLiftingEffects')]
    public function test_delegated_manager_cannot_lift_a_deny_beyond_the_boundary(string $effect, array $scopes): void
    {
        [$manager, $target] = $this->delegatedScenario(
            [self::VIEW => ['own']],
            [
                [self::VIEW => ['own']],
                [self::VIEW => ['organization_read']],
            ],
        );
        $this->denyAsAdmin($target, self::VIEW);
        $before = $this->permissionState($target, self::VIEW);

        $this->assertForbidden(function () use ($manager, $target, $effect, $scopes): void {
            $this->permissions->setOverride($target->id, self::VIEW, $effect, $scopes, '尝试解除超管撤销', $manager->id, $this->version($target));
        });

        $this->assertDenyUnchanged($target, self::VIEW, $before);
    }

    public function test_delegated_manager_cannot_lift_a_deny_for_a_pending_target_outside_the_boundary(): void
    {
        [$manager, $target] = $this->delegatedScenario(
            [self::VIEW => ['own']],
            [
                [self::VIEW => ['group']],
                [self::VIEW => ['organization_read']],
            ],
            targetAttributes: ['invitation_status' => 'sent'],
        );
        $this->denyAsAdmin($target, self::VIEW);
        $this->assertFalse(app(AccessContextResolver::class)->forUser($target)->allows(self::VIEW));
        $before = $this->permissionState($target, self::VIEW);

        $this->assertForbidden(function () use ($manager, $target): void {
            $this->permissions->setOverride($target->id, self::VIEW, 'inherit', [], '待接受账号也不能恢复超范围权限', $manager->id, $this->version($target));
        });

        $this->assertDenyUnchanged($target, self::VIEW, $before);
    }

    public function test_restoring_a_scoped_override_requires_scope_assignment_permission(): void
    {
        [$manager, $target] = $this->delegatedScenario(
            [self::VIEW => ['group']],
            [[self::VIEW => ['group']]],
            managerCanAssignScopes: false,
        );
        $this->denyAsAdmin($target, self::VIEW);

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('auth.scopes.assign');
        $this->permissions->setOverride($target->id, self::VIEW, 'inherit', [], '无范围分配权限仍尝试恢复', $manager->id, $this->version($target));
    }

    public function test_restoring_a_dependency_cannot_reactivate_a_non_delegated_permission(): void
    {
        [$manager, $target] = $this->delegatedScenario(
            [self::VIEW => ['group']],
            [
                [self::VIEW => ['group']],
                [self::UPDATE => ['own']],
            ],
        );
        $this->denyAsAdmin($target, self::VIEW);
        $resolver = app(AccessContextResolver::class);
        $this->assertFalse($resolver->forUser($target)->allows(self::VIEW));
        $this->assertFalse($resolver->forUser($target)->allows(self::UPDATE));
        $before = $this->permissionState($target, self::VIEW);

        $this->assertForbidden(function () use ($manager, $target): void {
            $this->permissions->setOverride($target->id, self::VIEW, 'inherit', [], '恢复依赖会激活未委托的更新权限', $manager->id, $this->version($target));
        });

        $this->assertDenyUnchanged($target, self::VIEW, $before);
    }

    public function test_extending_read_scope_cannot_enable_sensitive_group_access_through_an_existing_grant(): void
    {
        $sensitive = 'offline.customers.sensitive.view';
        [$manager, $target] = $this->delegatedScenario(
            [self::VIEW => ['group']],
            [[self::VIEW => ['own'], $sensitive => ['group']]],
        );
        $this->assertTrue(app(AccessContextResolver::class)->forUser($target)->allows($sensitive));
        $before = $this->permissionState($target, self::VIEW);
        $this->assertForbidden(function () use ($manager, $target): void {
            $this->permissions->setOverride($target->id, self::VIEW, 'grant', ['group'], '扩大读取将同时开放组内敏感资料', $manager->id, $this->version($target));
        });
        $this->assertSame($before, $this->permissionState($target, self::VIEW));
    }

    public function test_expanding_read_scope_does_not_require_redelegating_an_unchanged_own_permission(): void
    {
        [$manager, $target] = $this->delegatedScenario(
            [self::VIEW => ['group']],
            [[self::VIEW => ['own'], self::UPDATE => ['own']]],
        );
        $this->permissions->setOverride($target->id, self::VIEW, 'grant', ['group'], '扩大读取但不扩大编辑', $manager->id, $this->version($target));
        $context = app(AccessContextResolver::class)->forUser($target);
        $this->assertEqualsCanonicalizing(['own', 'group'], $context->scopesFor(self::VIEW));
        $this->assertSame(['own'], $context->scopesFor(self::UPDATE));
    }

    public function test_delegated_manager_can_restore_when_the_boundary_covers_reactivated_dependencies(): void
    {
        [$manager, $target] = $this->delegatedScenario(
            [self::VIEW => ['group'], self::UPDATE => ['own']],
            [
                [self::VIEW => ['group']],
                [self::UPDATE => ['own']],
            ],
        );
        $this->denyAsAdmin($target, self::VIEW);
        $this->assertFalse(app(AccessContextResolver::class)->forUser($target)->allows(self::UPDATE));

        $beforeVersion = $this->version($target);
        $this->permissions->setOverride($target->id, self::VIEW, 'inherit', [], '在委托范围内恢复读取依赖', $manager->id, $beforeVersion);

        $context = app(AccessContextResolver::class)->forUser($target);
        $this->assertTrue($context->allows(self::VIEW));
        $this->assertTrue($context->allows(self::UPDATE));
        $this->assertSame(['group'], $context->scopesFor(self::VIEW));
        $this->assertSame(['own'], $context->scopesFor(self::UPDATE));
        $this->assertSame($beforeVersion + 1, $this->version($target));
        $this->assertDatabaseMissing('user_permission_overrides', ['user_id' => $target->id, 'permission_key' => self::VIEW]);
        $this->assertPermissionOverrideAudit($manager, $target, self::VIEW, 'inherit');
    }

    public function test_super_admin_can_restore_an_override_outside_any_delegation_boundary(): void
    {
        $target = User::factory()->create();
        $this->assignRoles($target, [
            $this->createRole('admin_restore_group_role', [self::VIEW => ['group']]),
            $this->createRole('admin_restore_organization_role', [self::VIEW => ['organization_read']]),
        ]);
        $this->denyAsAdmin($target, self::VIEW);

        $beforeVersion = $this->version($target);
        $this->permissions->setOverride($target->id, self::VIEW, 'inherit', [], '超管恢复被撤销的多角色范围', $this->admin->id, $beforeVersion);

        $context = app(AccessContextResolver::class)->forUser($target);
        $this->assertTrue($context->allows(self::VIEW));
        $this->assertContains('group', $context->scopesFor(self::VIEW));
        $this->assertContains('organization_read', $context->scopesFor(self::VIEW));
        $this->assertSame($beforeVersion + 1, $this->version($target));
        $this->assertPermissionOverrideAudit($this->admin, $target, self::VIEW, 'inherit');
    }

    /**
     * The manager only receives the management permissions it needs; the target
     * roles are deliberately custom instead of the customer_service template.
     *
     * @param  array<string, list<string>>  $delegatedScopes
     * @param  list<array<string, list<string>>>  $targetRoleGrants
     * @param  array<string, mixed>  $targetAttributes
     * @return array{User, User}
     */
    private function delegatedScenario(array $delegatedScopes, array $targetRoleGrants, bool $managerCanAssignScopes = true, array $targetAttributes = []): array
    {
        $managerGrants = [
            'auth.permissions.assign' => ['none'],
            'config.users.view' => ['none'],
        ];
        if ($managerCanAssignScopes) {
            $managerGrants['auth.scopes.assign'] = ['none'];
        }

        $manager = User::factory()->create();
        $this->assignRoles($manager, [$this->createRole('delegated_override_manager', $managerGrants)]);

        $target = User::factory()->create($targetAttributes);
        $targetRoles = [];
        foreach ($targetRoleGrants as $index => $grants) {
            $targetRoles[] = $this->createRole('delegated_target_role_'.$index, $grants);
        }
        $this->assignRoles($target, $targetRoles);

        $this->permissions->setDelegation($manager->id, [
            'permission_scopes' => $delegatedScopes,
            'business_group_ids' => [],
            'user_ids' => [$target->id],
            'role_ids' => [],
        ], '限定受托员工与数据范围', $this->admin->id, $this->version($manager));

        return [$manager, $target];
    }

    /** @param array<string, list<string>> $grants */
    private function createRole(string $key, array $grants): int
    {
        return $this->permissions->saveRole(null, $key, $key, '', $grants, '测试委托恢复边界', $this->admin->id);
    }

    /** @param list<int> $roleIds */
    private function assignRoles(User $user, array $roleIds): void
    {
        $this->permissions->assignRoles($user->id, $roleIds, '测试业务角色分配', $this->admin->id, $this->version($user));
    }

    private function denyAsAdmin(User $target, string $permission): void
    {
        $this->permissions->setOverride($target->id, $permission, 'deny', [], '超管临时撤销权限', $this->admin->id, $this->version($target));
    }

    /**
     * @return array{override: object|null, version: int, audit_ids: list<int>}
     */
    private function permissionState(User $target, string $permission): array
    {
        return [
            'override' => DB::table('user_permission_overrides')->where('user_id', $target->id)->where('permission_key', $permission)->first(),
            'version' => $this->version($target),
            'audit_ids' => DB::table('activity_log')
                ->where('log_name', 'permissions')
                ->where('event', 'permission_override')
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all(),
        ];
    }

    /** @param array{override: object|null, version: int, audit_ids: list<int>} $before */
    private function assertDenyUnchanged(User $target, string $permission, array $before): void
    {
        $after = $this->permissionState($target, $permission);

        $this->assertNotNull($after['override']);
        $this->assertSame('deny', $after['override']->effect);
        $this->assertEquals($before['override'], $after['override']);
        $this->assertSame($before['version'], $after['version']);
        $this->assertSame($before['audit_ids'], $after['audit_ids']);
        $this->assertFalse(app(AccessContextResolver::class)->forUser($target)->allows($permission));
    }

    private function assertPermissionOverrideAudit(User $actor, User $target, string $permission, string $effect): void
    {
        $entry = DB::table('activity_log')
            ->where('log_name', 'permissions')
            ->where('event', 'permission_override')
            ->where('causer_id', $actor->id)
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($entry);

        $properties = json_decode((string) $entry->properties, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($target->id, $properties['user_id'] ?? null);
        $this->assertSame($permission, $properties['permission'] ?? null);
        $this->assertSame($effect, $properties['effect'] ?? null);
    }

    private function assertForbidden(\Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Expected the delegated override to be forbidden.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    private function version(User $user): int
    {
        return (int) $user->fresh()->permission_version;
    }
}
