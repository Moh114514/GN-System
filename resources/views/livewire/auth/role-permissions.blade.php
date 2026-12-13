<div class="space-y-6">
    <x-page-back :href="route('configuration.index')" :label="__('permissions.back')" />
    <div class="flex flex-wrap items-center justify-between gap-4"><h1 class="text-2xl font-semibold">{{ __('permissions.title') }}</h1></div>
    @if (session('permission-status'))<div role="status">{{ session('permission-status') }}</div>@endif
    @error('version')
        <div class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/30 dark:text-red-200" role="alert">
            <p class="font-medium">{{ $message }}</p>
            <div class="mt-3"><flux:button size="sm" wire:click="reloadAfterConflict">{{ __('permissions.reload') }}</flux:button></div>
        </div>
    @enderror
    <div class="flex flex-wrap gap-3">
        @foreach ($availableTabs as $section)
            <flux:button wire:click="$set('tab', '{{ $section }}')" :variant="$tab === $section ? 'primary' : 'outline'">{{ __('permissions.'.$section) }}</flux:button>
        @endforeach
    </div>
    <flux:error name="reason" />
    @if ($tab === 'roles' || $tab === 'catalog')
        @if ($tab === 'roles')
            <div class="grid gap-4 md:grid-cols-3">
                @foreach ($roles as $role)
                    <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" wire:key="role-{{ $role['id'] }}">
                        <h2 class="font-semibold">{{ $role['name'] }}</h2><p class="text-sm text-zinc-500">{{ $role['key'] }} · {{ $role['users_count'] }}</p>
                        <p class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs text-zinc-500 dark:text-zinc-400">
                            <span>{{ $role['is_builtin'] ? __('permissions.role_builtin') : __('permissions.role_custom') }}</span>
                            <span class="{{ $role['is_active'] ? 'text-green-700 dark:text-green-300' : 'text-red-700 dark:text-red-300' }}">{{ $role['is_active'] ? __('permissions.role_enabled') : __('permissions.role_disabled') }}</span>
                            <span>{{ __('permissions.role_permission_count', ['count' => count($role['permissions'])]) }}</span>
                            <span>{{ __('permissions.role_updated_at', ['time' => ! empty($role['updated_at']) ? \Carbon\CarbonImmutable::parse($role['updated_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i') : '—']) }}</span>
                        </p>
                        <flux:button class="mt-3" wire:click="editRole({{ $role['id'] }})">{{ __('permissions.edit') }}</flux:button>
                        @if ($context->allows('auth.roles.manage') && ! $role['is_builtin'])
                            <flux:button wire:click="retireRole({{ $role['id'] }}, false, {{ $role['version'] }})" wire:confirm="{{ __('permissions.disable') }}?">{{ __('permissions.disable') }}</flux:button>
                            <flux:button wire:click="retireRole({{ $role['id'] }}, true, {{ $role['version'] }})" wire:confirm="{{ __('permissions.delete') }}?">{{ __('permissions.delete') }}</flux:button>
                        @endif
                    </div>
                @endforeach
            </div>
            @if ($context->allows('auth.roles.manage') && $context->allows('auth.roles.view'))
                <flux:button wire:click="newRole">{{ __('permissions.new') }}</flux:button>
                @if ($readOnlyReason !== null)
                    <div role="alert" class="space-y-2 text-sm">
                        <p>{{ __('permissions.selection_readonly') }} {{ $readOnlyReason }}</p>
                        @if ($reloadRole && ! $errors->has('version'))
                            <flux:button size="sm" wire:click="reloadAfterConflict">{{ __('permissions.reload') }}</flux:button>
                        @endif
                    </div>
                @else
                    <p class="text-sm">{{ __('permissions.selection_hint') }}</p>
                @endif
                <div class="grid gap-4 md:grid-cols-2">
                    <flux:input wire:model="name" :label="__('permissions.name')" /><flux:input wire:model="key" :label="__('permissions.key')" />
                    <flux:textarea wire:model="description" :label="__('permissions.description')" /><flux:textarea wire:model="reason" :label="__('permissions.reason')" />
                </div>
            @endif
        @endif
        <flux:input wire:model.live.debounce.300ms="search" :label="__('permissions.search')" />
        @foreach ($groups as $module => $definitions)
            <section class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <h2 class="font-semibold">{{ $module }}</h2>
                @if ($tab === 'roles' && in_array($module, $bulkModules, true))
                    <div class="my-3 flex gap-2"><flux:button size="sm" wire:click="selectModule(@js($module), true)">{{ __('permissions.select_all') }}</flux:button><flux:button size="sm" wire:click="selectModule(@js($module), false)">{{ __('permissions.clear') }}</flux:button></div>
                @endif
                <div class="space-y-3">
                    @foreach ($definitions as $permission => $definition)
                        <div class="grid gap-2 border-t border-zinc-100 py-3 md:grid-cols-2 dark:border-zinc-800" wire:key="permission-{{ $permission }}">
                            <div>
                                @if ($tab === 'roles')
                                    <label class="flex gap-2"><input type="checkbox" wire:model="selectedPermissions" wire:dirty.class="ring-2 ring-amber-400 dark:ring-amber-300" value="{{ $permission }}" @disabled(! isset($selectionScopes[$permission])) /><span>{{ $definition['label'] }}</span></label>
                                @else <p>{{ $definition['label'] }}</p> @endif
                                <p class="text-xs text-zinc-500">{{ $permission }} · {{ __('permissions.'.$definition['risk']) }} @if($definition['system_only']) · {{ __('permissions.system_only') }} @endif</p>
                            </div>
                            @if ($tab === 'roles' && ! $definition['system_only'] && $context->allows('auth.roles.view'))
                                <div class="flex flex-wrap gap-3">
                                    @foreach ($definition['scopes'] as $scope)
                                        <label><input type="checkbox" wire:model="scopeSelections.{{ str_replace('.', '__', $permission) }}" wire:dirty.class="ring-2 ring-amber-400 dark:ring-amber-300" value="{{ $scope }}" @disabled(! in_array($scope, $selectionScopes[$permission] ?? [], true)) /> {{ __('permissions.'.$scope) }}</label>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @endforeach
        @if ($tab === 'roles' && $context->allows('auth.roles.manage') && $context->allows('auth.roles.view'))
            <div class="flex flex-wrap items-center gap-3">
                <flux:button wire:click="previewChanges">{{ __('permissions.preview') }}</flux:button>
                @if ($preview !== [])
                    <span wire:dirty wire:target="selectedPermissions, scopeSelections" class="text-xs font-medium text-amber-700 dark:text-amber-300">{{ __('permissions.preview_dirty_hint') }}</span>
                @endif
                <div class="min-w-0 flex-1"><flux:error name="preview" /></div>
            </div>
            @if ($preview !== [])
                @php
                    $previewChanges = $preview['changes'];
                    $holderCount = $preview['holder_count'];
                    $affectedCount = $preview['affected_count'];
                    $inactiveCount = $preview['inactive_count'];
                    $indirectRisk = $preview['indirect_risk'];
                    $previewRisks = array_column($previewChanges, 'risk');
                    $scopeLabels = static fn (array $scopes): string => implode(__('permissions.preview_scope_separator'), array_map(static fn ($scope): string => __('permissions.'.$scope), $scopes));
                @endphp
                <section class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" aria-labelledby="permission-preview-title" data-test="permission-preview">
                    <h3 id="permission-preview-title" class="text-lg font-semibold">{{ __('permissions.preview_title') }}</h3>
                    @if ($affectedCount === null)
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('permissions.preview_limited_scope') }}</p>
                    @else
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('permissions.preview_authorization_note') }}</p>
                    @endif
                    <dl class="mt-4 flex flex-wrap gap-3">
                        <div class="min-w-[150px] flex-1 rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                            <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.preview_holders') }}</dt>
                            <dd class="mt-2 text-2xl font-semibold">{{ $holderCount }}</dd>
                        </div>
                        @if ($affectedCount !== null)
                            <div class="min-w-[150px] flex-1 rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                                <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.preview_affected') }}</dt>
                                <dd class="mt-2 text-2xl font-semibold">{{ $affectedCount }}</dd>
                            </div>
                        @endif
                        @if ($inactiveCount !== null)
                            <div class="min-w-[150px] flex-1 rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                                <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.preview_inactive') }}</dt>
                                <dd class="mt-2 text-2xl font-semibold">{{ $inactiveCount }}</dd>
                            </div>
                        @endif
                    </dl>
                    @if ($inactiveCount !== null && $inactiveCount > 0)
                        <p class="mt-2 text-xs text-amber-700 dark:text-amber-300">{{ __('permissions.preview_inactive_note', ['count' => $inactiveCount]) }}</p>
                    @endif
                    @if (in_array('high', $previewRisks, true))
                        <p class="mt-3 rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/30 dark:text-red-200" role="alert">{{ __('permissions.preview_high_risk') }}</p>
                    @elseif (in_array('sensitive', $previewRisks, true))
                        <p class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200" role="alert">{{ __('permissions.preview_sensitive') }}</p>
                    @endif
                    @if ($indirectRisk === true)
                        <p class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200" role="alert">{{ __('permissions.preview_indirect_risk') }}</p>
                    @endif
                    <h4 class="mt-4 font-semibold">{{ __('permissions.preview_change_count', ['count' => count($previewChanges)]) }}</h4>
                    @if ($previewChanges === [])
                        <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('permissions.preview_no_changes') }}</p>
                    @else
                        <div class="mt-2 space-y-2">
                            @foreach ($previewChanges as $change)
                                @php
                                    $changeKey = $change['key'];
                                    $beforeScopes = $change['before'];
                                    $afterScopes = $change['after'];
                                    $kind = $beforeScopes === [] ? 'added' : ($afterScopes === [] ? 'removed' : 'adjusted');
                                    $risk = $change['risk'];
                                    $kindClass = match ($kind) {
                                        'added' => 'bg-green-100 text-green-800 dark:bg-green-950/40 dark:text-green-200',
                                        'removed' => 'bg-red-100 text-red-800 dark:bg-red-950/40 dark:text-red-200',
                                        default => 'bg-amber-100 text-amber-800 dark:bg-amber-950/40 dark:text-amber-200',
                                    };
                                    $riskClass = match ($risk) {
                                        'high' => 'bg-red-100 text-red-800 dark:bg-red-950/40 dark:text-red-200',
                                        'sensitive' => 'bg-amber-100 text-amber-800 dark:bg-amber-950/40 dark:text-amber-200',
                                        default => 'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300',
                                    };
                                @endphp
                                <article class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" data-test="permission-preview-change-{{ $changeKey }}">
                                    <div class="flex flex-wrap items-start justify-between gap-2">
                                        <div>
                                            <h5 class="font-medium">{{ $catalog[$changeKey]['label'] ?? $changeKey }}</h5>
                                            <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $changeKey }}</p>
                                        </div>
                                        <div class="flex flex-wrap gap-2 text-xs">
                                            <span class="rounded-full px-2 py-0.5 {{ $kindClass }}">{{ __('permissions.preview_'.$kind) }}</span>
                                            <span class="rounded-full px-2 py-0.5 {{ $riskClass }}">{{ __('permissions.'.$risk) }}</span>
                                        </div>
                                    </div>
                                    <dl class="mt-2 grid gap-2 sm:grid-cols-2">
                                        <div>
                                            <dt class="text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ __('permissions.before') }}</dt>
                                            <dd class="mt-1 text-sm">{{ $beforeScopes === [] ? __('permissions.preview_not_granted') : $scopeLabels($beforeScopes) }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ __('permissions.after') }}</dt>
                                            <dd class="mt-1 text-sm">{{ $afterScopes === [] ? __('permissions.preview_not_granted') : $scopeLabels($afterScopes) }}</dd>
                                        </div>
                                    </dl>
                                </article>
                            @endforeach
                        </div>
                    @endif
                    <div class="mt-4"><flux:button variant="primary" wire:click="saveRole">{{ __('permissions.save') }}</flux:button></div>
                </section>
            @endif
            @if ($editingRoleId !== null)<flux:button wire:click="copyRole({{ $editingRoleId }})">{{ __('permissions.copy') }}</flux:button>@endif
        @endif
    @elseif ($tab === 'users')
        <div class="grid gap-4 md:grid-cols-2"><flux:select wire:model.live="selectedUserId" :label="__('permissions.select_user')"><option value="">—</option>@foreach($users as $user)<option value="{{ $user['id'] }}">{{ $user['name'] }} · {{ $user['email'] }}</option>@endforeach</flux:select><flux:button wire:click="loadUser">{{ __('permissions.load') }}</flux:button></div>
        <flux:error name="selectedUserId" />
        @if ($selectedUserId !== null && $userAccess === null && ! $errors->has('selectedUserId'))
            <p class="text-sm text-zinc-500">{{ __('permissions.load_required') }}</p>
        @endif
        @if ($userAccess !== null)
            <h2 class="font-semibold">{{ $userAccess['user']['name'] }}</h2>
            @if ($userAccess['user']['system_role'])<p>{{ __('permissions.system_identity') }}: {{ $userAccess['user']['system_role'] }}</p>@endif
            <flux:textarea wire:model="reason" :label="__('permissions.reason')" />
            @if ($context->allows('auth.roles.assign') && $context->allows('auth.roles.view') && $context->allows('config.users.view') && ! $userAccess['user']['system_role'])
                <div class="flex flex-wrap gap-4">@foreach($roles as $role)@if($role['is_active'])<label><input type="checkbox" wire:model="userRoleIds" value="{{ $role['id'] }}" /> {{ $role['name'] }}</label>@endif @endforeach</div>
                <flux:button wire:click="saveUserRoles">{{ __('permissions.save_roles') }}</flux:button>
            @endif
            @if ($context->allows('auth.permissions.assign'))
                <div class="grid gap-4 md:grid-cols-2"><flux:select wire:model="overridePermission"><option value="">—</option>@foreach($catalog as $permission => $definition)@if(!$definition['system_only'])<option value="{{ $permission }}">{{ $definition['label'] }}</option>@endif @endforeach</flux:select><flux:select wire:model="overrideEffect">@foreach(['inherit','grant','deny'] as $effect)<option value="{{ $effect }}">{{ __('permissions.'.$effect) }}</option>@endforeach</flux:select></div>
                <div class="flex gap-4">@foreach(['own','group','organization_read','none'] as $scope)<label><input type="checkbox" wire:model="overrideScopes" value="{{ $scope }}" /> {{ __('permissions.'.$scope) }}</label>@endforeach</div>
                <flux:button wire:click="saveOverride">{{ __('permissions.save_override') }}</flux:button>
            @endif
            <h3 class="font-semibold">{{ __('permissions.effective') }}</h3>
            @foreach($userAccess['effective'] as $permission => $grants)<div class="text-sm"><strong>{{ $catalog[$permission]['label'] }}</strong>@foreach($grants as $grant)<p>{{ $grant['source'] }} · {{ implode(', ', array_map(fn($scope) => __('permissions.'.$scope), $grant['scopes'])) }}</p>@endforeach</div>@endforeach
            <h3 class="font-semibold">{{ __('permissions.overrides') }}</h3>
            @foreach($userAccess['overrides'] as $override)<p class="text-sm">{{ $catalog[$override['permission_key']]['label'] }} · {{ __('permissions.'.$override['effect']) }} · {{ $override['reason'] }} · {{ $override['granted_by'] }} · {{ $override['updated_at'] }}</p>@endforeach
            @if ($context->isSuperAdmin())
                <h3 class="font-semibold">{{ __('permissions.delegation') }}</h3>
                <div class="grid gap-4 md:grid-cols-2">
                    <div><h4>{{ __('permissions.delegate_permissions') }}</h4>@foreach($catalog as $permission => $definition)@if($definition['risk']==='normal' && !$definition['system_only'])<label class="block text-sm"><input type="checkbox" wire:model="delegatePermissions" value="{{ $permission }}" /> {{ $definition['label'] }}</label><div class="ml-5 flex flex-wrap gap-2">@foreach($definition['scopes'] as $scope)<label><input type="checkbox" wire:model="delegatePermissionScopes.{{ str_replace('.', '__', $permission) }}" value="{{ $scope }}" /> {{ __('permissions.'.$scope) }}</label>@endforeach</div>@endif @endforeach</div>
                    <div class="space-y-4">
                        <div><h4>{{ __('permissions.delegate_groups') }}</h4>@foreach($businessGroups as $group)<label class="block"><input type="checkbox" wire:model="delegateGroupIds" value="{{ $group['id'] }}" /> {{ $group['name'] }}</label>@endforeach</div>
                        <div><h4>{{ __('permissions.delegate_users') }}</h4>@foreach($users as $user)<label class="block"><input type="checkbox" wire:model="delegateUserIds" value="{{ $user['id'] }}" /> {{ $user['name'] }}</label>@endforeach</div>
                        <div><h4>{{ __('permissions.delegate_roles') }}</h4>@foreach($roles as $role)<label class="block"><input type="checkbox" wire:model="delegateRoleIds" value="{{ $role['id'] }}" /> {{ $role['name'] }}</label>@endforeach</div>
                    </div>
                </div>
                <flux:button wire:click="saveDelegation">{{ __('permissions.save_delegation') }}</flux:button>
            @endif
        @endif
    @elseif ($tab === 'changes')
        <div class="flex items-center gap-3"><flux:button wire:click="$set('changePage', {{ max(1, $changePage - 1) }})" :disabled="$changePage <= 1">←</flux:button><span>{{ $changePage }} · 50</span><flux:button wire:click="$set('changePage', {{ $changePage + 1 }})" :disabled="count($changes) < 50">→</flux:button></div>
        @forelse ($changes as $change)<div class="rounded-xl border p-4"><p>{{ $change['created_at'] }} · {{ $change['causer_id'] }} · {{ $change['event'] }}</p><pre class="overflow-x-auto whitespace-pre-wrap text-sm">{{ json_encode(json_decode($change['properties'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre></div>@empty<p>{{ __('permissions.empty') }}</p>@endforelse
    @endif
</div>
