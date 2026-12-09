<?php

namespace App\Modules\Auth\Presentation\Livewire;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Application\Contracts\UserManagementGateway;
use App\Modules\Auth\Infrastructure\Models\BusinessGroup;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class RolePermissions extends Component
{
    public string $tab = 'roles';

    public int $changePage = 1;

    public string $search = '';

    public ?int $editingRoleId = null;

    public string $key = '';

    public string $name = '';

    public string $description = '';

    public string $reason = '';

    /** @var list<string> */
    public array $selectedPermissions = [];

    /** @var array<string, list<string>> */
    public array $scopeSelections = [];

    /** @var array<string, mixed> */
    public array $preview = [];

    public ?int $selectedUserId = null;

    /** @var list<int> */
    public array $userRoleIds = [];

    public string $overridePermission = '';

    public string $overrideEffect = 'inherit';

    /** @var list<string> */
    public array $overrideScopes = ['own'];

    /** @var list<string> */
    public array $delegatePermissions = [];

    /** @var array<string, list<string>> */
    public array $delegatePermissionScopes = [];

    /** @var list<int> */
    public array $delegateGroupIds = [];

    /** @var list<int> */
    public array $delegateUserIds = [];

    /** @var list<int> */
    public array $delegateRoleIds = [];

    public function editRole(int $id, PermissionManagementGateway $manager): void
    {
        $role = collect($manager->roles())->firstWhere('id', $id);
        abort_if($role === null, 404);
        $this->editingRoleId = $id;
        $this->key = $role['key'];
        $this->name = $role['name'];
        $this->description = $role['description'] ?? '';
        $this->selectedPermissions = array_keys($role['permissions']);
        $this->scopeSelections = [];
        foreach ($role['permissions'] as $key => $scopes) {
            $this->scopeSelections[str_replace('.', '__', $key)] = $scopes;
        }
        $this->preview = [];
    }

    public function newRole(): void
    {
        app(AccessContextResolver::class)->current()->authorize('auth.roles.manage');
        $this->reset('editingRoleId', 'key', 'name', 'description', 'selectedPermissions', 'scopeSelections', 'preview', 'reason');
    }

    public function selectModule(string $module, bool $selected, PermissionManagementGateway $manager): void
    {
        $context = app(AccessContextResolver::class)->current();
        $context->authorize('auth.roles.manage');
        foreach ($manager->catalog() as $key => $definition) {
            if ($definition['module'] !== $module || $definition['system_only'] || $definition['risk'] !== 'normal') {
                continue;
            }
            $this->selectedPermissions = array_values(array_diff($this->selectedPermissions, [$key]));
            if ($selected) {
                $this->selectedPermissions[] = $key;
                $this->scopeSelections[str_replace('.', '__', $key)] ??= [in_array('own', $definition['scopes'], true) ? 'own' : $definition['scopes'][0]];
            }
        }
        $this->preview = [];
    }

    public function previewChanges(PermissionManagementGateway $manager): void
    {
        app(AccessContextResolver::class)->current()->authorize('auth.roles.manage');
        $before = $this->editingRoleId === null ? [] : (collect($manager->roles())->firstWhere('id', $this->editingRoleId)['permissions'] ?? []);
        $this->preview = ['before' => $before, 'after' => $this->grants()];
    }

    public function saveRole(PermissionManagementGateway $manager): void
    {
        $this->editingRoleId = $manager->saveRole($this->editingRoleId, $this->key, $this->name, $this->description, $this->grants(), $this->reason, (int) Auth::id());
        $this->preview = [];
        session()->flash('permission-status', __('permissions.saved'));
    }

    public function copyRole(int $id, PermissionManagementGateway $manager): void
    {
        $newId = $manager->copyRole($id, $this->key, $this->name, $this->reason, (int) Auth::id());
        $this->editRole($newId, $manager);
    }

    public function retireRole(int $id, bool $delete, PermissionManagementGateway $manager): void
    {
        $manager->retireRole($id, $delete, $this->reason, (int) Auth::id());
        $this->newRole();
    }

    public function loadUser(PermissionManagementGateway $manager): void
    {
        abort_if($this->selectedUserId === null, 422);
        $access = $manager->userAccess($this->selectedUserId);
        $this->userRoleIds = $access['role_ids'];
        $delegated = $access['delegation'] === null ? [] : json_decode($access['delegation']->permission_scopes, true, 512, JSON_THROW_ON_ERROR);
        $this->delegatePermissions = array_keys($delegated);
        $this->delegatePermissionScopes = [];
        foreach ($delegated as $key => $scopes) {
            $this->delegatePermissionScopes[str_replace('.', '__', $key)] = $scopes;
        }
        foreach (['business_group_ids' => 'delegateGroupIds', 'user_ids' => 'delegateUserIds', 'role_ids' => 'delegateRoleIds'] as $key => $property) {
            $this->{$property} = $access['delegation'] === null ? [] : json_decode($access['delegation']->{$key}, true, 512, JSON_THROW_ON_ERROR);
        }
    }

    public function saveUserRoles(PermissionManagementGateway $manager): void
    {
        abort_if($this->selectedUserId === null, 422);
        $manager->assignRoles($this->selectedUserId, $this->userRoleIds, $this->reason, (int) Auth::id());
    }

    public function saveOverride(PermissionManagementGateway $manager): void
    {
        abort_if($this->selectedUserId === null, 422);
        $manager->setOverride($this->selectedUserId, $this->overridePermission, $this->overrideEffect, $this->overrideScopes, $this->reason, (int) Auth::id());
    }

    public function saveDelegation(PermissionManagementGateway $manager): void
    {
        abort_if($this->selectedUserId === null, 422);
        $grants = [];
        foreach ($this->delegatePermissions as $key) {
            $grants[$key] = $this->delegatePermissionScopes[str_replace('.', '__', $key)] ?? [];
        }
        $boundary = ['permission_scopes' => $grants, 'business_group_ids' => $this->delegateGroupIds, 'user_ids' => $this->delegateUserIds, 'role_ids' => $this->delegateRoleIds];
        $manager->setDelegation($this->selectedUserId, $boundary, $this->reason, (int) Auth::id());
    }

    public function render(PermissionManagementGateway $manager, UserManagementGateway $users): View
    {
        $context = app(AccessContextResolver::class)->current();
        $canViewRoles = $context->allows('auth.roles.view');
        $canViewCatalog = $context->allowsAny(['auth.roles.view', 'auth.roles.manage', 'auth.roles.assign', 'auth.permissions.assign', 'auth.scopes.assign']);
        $canViewUsers = $context->allows('config.users.view');
        $availableTabs = [];
        if ($canViewRoles) {
            $availableTabs[] = 'roles';
            $availableTabs[] = 'catalog';
        } elseif ($canViewCatalog) {
            $availableTabs[] = 'catalog';
        }
        if ($canViewUsers && $context->allowsAny(['auth.roles.view', 'auth.roles.assign', 'auth.permissions.assign', 'auth.scopes.assign'])) {
            $availableTabs[] = 'users';
        }
        if ($context->allows('auth.changes.view')) {
            $availableTabs[] = 'changes';
        }
        abort_if($availableTabs === [], 403);
        if (! in_array($this->tab, $availableTabs, true)) {
            $this->tab = $availableTabs[0];
        }

        $catalog = $canViewCatalog ? $manager->catalog() : [];
        $groups = collect($catalog)->filter(fn ($row, $key): bool => $this->search === '' || str_contains($key.' '.$row['label'], $this->search))->groupBy('module', preserveKeys: true);

        return view('livewire.auth.role-permissions', [
            'roles' => $canViewRoles ? $manager->roles() : [], 'catalog' => $catalog, 'groups' => $groups,
            'users' => $canViewUsers ? $users->users() : [],
            'userAccess' => $this->selectedUserId !== null && $canViewUsers ? $manager->userAccess($this->selectedUserId) : null,
            'businessGroups' => $context->isSuperAdmin() ? BusinessGroup::query()->orderBy('name')->get()->toArray() : [],
            'changes' => $this->tab === 'changes' && $context->allows('auth.changes.view') ? $manager->changes($this->changePage) : [],
            'availableTabs' => $availableTabs, 'context' => $context,
        ])->title(__('permissions.title'));
    }

    /** @return array<string, list<string>> */
    private function grants(): array
    {
        $grants = [];
        foreach ($this->selectedPermissions as $key) {
            $grants[$key] = $this->scopeSelections[str_replace('.', '__', $key)] ?? [];
        }

        return $grants;
    }
}
