<?php

namespace App\Modules\Auth\Presentation\Livewire;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Application\Contracts\UserManagementGateway;
use App\Modules\Auth\Infrastructure\Models\BusinessGroup;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Layout('layouts.app')]
class RolePermissions extends Component
{
    public string $tab = 'roles';

    public int $changePage = 1;

    public string $search = '';

    #[Locked]
    public ?int $editingRoleId = null;

    #[Locked]
    public ?int $expectedRoleVersion = null;

    public string $key = '';

    public string $name = '';

    public string $description = '';

    public string $reason = '';

    /** @var list<mixed> Untrusted checkbox values, validated before building the permission map. */
    public array $selectedPermissions = [];

    /** @var array<string, list<string>> */
    public array $scopeSelections = [];

    /** @var array<string, mixed> */
    #[Locked]
    public array $preview = [];

    public ?int $selectedUserId = null;

    #[Locked]
    public ?int $loadedUserId = null;

    #[Locked]
    public ?int $loadedPermissionVersion = null;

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
        $this->resetValidation(['version', 'preview']);
        $this->editingRoleId = $id;
        $this->expectedRoleVersion = (int) $role['version'];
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
        $this->resetValidation(['version', 'preview']);
        $this->reset('editingRoleId', 'expectedRoleVersion', 'key', 'name', 'description', 'selectedPermissions', 'scopeSelections', 'preview', 'reason');
    }

    public function selectModule(string $module, bool $selected, PermissionManagementGateway $manager): void
    {
        $this->preview = [];
        $options = $manager->roleSelectionScopes($this->editingRoleId, $this->expectedRoleVersion);
        $grants = $this->grants();
        foreach ($manager->catalog() as $key => $definition) {
            if ($definition['module'] !== $module || $definition['risk'] !== 'normal' || ! isset($options[$key])) {
                continue;
            }
            if (! $selected) {
                unset($grants[$key]);

                continue;
            }
            $field = str_replace('.', '__', $key);
            /** @var mixed $scopes Browser-provided scopes are not validated until preview. */
            $scopes = $this->scopeSelections[$field] ?? [];
            if ($scopes === []) {
                $this->scopeSelections[$field] = [$options[$key][0]];
            } elseif (! is_array($scopes) || array_filter($scopes, 'is_string') !== $scopes || array_diff($scopes, $options[$key]) !== []) {
                throw ValidationException::withMessages(['preview' => __('permissions.invalid_grants')]);
            }
            $grants[$key] = $this->scopeSelections[$field];
        }
        $this->selectedPermissions = array_keys($grants);
    }

    public function updated(string $property): void
    {
        if (in_array(explode('.', $property)[0], ['key', 'name', 'description', 'selectedPermissions', 'scopeSelections'], true)) {
            $this->preview = [];
        }
    }

    public function previewChanges(PermissionManagementGateway $manager): void
    {
        $this->preview = [];
        $this->resetValidation('preview');
        $viewer = app(AccessContextResolver::class)->current();
        $viewer->authorize('auth.roles.manage');
        $viewer->authorize('auth.roles.view');
        try {
            $this->preview = $manager->previewRole($this->editingRoleId, $this->grants(), (int) Auth::id(), $this->expectedRoleVersion);
        } catch (AuthorizationException|HttpException $exception) {
            if ($exception instanceof HttpException && $exception->getStatusCode() !== 403) {
                throw $exception;
            }
            throw ValidationException::withMessages(['preview' => __('permissions.preview_forbidden')]);
        }
        $this->preview['viewer'] = $viewer->fingerprint;
    }

    public function saveRole(PermissionManagementGateway $manager): void
    {
        if ($this->editingRoleId !== null && $this->expectedRoleVersion === null) {
            throw ValidationException::withMessages(['version' => __('permissions.load_required')]);
        }
        $token = $this->preview['token'] ?? null;
        if (! is_string($token)) {
            throw ValidationException::withMessages(['preview' => __('permissions.preview_stale')]);
        }
        $this->preview = [];
        $roleId = $manager->saveRole($this->editingRoleId, $this->key, $this->name, $this->description, $this->grants(), $this->reason, (int) Auth::id(), $this->expectedRoleVersion, $token);
        $this->editRole($roleId, $manager);
        session()->flash('permission-status', __('permissions.saved'));
    }

    public function copyRole(int $id, PermissionManagementGateway $manager): void
    {
        $newId = $manager->copyRole($id, $this->key, $this->name, $this->reason, (int) Auth::id());
        $this->editRole($newId, $manager);
    }

    public function retireRole(int $id, bool $delete, int $listVersion, PermissionManagementGateway $manager): void
    {
        $expectedVersion = $id === $this->editingRoleId ? $this->expectedRoleVersion : $listVersion;
        if ($expectedVersion === null) {
            throw ValidationException::withMessages(['version' => __('permissions.load_required')]);
        }
        $manager->retireRole($id, $delete, $this->reason, (int) Auth::id(), $expectedVersion);
        if ($this->editingRoleId === $id) {
            $this->newRole();
        }
    }

    public function loadUser(PermissionManagementGateway $manager): void
    {
        abort_if($this->selectedUserId === null, 422);
        $access = $manager->userAccess($this->selectedUserId);
        $delegation = $access['delegation'] === null ? null : (array) $access['delegation'];
        $this->loadedUserId = $this->selectedUserId;
        $this->loadedPermissionVersion = (int) $access['permission_version'];
        $this->resetUserDrafts();
        $this->userRoleIds = $access['role_ids'];
        $delegated = $delegation === null ? [] : json_decode((string) $delegation['permission_scopes'], true, 512, JSON_THROW_ON_ERROR);
        $this->delegatePermissions = array_keys($delegated);
        foreach ($delegated as $key => $scopes) {
            $this->delegatePermissionScopes[str_replace('.', '__', $key)] = $scopes;
        }
        foreach (['business_group_ids' => 'delegateGroupIds', 'user_ids' => 'delegateUserIds', 'role_ids' => 'delegateRoleIds'] as $key => $property) {
            $this->{$property} = $delegation === null ? [] : json_decode((string) $delegation[$key], true, 512, JSON_THROW_ON_ERROR);
        }
        $this->resetValidation('selectedUserId');
        $this->resetValidation(['version', 'preview']);
    }

    public function updatedSelectedUserId(): void
    {
        $this->loadedUserId = null;
        $this->loadedPermissionVersion = null;
        $this->resetUserDrafts();
        $this->resetValidation();
    }

    public function saveUserRoles(PermissionManagementGateway $manager): void
    {
        [$userId, $expectedVersion] = $this->loadedUserContext();
        $manager->assignRoles($userId, $this->userRoleIds, $this->reason, (int) Auth::id(), $expectedVersion);
        $this->loadUser($manager);
        session()->flash('permission-status', __('permissions.saved'));
    }

    public function saveOverride(PermissionManagementGateway $manager): void
    {
        [$userId, $expectedVersion] = $this->loadedUserContext();
        $manager->setOverride($userId, $this->overridePermission, $this->overrideEffect, $this->overrideScopes, $this->reason, (int) Auth::id(), $expectedVersion);
        $this->loadUser($manager);
        session()->flash('permission-status', __('permissions.saved'));
    }

    public function saveDelegation(PermissionManagementGateway $manager): void
    {
        [$userId, $expectedVersion] = $this->loadedUserContext();
        $grants = [];
        foreach ($this->delegatePermissions as $key) {
            $grants[$key] = $this->delegatePermissionScopes[str_replace('.', '__', $key)] ?? [];
        }
        $boundary = ['permission_scopes' => $grants, 'business_group_ids' => $this->delegateGroupIds, 'user_ids' => $this->delegateUserIds, 'role_ids' => $this->delegateRoleIds];
        $manager->setDelegation($userId, $boundary, $this->reason, (int) Auth::id(), $expectedVersion);
        $this->loadUser($manager);
        session()->flash('permission-status', __('permissions.saved'));
    }

    public function reloadAfterConflict(PermissionManagementGateway $manager): void
    {
        $this->resetValidation();
        if ($this->tab === 'users') {
            if ($this->selectedUserId !== null) {
                $this->loadUser($manager);
            }

            return;
        }
        if ($this->editingRoleId === null) {
            return;
        }
        if (collect($manager->roles())->firstWhere('id', $this->editingRoleId) === null) {
            $this->newRole();

            return;
        }
        $this->editRole($this->editingRoleId, $manager);
    }

    public function render(PermissionManagementGateway $manager, UserManagementGateway $users): View
    {
        $context = app(AccessContextResolver::class)->current();
        // Do not replay employee statistics from an older authorization context.
        if ($this->preview !== [] && ($this->preview['viewer'] ?? null) !== $context->fingerprint) {
            $this->preview = [];
        }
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
        // Re-authorize and render the latest access for the loaded employee without refreshing the edit token.
        $userAccess = $this->tab === 'users' && $canViewUsers && $this->selectedUserId !== null && $this->loadedUserId === $this->selectedUserId
            ? $manager->userAccess($this->selectedUserId)
            : null;

        $selectionScopes = [];
        $readOnlyReason = null;
        $reloadRole = false;
        if ($this->tab === 'roles' && $canViewRoles && $context->allows('auth.roles.manage')) {
            try {
                $selectionScopes = $manager->roleSelectionScopes($this->editingRoleId, $this->expectedRoleVersion);
            } catch (AuthorizationException|HttpException|ValidationException $exception) {
                // Keep stale or out-of-bound templates readable, never editable.
                if ($exception instanceof HttpException && $exception->getStatusCode() !== 403) {
                    throw $exception;
                }
                $this->preview = [];
                if ($exception instanceof ValidationException) {
                    $reloadRole = isset($exception->errors()['version']);
                    $readOnlyReason = $exception->validator->errors()->first();
                } else {
                    $readOnlyReason = __('permissions.preview_forbidden');
                }
            }
        }
        $bulkModules = collect($catalog)->filter(static fn ($row, $key): bool => isset($selectionScopes[$key]) && $row['risk'] === 'normal')->pluck('module')->all();

        return view('livewire.auth.role-permissions', [
            'selectionScopes' => $selectionScopes, 'bulkModules' => $bulkModules,
            'readOnlyReason' => $readOnlyReason, 'reloadRole' => $reloadRole,
            'roles' => $canViewRoles ? $manager->roles() : [], 'catalog' => $catalog, 'groups' => $groups,
            'users' => $this->tab === 'users' && $canViewUsers ? $users->users() : [],
            'userAccess' => $userAccess,
            'businessGroups' => $context->isSuperAdmin() ? BusinessGroup::query()->orderBy('name')->get()->toArray() : [],
            'changes' => $this->tab === 'changes' && $context->allows('auth.changes.view') ? $manager->changes($this->changePage) : [],
            'availableTabs' => $availableTabs, 'context' => $context,
        ])->title(__('permissions.title'));
    }

    private function resetUserDrafts(): void
    {
        $this->reset('reason', 'userRoleIds', 'overridePermission', 'overrideEffect', 'overrideScopes', 'delegatePermissions', 'delegatePermissionScopes', 'delegateGroupIds', 'delegateUserIds', 'delegateRoleIds');
    }

    /** @return array{0: int, 1: int} */
    private function loadedUserContext(): array
    {
        $userId = $this->selectedUserId;
        $version = $this->loadedPermissionVersion;
        if ($userId === null || $this->loadedUserId !== $userId || $version === null) {
            throw ValidationException::withMessages(['selectedUserId' => __('permissions.load_required')]);
        }

        return [$userId, $version];
    }

    /** @return array<string, list<string>> */
    private function grants(): array
    {
        $grants = [];
        foreach ($this->selectedPermissions as $key) {
            if (! is_string($key) || is_numeric($key)) {
                throw ValidationException::withMessages(['preview' => __('permissions.invalid_grants')]);
            }
            $grants[$key] = $this->scopeSelections[str_replace('.', '__', $key)] ?? [];
        }

        return $grants;
    }
}
