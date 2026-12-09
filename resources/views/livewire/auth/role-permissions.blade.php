<div class="space-y-6">
    <x-page-back :href="route('configuration.index')" :label="__('permissions.back')" />
    <div class="flex flex-wrap items-center justify-between gap-4"><h1 class="text-2xl font-semibold">{{ __('permissions.title') }}</h1></div>
    @if (session('permission-status'))<div role="status">{{ session('permission-status') }}</div>@endif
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
                        <flux:button class="mt-3" wire:click="editRole({{ $role['id'] }})">{{ __('permissions.edit') }}</flux:button>
                        @if ($context->allows('auth.roles.manage') && ! $role['is_builtin'])
                            <flux:button wire:click="retireRole({{ $role['id'] }}, false)" wire:confirm="{{ __('permissions.disable') }}?">{{ __('permissions.disable') }}</flux:button>
                            <flux:button wire:click="retireRole({{ $role['id'] }}, true)" wire:confirm="{{ __('permissions.delete') }}?">{{ __('permissions.delete') }}</flux:button>
                        @endif
                    </div>
                @endforeach
            </div>
            @if ($context->allows('auth.roles.manage') && $context->allows('auth.roles.view'))
                <flux:button wire:click="newRole">{{ __('permissions.new') }}</flux:button>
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
                @if ($tab === 'roles' && $context->allows('auth.roles.manage') && $context->allows('auth.roles.view'))
                    <div class="my-3 flex gap-2"><flux:button size="sm" wire:click="selectModule(@js($module), true)">{{ __('permissions.select_all') }}</flux:button><flux:button size="sm" wire:click="selectModule(@js($module), false)">{{ __('permissions.clear') }}</flux:button></div>
                @endif
                <div class="space-y-3">
                    @foreach ($definitions as $permission => $definition)
                        <div class="grid gap-2 border-t border-zinc-100 py-3 md:grid-cols-2 dark:border-zinc-800" wire:key="permission-{{ $permission }}">
                            <div>
                                @if ($tab === 'roles')
                                    <label class="flex gap-2"><input type="checkbox" wire:model="selectedPermissions" value="{{ $permission }}" @disabled(! $context->allows('auth.roles.manage') || ! $context->allows('auth.roles.view') || $definition['system_only'] || (! $context->isSuperAdmin() && $definition['risk'] !== 'normal')) /><span>{{ $definition['label'] }}</span></label>
                                @else <p>{{ $definition['label'] }}</p> @endif
                                <p class="text-xs text-zinc-500">{{ $permission }} · {{ __('permissions.'.$definition['risk']) }} @if($definition['system_only']) · {{ __('permissions.system_only') }} @endif</p>
                            </div>
                            @if ($tab === 'roles' && ! $definition['system_only'] && $context->allows('auth.roles.view'))
                                <div class="flex flex-wrap gap-3">
                                    @foreach ($definition['scopes'] as $scope)
                                        <label><input type="checkbox" wire:model="scopeSelections.{{ str_replace('.', '__', $permission) }}" value="{{ $scope }}" @disabled(! $context->allows('auth.roles.manage') || (! $context->isSuperAdmin() && $definition['risk'] !== 'normal')) /> {{ __('permissions.'.$scope) }}</label>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @endforeach
        @if ($tab === 'roles' && $context->allows('auth.roles.manage') && $context->allows('auth.roles.view'))
            <flux:button wire:click="previewChanges">{{ __('permissions.preview') }}</flux:button>
            @if ($preview !== [])
                <div class="grid gap-4 md:grid-cols-2">@foreach (['before', 'after'] as $side)<div><h3 class="font-semibold">{{ __('permissions.'.$side) }}</h3>@foreach ($preview[$side] as $permission => $scopes)<p class="text-sm">{{ $catalog[$permission]['label'] }}: {{ implode(', ', array_map(fn($scope) => __('permissions.'.$scope), $scopes)) }}</p>@endforeach</div>@endforeach</div>
                <flux:button variant="primary" wire:click="saveRole">{{ __('permissions.save') }}</flux:button>
            @endif
            @if ($editingRoleId !== null)<flux:button wire:click="copyRole({{ $editingRoleId }})">{{ __('permissions.copy') }}</flux:button>@endif
        @endif
    @elseif ($tab === 'users')
        <div class="grid gap-4 md:grid-cols-2"><flux:select wire:model="selectedUserId" :label="__('permissions.select_user')"><option value="">—</option>@foreach($users as $user)<option value="{{ $user['id'] }}">{{ $user['name'] }} · {{ $user['email'] }}</option>@endforeach</flux:select><flux:button wire:click="loadUser">{{ __('permissions.load') }}</flux:button></div>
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
