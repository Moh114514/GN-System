<?php

namespace App\Modules\Auth\Presentation\Livewire;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Auth\Application\Contracts\PermissionManagementGateway;
use App\Modules\Auth\Application\Contracts\UserManagementGateway;
use App\Modules\Auth\Application\Services\PermissionCatalog;
use App\Modules\Auth\Infrastructure\Models\BusinessGroup;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Layout('layouts.app')]
class RolePermissions extends Component
{
    /** @var list<string> */
    private const STATUS_COMBO_OPERATIONS = ['complete', 'rollback_completed', 'cancel', 'reopen', 'restore_completion'];

    /** @var list<string> */
    private const STATUS_COMBO_PREFIXES = ['offline', 'direct'];

    public string $tab = 'roles';

    public ?int $userId = null;

    public string $userSection = 'grants';

    public int $changePage = 1;

    public string $search = '';

    public string $catalogRiskFilter = '';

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

    public string $overrideModuleFilter = '';

    public string $effectiveSearch = '';

    public string $effectiveFilter = 'all';

    public string $diagnosisPermission = '';

    public string $delegationPermissionSearch = '';

    public string $delegationUserSearch = '';

    /** @var array<string, array{except: mixed}> */
    protected array $queryString = [
        'tab' => ['except' => 'roles'],
        'userId' => ['except' => null],
    ];

    public function mount(PermissionManagementGateway $manager): void
    {
        if (
            $this->tab === 'users'
            && $this->userId !== null
            && app(AccessContextResolver::class)->current()->allows('config.users.view')
        ) {
            $this->selectedUserId = $this->userId;
            try {
                $this->loadUser($manager);
            } catch (AuthorizationException|HttpException|ModelNotFoundException) {
                $this->selectedUserId = null;
                $this->userId = null;
                $this->loadedUserId = null;
                $this->loadedPermissionVersion = null;
            }
        }
    }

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

    /**
     * Toggle the "unsettled order status management" shortcut for one source.
     *
     * Checking selects the five status permissions for the prefix (leaving every
     * other permission untouched) and checking again removes exactly those five.
     * All five must be inside the actor's editable selection scope, so the
     * shortcut never bypasses the per-key high-risk and delegation checks.
     */
    public function toggleStatusCombo(string $prefix, PermissionManagementGateway $manager): void
    {
        if (! in_array($prefix, self::STATUS_COMBO_PREFIXES, true)) {
            throw ValidationException::withMessages(['preview' => __('permissions.status_combos.invalid')]);
        }
        $this->preview = [];
        $options = $manager->roleSelectionScopes($this->editingRoleId, $this->expectedRoleVersion);
        $keys = $this->statusComboKeys($prefix);
        foreach ($keys as $key) {
            if (! isset($options[$key]) || $options[$key] === []) {
                throw new AuthorizationException(__('permissions.status_combos.forbidden'));
            }
        }
        $grants = $this->grants();
        if (array_diff($keys, array_keys($grants)) === []) {
            // Unchecking only removes the five shortcut permissions and their scope drafts.
            foreach ($keys as $key) {
                unset($grants[$key], $this->scopeSelections[str_replace('.', '__', $key)]);
            }
            $this->selectedPermissions = array_keys($grants);

            return;
        }
        foreach ($keys as $key) {
            $field = str_replace('.', '__', $key);
            $existing = $this->stringScopes($this->scopeSelections[$field] ?? $grants[$key] ?? []);
            if (array_key_exists($key, $grants) && $existing !== [] && array_diff($existing, $options[$key]) === []) {
                // Keep an already selected permission's own scope; never widen or narrow it.
                $this->scopeSelections[$field] = $existing;
                $grants[$key] = $existing;

                continue;
            }
            $scopes = $this->statusComboScope($prefix, $key, $grants, $options);
            $this->scopeSelections[$field] = $scopes;
            $grants[$key] = $scopes;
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
        Flux::toast(variant: 'success', text: __('permissions.saved'));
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
        $this->userId = $this->selectedUserId;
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
        $this->userId = $this->selectedUserId;
        $this->userSection = 'grants';
        $this->loadedUserId = null;
        $this->loadedPermissionVersion = null;
        $this->resetUserDrafts();
        $this->resetValidation();
    }

    public function updatedOverridePermission(): void
    {
        if ($this->overridePermission === '' || ! PermissionCatalog::has($this->overridePermission)) {
            return;
        }
        $allowedScopes = PermissionCatalog::definition($this->overridePermission)['scopes'];
        $matching = array_values(array_intersect($this->overrideScopes, $allowedScopes));
        $this->overrideScopes = $matching !== [] ? $matching : [$allowedScopes[0]];
    }

    public function prefillInheritOverride(string $permission): void
    {
        if (! PermissionCatalog::has($permission)) {
            return;
        }
        $this->overridePermission = $permission;
        $this->overrideEffect = 'inherit';
        $this->overrideScopes = [];
    }

    public function selectDelegationModule(string $module, bool $selected): void
    {
        $delegated = [];
        foreach ($this->delegatePermissions as $key) {
            $delegated[$key] = $this->delegatePermissionScopes[str_replace('.', '__', $key)] ?? [];
        }
        foreach (PermissionCatalog::all() as $key => $definition) {
            if ($definition['module'] !== $module || $definition['risk'] !== 'normal' || $definition['system_only']) {
                continue;
            }
            if (! $selected) {
                unset($delegated[$key]);

                continue;
            }
            $field = str_replace('.', '__', $key);
            $scopes = $this->delegatePermissionScopes[$field] ?? [];
            if ($scopes === []) {
                $this->delegatePermissionScopes[$field] = [$definition['scopes'][0]];
            }
            $delegated[$key] = $this->delegatePermissionScopes[$field];
        }
        $this->delegatePermissions = array_keys($delegated);
    }

    public function saveUserRoles(PermissionManagementGateway $manager): void
    {
        [$userId, $expectedVersion] = $this->loadedUserContext();
        $manager->assignRoles($userId, $this->userRoleIds, $this->reason, (int) Auth::id(), $expectedVersion);
        $this->loadUser($manager);
        session()->flash('permission-status', __('permissions.saved'));
        Flux::toast(variant: 'success', text: __('permissions.saved'));
    }

    public function saveOverride(PermissionManagementGateway $manager): void
    {
        [$userId, $expectedVersion] = $this->loadedUserContext();
        $manager->setOverride($userId, $this->overridePermission, $this->overrideEffect, $this->overrideScopes, $this->reason, (int) Auth::id(), $expectedVersion);
        $this->loadUser($manager);
        session()->flash('permission-status', __('permissions.saved'));
        Flux::toast(variant: 'success', text: __('permissions.saved'));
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
        Flux::toast(variant: 'success', text: __('permissions.saved'));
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
        $moduleLabels = collect($catalog)->mapWithKeys(fn (array $row): array => [$row['module'] => $row['module_label']])->all();
        $needle = mb_strtolower(trim($this->search));
        $groups = collect($catalog)
            ->filter(function (array $row, string $key) use ($needle): bool {
                if ($this->catalogRiskFilter !== '' && $row['risk'] !== $this->catalogRiskFilter) {
                    return false;
                }
                if ($needle === '') {
                    return true;
                }

                return str_contains(mb_strtolower($key.' '.$row['label'].' '.$row['module_label']), $needle);
            })
            ->groupBy('module', preserveKeys: true);

        // Re-authorize and render the latest access for the loaded employee without refreshing the edit token.
        $userAccess = $this->tab === 'users' && $canViewUsers && $this->selectedUserId !== null && $this->loadedUserId === $this->selectedUserId
            ? $manager->userAccess($this->selectedUserId)
            : null;

        $roles = $canViewRoles
            ? array_map(fn (array $role): array => [...$role, 'display_name' => $this->displayRoleName($role)], $manager->roles())
            : [];

        $allUsers = $this->tab === 'users' && $canViewUsers ? $users->users() : [];

        $overrideCatalog = collect($catalog)->filter(function (array $row): bool {
            if ($row['system_only']) {
                return false;
            }

            return $this->overrideModuleFilter === '' || $row['module'] === $this->overrideModuleFilter;
        });

        $effectiveGroups = collect();
        $diagnosis = null;
        if ($userAccess !== null) {
            $effectiveGroups = $this->buildEffectiveGroups($userAccess, $catalog);
            if ($this->diagnosisPermission !== '' && isset($catalog[$this->diagnosisPermission])) {
                $diagnosis = $this->diagnosePermission($this->diagnosisPermission, $userAccess, $catalog);
            }
        }

        $delegationUserNeedle = mb_strtolower(trim($this->delegationUserSearch));
        $filteredDelegationUsers = array_values(array_filter(
            $allUsers,
            fn (array $user): bool => $delegationUserNeedle === ''
                || str_contains(mb_strtolower($user['name'].' '.$user['email']), $delegationUserNeedle),
        ));

        $delegationPermissionNeedle = mb_strtolower(trim($this->delegationPermissionSearch));
        $delegationGroups = collect($catalog)
            ->filter(function (array $row, string $key) use ($delegationPermissionNeedle): bool {
                if ($row['risk'] !== 'normal' || $row['system_only']) {
                    return false;
                }
                if ($delegationPermissionNeedle === '') {
                    return true;
                }

                return str_contains(mb_strtolower($key.' '.$row['label'].' '.$row['module_label']), $delegationPermissionNeedle);
            })
            ->groupBy('module', preserveKeys: true);

        $changes = $this->tab === 'changes' && $context->allows('auth.changes.view')
            ? $this->formatChanges($manager->changes($this->changePage))
            : [];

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
        $statusCombos = [];
        if ($this->tab === 'roles' && $canViewRoles && $context->allows('auth.roles.manage') && $readOnlyReason === null) {
            $selectedStrings = [];
            foreach ($this->selectedPermissions as $permission) {
                if (is_string($permission)) {
                    $selectedStrings[] = $permission;
                }
            }
            foreach (self::STATUS_COMBO_PREFIXES as $comboPrefix) {
                $comboKeys = $this->statusComboKeys($comboPrefix);
                $comboEnabled = true;
                foreach ($comboKeys as $comboKey) {
                    if (! isset($selectionScopes[$comboKey])) {
                        $comboEnabled = false;
                        break;
                    }
                }
                $statusCombos[$comboPrefix] = [
                    'checked' => array_diff($comboKeys, $selectedStrings) === [],
                    'enabled' => $comboEnabled,
                    'keys' => $comboKeys,
                ];
            }
        }

        return view('livewire.auth.role-permissions', [
            'selectionScopes' => $selectionScopes, 'bulkModules' => $bulkModules,
            'statusCombos' => $statusCombos,
            'readOnlyReason' => $readOnlyReason, 'reloadRole' => $reloadRole,
            'roles' => $roles, 'catalog' => $catalog, 'groups' => $groups, 'moduleLabels' => $moduleLabels,
            'overrideCatalog' => $overrideCatalog, 'effectiveGroups' => $effectiveGroups, 'diagnosis' => $diagnosis,
            'filteredDelegationUsers' => $filteredDelegationUsers, 'delegationGroups' => $delegationGroups,
            'users' => $allUsers,
            'userAccess' => $userAccess,
            'businessGroups' => $context->isSuperAdmin() ? BusinessGroup::query()->orderBy('name')->get()->toArray() : [],
            'changes' => $changes,
            'availableTabs' => $availableTabs, 'context' => $context,
        ])->title(__('permissions.title'));
    }

    private function resetUserDrafts(): void
    {
        $this->reset('reason', 'userRoleIds', 'overridePermission', 'overrideEffect', 'overrideScopes', 'delegatePermissions', 'delegatePermissionScopes', 'delegateGroupIds', 'delegateUserIds', 'delegateRoleIds', 'overrideModuleFilter', 'effectiveSearch', 'effectiveFilter', 'diagnosisPermission', 'delegationPermissionSearch', 'delegationUserSearch');
    }

    /** @param array<string, mixed> $role */
    private function displayRoleName(array $role): string
    {
        $key = (string) ($role['key'] ?? '');
        if (($role['is_builtin'] ?? false) === true && Lang::has('config.user_management.roles.'.$key)) {
            return __('config.user_management.roles.'.$key);
        }

        return (string) ($role['name'] ?? $key);
    }

    /** @param array<int, string> $roleNames */
    private function formatGrantSource(string $source, array $roleNames): string
    {
        if (str_starts_with($source, 'role:')) {
            $roleId = (int) substr($source, 5);

            return $roleNames[$roleId] ?? $source;
        }
        if (str_starts_with($source, 'override')) {
            return __('permissions.effective_source_personal');
        }
        if (str_starts_with($source, 'system:')) {
            return __('permissions.effective_source_system');
        }

        return $source;
    }

    /**
     * @param  array<string, mixed>  $userAccess
     * @param  array<string, array<string, mixed>>  $catalog
     * @return Collection<int|string, Collection<int, array<string, mixed>>>
     */
    private function buildEffectiveGroups(array $userAccess, array $catalog): Collection
    {
        $roleNames = $userAccess['role_names'] ?? [];
        /** @var array<string, array<string, mixed>> $overrideByKey */
        $overrideByKey = [];
        foreach (is_array($userAccess['overrides'] ?? null) ? $userAccess['overrides'] : [] as $override) {
            if (is_array($override) && isset($override['permission_key'])) {
                $overrideByKey[(string) $override['permission_key']] = $override;
            }
        }
        $needle = mb_strtolower(trim($this->effectiveSearch));
        /** @var list<array<string, mixed>> $rows */
        $rows = [];

        foreach ($userAccess['effective'] as $permission => $grants) {
            if (! isset($catalog[$permission])) {
                continue;
            }
            $definition = $catalog[$permission];
            $hasOverride = isset($overrideByKey[$permission]);
            if ($this->effectiveFilter === 'overrides' && ! $hasOverride) {
                continue;
            }
            if ($this->effectiveFilter === 'risky' && ! in_array($definition['risk'], ['sensitive', 'high'], true)) {
                continue;
            }
            if ($needle !== '' && ! str_contains(mb_strtolower($permission.' '.$definition['label'].' '.$definition['module_label']), $needle)) {
                continue;
            }

            $rows[] = [
                'permission' => $permission,
                'label' => $definition['label'],
                'module' => $definition['module'],
                'module_label' => $definition['module_label'],
                'risk' => $definition['risk'],
                'has_override' => $hasOverride,
                'override_effect' => $hasOverride ? (string) ($overrideByKey[$permission]['effect'] ?? '') : null,
                'grants' => array_map(fn (array $grant): array => [
                    'source_label' => $this->formatGrantSource((string) $grant['source'], $roleNames),
                    'scope_labels' => array_map(static fn (string $scope): string => __('permissions.'.$scope), $grant['scopes']),
                ], $grants),
            ];
        }

        return (new Collection($rows))->groupBy('module');
    }

    /**
     * @param  array<string, mixed>  $userAccess
     * @param  array<string, array<string, mixed>>  $catalog
     * @return array<string, mixed>
     */
    private function diagnosePermission(string $permission, array $userAccess, array $catalog): array
    {
        $targetContext = app(AccessContextResolver::class)->forUserId((int) $userAccess['user']['id']);
        $definition = $catalog[$permission];
        $allowed = $targetContext->allows($permission);
        $scopes = $targetContext->isSuperAdmin()
            ? $definition['scopes']
            : array_values(array_intersect($targetContext->scopesFor($permission), $definition['scopes']));
        $missingRequires = array_values(array_filter(
            $definition['requires'],
            static fn (string $req): bool => ! $targetContext->allows($req),
        ));
        $roleNames = $userAccess['role_names'] ?? [];
        $sources = array_map(
            fn (array $grant): string => $this->formatGrantSource((string) $grant['source'], $roleNames),
            $userAccess['effective'][$permission] ?? [],
        );

        return [
            'permission' => $permission,
            'label' => $definition['label'],
            'allowed' => $allowed,
            'scopes' => $scopes,
            'sources' => array_values(array_unique($sources)),
            'missing_requires' => array_map(static fn (string $req): string => $catalog[$req]['label'] ?? $req, $missingRequires),
            'is_inactive' => ! ($userAccess['user']['is_active'] ?? true)
                || ($userAccess['user']['invitation_status'] ?? 'accepted') !== 'accepted',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $changes
     * @return list<array<string, mixed>>
     */
    private function formatChanges(array $changes): array
    {
        return array_map(function (array $change): array {
            $decoded = json_decode((string) ($change['properties'] ?? ''), true);
            $properties = is_array($decoded) ? $decoded : [];
            $event = (string) ($change['event'] ?? '');
            $eventKey = 'permissions.events.'.$event;

            return [
                ...$change,
                'event_label' => Lang::has($eventKey) ? __($eventKey) : $event,
                'actor_label' => (string) ($change['causer_name'] ?? ('#'.($change['causer_id'] ?? '—'))),
                'reason' => is_string($properties['reason'] ?? null) ? $properties['reason'] : null,
                'pretty_properties' => json_encode($properties, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            ];
        }, $changes);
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

    /** @return list<string> */
    private function statusComboKeys(string $prefix): array
    {
        return array_map(
            static fn (string $operation): string => $prefix.'.orders.'.$operation,
            self::STATUS_COMBO_OPERATIONS,
        );
    }

    /** @return list<string> */
    private function stringScopes(mixed $scopes): array
    {
        if (! is_array($scopes)) {
            return [];
        }
        $result = [];
        foreach ($scopes as $scope) {
            if (is_string($scope) && $scope !== '' && ! in_array($scope, $result, true)) {
                $result[] = $scope;
            }
        }

        return $result;
    }

    /**
     * Scope for a newly added shortcut permission: reuse the role's existing
     * order-permission scope choice (view first, then catalog order) narrowed to
     * the allowed scopes, otherwise fall back to the lowest allowed scope
     * (preferring own). Never widens scope and never touches other permissions.
     *
     * @param  array<string, list<string>>  $grants
     * @param  array<string, list<string>>  $options
     * @return list<string>
     */
    private function statusComboScope(string $prefix, string $key, array $grants, array $options): array
    {
        $allowed = $options[$key] ?? [];
        if ($allowed === []) {
            throw new AuthorizationException(__('permissions.status_combos.forbidden'));
        }
        $orderPrefix = $prefix.'.orders.';
        foreach (array_keys(PermissionCatalog::all()) as $candidate) {
            if (! str_starts_with($candidate, $orderPrefix) || ! array_key_exists($candidate, $grants)) {
                continue;
            }
            $reused = array_values(array_intersect($this->stringScopes($grants[$candidate]), $allowed));
            if ($reused !== []) {
                return $reused;
            }
        }

        return in_array('own', $allowed, true) ? ['own'] : [$allowed[0]];
    }
}
