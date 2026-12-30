<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="{{ request()->cookie('flux_resolved_appearance') === 'dark' ? 'dark' : '' }}">
    <head>
        @include('partials.head')
    </head>
    <body
        class="crm-body"
        data-page-navigation-scope="{{ auth()->check() ? hash('sha256', 'gn-page-navigation:'.auth()->id()) : 'guest' }}"
        x-data="{ sidebarOpen: false, isMobile: window.matchMedia('(max-width: 1023px)').matches }"
        x-init="const mq = window.matchMedia('(max-width: 1023px)'); const sync = () => { isMobile = mq.matches; if (!isMobile) sidebarOpen = false; }; sync(); mq.addEventListener('change', sync);"
        @keydown.escape.window="if (sidebarOpen) { sidebarOpen = false; $nextTick(() => $refs.menuButton?.focus()); }"
    >
        <aside
            class="crm-sidebar"
            :class="{ 'is-open': sidebarOpen }"
            x-bind:inert="isMobile && !sidebarOpen"
            x-bind:aria-hidden="(isMobile && !sidebarOpen).toString()"
            aria-label="{{ __('navigation.main') }}"
        >
            <a href="{{ route('dashboard') }}" class="crm-brand" wire:navigate>
                <x-theme-logo class="crm-brand-logo" />
                <span>
                    <strong>GN-System</strong>
                    <small>{{ __('navigation.brand_tagline') }}</small>
                </span>
            </a>

            @php
                $navigationAccess = app(\App\Modules\Auth\Application\Contracts\AccessContextResolver::class)->current();
            @endphp
            <nav class="crm-nav">
                @if ($navigationAccess->allowsAny(['dashboard.view']))
<a href="{{ route('dashboard') }}" class="crm-nav-item {{ request()->routeIs('dashboard') ? 'is-active' : '' }}" wire:navigate>
                    <flux:icon.home aria-hidden="true" />
                    <span>{{ __('navigation.dashboard') }}</span>
                </a>
@endif

                @php
                    $isSuperAdmin = auth()->user()->isSuperAdmin();
                    $canManageConfiguration = auth()->user()->canManageConfiguration();
                    $canAccessOnlineDirect = $navigationAccess->allowsAny(['direct.team.view', 'direct.customers.view', 'direct.orders.view', 'direct.commissions.view']);
                    $canAccessOfflineChannels = $navigationAccess->allowsAny(['offline.team.view', 'offline.customers.view', 'offline.orders.view', 'offline.agents.view', 'bd_commissions.view']);
                    $canAccessInstitutions = $navigationAccess->allows('institutions.sales.view');
                    $canManageOfflineChannels = $navigationAccess->allowsAny(['offline.team.view', 'offline.agents.view', 'bd_commissions.view']);
                    $onlineDirectNavigationActive = request()->routeIs('direct-customers.*', 'direct-commissions.*', 'direct-team-overview.*')
                        || (request()->routeIs('orders.*') && request()->query('sourceTypeFilter') === 'direct');
                @endphp

                @if ($canAccessOnlineDirect)
                    <div class="crm-nav-group" x-data="{ open: @js($onlineDirectNavigationActive) }" data-test="online-direct-nav-group">
                        <button type="button" class="crm-nav-group-head {{ $onlineDirectNavigationActive ? 'is-active' : '' }}" @click="open = !open" aria-expanded="{{ $onlineDirectNavigationActive ? 'true' : 'false' }}" :aria-expanded="open" aria-controls="online-direct-subnav" aria-label="{{ __('navigation.toggle_online_direct') }}" data-test="online-direct-nav-toggle">
                            <span class="crm-nav-group-link"><flux:icon.user aria-hidden="true" /><span>{{ __('navigation.online_direct') }}</span></span>
                            <span class="crm-nav-group-toggle"><flux:icon.chevron-down class="crm-nav-chevron" x-bind:class="{ 'is-open': open }" aria-hidden="true" /></span>
                        </button>
                        <div id="online-direct-subnav" class="crm-subnav-collapse {{ $onlineDirectNavigationActive ? 'is-open' : '' }}" aria-hidden="{{ $onlineDirectNavigationActive ? 'false' : 'true' }}" x-bind:class="{ 'is-open': open }" x-bind:aria-hidden="(!open).toString()" @if (! $onlineDirectNavigationActive) inert @endif x-bind:inert="!open" data-test="online-direct-subnav">
                            <div class="crm-subnav-collapse-inner"><div class="crm-subnav">
                                @if ($navigationAccess->allowsAny(['direct.team.view']))
<a href="{{ route('direct-team-overview.index') }}" class="crm-subnav-item {{ request()->routeIs('direct-team-overview.*') ? 'is-active' : '' }}" data-test="online-direct-team-overview" wire:navigate>{{ __('navigation.direct_team_overview') }}</a>
@endif
                                @if ($navigationAccess->allowsAny(['direct.customers.view']))
<a href="{{ route('direct-customers.index') }}" class="crm-subnav-item {{ request()->routeIs('direct-customers.*') ? 'is-active' : '' }}" data-test="online-direct-customers" wire:navigate>{{ __('navigation.direct_customers') }}</a>
@endif
                                @if ($navigationAccess->allowsAny(['direct.orders.view']))
<a href="{{ route('orders.index', ['sourceTypeFilter' => 'direct']) }}" class="crm-subnav-item {{ request()->routeIs('orders.*') && request()->query('sourceTypeFilter') === 'direct' ? 'is-active' : '' }}" data-test="online-direct-orders" wire:navigate>{{ __('navigation.online_orders') }}</a>
@endif
                                @if ($navigationAccess->allowsAny(['direct.commissions.view']))
<a href="{{ route('direct-commissions.index') }}" class="crm-subnav-item {{ request()->routeIs('direct-commissions.*') ? 'is-active' : '' }}" data-test="online-direct-commissions" wire:navigate>{{ __('navigation.direct_commissions') }}</a>
@endif
                            </div></div>
                        </div>
                    </div>
                @endif

                @php
                    $offlineChannelNavigationActive = request()->routeIs('customers.*', 'team-overview.*', 'bd-commissions.*', 'agents.*')
                        || (request()->routeIs('orders.*') && request()->query('sourceTypeFilter') === 'agent');
                @endphp
                @if ($canAccessOfflineChannels)
                    <div class="crm-nav-group" x-data="{ open: @js($offlineChannelNavigationActive) }" data-test="offline-channel-nav-group">
                        <button type="button" class="crm-nav-group-head {{ $offlineChannelNavigationActive ? 'is-active' : '' }}" @click="open = !open" aria-expanded="{{ $offlineChannelNavigationActive ? 'true' : 'false' }}" :aria-expanded="open" aria-controls="offline-channel-subnav" aria-label="{{ __('navigation.toggle_offline_channel') }}" data-test="offline-channel-nav-toggle">
                            <span class="crm-nav-group-link"><flux:icon.building-office-2 aria-hidden="true" /><span>{{ __('navigation.offline_channel') }}</span></span>
                            <span class="crm-nav-group-toggle"><flux:icon.chevron-down class="crm-nav-chevron" x-bind:class="{ 'is-open': open }" aria-hidden="true" /></span>
                        </button>
                        <div id="offline-channel-subnav" class="crm-subnav-collapse {{ $offlineChannelNavigationActive ? 'is-open' : '' }}" aria-hidden="{{ $offlineChannelNavigationActive ? 'false' : 'true' }}" x-bind:class="{ 'is-open': open }" x-bind:aria-hidden="(!open).toString()" @if (! $offlineChannelNavigationActive) inert @endif x-bind:inert="!open" data-test="offline-channel-subnav">
                            <div class="crm-subnav-collapse-inner"><div class="crm-subnav">
                                @if ($canManageOfflineChannels)
                                    @if ($navigationAccess->allowsAny(['offline.team.view']))
<a href="{{ route('team-overview.index') }}" class="crm-subnav-item {{ request()->routeIs('team-overview.*') ? 'is-active' : '' }}" data-test="offline-channel-team-overview" wire:navigate>{{ __('navigation.team_overview_page') }}</a>
@endif
                                    @if ($navigationAccess->allowsAny(['offline.agents.view']))
<a href="{{ route('agents.index') }}" class="crm-subnav-item {{ request()->routeIs('agents.*') ? 'is-active' : '' }}" data-test="offline-channel-agents" wire:navigate>{{ __('navigation.agents') }}</a>
@endif
                                @endif
                                @if ($navigationAccess->allowsAny(['offline.customers.view']))
<a href="{{ route('customers.index') }}" class="crm-subnav-item {{ request()->routeIs('customers.index', 'customers.create', 'customers.show', 'customers.edit') ? 'is-active' : '' }}" data-test="offline-channel-customers" wire:navigate>{{ __('navigation.agent_customers') }}</a>
@endif
                                @if ($navigationAccess->allowsAny(['offline.orders.view']))
<a href="{{ route('orders.index', ['sourceTypeFilter' => 'agent']) }}" class="crm-subnav-item {{ request()->routeIs('orders.*') && request()->query('sourceTypeFilter') === 'agent' ? 'is-active' : '' }}" data-test="offline-channel-orders" wire:navigate>{{ __('navigation.offline_orders') }}</a>
@endif
                                @if ($canManageOfflineChannels)
                                    @if ($navigationAccess->allowsAny(['bd_commissions.view']))
<a href="{{ route('bd-commissions.index') }}" class="crm-subnav-item {{ request()->routeIs('bd-commissions.*') ? 'is-active' : '' }}" data-test="offline-channel-bd-commissions" wire:navigate>{{ __('navigation.bd_commissions') }}</a>
@endif
                                @endif
                            </div></div>
                        </div>
                    </div>
                @endif

                @php
                    $institutionNavigationActive = request()->routeIs('reports.institution-sales');
                @endphp
                @if ($canAccessInstitutions)
                    <div class="crm-nav-group" x-data="{ open: @js($institutionNavigationActive) }" data-test="institution-nav-group">
                        <button type="button" class="crm-nav-group-head {{ $institutionNavigationActive ? 'is-active' : '' }}" @click="open = !open" aria-expanded="{{ $institutionNavigationActive ? 'true' : 'false' }}" :aria-expanded="open" aria-controls="institution-subnav" aria-label="{{ __('navigation.toggle_institutions') }}" data-test="institution-nav-toggle">
                            <span class="crm-nav-group-link"><flux:icon.building-office aria-hidden="true" /><span>{{ __('navigation.partner_institutions') }}</span></span>
                            <span class="crm-nav-group-toggle"><flux:icon.chevron-down class="crm-nav-chevron" x-bind:class="{ 'is-open': open }" aria-hidden="true" /></span>
                        </button>
                        <div id="institution-subnav" class="crm-subnav-collapse {{ $institutionNavigationActive ? 'is-open' : '' }}" aria-hidden="{{ $institutionNavigationActive ? 'false' : 'true' }}" x-bind:class="{ 'is-open': open }" x-bind:aria-hidden="(!open).toString()" @if (! $institutionNavigationActive) inert @endif x-bind:inert="!open" data-test="institution-subnav">
                            <div class="crm-subnav-collapse-inner"><div class="crm-subnav">
<a href="{{ route('reports.institution-sales') }}" class="crm-subnav-item {{ request()->routeIs('reports.institution-sales') ? 'is-active' : '' }}" data-test="institution-monthly-sales" wire:navigate>{{ __('navigation.institution_sales') }}</a>
                            </div></div>
                        </div>
                    </div>
                @endif

                @if ($canManageConfiguration)
                    @php
                        $configurationEmployeesActive = request()->routeIs('configuration.users-and-notifications', 'configuration.users', 'configuration.notifications');
                        $configurationRolesActive = request()->routeIs('configuration.roles');
                        $configurationInstitutionsActive = request()->routeIs('configuration.catalog');
                        $configurationCommissionsActive = request()->routeIs('configuration.direct-customer', 'agent-configuration.*');
                        $configurationBasicsActive = request()->routeIs('customer-statuses.*', 'reminder-configuration.*');
                        $configurationNavigationActive = request()->routeIs(
                            'configuration.*',
                            'agent-configuration.*',
                            'customer-statuses.*',
                            'reminder-configuration.*',
                            'reference-configuration-imports.*',
                            'data-imports.*',
                        );
                    @endphp

                    <div
                        class="crm-nav-group"
                        x-data="{ open: @js($configurationNavigationActive) }"
                        data-test="configuration-nav-group"
                    >
                        <button
                            type="button"
                            class="crm-nav-group-head {{ $configurationNavigationActive ? 'is-active' : '' }}"
                            @click="open = !open"
                            aria-expanded="{{ $configurationNavigationActive ? 'true' : 'false' }}"
                            :aria-expanded="open"
                            aria-controls="configuration-subnav"
                            aria-label="{{ __('navigation.toggle_configuration') }}"
                            data-test="configuration-nav-toggle"
                        >
                            <span class="crm-nav-group-link">
                                <flux:icon.cog-6-tooth aria-hidden="true" />
                                <span>{{ __('navigation.configuration') }}</span>
                            </span>
                            <span class="crm-nav-group-toggle">
                                <flux:icon.chevron-down
                                    class="crm-nav-chevron"
                                    x-bind:class="{ 'is-open': open }"
                                    aria-hidden="true"
                                />
                            </span>
                        </button>

                        <div
                            id="configuration-subnav"
                            class="crm-subnav-collapse {{ $configurationNavigationActive ? 'is-open' : '' }}"
                            aria-hidden="{{ $configurationNavigationActive ? 'false' : 'true' }}"
                            x-bind:class="{ 'is-open': open }"
                            x-bind:aria-hidden="(!open).toString()"
                            @if (! $configurationNavigationActive) inert @endif
                            x-bind:inert="!open"
                        >
                            <div class="crm-subnav-collapse-inner">
                                <div class="crm-subnav">
                                    @if ($navigationAccess->allowsAny(['config.users.view', 'config.users.invite', 'config.business_groups.view', 'config.notification_recipients.manage']))<a
                                        href="{{ route('configuration.users-and-notifications') }}"
                                        class="crm-subnav-item {{ $configurationEmployeesActive ? 'is-active' : '' }}"
                                        data-test="configuration-subnav-employees"
                                        wire:navigate
                                    >
                                        {{ __('navigation.employees_and_groups') }}
                                    </a>
                                    @endif

                                    @if ($navigationAccess->allowsAny(['auth.roles.view', 'auth.roles.manage', 'auth.roles.assign', 'auth.permissions.assign', 'auth.scopes.assign', 'auth.changes.view']))<a
                                        href="{{ route('configuration.roles') }}"
                                        class="crm-subnav-item {{ $configurationRolesActive ? 'is-active' : '' }}"
                                        data-test="configuration-subnav-roles"
                                        wire:navigate
                                    >
                                        {{ __('permissions.title') }}
                                    </a>
                                    @endif

                                    @if ($navigationAccess->allowsAny(['config.institutions.manage', 'config.dictionaries.manage', 'config.parameters.manage']))<a
                                        href="{{ route('configuration.index') }}#configuration-institutions"
                                        class="crm-subnav-item {{ $configurationInstitutionsActive ? 'is-active' : '' }}"
                                        data-test="configuration-subnav-institutions"
                                    >
                                        {{ __('config.center.groups.institutions') }}
                                    </a>
                                    @endif

                                    @if ($navigationAccess->allowsAny(['config.direct_commission_rates.manage', 'config.direct_channels.manage', 'bd_commissions.view', 'config.agent_types.manage', 'config.agent_policies.manage', 'config.agent_grades.manage', 'config.agent_commission_rates.manage', 'config.agent_special_rates.manage']))<a
                                        href="{{ route('configuration.index') }}#configuration-commissions"
                                        class="crm-subnav-item {{ $configurationCommissionsActive ? 'is-active' : '' }}"
                                        data-test="configuration-subnav-commissions"
                                    >
                                        {{ __('config.center.groups.commissions') }}
                                    </a>
                                    @endif

                                    @if ($navigationAccess->allowsAny(['config.customer_status.manage', 'config.reminder_rules.manage', 'config.reminder_templates.manage', 'config.customer.history.view', 'config.agent.history.view', 'config.settlement.history.view']) || $isSuperAdmin)<a
                                        href="{{ route('configuration.index') }}#configuration-basics"
                                        class="crm-subnav-item {{ $configurationBasicsActive ? 'is-active' : '' }}"
                                        data-test="configuration-subnav-basics"
                                    >
                                        {{ __('config.center.groups.basics') }}
                                    </a>
                                    @endif

                                    @if ($navigationAccess->allowsAny(['config.customer.history.view', 'config.agent.history.view', 'config.settlement.history.view']) || $isSuperAdmin)
                                        <p class="crm-subnav-section-label">{{ __('navigation.configuration_more_tools') }}</p>
                                    @endif
                                    @if ($navigationAccess->allowsAny(['config.customer.history.view', 'config.agent.history.view', 'config.settlement.history.view']))
<a href="{{ route('configuration.history') }}" class="crm-subnav-item {{ request()->routeIs('configuration.history') ? 'is-active' : '' }}" data-test="configuration-subnav-history" wire:navigate>{{ __('navigation.history') }}</a>
@endif

                                    @if ($isSuperAdmin)
                                        <a
                                            href="{{ route('configuration.data-maintenance') }}"
                                            class="crm-subnav-item {{ request()->routeIs('configuration.data-maintenance', 'reference-configuration-imports.*', 'data-imports.*') ? 'is-active' : '' }}"
                                            data-test="configuration-subnav-data-maintenance"
                                            wire:navigate
                                        >
                                            {{ __('navigation.data_maintenance') }}
                                        </a>

                                        @if (app(\App\Infrastructure\Time\BusinessClock::class)->isAvailable())
                                            <a
                                                href="{{ route('configuration.time-travel') }}"
                                                class="crm-subnav-item {{ request()->routeIs('configuration.time-travel') ? 'is-active' : '' }}"
                                                data-test="configuration-subnav-time-travel"
                                                wire:navigate
                                            >
                                                {{ __('navigation.time_travel') }}
                                            </a>
                                        @endif
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                @endif

                @php
                    $canSeeAuxReminders = $navigationAccess->allowsAny(['reminders.view']);
                    $canSeeAuxReports = $navigationAccess->allows('reports.query');
                    $canSeeAuxSettlements = $navigationAccess->allowsAny(['settlements.view']);
                    $canSeeAuxAudit = $navigationAccess->allows('audit.view');
                @endphp
                @if ($canSeeAuxReminders || $canSeeAuxReports || $canSeeAuxSettlements || $canSeeAuxAudit)
                    @php
                        $auxiliaryNavigationActive = request()->routeIs('reminders.*', 'reports.search', 'reports.exports.*', 'settlements.*', 'audit-logs.*');
                    @endphp
                    <div class="crm-nav-group" x-data="{ open: @js($auxiliaryNavigationActive) }" data-test="auxiliary-nav-group">
                        <button type="button" class="crm-nav-group-head {{ $auxiliaryNavigationActive ? 'is-active' : '' }}" @click="open = !open" aria-expanded="{{ $auxiliaryNavigationActive ? 'true' : 'false' }}" :aria-expanded="open" aria-controls="auxiliary-subnav" aria-label="{{ __('navigation.toggle_auxiliary') }}" data-test="auxiliary-nav-toggle">
                            <span class="crm-nav-group-link"><flux:icon.squares-2x2 aria-hidden="true" /><span>{{ __('navigation.auxiliary') }}</span></span>
                            <span class="crm-nav-group-toggle"><flux:icon.chevron-down class="crm-nav-chevron" x-bind:class="{ 'is-open': open }" aria-hidden="true" /></span>
                        </button>
                        <div id="auxiliary-subnav" class="crm-subnav-collapse {{ $auxiliaryNavigationActive ? 'is-open' : '' }}" aria-hidden="{{ $auxiliaryNavigationActive ? 'false' : 'true' }}" x-bind:class="{ 'is-open': open }" x-bind:aria-hidden="(!open).toString()" @if (! $auxiliaryNavigationActive) inert @endif x-bind:inert="!open" data-test="auxiliary-subnav">
                            <div class="crm-subnav-collapse-inner"><div class="crm-subnav">
                                @if ($canSeeAuxReminders)
<a href="{{ route('reminders.index') }}" class="crm-subnav-item {{ request()->routeIs('reminders.*') ? 'is-active' : '' }}" data-test="auxiliary-reminders" wire:navigate>{{ __('navigation.reminders') }}</a>
@endif
                                @if ($canSeeAuxReports)
<a href="{{ route('reports.search') }}" class="crm-subnav-item {{ request()->routeIs('reports.search', 'reports.exports.*') ? 'is-active' : '' }}" data-test="auxiliary-reports" wire:navigate>{{ __('navigation.reports') }}</a>
@endif
                                @if ($canSeeAuxSettlements)
<a href="{{ route('settlements.index') }}" class="crm-subnav-item {{ request()->routeIs('settlements.*') ? 'is-active' : '' }}" data-test="auxiliary-settlements" wire:navigate>{{ __('navigation.settlements') }}</a>
@endif
                                @if ($canSeeAuxAudit)
<a href="{{ route('audit-logs.index') }}" class="crm-subnav-item {{ request()->routeIs('audit-logs.*') ? 'is-active' : '' }}" data-test="auxiliary-audit-logs" wire:navigate>{{ __('navigation.audit_logs') }}</a>
@endif
                            </div></div>
                        </div>
                    </div>
                @endif

            </nav>

            <div class="crm-sidebar-footer">
                <a href="{{ route('security.edit') }}" class="crm-security-card" wire:navigate>
                    <span class="crm-security-title">
                        <flux:icon.shield-check aria-hidden="true" />
                        {{ __('navigation.security_title') }}
                    </span>
                    <span>{{ __('navigation.security_subtitle') }}</span>
                    <strong>{{ __('navigation.security_link') }} <span aria-hidden="true">›</span></strong>
                </a>
            </div>
        </aside>

        <button
            type="button"
            class="crm-scrim"
            tabindex="-1"
            :class="{ 'is-visible': sidebarOpen }"
            @click="sidebarOpen = false"
            aria-label="{{ __('navigation.close_nav') }}"
        ></button>

        <div class="crm-shell">
            @php
                $businessClock = app(\App\Infrastructure\Time\BusinessClock::class);
                $businessClockActive = $businessClock->isActive();
                $userImpersonation = app(\App\Modules\Auth\Application\Services\UserImpersonationService::class);
                $impersonationOwner = $userImpersonation->realUser();
                $canImpersonate = $userImpersonation->canImpersonate();
                $impersonationActive = $userImpersonation->isActive();
                $impersonatedUser = $userImpersonation->targetUser();
                $impersonationTargets = $canImpersonate ? $userImpersonation->availableTargets() : [];
            @endphp
            <header class="crm-topbar">
                <button
                    type="button"
                    class="crm-icon-button crm-menu-button"
                    x-ref="menuButton"
                    :aria-expanded="sidebarOpen.toString()"
                    @click="sidebarOpen = true"
                    aria-label="{{ __('navigation.open_nav') }}"
                >
                    <flux:icon.bars-3 />
                </button>

                <h1>{{ $title ?? __('common.app_name') }}</h1>
                <div class="crm-topbar-spacer"></div>

                @if ($canImpersonate)
                    <flux:dropdown position="bottom" align="end">
                        <button
                            type="button"
                            class="crm-language-trigger"
                            data-test="impersonation-menu-button"
                            aria-label="{{ __('navigation.test_identity') }}"
                        >
                            <span aria-hidden="true">🧪</span>
                            <span class="crm-language-label">
                                {{ $impersonationActive && $impersonatedUser instanceof \App\Models\User
                                    ? __('navigation.impersonation_active_short', ['name' => $impersonatedUser->name])
                                    : __('navigation.impersonation_inactive_short') }}
                            </span>
                            <flux:icon.chevron-down aria-hidden="true" />
                        </button>

                        <flux:menu class="min-w-72">
                            <div class="px-2 py-1.5">
                                <div class="text-sm font-semibold">{{ __('navigation.test_identity') }}</div>
                                <div class="text-xs text-zinc-500">{{ __('navigation.impersonation_owner', ['name' => $impersonationOwner?->name ?? '']) }}</div>
                            </div>
                            <flux:menu.separator />

                            @if ($impersonationActive)
                                <div class="px-2 py-1 text-xs font-semibold text-amber-700">{{ __('navigation.impersonation_active_menu', ['name' => $impersonatedUser?->name ?? '']) }}</div>
                                <form method="POST" action="{{ route('test.impersonation.destroy') }}" class="w-full">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="flex w-full items-center gap-2 rounded-lg px-2 py-2 text-left text-sm font-semibold text-red-700 hover:bg-red-50" data-test="impersonation-stop-button">
                                        {{ __('navigation.impersonation_stop') }}
                                    </button>
                                </form>
                            @else
                                <div class="px-2 py-1 text-xs text-zinc-500">{{ __('navigation.impersonation_choose_target') }}</div>
                                @forelse ($impersonationTargets as $role => $targets)
                                    <div class="px-2 pt-2 text-xs font-semibold text-zinc-500">{{ __('config.user_management.roles.'.$role) }}</div>
                                    @foreach ($targets as $target)
                                        <form method="POST" action="{{ route('test.impersonation.store') }}" class="w-full">
                                            @csrf
                                            <input type="hidden" name="user_id" value="{{ $target['id'] }}">
                                            <button type="submit" class="flex w-full flex-col items-start rounded-lg px-2 py-2 text-left hover:bg-zinc-100" data-test="impersonation-target-{{ $target['id'] }}">
                                                <span class="text-sm font-semibold">{{ $target['name'] }}</span>
                                                <span class="text-xs text-zinc-500">
                                                    {{ $target['groups'] === [] ? __('navigation.impersonation_no_group') : implode(' · ', $target['groups']) }}
                                                </span>
                                            </button>
                                        </form>
                                    @endforeach
                                @empty
                                    <div class="px-2 py-2 text-sm text-zinc-500">{{ __('navigation.impersonation_no_targets') }}</div>
                                @endforelse
                            @endif
                        </flux:menu>
                    </flux:dropdown>
                @endif

                @php
                    $topbarSearchQuery = request()->routeIs('global-search')
                        ? (string) request('q', '')
                        : (request()->routeIs('customers.*', 'agents.*') ? (string) request('search', '') : '');
                @endphp
                @if ($navigationAccess->allows('search.global.use'))
                <div
                    class="crm-global-search"
                    x-data="{ open: false, query: @js($topbarSearchQuery) }"
                    @click.outside="open = false"
                    @keydown.window.prevent.meta.k="$refs.input.focus(); open = true"
                    @keydown.window.prevent.ctrl.k="$refs.input.focus(); open = true"
                >
                    <form action="{{ route('global-search') }}" method="GET" class="crm-search" @submit="open = false">
                        <flux:icon.magnifying-glass aria-hidden="true" />
                        <label class="sr-only" for="global-search">{{ __('navigation.search_label') }}</label>
                        <input
                            id="global-search"
                            x-ref="input"
                            x-model="query"
                            @focus="open = true"
                            @input="open = true"
                            name="q"
                            type="search"
                            placeholder="{{ __('navigation.search_placeholder') }}"
                            autocomplete="off"
                        >
                        <kbd>⌘ K</kbd>
                    </form>

                    <div class="crm-search-menu" x-cloak x-show="open" role="menu">
                        @if ($navigationAccess->allows('offline.customers.view'))
<a
                            x-bind:href="'{{ route('customers.index') }}?search=' + encodeURIComponent(query)"
                            @click="open = false"
                            role="menuitem"
                        >
                            <flux:icon.users aria-hidden="true" />
                            <span>{{ __('navigation.search_customer') }}<strong x-text="query ? `“${query}”` : ''"></strong></span>
                        </a>
@endif
                        @if ($navigationAccess->allows('reports.query'))
<a
                            x-bind:href="'{{ route('reports.search') }}' + (query ? '?projectName=' + encodeURIComponent(query) : '')"
                            @click="open = false"
                            role="menuitem"
                        >
                            <flux:icon.clipboard-document-list aria-hidden="true" />
                            <span>{{ __('navigation.search_order') }}<strong x-text="query ? `“${query}”` : ''"></strong></span>
                        </a>
@endif
                        @if ($navigationAccess->allows('offline.agents.view'))
                            <a
                                x-bind:href="'{{ route('agents.index') }}?search=' + encodeURIComponent(query)"
                                @click="open = false"
                                role="menuitem"
                            >
                                <flux:icon.building-office aria-hidden="true" />
                                <span>{{ __('navigation.search_agent') }}<strong x-text="query ? `“${query}”` : ''"></strong></span>
                            </a>
                        @endif
                    </div>
                </div>

                @endif
                @if ($navigationAccess->allows('dashboard.view'))
                <form action="{{ route('dashboard') }}" method="GET" class="crm-date-form">
                    <label class="crm-date-range">
                        <span class="sr-only">{{ __('navigation.date_label') }}</span>
                        <x-date-time-picker
                            :value="request()->routeIs('dashboard') ? (string) request('date', $businessClock->now()->format('Y-m-d')) : $businessClock->now()->format('Y-m-d')"
                            name="date"
                            data-test="topbar-date-control"
                            :aria-label="__('navigation.date_label')"
                            onchange="this.form.requestSubmit()"
                        />
                    </label>
                </form>
                @endif

                @livewire(\App\Modules\Config\Presentation\Livewire\NotificationBell::class)

                <flux:dropdown position="bottom" align="end">
                    <button
                        type="button"
                        class="crm-language-trigger"
                        data-test="topbar-language-button"
                        aria-label="{{ __('navigation.language') }}"
                    >
                        <flux:icon.globe-alt aria-hidden="true" />
                        <span class="crm-language-label">
                            {{ __('language.options.'.app()->getLocale(), [], app()->getLocale()) }}
                        </span>
                        <flux:icon.chevron-down aria-hidden="true" />
                    </button>

                    <flux:menu>
                        @foreach (config('localization.supported', []) as $locale => $label)
                            <form method="POST" action="{{ route('locale.update') }}" class="w-full">
                                @csrf
                                <input type="hidden" name="locale" value="{{ $locale }}">
                                <flux:menu.item
                                    as="button"
                                    type="submit"
                                    class="w-full cursor-pointer"
                                    data-test="topbar-language-option-{{ $locale }}"
                                >
                                    <span class="flex w-full items-center justify-between gap-4">
                                        <span>{{ __('language.options.'.$locale, [], $locale) }}</span>
                                        @if (app()->getLocale() === $locale)
                                            <flux:icon.check class="size-4" aria-hidden="true" />
                                        @endif
                                    </span>
                                </flux:menu.item>
                            </form>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>

                <flux:dropdown position="bottom" align="end">
                    <button type="button" class="crm-user-pill" data-test="sidebar-menu-button">
                        <span class="crm-avatar">{{ auth()->user()->initials() }}</span>
                        <span class="crm-user-copy">
                            <strong>{{ auth()->user()->name }}</strong>
                            <small>{{ auth()->user()->isSuperAdmin() ? __('navigation.super_admin') : (auth()->user()->isOperationsDirector() ? __('config.user_management.roles.operations_director') : __('navigation.internal_user')) }}</small>
                        </span>
                        <flux:icon.chevron-down aria-hidden="true" />
                    </button>

                    <flux:menu>
                        <div class="px-2 py-1.5">
                            <div class="text-sm font-semibold">{{ auth()->user()->name }}</div>
                            <div class="truncate text-xs text-zinc-500">{{ auth()->user()->email }}</div>
                        </div>
                        <flux:menu.separator />
                        <flux:menu.item :href="route('profile.edit')" icon="user-circle" wire:navigate>{{ __('navigation.profile') }}</flux:menu.item>
                        <flux:menu.item :href="route('security.edit')" icon="shield-check" wire:navigate>{{ __('navigation.security') }}</flux:menu.item>
                        <flux:menu.item :href="route('appearance.edit')" icon="swatch" wire:navigate>{{ __('navigation.appearance') }}</flux:menu.item>
                        <flux:menu.item :href="route('language.edit')" icon="globe-alt" wire:navigate>{{ __('navigation.language') }}</flux:menu.item>
                        <flux:menu.separator />
                        <form method="POST" action="{{ route('logout') }}" class="w-full">
                            @csrf
                            <flux:menu.item
                                as="button"
                                type="submit"
                                icon="arrow-right-start-on-rectangle"
                                class="w-full cursor-pointer"
                                data-test="logout-button"
                            >
                                {{ __('navigation.logout') }}
                            </flux:menu.item>
                        </form>
                    </flux:menu>
                </flux:dropdown>
            </header>

            @if ($businessClockActive)
                <div class="mx-4 mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 shadow-sm dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100" data-test="business-clock-warning">
                    <span class="font-semibold">{{ __('navigation.time_travel_warning', ['time' => $businessClock->now()->format('Y-m-d H:i')]) }}</span>
                    @if (auth()->user()->isSuperAdmin())
                        <form method="POST" action="{{ route('configuration.time-travel.disable') }}">
                            @csrf
                            <button type="submit" class="font-semibold underline underline-offset-2">{{ __('navigation.restore_real_time') }}</button>
                        </form>
                    @endif
                </div>
            @endif

            @if ($impersonationActive && $impersonatedUser instanceof \App\Models\User)
                <div class="mx-4 mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-900 shadow-sm dark:border-red-700 dark:bg-red-950/40 dark:text-red-100" role="alert" data-test="impersonation-warning">
                    <span class="font-semibold">🧪 {{ __('navigation.impersonation_warning', ['role' => __('config.user_management.roles.'.$impersonatedUser->roleValue()->value), 'name' => $impersonatedUser->name]) }}</span>
                    <form method="POST" action="{{ route('test.impersonation.destroy') }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="font-semibold underline underline-offset-2" data-test="impersonation-warning-stop-button">{{ __('navigation.impersonation_stop') }}</button>
                    </form>
                </div>
            @endif

            {{ $slot }}

            @persist('toast')
                <flux:toast.group>
                    <flux:toast />
                </flux:toast.group>
            @endpersist
        </div>

        @fluxScripts
    </body>
</html>
