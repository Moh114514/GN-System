<div class="space-y-6">
    <x-page-back :href="route('configuration.index')" :label="__('permissions.back')" />

    <section class="crm-section-header flex flex-col items-start justify-between gap-4 sm:flex-row sm:items-end">
        <div class="min-w-0">
            <p class="text-xs font-medium text-teal-700 dark:text-teal-300">{{ __('permissions.eyebrow') }}</p>
            <h1 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-zinc-50">{{ __('permissions.title') }}</h1>
            <p class="mt-1.5 text-sm text-zinc-500 dark:text-zinc-400">{{ __('permissions.page_description') }}</p>
        </div>
    </section>

    @if (session('permission-status'))
        <div
            role="status"
            class="rounded-xl border border-teal-200 bg-teal-50/90 px-4 py-3 text-sm font-medium text-teal-800 dark:border-teal-800 dark:bg-teal-950/40 dark:text-teal-200"
        >
            {{ session('permission-status') }}
        </div>
    @endif

    @error('version')
        <div class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/30 dark:text-red-200" role="alert">
            <p class="font-medium">{{ $message }}</p>
            <div class="mt-3">
                <flux:button size="sm" variant="primary" wire:click="reloadAfterConflict">{{ __('permissions.reload') }}</flux:button>
            </div>
        </div>
    @enderror

    <nav class="border-b border-zinc-200 dark:border-zinc-700" aria-label="{{ __('permissions.title') }}">
        <div class="flex flex-wrap gap-2 sm:gap-6" role="tablist">
            @foreach ($availableTabs as $section)
                @php
                    $isActiveTab = $tab === $section;
                @endphp
                <button
                    type="button"
                    role="tab"
                    aria-selected="{{ $isActiveTab ? 'true' : 'false' }}"
                    wire:click="$set('tab', '{{ $section }}')"
                    class="-mb-px border-b-2 px-2 py-3 text-sm font-medium transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-teal-600 {{ $isActiveTab ? 'border-teal-600 text-teal-700 dark:border-teal-400 dark:text-teal-300' : 'border-transparent text-zinc-500 hover:border-zinc-300 hover:text-zinc-800 dark:text-zinc-400 dark:hover:border-zinc-600 dark:hover:text-zinc-200' }}"
                >
                    {{ __('permissions.'.$section) }}
                </button>
            @endforeach
        </div>
    </nav>

    <flux:error name="reason" />

    @if ($tab === 'roles' || $tab === 'catalog')
        @if ($tab === 'roles')
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($roles as $role)
                    @php
                        $isEditingThisRole = $editingRoleId === (int) $role['id'];
                    @endphp
                    <article
                        class="crm-card flex flex-col justify-between p-4 transition {{ $isEditingThisRole ? 'ring-2 ring-teal-500/70 dark:ring-teal-400/70' : '' }}"
                        wire:key="role-{{ $role['id'] }}"
                    >
                        <div>
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <h2 class="truncate text-base font-semibold text-zinc-900 dark:text-zinc-50" title="{{ $role['key'] }}">{{ $role['display_name'] ?? $role['name'] }}</h2>
                                    @if (! empty($role['description']))
                                        <p class="mt-0.5 line-clamp-2 text-xs text-zinc-500 dark:text-zinc-400">{{ $role['description'] }}</p>
                                    @endif
                                </div>
                                <div class="flex shrink-0 flex-wrap gap-1.5">
                                    <span class="crm-pill {{ $role['is_builtin'] ? 'tone-blue' : 'tone-amber' }}">
                                        {{ $role['is_builtin'] ? __('permissions.role_builtin') : __('permissions.role_custom') }}
                                    </span>
                                    <span class="crm-pill {{ $role['is_active'] ? 'tone-green' : 'tone-red' }}">
                                        {{ $role['is_active'] ? __('permissions.role_enabled') : __('permissions.role_disabled') }}
                                    </span>
                                </div>
                            </div>

                            <div class="mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs text-zinc-500 dark:text-zinc-400">
                                <span>{{ __('permissions.role_holder_count', ['count' => $role['users_count']]) }}</span>
                                <span>{{ __('permissions.role_permission_count', ['count' => count($role['permissions'])]) }}</span>
                            </div>
                            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                {{ __('permissions.role_updated_at', ['time' => ! empty($role['updated_at']) ? \Carbon\CarbonImmutable::parse($role['updated_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i') : '—']) }}
                            </p>
                        </div>

                        <div class="mt-4 flex flex-wrap gap-2 border-t border-zinc-100 pt-3 dark:border-zinc-800">
                            <flux:button size="sm" :variant="$isEditingThisRole ? 'primary' : 'outline'" wire:click="editRole({{ $role['id'] }})">{{ __('permissions.edit') }}</flux:button>
                            @if ($context->allows('auth.roles.manage') && ! $role['is_builtin'])
                                <flux:button size="sm" variant="ghost" wire:click="retireRole({{ $role['id'] }}, false, {{ $role['version'] }})" wire:confirm="{{ __('permissions.disable') }}?">{{ __('permissions.disable') }}</flux:button>
                                <flux:button size="sm" variant="ghost" wire:click="retireRole({{ $role['id'] }}, true, {{ $role['version'] }})" wire:confirm="{{ __('permissions.delete') }}?">{{ __('permissions.delete') }}</flux:button>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>

            @if ($context->allows('auth.roles.manage') && $context->allows('auth.roles.view'))
                <section class="crm-card space-y-4 p-4 sm:p-5">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-zinc-100 pb-3 dark:border-zinc-800">
                        <div>
                            <h2 class="text-base font-semibold text-zinc-900 dark:text-zinc-50">
                                {{ $editingRoleId !== null ? __('permissions.editing_role', ['name' => $name ?: $key]) : __('permissions.creating_role') }}
                            </h2>
                            @if ($readOnlyReason !== null)
                                <div role="alert" class="mt-2 space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200">
                                    <p>{{ __('permissions.selection_readonly') }} {{ $readOnlyReason }}</p>
                                    @if ($reloadRole && ! $errors->has('version'))
                                        <flux:button size="sm" wire:click="reloadAfterConflict">{{ __('permissions.reload') }}</flux:button>
                                    @endif
                                </div>
                            @else
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.selection_hint') }}</p>
                            @endif
                        </div>
                        <flux:button size="sm" variant="outline" wire:click="newRole">{{ __('permissions.new') }}</flux:button>
                    </div>

                    <div class="grid gap-4 md:grid-cols-2">
                        <flux:input wire:model="name" :label="__('permissions.name')" />
                        <flux:input wire:model="key" :label="__('permissions.key')" />
                        <flux:textarea wire:model="description" :label="__('permissions.description')" rows="2" />
                        <flux:textarea wire:model="reason" :label="__('permissions.reason')" rows="2" />
                    </div>

                    @if ($statusCombos !== [])
                        <div class="rounded-xl border border-zinc-200 bg-zinc-50/70 p-4 dark:border-zinc-700 dark:bg-zinc-800/40" data-test="status-combos">
                            <div>
                                <h3 class="text-sm font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.status_combos.title') }}</h3>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.status_combos.description') }}</p>
                            </div>
                            <div class="mt-3 grid gap-3 md:grid-cols-2">
                                @foreach ($statusCombos as $comboPrefix => $combo)
                                    <label
                                        class="flex items-start gap-2.5 rounded-lg border border-zinc-200 bg-white p-3 text-sm dark:border-zinc-700 dark:bg-zinc-900/60 {{ $combo['enabled'] ? 'cursor-pointer' : 'opacity-70' }}"
                                        wire:key="status-combo-{{ $comboPrefix }}-{{ $combo['checked'] ? 'on' : 'off' }}-{{ $combo['enabled'] ? 'on' : 'off' }}"
                                    >
                                        <input
                                            type="checkbox"
                                            class="mt-0.5 rounded border-zinc-300 text-teal-600 focus:ring-teal-500 dark:border-zinc-600 dark:bg-zinc-800"
                                            data-test="status-combo-{{ $comboPrefix }}"
                                            @if ($combo['enabled']) wire:click="toggleStatusCombo('{{ $comboPrefix }}')" @endif
                                            @checked($combo['checked'])
                                            @disabled(! $combo['enabled'])
                                        />
                                        <span class="min-w-0">
                                            <span class="block font-medium text-zinc-900 dark:text-zinc-50">{{ __('permissions.status_combos.'.$comboPrefix.'.label') }}</span>
                                            <span class="mt-0.5 block text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.status_combos.'.$comboPrefix.'.description') }}</span>
                                            @if (! $combo['enabled'])
                                                <span class="mt-1 block text-xs text-amber-700 dark:text-amber-300">{{ __('permissions.status_combos.unavailable') }}</span>
                                            @endif
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.status_combos.scope_hint') }}</p>
                        </div>
                    @endif
                </section>
            @endif
        @endif

        <section class="crm-card p-4 sm:p-5">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div class="w-full sm:max-w-md">
                    <flux:input wire:model.live.debounce.300ms="search" :label="__('permissions.search')" />
                </div>
                <div class="flex flex-wrap gap-1.5">
                    @foreach (['' => 'all_risks', 'normal' => 'normal', 'sensitive' => 'sensitive', 'high' => 'high'] as $riskValue => $riskLabelKey)
                        <flux:button
                            size="sm"
                            :variant="$catalogRiskFilter === $riskValue ? 'primary' : 'outline'"
                            wire:click="$set('catalogRiskFilter', '{{ $riskValue }}')"
                        >
                            {{ __('permissions.'.$riskLabelKey) }}
                        </flux:button>
                    @endforeach
                </div>
            </div>
        </section>

        @forelse ($groups as $module => $definitions)
            @php
                $moduleLabel = $definitions->first()['module_label'] ?? ($moduleLabels[$module] ?? $module);
            @endphp
            <section class="crm-card p-4 sm:p-5" wire:key="module-{{ $module }}">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-base font-semibold text-zinc-900 dark:text-zinc-50">{{ $moduleLabel }}</h2>
                    @if ($tab === 'roles' && in_array($module, $bulkModules, true))
                        <div class="flex gap-2">
                            <flux:button size="sm" variant="outline" wire:click="selectModule(@js($module), true)">{{ __('permissions.select_all') }}</flux:button>
                            <flux:button size="sm" variant="ghost" wire:click="selectModule(@js($module), false)">{{ __('permissions.clear') }}</flux:button>
                        </div>
                    @endif
                </div>
                <div class="mt-3 divide-y divide-zinc-100 dark:divide-zinc-800">
                    @foreach ($definitions as $permission => $definition)
                        @php
                            $riskTone = match ($definition['risk']) {
                                'high' => 'tone-red',
                                'sensitive' => 'tone-amber',
                                default => 'tone-slate',
                            };
                        @endphp
                        <div class="grid gap-3 py-3 md:grid-cols-2 md:items-center" wire:key="permission-{{ $permission }}">
                            <div class="flex flex-wrap items-center gap-2" title="{{ $permission }}">
                                @if ($tab === 'roles')
                                    <label class="flex items-start gap-2.5 text-sm font-medium text-zinc-900 dark:text-zinc-100">
                                        <input
                                            type="checkbox"
                                            class="mt-0.5 rounded border-zinc-300 text-teal-600 focus:ring-teal-500 dark:border-zinc-600 dark:bg-zinc-800"
                                            wire:model="selectedPermissions"
                                            wire:dirty.class="ring-2 ring-amber-400 dark:ring-amber-300"
                                            value="{{ $permission }}" @disabled(! isset($selectionScopes[$permission]))
                                        />
                                        <span>{{ $definition['label'] }}</span>
                                    </label>
                                @else
                                    <p class="text-sm font-medium text-zinc-900 dark:text-zinc-100">{{ $definition['label'] }}</p>
                                @endif
                                <span class="crm-pill {{ $riskTone }}">{{ __('permissions.'.$definition['risk']) }}</span>
                                @if ($definition['system_only'])
                                    <span class="crm-pill tone-purple">{{ __('permissions.system_only') }}</span>
                                @endif
                            </div>
                            @if ($tab === 'roles' && ! $definition['system_only'] && $context->allows('auth.roles.view'))
                                <div class="flex flex-wrap gap-3 text-sm text-zinc-700 dark:text-zinc-300">
                                    @foreach ($definition['scopes'] as $scope)
                                        <label class="inline-flex items-center gap-1.5">
                                            <input
                                                type="checkbox"
                                                class="rounded border-zinc-300 text-teal-600 focus:ring-teal-500 dark:border-zinc-600 dark:bg-zinc-800"
                                                wire:model="scopeSelections.{{ str_replace('.', '__', $permission) }}"
                                                wire:dirty.class="ring-2 ring-amber-400 dark:ring-amber-300"
                                                value="{{ $scope }}" @disabled(! in_array($scope, $selectionScopes[$permission] ?? [], true))
                                            />
                                            <span>{{ __('permissions.'.$scope) }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            @elseif ($tab === 'catalog' && ! $definition['system_only'])
                                <div class="flex flex-wrap gap-1.5 md:justify-end">
                                    @foreach ($definition['scopes'] as $scope)
                                        <span class="crm-pill tone-slate">{{ __('permissions.'.$scope) }}</span>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @empty
            <div class="crm-card p-6 text-center text-sm text-zinc-500 dark:text-zinc-400">{{ __('permissions.empty') }}</div>
        @endforelse

        @if ($tab === 'roles' && $context->allows('auth.roles.manage') && $context->allows('auth.roles.view'))
            <div class="flex flex-wrap items-center gap-3">
                <flux:button variant="outline" wire:click="previewChanges">{{ __('permissions.preview') }}</flux:button>
                @if ($editingRoleId !== null)
                    <flux:button variant="ghost" wire:click="copyRole({{ $editingRoleId }})">{{ __('permissions.copy') }}</flux:button>
                @endif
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
                <section class="crm-card p-4 sm:p-5" aria-labelledby="permission-preview-title" data-test="permission-preview">
                    <h3 id="permission-preview-title" class="text-lg font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.preview_title') }}</h3>
                    @if ($affectedCount === null)
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('permissions.preview_limited_scope') }}</p>
                    @else
                        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('permissions.preview_authorization_note') }}</p>
                    @endif
                    <dl class="mt-4 flex flex-wrap gap-3">
                        <div class="min-w-[150px] flex-1 rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                            <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.preview_holders') }}</dt>
                            <dd class="mt-2 text-2xl font-semibold text-zinc-900 dark:text-zinc-50">{{ $holderCount }}</dd>
                        </div>
                        @if ($affectedCount !== null)
                            <div class="min-w-[150px] flex-1 rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                                <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.preview_affected') }}</dt>
                                <dd class="mt-2 text-2xl font-semibold text-zinc-900 dark:text-zinc-50">{{ $affectedCount }}</dd>
                            </div>
                        @endif
                        @if ($inactiveCount !== null)
                            <div class="min-w-[150px] flex-1 rounded-lg border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                                <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.preview_inactive') }}</dt>
                                <dd class="mt-2 text-2xl font-semibold text-zinc-900 dark:text-zinc-50">{{ $inactiveCount }}</dd>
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
                    <h4 class="mt-4 font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.preview_change_count', ['count' => count($previewChanges)]) }}</h4>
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
                                    $kindTone = match ($kind) {
                                        'added' => 'tone-green',
                                        'removed' => 'tone-red',
                                        default => 'tone-amber',
                                    };
                                    $riskTone = match ($risk) {
                                        'high' => 'tone-red',
                                        'sensitive' => 'tone-amber',
                                        default => 'tone-slate',
                                    };
                                @endphp
                                <article class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" data-test="permission-preview-change-{{ $changeKey }}">
                                    <div class="flex flex-wrap items-start justify-between gap-2">
                                        <div>
                                            <h5 class="font-medium text-zinc-900 dark:text-zinc-50" title="{{ $changeKey }}">{{ $catalog[$changeKey]['label'] ?? $changeKey }}</h5>
                                        </div>
                                        <div class="flex flex-wrap gap-2 text-xs">
                                            <span class="crm-pill {{ $kindTone }}">{{ __('permissions.preview_'.$kind) }}</span>
                                            <span class="crm-pill {{ $riskTone }}">{{ __('permissions.'.$risk) }}</span>
                                        </div>
                                    </div>
                                    <dl class="mt-2 grid gap-2 sm:grid-cols-2">
                                        <div>
                                            <dt class="text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ __('permissions.before') }}</dt>
                                            <dd class="mt-1 text-sm text-zinc-800 dark:text-zinc-200">{{ $beforeScopes === [] ? __('permissions.preview_not_granted') : $scopeLabels($beforeScopes) }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ __('permissions.after') }}</dt>
                                            <dd class="mt-1 text-sm text-zinc-800 dark:text-zinc-200">{{ $afterScopes === [] ? __('permissions.preview_not_granted') : $scopeLabels($afterScopes) }}</dd>
                                        </div>
                                    </dl>
                                </article>
                            @endforeach
                        </div>
                    @endif
                    <div class="mt-4">
                        <flux:button variant="primary" wire:click="saveRole">{{ __('permissions.save') }}</flux:button>
                    </div>
                </section>
            @endif
        @endif
    @elseif ($tab === 'users')
        <section class="crm-card p-4 sm:p-5">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                <div class="min-w-0 flex-1 sm:max-w-lg">
                    <flux:select wire:model.live="selectedUserId" :label="__('permissions.select_user')">
                        <option value="">{{ __('permissions.select_user_placeholder') }}</option>
                        @foreach ($users as $user)
                            <option value="{{ $user['id'] }}">{{ $user['name'] }} · {{ $user['email'] }}</option>
                        @endforeach
                    </flux:select>
                </div>
                <div class="shrink-0">
                    <flux:button variant="primary" wire:click="loadUser">{{ __('permissions.load') }}</flux:button>
                </div>
            </div>
            <div class="mt-2">
                <flux:error name="selectedUserId" />
                @if ($selectedUserId !== null && $userAccess === null && ! $errors->has('selectedUserId'))
                    <p class="text-sm text-amber-700 dark:text-amber-300">{{ __('permissions.load_required') }}</p>
                @endif
            </div>
        </section>

        @if ($userAccess === null)
            <section class="crm-card p-8 text-center" data-test="employee-permissions-empty">
                <div class="mx-auto max-w-lg space-y-2">
                    <h2 class="text-base font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.employee_empty_title') }}</h2>
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('permissions.employee_empty_description') }}</p>
                </div>
            </section>
        @else
            @php
                $targetUser = $userAccess['user'];
                $isActiveUser = (bool) ($targetUser['is_active'] ?? true);
                $invitationStatus = (string) ($targetUser['invitation_status'] ?? 'accepted');
                $statusLabel = ! $isActiveUser
                    ? __('permissions.employee_status_disabled')
                    : ($invitationStatus !== 'accepted' ? __('permissions.employee_status_pending') : __('permissions.employee_status_active'));
                $statusTone = ! $isActiveUser ? 'tone-red' : ($invitationStatus !== 'accepted' ? 'tone-amber' : 'tone-green');
                $systemRoleKey = $targetUser['system_role'];
                $systemRoleLabel = $systemRoleKey
                    ? (\Illuminate\Support\Facades\Lang::has('config.user_management.roles.'.$systemRoleKey)
                        ? __('config.user_management.roles.'.$systemRoleKey)
                        : $systemRoleKey)
                    : null;
                $userSections = ['grants', 'effective'];
                if ($context->isSuperAdmin()) {
                    $userSections[] = 'delegation';
                }
                if (! in_array($userSection, $userSections, true)) {
                    $userSection = 'grants';
                }
            @endphp

            <section class="crm-card p-4 sm:p-5" data-test="employee-summary-card">
                <div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-start">
                    <div class="min-w-0 space-y-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-lg font-bold text-zinc-900 dark:text-zinc-50">{{ $targetUser['name'] }}</h2>
                            <span class="crm-pill {{ $statusTone }}">{{ $statusLabel }}</span>
                            @if ($systemRoleLabel !== null)
                                <span class="crm-pill tone-purple">{{ __('permissions.system_identity') }}: {{ $systemRoleLabel }}</span>
                            @endif
                        </div>
                        @if (! empty($targetUser['email']))
                            <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ $targetUser['email'] }}</p>
                        @endif
                        <div class="flex flex-wrap items-center gap-2 pt-1 text-xs">
                            <span class="font-medium text-zinc-500 dark:text-zinc-400">{{ __('permissions.employee_groups_label') }}:</span>
                            @forelse ($userAccess['current_memberships'] ?? [] as $membership)
                                @php
                                    $positionLabels = array_map(
                                        static fn (string $pos): string => \Illuminate\Support\Facades\Lang::has('config.user_management.roles.'.$pos)
                                            ? __('config.user_management.roles.'.$pos)
                                            : $pos,
                                        $membership['positions'] ?? [],
                                    );
                                @endphp
                                <span class="crm-pill tone-blue">
                                    {{ $membership['group_name'] }}
                                    @if ($positionLabels !== [])
                                        · {{ implode(' / ', $positionLabels) }}
                                    @endif
                                </span>
                            @empty
                                <span class="text-zinc-500 dark:text-zinc-400">{{ __('permissions.employee_no_groups') }}</span>
                            @endforelse
                        </div>
                    </div>

                    <div class="shrink-0">
                        <flux:button
                            href="{{ route('configuration.users-and-notifications') }}"
                            wire:navigate
                            variant="outline"
                            size="sm"
                            data-test="employee-manage-membership"
                        >
                            {{ __('permissions.manage_membership_link') }}
                        </flux:button>
                    </div>
                </div>
            </section>

            <div class="flex flex-wrap gap-2" role="tablist" aria-label="{{ __('permissions.users') }}">
                @foreach ($userSections as $sectionKey)
                    <flux:button
                        size="sm"
                        :variant="$userSection === $sectionKey ? 'primary' : 'outline'"
                        wire:click="$set('userSection', '{{ $sectionKey }}')"
                    >
                        {{ __('permissions.employee_sections.'.$sectionKey) }}
                    </flux:button>
                @endforeach
            </div>

            @if ($userSection === 'grants')
                <section class="crm-card p-4 sm:p-5">
                    <flux:textarea wire:model="reason" :label="__('permissions.reason')" rows="2" />
                </section>

                <section class="crm-card space-y-4 p-4 sm:p-5">
                    <div>
                        <h3 class="text-base font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.role_assignment_heading') }}</h3>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.role_assignment_description') }}</p>
                    </div>

                    @if ($targetUser['system_role'])
                        <p class="rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-sm text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-300">
                            {{ __('permissions.system_identity_protected_hint') }}
                        </p>
                    @elseif ($context->allows('auth.roles.assign') && $context->allows('auth.roles.view') && $context->allows('config.users.view'))
                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            @foreach ($roles as $role)
                                @if ($role['is_active'])
                                    <label
                                        class="flex cursor-pointer items-start gap-2.5 rounded-xl border border-zinc-200 p-3 transition hover:border-teal-400 dark:border-zinc-700 dark:hover:border-teal-600"
                                        wire:key="user-role-{{ $role['id'] }}"
                                    >
                                        <input
                                            type="checkbox"
                                            class="mt-0.5 rounded border-zinc-300 text-teal-600 focus:ring-teal-500 dark:border-zinc-600 dark:bg-zinc-800"
                                            wire:model="userRoleIds"
                                            value="{{ $role['id'] }}"
                                        />
                                        <span class="min-w-0 flex-1">
                                            <span class="block text-sm font-medium text-zinc-900 dark:text-zinc-50">{{ $role['display_name'] ?? $role['name'] }}</span>
                                            <span class="mt-1 flex flex-wrap gap-1.5 text-xs text-zinc-500 dark:text-zinc-400">
                                                <span>{{ $role['is_builtin'] ? __('permissions.role_builtin') : __('permissions.role_custom') }}</span>
                                                <span>·</span>
                                                <span>{{ __('permissions.role_permission_count', ['count' => count($role['permissions'])]) }}</span>
                                            </span>
                                        </span>
                                    </label>
                                @endif
                            @endforeach
                        </div>
                        <div>
                            <flux:button variant="primary" wire:click="saveUserRoles">{{ __('permissions.save_roles') }}</flux:button>
                        </div>
                    @endif
                </section>

                <section class="crm-card space-y-4 p-4 sm:p-5">
                    <div>
                        <h3 class="text-base font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.override_heading') }}</h3>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.override_description') }}</p>
                    </div>

                    @if ($context->allows('auth.permissions.assign'))
                        <div class="grid gap-4 md:grid-cols-3">
                            <flux:select wire:model.live="overrideModuleFilter" :label="__('permissions.override_module_filter')">
                                <option value="">{{ __('permissions.all_modules') }}</option>
                                @foreach ($moduleLabels as $modKey => $modLabel)
                                    <option value="{{ $modKey }}">{{ $modLabel }}</option>
                                @endforeach
                            </flux:select>

                            <flux:select wire:model.live="overridePermission" :label="__('permissions.override_permission')">
                                <option value="">—</option>
                                @foreach ($overrideCatalog as $permission => $definition)
                                    <option value="{{ $permission }}">{{ $definition['label'] }}</option>
                                @endforeach
                            </flux:select>

                            <flux:select wire:model.live="overrideEffect" :label="__('permissions.override_effect')">
                                @foreach (['inherit', 'grant', 'deny'] as $effect)
                                    <option value="{{ $effect }}">{{ __('permissions.'.$effect) }}</option>
                                @endforeach
                            </flux:select>
                        </div>

                        <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                            <p class="text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ __('permissions.override_scopes') }}</p>
                            @if ($overrideEffect === 'grant' && $overridePermission !== '' && isset($catalog[$overridePermission]))
                                <div class="mt-2 flex flex-wrap gap-4 text-sm text-zinc-700 dark:text-zinc-300">
                                    @foreach ($catalog[$overridePermission]['scopes'] as $scope)
                                        <label class="inline-flex items-center gap-1.5">
                                            <input
                                                type="checkbox"
                                                class="rounded border-zinc-300 text-teal-600 focus:ring-teal-500 dark:border-zinc-600 dark:bg-zinc-800"
                                                wire:model="overrideScopes"
                                                value="{{ $scope }}"
                                            />
                                            <span>{{ __('permissions.'.$scope) }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            @elseif ($overrideEffect === 'grant')
                                <div class="mt-2 flex flex-wrap gap-4 text-sm text-zinc-700 dark:text-zinc-300">
                                    @foreach (['own', 'group', 'organization_read', 'none'] as $scope)
                                        <label class="inline-flex items-center gap-1.5">
                                            <input
                                                type="checkbox"
                                                class="rounded border-zinc-300 text-teal-600 focus:ring-teal-500 dark:border-zinc-600 dark:bg-zinc-800"
                                                wire:model="overrideScopes"
                                                value="{{ $scope }}"
                                            />
                                            <span>{{ __('permissions.'.$scope) }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            @else
                                <p class="mt-1.5 text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.override_no_scope_needed') }}</p>
                            @endif
                        </div>

                        <div>
                            <flux:button variant="primary" wire:click="saveOverride">{{ __('permissions.save_override') }}</flux:button>
                        </div>
                    @endif

                    <div class="pt-2">
                        <h4 class="text-sm font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.overrides') }}</h4>
                        @if (($userAccess['overrides'] ?? []) === [])
                            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('permissions.override_empty') }}</p>
                        @else
                            <div class="crm-table-wrap mt-3">
                                <table class="crm-table">
                                    <thead>
                                        <tr>
                                            <th>{{ __('permissions.override_table.permission') }}</th>
                                            <th>{{ __('permissions.override_table.effect') }}</th>
                                            <th>{{ __('permissions.override_table.scopes') }}</th>
                                            <th>{{ __('permissions.override_table.reason') }}</th>
                                            <th>{{ __('permissions.override_table.actor') }}</th>
                                            <th>{{ __('permissions.override_table.updated_at') }}</th>
                                            @if ($context->allows('auth.permissions.assign'))
                                                <th>{{ __('permissions.override_table.actions') }}</th>
                                            @endif
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($userAccess['overrides'] as $override)
                                            @php
                                                $ovKey = (string) $override['permission_key'];
                                                $ovScopes = json_decode((string) ($override['scope_keys'] ?? '[]'), true);
                                                $ovScopes = is_array($ovScopes) ? $ovScopes : [];
                                                $ovScopeLabels = array_map(static fn (string $s): string => __('permissions.'.$s), $ovScopes);
                                                $ovTone = $override['effect'] === 'deny' ? 'tone-red' : 'tone-green';
                                                $ovActor = ($userAccess['actor_names'] ?? [])[$override['granted_by'] ?? 0] ?? ('#'.($override['granted_by'] ?? '—'));
                                                $ovTime = ! empty($override['updated_at'])
                                                    ? \Carbon\CarbonImmutable::parse($override['updated_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i')
                                                    : '—';
                                            @endphp
                                            <tr wire:key="override-{{ $ovKey }}">
                                                <td>
                                                    <div class="font-medium text-zinc-900 dark:text-zinc-100" title="{{ $ovKey }}">{{ $catalog[$ovKey]['label'] ?? $ovKey }}</div>
                                                </td>
                                                <td><span class="crm-pill {{ $ovTone }}">{{ __('permissions.'.$override['effect']) }}</span></td>
                                                <td>{{ $ovScopeLabels !== [] ? implode(__('permissions.preview_scope_separator'), $ovScopeLabels) : '—' }}</td>
                                                <td>{{ $override['reason'] }}</td>
                                                <td>{{ $ovActor }}</td>
                                                <td class="tabular-nums">{{ $ovTime }}</td>
                                                @if ($context->allows('auth.permissions.assign'))
                                                    <td>
                                                        <flux:button size="sm" variant="ghost" wire:click="prefillInheritOverride('{{ $ovKey }}')">
                                                            {{ __('permissions.restore_inherit_action') }}
                                                        </flux:button>
                                                    </td>
                                                @endif
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </section>
            @elseif ($userSection === 'effective')
                <section class="crm-card space-y-4 p-4 sm:p-5" data-test="permission-diagnosis">
                    <div>
                        <h3 class="text-base font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.diagnosis.heading') }}</h3>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.diagnosis.description') }}</p>
                    </div>
                    <div class="max-w-lg">
                        <flux:select wire:model.live="diagnosisPermission" :label="__('permissions.diagnosis.select_permission')">
                            <option value="">—</option>
                            @foreach ($catalog as $permission => $definition)
                                <option value="{{ $permission }}">{{ $definition['module_label'] }} · {{ $definition['label'] }}</option>
                            @endforeach
                        </flux:select>
                    </div>
                    @if ($diagnosis !== null)
                        <div class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                            @if ($diagnosis['is_inactive'])
                                <p class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-800 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200" role="alert">
                                    {{ __('permissions.diagnosis.inactive_warning') }}
                                </p>
                            @endif
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <p class="font-semibold text-zinc-900 dark:text-zinc-50" title="{{ $diagnosis['permission'] }}">{{ $diagnosis['label'] }}</p>
                                </div>
                                <span class="crm-pill {{ $diagnosis['allowed'] ? 'tone-green' : 'tone-red' }}">
                                    {{ $diagnosis['allowed'] ? __('permissions.diagnosis.allowed') : __('permissions.diagnosis.denied') }}
                                </span>
                            </div>
                            <dl class="grid gap-3 text-sm sm:grid-cols-2">
                                <div>
                                    <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.diagnosis.scopes') }}</dt>
                                    <dd class="mt-1 flex flex-wrap gap-1.5">
                                        @forelse ($diagnosis['scopes'] as $scope)
                                            <span class="crm-pill tone-blue">{{ __('permissions.'.$scope) }}</span>
                                        @empty
                                            <span class="text-zinc-500 dark:text-zinc-400">—</span>
                                        @endforelse
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.diagnosis.sources') }}</dt>
                                    <dd class="mt-1 flex flex-wrap gap-1.5">
                                        @forelse ($diagnosis['sources'] as $sourceLabel)
                                            <span class="crm-pill tone-slate">{{ $sourceLabel }}</span>
                                        @empty
                                            <span class="text-zinc-500 dark:text-zinc-400">—</span>
                                        @endforelse
                                    </dd>
                                </div>
                            </dl>
                            @if ($diagnosis['missing_requires'] !== [])
                                <p class="text-xs text-red-700 dark:text-red-300">
                                    {{ __('permissions.diagnosis.missing_requires') }}: {{ implode(__('permissions.preview_scope_separator'), $diagnosis['missing_requires']) }}
                                </p>
                            @elseif (! $diagnosis['allowed'])
                                <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.diagnosis.denied_reason') }}</p>
                            @endif
                        </div>
                    @endif
                </section>

                <section class="crm-card space-y-4 p-4 sm:p-5">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                        <div class="w-full sm:max-w-md">
                            <flux:input wire:model.live.debounce.300ms="effectiveSearch" :label="__('permissions.effective_search')" />
                        </div>
                        <div class="flex flex-wrap gap-1.5" aria-label="{{ __('permissions.effective_filter_label') }}">
                            @foreach (['all', 'overrides', 'risky'] as $filterKey)
                                <flux:button
                                    size="sm"
                                    :variant="$effectiveFilter === $filterKey ? 'primary' : 'outline'"
                                    wire:click="$set('effectiveFilter', '{{ $filterKey }}')"
                                >
                                    {{ __('permissions.effective_filters.'.$filterKey) }}
                                </flux:button>
                            @endforeach
                        </div>
                    </div>

                    <div class="space-y-3">
                        @forelse ($effectiveGroups as $modKey => $items)
                            <details open class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" wire:key="eff-mod-{{ $modKey }}">
                                <summary class="cursor-pointer font-semibold text-zinc-900 dark:text-zinc-50">
                                    {{ $items->first()['module_label'] ?? $modKey }} ({{ $items->count() }})
                                </summary>
                                <div class="mt-3 divide-y divide-zinc-100 dark:divide-zinc-800">
                                    @foreach ($items as $item)
                                        @php
                                            $effRiskTone = match ($item['risk']) {
                                                'high' => 'tone-red',
                                                'sensitive' => 'tone-amber',
                                                default => 'tone-slate',
                                            };
                                        @endphp
                                        <div class="flex flex-col justify-between gap-2 py-2.5 sm:flex-row sm:items-center" wire:key="eff-{{ $item['permission'] }}">
                                            <div>
                                                <div class="flex flex-wrap items-center gap-2" title="{{ $item['permission'] }}">
                                                    <span class="text-sm font-medium text-zinc-900 dark:text-zinc-100">{{ $item['label'] }}</span>
                                                    <span class="crm-pill {{ $effRiskTone }}">{{ __('permissions.'.$item['risk']) }}</span>
                                                    @if ($item['has_override'])
                                                        <span class="crm-pill tone-purple">{{ __('permissions.effective_source_personal') }}</span>
                                                    @endif
                                                </div>
                                            </div>
                                            <div class="flex flex-wrap gap-2 text-xs">
                                                @foreach ($item['grants'] as $grant)
                                                    <span class="crm-pill tone-blue">
                                                        {{ $grant['source_label'] }} · {{ implode(' / ', $grant['scope_labels']) }}
                                                    </span>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </details>
                        @empty
                            <p class="py-4 text-center text-sm text-zinc-500 dark:text-zinc-400">{{ __('permissions.effective_empty') }}</p>
                        @endforelse
                    </div>
                </section>
            @elseif ($userSection === 'delegation' && $context->isSuperAdmin())
                <section class="crm-card space-y-4 p-4 sm:p-5">
                    <div>
                        <h3 class="text-base font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.delegation') }}</h3>
                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('permissions.delegation_description') }}</p>
                    </div>
                    <flux:textarea wire:model="reason" :label="__('permissions.reason')" rows="2" />

                    <div class="grid gap-4 lg:grid-cols-3">
                        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                            <h4 class="text-sm font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.delegate_groups') }}</h4>
                            <div class="mt-3 max-h-64 space-y-2 overflow-y-auto text-sm text-zinc-700 dark:text-zinc-300">
                                @foreach ($businessGroups as $group)
                                    <label class="flex items-center gap-2">
                                        <input type="checkbox" class="rounded border-zinc-300 text-teal-600 dark:border-zinc-600 dark:bg-zinc-800" wire:model="delegateGroupIds" value="{{ $group['id'] }}" />
                                        <span>{{ $group['name'] }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>

                        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                            <h4 class="text-sm font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.delegate_users') }}</h4>
                            <div class="mt-2">
                                <flux:input wire:model.live.debounce.300ms="delegationUserSearch" :placeholder="__('permissions.delegation_user_search')" />
                            </div>
                            <div class="mt-3 max-h-52 space-y-2 overflow-y-auto text-sm text-zinc-700 dark:text-zinc-300">
                                @foreach ($filteredDelegationUsers as $user)
                                    <label class="flex items-center gap-2">
                                        <input type="checkbox" class="rounded border-zinc-300 text-teal-600 dark:border-zinc-600 dark:bg-zinc-800" wire:model="delegateUserIds" value="{{ $user['id'] }}" />
                                        <span class="truncate">{{ $user['name'] }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>

                        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                            <h4 class="text-sm font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.delegate_roles') }}</h4>
                            <div class="mt-3 max-h-64 space-y-2 overflow-y-auto text-sm text-zinc-700 dark:text-zinc-300">
                                @foreach ($roles as $role)
                                    <label class="flex items-center gap-2">
                                        <input type="checkbox" class="rounded border-zinc-300 text-teal-600 dark:border-zinc-600 dark:bg-zinc-800" wire:model="delegateRoleIds" value="{{ $role['id'] }}" />
                                        <span>{{ $role['display_name'] ?? $role['name'] }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </section>

                <section class="crm-card space-y-4 p-4 sm:p-5">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                        <div>
                            <h4 class="text-sm font-semibold text-zinc-900 dark:text-zinc-50">{{ __('permissions.delegate_permissions') }}</h4>
                        </div>
                        <div class="w-full sm:max-w-sm">
                            <flux:input wire:model.live.debounce.300ms="delegationPermissionSearch" :placeholder="__('permissions.delegation_permission_search')" />
                        </div>
                    </div>

                    <div class="space-y-3">
                        @foreach ($delegationGroups as $delModule => $delDefinitions)
                            @php
                                $delModuleLabel = $delDefinitions->first()['module_label'] ?? ($moduleLabels[$delModule] ?? $delModule);
                            @endphp
                            <details open class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" wire:key="del-mod-{{ $delModule }}">
                                <summary class="flex cursor-pointer flex-wrap items-center justify-between gap-2 font-semibold text-zinc-900 dark:text-zinc-50">
                                    <span>{{ $delModuleLabel }} ({{ $delDefinitions->count() }})</span>
                                    <span class="flex gap-2">
                                        <flux:button size="sm" variant="outline" wire:click.stop="selectDelegationModule(@js($delModule), true)">{{ __('permissions.select_all') }}</flux:button>
                                        <flux:button size="sm" variant="ghost" wire:click.stop="selectDelegationModule(@js($delModule), false)">{{ __('permissions.clear') }}</flux:button>
                                    </span>
                                </summary>
                                <div class="mt-3 divide-y divide-zinc-100 dark:divide-zinc-800">
                                    @foreach ($delDefinitions as $permission => $definition)
                                        <div class="grid gap-2 py-2.5 md:grid-cols-2 md:items-center" wire:key="del-perm-{{ $permission }}">
                                            <label class="flex items-start gap-2 text-sm text-zinc-800 dark:text-zinc-200">
                                                <input type="checkbox" class="mt-0.5 rounded border-zinc-300 text-teal-600 dark:border-zinc-600 dark:bg-zinc-800" wire:model="delegatePermissions" value="{{ $permission }}" />
                                                <span>{{ $definition['label'] }}</span>
                                            </label>
                                            <div class="flex flex-wrap gap-3 text-xs text-zinc-600 dark:text-zinc-300">
                                                @foreach ($definition['scopes'] as $scope)
                                                    <label class="inline-flex items-center gap-1.5">
                                                        <input
                                                            type="checkbox"
                                                            class="rounded border-zinc-300 text-teal-600 dark:border-zinc-600 dark:bg-zinc-800"
                                                            wire:model="delegatePermissionScopes.{{ str_replace('.', '__', $permission) }}"
                                                            value="{{ $scope }}"
                                                        />
                                                        <span>{{ __('permissions.'.$scope) }}</span>
                                                    </label>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </details>
                        @endforeach
                    </div>

                    <div>
                        <flux:button variant="primary" wire:click="saveDelegation">{{ __('permissions.save_delegation') }}</flux:button>
                    </div>
                </section>
            @endif
        @endif
    @elseif ($tab === 'changes')
        <section class="crm-card space-y-4 p-4 sm:p-5">
            <div class="flex items-center justify-between gap-3">
                <div class="flex items-center gap-2">
                    <flux:button size="sm" variant="outline" wire:click="$set('changePage', {{ max(1, $changePage - 1) }})" :disabled="$changePage <= 1">←</flux:button>
                    <span class="text-sm tabular-nums text-zinc-600 dark:text-zinc-300">{{ $changePage }} · 50</span>
                    <flux:button size="sm" variant="outline" wire:click="$set('changePage', {{ $changePage + 1 }})" :disabled="count($changes) < 50">→</flux:button>
                </div>
            </div>

            @if ($changes === [])
                <p class="py-8 text-center text-sm text-zinc-500 dark:text-zinc-400">{{ __('permissions.empty') }}</p>
            @else
                <div class="crm-table-wrap">
                    <table class="crm-table">
                        <thead>
                            <tr>
                                <th>{{ __('permissions.changes_columns.time') }}</th>
                                <th>{{ __('permissions.changes_columns.actor') }}</th>
                                <th>{{ __('permissions.changes_columns.event') }}</th>
                                <th>{{ __('permissions.changes_columns.reason') }}</th>
                                <th>{{ __('permissions.changes_columns.detail') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($changes as $change)
                                @php
                                    $changeTime = ! empty($change['created_at'])
                                        ? \Carbon\CarbonImmutable::parse($change['created_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i')
                                        : '—';
                                @endphp
                                <tr wire:key="change-{{ $loop->index }}-{{ $change['created_at'] ?? '' }}">
                                    <td class="whitespace-nowrap tabular-nums">{{ $changeTime }}</td>
                                    <td class="whitespace-nowrap font-medium text-zinc-900 dark:text-zinc-100">{{ $change['actor_label'] }}</td>
                                    <td><span class="crm-pill tone-blue">{{ $change['event_label'] }}</span></td>
                                    <td>{{ $change['reason'] ?? '—' }}</td>
                                    <td>
                                        <details>
                                            <summary class="cursor-pointer text-xs font-medium text-teal-700 hover:underline dark:text-teal-300">
                                                {{ __('permissions.changes_columns.detail') }}
                                            </summary>
                                            <pre class="mt-2 max-w-md overflow-x-auto whitespace-pre-wrap rounded-lg bg-zinc-50 p-2 text-xs text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">{{ $change['pretty_properties'] }}</pre>
                                        </details>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif
</div>
