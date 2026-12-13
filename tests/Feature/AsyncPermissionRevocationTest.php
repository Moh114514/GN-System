<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Application\Data\SystemOperation;
use App\Modules\DataImport\Application\Services\ImportAuthorization;
use App\Modules\DataImport\Domain\ImportBatchStatus;
use App\Modules\DataImport\Infrastructure\Models\ImportBatch;
use App\Modules\Settlement\Application\Services\SettlementTaskAuthorization;
use App\Modules\Settlement\Infrastructure\Models\SettlementRun;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

final class AsyncPermissionRevocationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{User, ImportBatch, array<string, mixed>} */
    private function importTask(): array
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $user = User::factory()->create();
        $manager = app(PermissionManagementGateway::class);
        $role = $manager->saveRole(null, 'import_operator', 'Import operator', '', [
            'imports.historical.view' => ['none'], 'imports.historical.upload' => ['none'], 'imports.historical.preflight' => ['none'], 'imports.historical.reparse' => ['none'],
        ], 'Limited import operator', $admin->id);
        $manager->assignRoles($user->id, [$role], 'Import scope', $admin->id, $user->fresh()->permission_version);
        $this->actingAs($user);
        $batch = ImportBatch::query()->create(['created_by' => $user->id, 'kind' => 'historical', 'status' => ImportBatchStatus::Uploaded]);
        $snapshot = app(ImportAuthorization::class)->capture($batch, 'upload');
        Auth::logout();

        return [$user, $batch, $snapshot];
    }

    public function test_import_worker_resolves_its_actor_without_an_http_login(): void
    {
        [$user, $batch, $snapshot] = $this->importTask();
        $resolver = app(AccessContextResolver::class);
        $this->assertFalse($resolver->current()->authenticated);
        $actorId = app(ImportAuthorization::class)->execute($batch->refresh(), $snapshot, fn (): ?int => $resolver->current()->userId);
        $this->assertSame($user->id, $actorId);
        $this->assertFalse($resolver->current()->authenticated);
    }

    public function test_import_revocation_fails_the_batch_before_any_parser_side_effect(): void
    {
        [$user, $batch, $snapshot] = $this->importTask();
        $user->update(['is_active' => false]);
        $ran = false;
        try {
            app(ImportAuthorization::class)->execute($batch->refresh(), $snapshot, function () use (&$ran): void {
                $ran = true;
            });
            $this->fail('A disabled employee must not execute a queued import.');
        } catch (AuthorizationException) {
            $this->assertFalse($ran);
            $this->assertSame(ImportBatchStatus::Failed, $batch->refresh()->status);
            $this->assertSame('permissions.task_revoked', $batch->failure_reason_key);
        }
    }

    public function test_revoking_then_restoring_a_permission_does_not_revive_an_old_import(): void
    {
        [$user, $batch, $snapshot] = $this->importTask();
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $manager = app(PermissionManagementGateway::class);
        $manager->setOverride($user->id, 'imports.historical.preflight', 'deny', [], 'Revoke', $admin->id, $user->fresh()->permission_version);
        $manager->setOverride($user->id, 'imports.historical.preflight', 'inherit', [], 'Restore', $admin->id, $user->fresh()->permission_version);
        $this->assertTrue(app(AccessContextResolver::class)->forUserId($user->id)->allows('imports.historical.preflight'));
        $this->expectException(AuthorizationException::class);
        app(ImportAuthorization::class)->execute($batch->refresh(), $snapshot, fn () => $this->fail('Restored permission cannot revive an old task.'));
    }

    public function test_a_superseded_import_cannot_fail_the_newer_parse_attempt(): void
    {
        [$user, $batch, $snapshot] = $this->importTask();
        $this->actingAs($user);
        $newSnapshot = app(ImportAuthorization::class)->capture($batch, 'reparse');
        Auth::logout();
        try {
            app(ImportAuthorization::class)->execute($batch->refresh(), $snapshot, fn () => $this->fail('Superseded task ran.'));
            $this->fail('An old queue delivery must be rejected.');
        } catch (AuthorizationException) {
            $this->assertSame(ImportBatchStatus::Uploaded, $batch->refresh()->status);
        }
        $this->assertTrue(app(ImportAuthorization::class)->execute($batch, $newSnapshot, fn (): bool => true));
    }

    public function test_manual_settlement_revocation_does_not_become_a_system_task(): void
    {
        $admin = User::factory()->superAdmin()->withTwoFactor()->create();
        $this->actingAs($admin);
        $authorization = app(SettlementTaskAuthorization::class)->capture('settlements.generate');
        $run = $this->createRun($authorization);
        $admin->update(['is_active' => false]);
        Auth::logout();
        $ran = false;
        try {
            app(SettlementTaskAuthorization::class)->execute($run->refresh(), function () use (&$ran): void {
                $ran = true;
            });
            $this->fail('A revoked manual task must not obtain scheduled authority.');
        } catch (AuthorizationException) {
            $this->assertFalse($ran);
            $this->assertSame('failed', $run->refresh()->status);
        }
    }

    public function test_unattended_settlement_uses_a_bounded_system_capability_and_restores_context(): void
    {
        $resolver = app(AccessContextResolver::class);
        $authorization = $resolver->asSystem(SystemOperation::SettlementGeneration, fn (): array => app(SettlementTaskAuthorization::class)->capture('settlements.generate'));
        $run = $this->createRun($authorization);
        app(SettlementTaskAuthorization::class)->execute($run->refresh(), function () use ($resolver): void {
            $this->assertTrue($resolver->current()->allows('settlements.generate'));
            $this->assertFalse($resolver->current()->isSuperAdmin());
            $this->assertFalse($resolver->current()->allows('auth.permissions.assign'));
        });
        $this->assertFalse($resolver->current()->authenticated);
    }

    public function test_an_authenticated_caller_cannot_claim_system_execution(): void
    {
        $this->actingAs(User::factory()->superAdmin()->withTwoFactor()->create());
        $this->expectException(AuthorizationException::class);
        app(AccessContextResolver::class)->asSystem(SystemOperation::SettlementGeneration, fn (): bool => true);
    }

    /** @param array<string, mixed> $authorization */
    private function createRun(array $authorization): SettlementRun
    {
        return SettlementRun::query()->create([
            'period_start' => '2026-01-01', 'period_end' => '2026-01-31', 'trigger_source' => 'manual', 'status' => 'queued', 'total_agents' => 0,
            ...$authorization,
        ]);
    }
}
