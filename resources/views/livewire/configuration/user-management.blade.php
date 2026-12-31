<div>
    @unless ($embedded)
        <x-page-back :href="route('configuration.index')" :label="__('config.back_to_configuration')" class="mb-4" />
    @endunless
    @unless ($embedded)
    <section class="crm-section-header">
        <div>
            <p class="text-xs font-medium text-zinc-400">{{ __('config.user_management.eyebrow') }}</p>
            <h2 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-zinc-50">{{ __('config.user_management.title') }}</h2>
            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('config.user_management.description') }}</p>
        </div>
        @if (auth()->user()->hasPermission('audit.view'))
            <a href="{{ route('audit-logs.index') }}" class="inline-flex items-center gap-1 text-sm font-semibold text-teal-700 hover:underline dark:text-teal-300" wire:navigate>
                {{ __('config.user_management.audit_link') }}
                <flux:icon.arrow-right class="size-4" aria-hidden="true" />
            </a>
        @endif
    </section>
    @endunless

    @if(auth()->user()->hasPermission('config.users.invite'))
    <form wire:submit="invite" class="w-full max-w-[720px] rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        <h3 class="font-semibold">{{ __('config.user_management.invite_heading') }}</h3>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('config.user_management.invite_description') }}</p>
        <div class="mt-5 grid gap-4 sm:grid-cols-[1fr_1.5fr]">
            <flux:input wire:model="name" :label="__('config.user_management.name')" class="min-w-0" />
            <flux:input wire:model="email" type="email" :label="__('config.user_management.email')" class="min-w-0" />
            <flux:select wire:model="inviteRole" :label="__('config.user_management.system_identity')">
                <flux:select.option value="employee">{{ __('permissions.employee_without_role') }}</flux:select.option>
                @if (auth()->user()->isSuperAdmin())
                    <flux:select.option value="super_admin">{{ __('config.user_management.roles.super_admin') }}</flux:select.option>
                    <flux:select.option value="operations_director">{{ __('config.user_management.roles.operations_director') }}</flux:select.option>
                @endif
            </flux:select>
        </div>
        <div class="mt-5 flex justify-end">
            <flux:button type="submit" variant="primary" class="w-auto shrink-0">{{ __('config.user_management.create_invitation') }}</flux:button>
        </div>
    </form>
    @endif

    <section class="mt-6 rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        <h3 class="font-semibold">{{ __('config.user_management.list_heading') }}</h3>
        <div class="crm-table-wrap mt-4">
            <table class="crm-table">
                <thead><tr><th>{{ __('config.user_management.table.user') }}</th><th>{{ __('config.user_management.dingtalk_mention') }}</th><th>{{ __('config.user_management.system_identity') }}</th><th>{{ __('config.user_management.table.account') }}</th><th>{{ __('config.user_management.table.invitation') }}</th><th>{{ __('config.user_management.table.actions') }}</th></tr></thead>
                <tbody>
                    @php
                        $canLinkPermissions = auth()->user()->hasPermission('auth.roles.view')
                            || auth()->user()->hasPermission('auth.roles.assign')
                            || auth()->user()->hasPermission('auth.permissions.assign')
                            || auth()->user()->hasPermission('auth.scopes.assign');
                    @endphp
                    @foreach ($users as $user)
                        <tr>
                            <td>
                                <strong>{{ $user['name'] }}</strong>
                                @if(!empty($user['business_roles']))
                                    <div class="mt-1 flex flex-wrap gap-1">
                                        @foreach ($user['business_roles'] as $roleKey)
                                            <span class="crm-pill tone-blue">{{ __('config.user_management.roles.'.$roleKey) === 'config.user_management.roles.'.$roleKey ? $roleKey : __('config.user_management.roles.'.$roleKey) }}</span>
                                        @endforeach
                                    </div>
                                @endif
                                <div class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ $user['email'] }}</div>
                            </td>
                            <td>
                                <div class="flex items-end gap-2">
                                    @if (auth()->user()->isSuperAdmin() || $user['system_role'] === null)
                                        <flux:select wire:model="dingtalkMentionTypes.{{ $user['id'] }}" :label="__('config.user_management.dingtalk_mention_type')" size="sm">
                                            <flux:select.option value="">{{ __('config.user_management.dingtalk_mention_empty') }}</flux:select.option>
                                            <flux:select.option value="user_id">{{ __('config.user_management.dingtalk_mention_types.user_id') }}</flux:select.option>
                                            <flux:select.option value="mobile">{{ __('config.user_management.dingtalk_mention_types.mobile') }}</flux:select.option>
                                        </flux:select>
                                        <flux:input wire:model="dingtalkMentionValues.{{ $user['id'] }}" :label="__('config.user_management.dingtalk_mention_value')" size="sm" />
                                        <flux:button wire:click="saveDingTalkMention({{ $user['id'] }})" variant="ghost" size="sm">{{ __('config.user_management.actions.save_dingtalk_mention') }}</flux:button>
                                    @else
                                        <span>{{ $user['dingtalk_mention_value'] ?: __('config.user_management.dingtalk_mention_empty') }}</span>
                                    @endif
                                </div>
                            </td>
                            <td>
                                <div class="flex items-end gap-2">
                                    @if ($user['system_role'] === 'super_admin')
                                        <span class="crm-pill tone-amber">{{ __('config.user_management.roles.super_admin') }}</span>
                                    @elseif ($user['system_role'] === 'operations_director')
                                        <span class="crm-pill tone-blue">{{ __('config.user_management.roles.operations_director') }}</span>
                                    @else
                                        <span class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('permissions.employee_without_role') }}</span>
                                    @endif
                                    @if (auth()->user()->isSuperAdmin())
                                        <div class="flex items-end gap-2">
                                            <flux:select wire:model="systemIdentitySelections.{{ $user['id'] }}" :label="__('config.user_management.system_identity')" size="sm">
                                                <flux:select.option value="employee">{{ __('permissions.employee_without_role') }}</flux:select.option>
                                                <flux:select.option value="super_admin">{{ __('config.user_management.roles.super_admin') }}</flux:select.option>
                                                <flux:select.option value="operations_director">{{ __('config.user_management.roles.operations_director') }}</flux:select.option>
                                            </flux:select>
                                            <flux:button wire:click="saveSystemIdentity({{ $user['id'] }})" variant="ghost" size="sm">{{ __('config.user_management.actions.save_system_identity') }}</flux:button>
                                        </div>
                                    @endif
                                </div>
                            </td>
                            <td><span class="crm-pill {{ $user['is_active'] ? 'tone-green' : 'tone-red' }}">{{ $user['is_active'] ? __('config.status.enabled') : __('config.status.disabled') }}</span></td>
                            <td>
                                {{ __('config.invitation_status.'.$user['invitation_status']) }}
                                @if ($user['invitation_sent_at'])<br><span class="text-xs text-zinc-500 dark:text-zinc-400">{{ $user['invitation_sent_at'] }}</span>@endif
                            </td>
                            <td>
                                <div class="flex flex-wrap gap-2">
                                    @if ($canLinkPermissions && (auth()->user()->isSuperAdmin() || $user['system_role'] === null))
                                        <flux:button :href="route('configuration.roles', ['tab' => 'users', 'userId' => $user['id']])" variant="ghost" size="sm" wire:navigate>{{ __('config.user_management.actions.manage_permissions') }}</flux:button>
                                    @endif
                                    @if (auth()->user()->isSuperAdmin() || $user['system_role'] === null)
                                        <flux:button wire:click="toggleActive({{ $user['id'] }}, {{ $user['is_active'] ? 'false' : 'true' }})" variant="ghost" size="sm">
                                            {{ $user['is_active'] ? __('config.user_management.actions.disable') : __('config.user_management.actions.enable') }}
                                        </flux:button>
                                        @if (in_array($user['invitation_status'], ['pending', 'failed', 'sent'], true))
                                            <flux:button wire:click="resend({{ $user['id'] }})" variant="ghost" size="sm">{{ __('config.user_management.actions.resend') }}</flux:button>
                                        @elseif ($user['invitation_status'] === 'accepted')
                                            <flux:button wire:click="resetPassword({{ $user['id'] }})" variant="ghost" size="sm">{{ __('config.user_management.toast.password_reset_action') }}</flux:button>
                                        @endif
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="mt-6 rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        <h3 class="font-semibold">{{ __('config.user_management.business_groups_heading') }}</h3>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('config.user_management.business_groups_description') }}</p>
        <form wire:submit="saveBusinessGroup" class="mt-5 grid gap-4 sm:grid-cols-[1fr_1.5fr_auto] sm:items-end">
            <flux:input wire:model="businessGroupCode" :label="__('config.user_management.business_group_code')" :disabled="$editingBusinessGroupId !== null" />
            <flux:input wire:model="businessGroupName" :label="__('config.user_management.business_group_name')" />
            <div class="flex items-end gap-2"><flux:button type="submit" variant="primary">{{ $editingBusinessGroupId ? __('config.user_management.actions.save_business_group') : __('config.user_management.actions.create_business_group') }}</flux:button>@if ($editingBusinessGroupId)<flux:button wire:click="cancelBusinessGroupEdit" type="button" variant="ghost">{{ __('config.user_management.actions.cancel') }}</flux:button>@endif</div>
        </form>
        <div class="crm-table-wrap mt-5">
            <table class="crm-table">
                <thead><tr><th>{{ __('config.user_management.table.business_group') }}</th><th>{{ __('config.user_management.current_bd') }}</th><th>{{ __('config.user_management.table.customer_service') }}</th><th>{{ __('config.user_management.table.agent_count') }}</th><th>{{ __('config.user_management.table.status') }}</th><th>{{ __('config.user_management.table.actions') }}</th></tr></thead>
                <tbody>
                    @forelse ($businessGroupSummaries as $group)
                        <tr>
                            <td><strong>{{ $group['code'] }}</strong><br><span class="text-xs text-zinc-500">{{ $group['name'] }}</span></td>
                            <td>{{ $group['current_bd_name'] ?? __('config.user_management.unassigned') }}</td>
                            <td>{{ $group['customer_service_count'] }}</td>
                            <td>{{ $group['agent_count'] }}</td>
                            <td>{{ $group['is_active'] ? __('config.status.enabled') : __('config.status.disabled') }}</td>
                            <td><div class="flex flex-wrap gap-2"><flux:button wire:click="viewBusinessGroup({{ $group['id'] }})" size="sm" variant="ghost">{{ __('config.user_management.actions.view_business_group') }}</flux:button>@if ($group['is_active'])<flux:button wire:click="editBusinessGroup({{ $group['id'] }})" size="sm" variant="ghost">{{ __('config.user_management.actions.edit_business_group') }}</flux:button><flux:button wire:click="beginReplaceBusinessGroupBd({{ $group['id'] }})" size="sm" variant="ghost">{{ __('config.user_management.actions.replace_bd') }}</flux:button>@if (auth()->user()->hasPermission('config.business_groups.deactivate'))<flux:button wire:click="beginBusinessGroupDeactivation({{ $group['id'] }})" size="sm" variant="ghost" data-test="deactivate-business-group-{{ $group['id'] }}">{{ __('config.user_management.actions.deactivate_business_group') }}</flux:button>@endif @endif</div></td>
                        </tr>
                    @empty
                        <tr><td colspan="6">{{ __('config.user_management.empty.business_groups') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($replacingBusinessGroupId !== null)
            <form wire:submit="replaceBusinessGroupBd" class="mt-5 rounded-xl border border-teal-200 bg-teal-50 p-4 dark:border-teal-900 dark:bg-teal-950/30">
                <h4 class="font-semibold">{{ __('config.user_management.replace_bd_heading') }}</h4>
                <div class="mt-4 grid gap-4 sm:grid-cols-3">
                    <flux:select wire:model="replacementBdUserId" :label="__('config.user_management.new_bd')"><flux:select.option value="">{{ __('config.user_management.select') }}</flux:select.option>@foreach ($memberCandidates as $user)@if ($user['role'] === 'bd_manager')<flux:select.option value="{{ $user['id'] }}">{{ $user['name'] }} · {{ $user['email'] }}</flux:select.option>@endif @endforeach</flux:select>
                    <flux:input wire:model="replacementEffectiveFrom" type="date" :label="__('config.user_management.effective_from')" />
                    <flux:input wire:model="replacementReason" :label="__('config.user_management.reason')" />
                </div>
                <div class="mt-4 flex justify-end gap-2"><flux:button type="submit" variant="primary">{{ __('config.user_management.actions.confirm_replace_bd') }}</flux:button><flux:button wire:click="cancelReplaceBusinessGroupBd" type="button" variant="ghost">{{ __('config.user_management.actions.cancel') }}</flux:button></div>
            </form>
        @endif
        @if ($deactivationPreview !== null)
            <form wire:submit="deactivateBusinessGroup" class="mt-5 rounded-xl border border-amber-300 bg-amber-50 p-4 dark:border-amber-900 dark:bg-amber-950/30">
                <h4 class="font-semibold">{{ __('config.user_management.deactivate_heading') }}</h4>
                <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ __('config.user_management.deactivate_description') }}</p>
                <p class="mt-2 text-sm">{{ __('config.user_management.lifecycle.impact', ['bd' => $deactivationPreview['bd_count'], 'cs' => $deactivationPreview['service_count'], 'agents' => $deactivationPreview['agent_count']]) }}</p>
                @if ($deactivationPreview['future_memberships'] !== [])
                    <p class="mt-2 font-medium">{{ __('config.user_management.lifecycle.future_members') }}</p>
                    <ul class="list-disc pl-5 text-sm">
                        @foreach ($deactivationPreview['future_memberships'] as $future)
                            <li>{{ $future['user_name'] }} · {{ $future['effective_from'] }} — {{ $future['effective_until'] ?? __('config.user_management.open_ended') }}</li>
                        @endforeach
                    </ul>
                    <flux:checkbox wire:model="confirmCancelFutureMemberships" :label="__('config.user_management.lifecycle.confirm_future')" class="mt-2" />
                @endif
                @foreach ($deactivationPreview['blockers'] as $blocker)
                    <div class="mt-2" data-test="deactivation-blocker-{{ $blocker['code'] }}">
                        <p class="font-medium" role="alert">{{ $blocker['message'] }}</p>
                        <ul class="list-disc pl-5 text-sm">
                            @foreach ($blocker['assignments'] as $blocked)
                                <li>{{ $blocked['agent_name'] }} · {{ $blocked['effective_from'] }} — {{ $blocked['effective_until'] ?? __('config.user_management.open_ended') }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
                <div class="mt-4"><flux:input wire:model="businessGroupDeactivateReason" :label="__('config.user_management.reason')" /></div>
                <div class="mt-4 flex justify-end gap-2"><flux:button type="submit" variant="danger" :disabled="$deactivationPreview['blockers'] !== []">{{ __('config.user_management.actions.confirm_deactivate_business_group') }}</flux:button><flux:button wire:click="cancelBusinessGroupDeactivation" type="button" variant="ghost">{{ __('config.user_management.actions.cancel') }}</flux:button></div>
            </form>
        @endif
        @if ($businessGroupDetails)
            @php($detailGroup = $businessGroupDetails['group'])
            <section class="mt-5 rounded-xl border border-zinc-200 bg-zinc-50 p-4 dark:border-zinc-700 dark:bg-zinc-950">
                <div class="flex flex-wrap items-start justify-between gap-3"><div><h4 class="text-lg font-semibold">{{ $detailGroup['name'] }}</h4><p class="text-sm text-zinc-500">{{ $detailGroup['code'] }} · {{ $detailGroup['is_active'] ? __('config.status.enabled') : __('config.status.disabled') }}</p></div><flux:button wire:click="closeBusinessGroupDetail" size="sm" variant="ghost">{{ __('config.user_management.actions.close_detail') }}</flux:button></div>
                @if ($detailGroup['is_active'])
                    <div class="mt-4 flex flex-wrap gap-4">
                        <a href="{{ route('team-overview.index', ['groupId' => $detailGroup['id']]) }}" wire:navigate class="font-semibold text-teal-700 hover:underline">{{ __('team.customer_overview') }} →</a>
                        <a href="{{ route('customers.index', ['businessGroupId' => $detailGroup['id']]) }}" wire:navigate class="font-semibold text-teal-700 hover:underline">{{ __('team.view_all_customers') }} →</a>
                    </div>
                @endif
                <div class="mt-4 grid gap-4 lg:grid-cols-3">
                    @php($currentBd = collect($businessGroupDetails['memberships'])->first(fn (array $membership): bool => in_array('bd_manager', $membership['roles'], true) && $membership['is_current']))
                    <div><h5 class="font-semibold">{{ __('config.user_management.current_bd') }}</h5><p class="mt-2 text-sm {{ $currentBd === null ? 'text-zinc-500' : '' }}">{{ $currentBd['user_name'] ?? __('config.user_management.unassigned') }}</p></div>
                    <div><h5 class="font-semibold">{{ __('config.user_management.detail_members') }}</h5><ul class="mt-2 space-y-1 text-sm">@forelse ($businessGroupDetails['memberships'] as $membership)<li class="{{ $membership['cancelled_at'] ? 'text-zinc-400 line-through dark:text-zinc-500' : '' }}">{{ $membership['user_name'] }} · {{ $membership['position_roles'] === [] ? '—' : implode(' / ', array_map(static fn (string $key): string => __('config.user_management.roles.'.$key), $membership['position_roles'])) }} · {{ $membership['effective_from'] }} — {{ $membership['effective_until'] ?? __('config.user_management.open_ended') }}@if ($membership['cancelled_at'])<span class="ml-1 rounded-full bg-zinc-100 px-2 py-0.5 text-xs text-zinc-500 no-underline dark:bg-zinc-800 dark:text-zinc-400">{{ __('config.user_management.lifecycle.cancelled') }}</span>@endif</li>@empty<li class="text-zinc-500">{{ __('config.user_management.empty.memberships') }}</li>@endforelse</ul></div>
                    <div><h5 class="font-semibold">{{ __('config.user_management.detail_agents') }}</h5><ul class="mt-2 space-y-1 text-sm">@forelse ($businessGroupDetails['assignments'] as $assignment)<li class="{{ $assignment['cancelled_at'] ? 'text-zinc-400 line-through dark:text-zinc-500' : '' }}">{{ $assignment['agent_code'] }} · {{ $assignment['agent_name'] }} · {{ $assignment['effective_from'] }} — {{ $assignment['effective_until'] ?? __('config.user_management.open_ended') }}@if ($assignment['cancelled_at'])<span class="ml-1 rounded-full bg-zinc-100 px-2 py-0.5 text-xs text-zinc-500 no-underline dark:bg-zinc-800 dark:text-zinc-400">{{ __('config.user_management.lifecycle.cancelled') }}</span>@endif</li>@empty<li class="text-zinc-500">{{ __('config.user_management.empty.agent_assignments') }}</li>@endforelse</ul></div>
                </div>
            </section>
        @endif
    </section>

    <section class="mt-6 rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        <h3 class="font-semibold">{{ __('config.user_management.members_heading') }}</h3>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('config.user_management.members_description') }}</p>
        <form wire:submit="assignMember" class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <flux:select wire:model="membershipGroupId" :label="__('config.user_management.business_group')">
                <flux:select.option value="">{{ __('config.user_management.select') }}</flux:select.option>
                @foreach ($businessGroups as $group)
                    @if ($group['is_active'])
                        <flux:select.option value="{{ $group['id'] }}">{{ $group['code'] }} · {{ $group['name'] }}</flux:select.option>
                    @endif
                @endforeach
            </flux:select>
            <flux:select wire:model="membershipUserId" :label="__('config.user_management.member_user')">
                <flux:select.option value="">{{ __('config.user_management.select') }}</flux:select.option>
                @foreach ($memberCandidates as $user)
                    <flux:select.option value="{{ $user['id'] }}">
                        {{ $user['name'] }} · {{ __('config.user_management.roles.'.$user['role']) }} ·
                        {{ $user['current_group_code'] ? __('config.user_management.current_group', ['group' => $user['current_group_code']]) : __('config.user_management.current_group_unassigned') }}
                    </flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="membershipEffectiveFrom" type="date" :label="__('config.user_management.effective_from')" />
            <flux:input wire:model="membershipEffectiveUntil" type="date" :label="__('config.user_management.effective_until')" />
            <flux:input wire:model="membershipReason" :label="__('config.user_management.reason')" class="sm:col-span-2" />
            <div class="flex items-end"><flux:button type="submit" variant="primary">{{ __('config.user_management.actions.assign_member') }}</flux:button></div>
        </form>
        <div class="crm-table-wrap mt-5">
            <table class="crm-table">
                <thead><tr><th>{{ __('config.user_management.table.business_group') }}</th><th>{{ __('config.user_management.table.user') }}</th><th>{{ __('config.user_management.table.role') }}</th><th>{{ __('config.user_management.table.effective_period') }}</th><th>{{ __('config.user_management.reason') }}</th><th>{{ __('config.user_management.table.actions') }}</th></tr></thead>
                <tbody>
                    @forelse ($memberships as $membership)
                        <tr>
                            <td><strong>{{ $membership['group_code'] }}</strong><br><span class="text-xs text-zinc-500">{{ $membership['group_name'] }}</span></td>
                            <td>{{ $membership['user_name'] }}</td>
                            <td>{{ $membership['position_roles'] === [] ? '—' : implode(' / ', array_map(static fn (string $key): string => __('config.user_management.roles.'.$key), $membership['position_roles'])) }}</td>
                            <td>{{ $membership['effective_from'] }} — {{ $membership['effective_until'] ?? __('config.user_management.open_ended') }} @if ($membership['is_current'])<span class="text-xs text-teal-700 dark:text-teal-300">({{ __('config.user_management.current') }})</span>@endif</td>
                            <td>{{ $membership['reason'] }}
                                @if ($membership['cancelled_at'])<div class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('config.user_management.lifecycle.cancelled') }} · {{ $membership['cancellation_reason'] }}</div>@endif
                            </td>
                            <td>
                                <div class="flex flex-wrap items-center gap-1">
                                @if (! $membership['cancelled_at'] && auth()->user()->hasPermission('config.business_groups.members.end'))
                                    @if ($membership['effective_from'] >= $businessDate)
                                        <flux:button wire:click="beginLifecycle('cancel_member', {{ $membership['id'] }})" variant="ghost" size="sm">{{ __('config.user_management.lifecycle.cancel_member') }}</flux:button>
                                    @endif
                                    {{-- Open-ended current rows use the dedicated end-membership form, so the period editor is only offered for bounded, future, or ended history rows. --}}
                                    @if (($membership['is_current'] && $membership['effective_until'] !== null) || $membership['is_future'] || (! $membership['is_current'] && ! $membership['is_future'] && auth()->user()->isSuperAdmin()))
                                        <flux:button wire:click="beginLifecycle('edit', {{ $membership['id'] }})" variant="ghost" size="sm">{{ __('config.user_management.lifecycle.edit') }}</flux:button>
                                    @endif
                                    @if ($membership['is_current'] && auth()->user()->hasPermission('config.business_groups.members.assign'))
                                        <flux:button wire:click="beginLifecycle('transfer', {{ $membership['id'] }})" variant="ghost" size="sm">{{ __('config.user_management.lifecycle.transfer') }}</flux:button>
                                    @endif
                                @endif
                                @if (! $membership['cancelled_at'] && $membership['is_current'] && $membership['effective_until'] === null && auth()->user()->hasPermission('config.business_groups.members.end'))
                                    @if ($endingMembershipId === $membership['id'])
                                        <div class="min-w-56 space-y-2">
                                            <flux:input wire:model="membershipEndDate" type="date" :label="__('config.user_management.end_date')" />
                                            <flux:input wire:model="membershipEndReason" :label="__('config.user_management.end_reason')" />
                                            <div class="flex flex-wrap gap-2">
                                                <flux:button wire:click="endMembership" variant="primary" size="sm">{{ __('config.user_management.actions.end_membership') }}</flux:button>
                                                <flux:button wire:click="cancelMembershipEnd" variant="ghost" size="sm">{{ __('config.user_management.actions.cancel') }}</flux:button>
                                            </div>
                                        </div>
                                    @else
                                        <flux:button wire:click="beginMembershipEnd({{ $membership['id'] }})" variant="ghost" size="sm">{{ __('config.user_management.actions.end_membership') }}</flux:button>
                                    @endif
                                @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6">{{ __('config.user_management.empty.memberships') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($lifecycleId !== null)
            <form wire:submit="saveLifecycle" class="crm-card mt-5 grid gap-3 sm:grid-cols-2" id="membership-lifecycle-form">
                <div class="sm:col-span-2">
                    <h4 class="font-semibold">{{ __('config.user_management.lifecycle.'.$lifecycleAction) }}</h4>
                    <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300" data-test="lifecycle-target-context">
                        {{ $lifecycleContext['subject'] }}@if ($lifecycleContext['roles'] !== '') · {{ $lifecycleContext['roles'] }}@endif · {{ $lifecycleContext['group'] }}
                    </p>
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">{{ $lifecycleContext['period'] }}</p>
                </div>
                @if ($lifecycleAction === 'edit' || $lifecycleAction === 'transfer')
                    <flux:input wire:model="lifecycleFrom" type="date" :label="__('config.user_management.lifecycle.from')" :disabled="$lifecycleAction === 'edit' && $lifecycleContext['is_current']" />
                @endif
                @if ($lifecycleAction === 'edit')
                    <flux:input wire:model="lifecycleUntil" type="date" :label="__('config.user_management.end_date')" />
                @endif
                @if ($lifecycleAction === 'transfer')
                    <flux:select wire:model="lifecycleTarget" :label="__('config.user_management.lifecycle.target')">
                        <flux:select.option value="">—</flux:select.option>
                        @foreach ($businessGroups as $group)
                            @if ($group['is_active'])<flux:select.option value="{{ $group['id'] }}">{{ $group['code'] }} · {{ $group['name'] }}</flux:select.option>@endif
                        @endforeach
                    </flux:select>
                @endif
                <flux:input wire:model="lifecycleReason" :label="__('config.user_management.reason')" class="sm:col-span-2" />
                <div class="flex flex-wrap gap-2 sm:col-span-2">
                    <flux:button type="submit" :variant="str_starts_with($lifecycleAction, 'cancel') ? 'danger' : 'primary'">{{ __('config.user_management.lifecycle.'.$lifecycleAction) }}</flux:button>
                    <flux:button type="button" wire:click="closeLifecycle" variant="ghost">{{ __('config.user_management.actions.cancel') }}</flux:button>
                </div>
            </form>
        @endif
    </section>

    <section class="mt-6 rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        <h3 class="font-semibold">{{ __('config.user_management.agent_assignments_heading') }}</h3>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('config.user_management.agent_assignments_description') }}</p>
        <form wire:submit="assignAgent" class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <flux:select wire:model="assignmentAgentId" :label="__('config.user_management.agent')">
                <flux:select.option value="">{{ __('config.user_management.select') }}</flux:select.option>
                @foreach ($agents as $agent)
                    <flux:select.option value="{{ $agent['id'] }}">{{ $agent['code'] }} · {{ $agent['name'] }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model="assignmentGroupId" :label="__('config.user_management.business_group')">
                <flux:select.option value="">{{ __('config.user_management.select') }}</flux:select.option>
                @foreach ($businessGroups as $group)
                    @if ($group['is_active'])
                        <flux:select.option value="{{ $group['id'] }}">{{ $group['code'] }} · {{ $group['name'] }}</flux:select.option>
                    @endif
                @endforeach
            </flux:select>
            <flux:input wire:model="assignmentEffectiveFrom" type="date" :label="__('config.user_management.effective_from')" />
            <flux:input wire:model="assignmentEffectiveUntil" type="date" :label="__('config.user_management.effective_until')" />
            <flux:input wire:model="assignmentReason" :label="__('config.user_management.reason')" class="sm:col-span-2" />
            <div class="flex items-end"><flux:button type="submit" variant="primary">{{ __('config.user_management.actions.assign_agent') }}</flux:button></div>
        </form>
        <div class="crm-table-wrap mt-5">
            <table class="crm-table">
                <thead><tr><th>{{ __('config.user_management.table.agent') }}</th><th>{{ __('config.user_management.table.business_group') }}</th><th>{{ __('config.user_management.table.effective_period') }}</th><th>{{ __('config.user_management.reason') }}</th><th>{{ __('config.user_management.table.actions') }}</th></tr></thead>
                <tbody>
                    @forelse ($agentAssignments as $assignment)
                        <tr>
                            <td><strong>{{ $assignment['agent_code'] }}</strong><br><span class="text-xs text-zinc-500">{{ $assignment['agent_name'] }}</span></td>
                            <td>{{ $assignment['group_code'] }} · {{ $assignment['group_name'] }}</td>
                            <td>{{ $assignment['effective_from'] }} — {{ $assignment['effective_until'] ?? __('config.user_management.open_ended') }}</td>
                            <td>{{ $assignment['reason'] }}
                                @if ($assignment['cancelled_at'])<div class="text-xs text-zinc-500">{{ __('config.user_management.lifecycle.cancelled') }} · {{ $assignment['cancellation_reason'] }}</div>@endif
                            </td>
                            <td>
                                @if (! $assignment['cancelled_at'] && auth()->user()->hasPermission('config.business_groups.agents.end'))
                                    @if ($assignment['effective_from'] >= $businessDate)
                                        <flux:button wire:click="beginLifecycle('cancel_agent', {{ $assignment['id'] }})" variant="ghost" size="sm">{{ __('config.user_management.lifecycle.cancel_agent') }}</flux:button>
                                    @endif
                                @endif
                                @if (! $assignment['cancelled_at'] && $assignment['effective_until'] === null && auth()->user()->hasPermission('config.business_groups.agents.end'))
                                    @if ($endingAssignmentId === $assignment['id'])
                                        <div class="min-w-56 space-y-2">
                                            <flux:input wire:model="assignmentEndDate" type="date" :label="__('config.user_management.end_date')" />
                                            <flux:input wire:model="assignmentEndReason" :label="__('config.user_management.end_reason')" />
                                            <div class="flex flex-wrap gap-2">
                                                <flux:button wire:click="endAssignment" variant="primary" size="sm">{{ __('config.user_management.actions.end_assignment') }}</flux:button>
                                                <flux:button wire:click="cancelAssignmentEnd" variant="ghost" size="sm">{{ __('config.user_management.actions.cancel') }}</flux:button>
                                            </div>
                                        </div>
                                    @else
                                        <flux:button wire:click="beginAssignmentEnd({{ $assignment['id'] }})" variant="ghost" size="sm">{{ __('config.user_management.actions.end_assignment') }}</flux:button>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5">{{ __('config.user_management.empty.agent_assignments') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="mt-6 rounded-2xl border border-amber-200 bg-amber-50 p-5 shadow-sm dark:border-amber-900 dark:bg-amber-950/30">
        <h3 class="font-semibold">{{ __('config.user_management.integrity_heading') }}</h3>
        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ __('config.user_management.integrity_description') }}</p>
        <div class="mt-4 grid gap-4 md:grid-cols-2">
            <div>
                <h4 class="font-semibold">{{ __('config.user_management.unassigned_users') }} ({{ count($unassignedUsers) }})</h4>
                @if (count($unassignedUsers) > 0)
                    <ul class="mt-2 list-disc pl-5 text-sm">@foreach ($unassignedUsers as $user)<li>{{ $user['name'] }} · {{ $user['email'] }}</li>@endforeach</ul>
                @else
                    <p class="mt-2 text-sm">{{ __('config.user_management.integrity_clear') }}</p>
                @endif
            </div>
            <div>
                <h4 class="font-semibold">{{ __('config.user_management.unassigned_agents') }} ({{ count($unassignedAgents) }})</h4>
                @if (count($unassignedAgents) > 0)
                    <ul class="mt-2 list-disc pl-5 text-sm">@foreach ($unassignedAgents as $agent)<li>{{ $agent['code'] }} · {{ $agent['name'] }}</li>@endforeach</ul>
                @else
                    <p class="mt-2 text-sm">{{ __('config.user_management.integrity_clear') }}</p>
                @endif
            </div>
        </div>
    </section>
</div>
