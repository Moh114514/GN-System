<?php

namespace App\Modules\Auth\Application\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class StoredTemplateComparison
{
    /**
     * Report differences without exposing database-only keys, employee data or free text.
     * A valid customization is evidence to preserve, not an error to repair.
     *
     * @param  array<string, array<string, list<string>>>  $templates
     * @return array<string, array{status: string, invalid_grants: int, added: list<string>, removed: list<string>, changed_scopes: list<string>}>
     */
    public function compare(array $templates): array
    {
        if (! app()->runningInConsole() || Auth::check()) {
            throw new AuthorizationException('Template diagnostics require an unattended console.');
        }

        $rows = DB::table('business_roles as r')
            ->leftJoin('role_permissions as p', 'p.role_id', '=', 'r.id')
            ->whereIn('r.key', array_keys($templates))
            ->orderBy('r.key')->orderBy('p.permission_key')
            ->get(['r.key', 'r.is_builtin', 'r.is_active', 'r.deleted_at', 'p.permission_key', 'p.scope_keys'])
            ->groupBy('key');

        $result = [];
        foreach ($templates as $key => $initial) {
            $grants = $rows->get($key);
            $role = $grants?->first();
            $status = match (true) {
                $role === null => 'missing',
                ! $role->is_builtin => 'not_builtin',
                $role->deleted_at !== null => 'deleted',
                ! $role->is_active => 'inactive',
                default => 'active',
            };
            $seen = $added = $changed = [];
            $invalid = 0;
            foreach ($grants ?? [] as $grant) {
                $permission = $grant->permission_key;
                if ($permission === null) {
                    continue;
                }
                $seen[$permission] = true;
                $scopes = json_decode($grant->scope_keys, false, 512, JSON_THROW_ON_ERROR);
                if (! $this->valid($permission, $scopes)) {
                    $invalid++;
                } elseif (! isset($initial[$permission])) {
                    $added[] = $permission;
                } elseif (array_diff($scopes, $initial[$permission]) !== [] || array_diff($initial[$permission], $scopes) !== []) {
                    $changed[] = $permission;
                }
            }
            $result[$key] = [
                'status' => $status, 'invalid_grants' => $invalid, 'added' => $added,
                'removed' => array_keys(array_diff_key($initial, $seen)), 'changed_scopes' => $changed,
            ];
        }

        return $result;
    }

    private function valid(string $permission, mixed $scopes): bool
    {
        if (! PermissionCatalog::has($permission) || ! is_array($scopes) || $scopes === []) {
            return false;
        }
        $definition = PermissionCatalog::definition($permission);
        foreach ($scopes as $scope) {
            if (! in_array($scope, $definition['scopes'], true)) {
                return false;
            }
        }

        return ! $definition['system_only'];
    }
}
