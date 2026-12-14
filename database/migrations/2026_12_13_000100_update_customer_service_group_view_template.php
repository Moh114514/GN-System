<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->updateBuiltInCustomerServiceViewScope(['own'], ['group', 'own']);
    }

    public function down(): void
    {
        $this->updateBuiltInCustomerServiceViewScope(['group', 'own'], ['own']);
    }

    /**
     * @param  list<string>  $expectedScopes
     * @param  list<string>  $targetScopes
     */
    private function updateBuiltInCustomerServiceViewScope(array $expectedScopes, array $targetScopes): void
    {
        DB::transaction(function () use ($expectedScopes, $targetScopes): void {
            $role = DB::table('business_roles')
                ->where('key', 'customer_service')
                ->where('is_builtin', true)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first(['id', 'version']);

            if ($role === null) {
                return;
            }

            $permission = DB::table('role_permissions')
                ->where('role_id', $role->id)
                ->where('permission_key', 'offline.customers.view')
                ->lockForUpdate()
                ->first(['id', 'scope_keys']);

            if ($permission === null) {
                return;
            }

            $currentScopes = json_decode((string) $permission->scope_keys, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($currentScopes)) {
                return;
            }

            $normalized = array_values(array_unique(array_filter($currentScopes, 'is_string')));
            sort($normalized);
            sort($expectedScopes);
            if ($normalized !== $expectedScopes) {
                return;
            }

            sort($targetScopes);
            DB::table('role_permissions')
                ->where('id', $permission->id)
                ->update([
                    'scope_keys' => json_encode($targetScopes, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);

            DB::table('business_roles')
                ->where('id', $role->id)
                ->update([
                    'version' => ((int) $role->version) + 1,
                    'updated_at' => now(),
                ]);

            $holderIds = DB::table('user_business_roles')
                ->where('role_id', $role->id)
                ->pluck('user_id')
                ->all();

            if ($holderIds !== []) {
                DB::table('users')
                    ->whereIn('id', $holderIds)
                    ->increment('permission_version');
            }
        });
    }
};
