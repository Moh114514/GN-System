<div>
    <section class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h2 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-zinc-50">{{ __('orders.title') }}</h2>
            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('orders.center.description') }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($canViewInstitutionReturns)
                <flux:button href="{{ route('institution-returns.index') }}" wire:navigate variant="primary" size="sm" icon="arrow-up-tray">{{ __('orders.institution_return.title') }}</flux:button>
            @endif
            @if (auth()->user()?->hasPermission('direct.orders.recycle_bin.view') || auth()->user()?->hasPermission('offline.orders.recycle_bin.view'))
                <flux:button :href="route('orders.recycle-bin')" wire:navigate variant="ghost" size="sm">{{ __('orders.center.recycle_bin') }}</flux:button>
            @endif
        </div>
    </section>

    <section class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        @php
            $selectedInstitution = collect($options['institutions'])->firstWhere('id', (int) $institutionFilter);
            $selectedAgent = collect($options['agents'])->firstWhere('id', (int) $agentFilter);
            $hasFilters = $search !== '' || $statusFilter !== '' || $institutionFilter !== '' || $agentFilter !== '' || $dateFrom !== '' || $dateTo !== '' || $sourceTypeFilter !== '' || $ownerIdFilter !== '' || $dateField !== 'created_at' || $perPage !== 20;
        @endphp
        <div class="flex flex-wrap items-center gap-2">
            <flux:input class="mr-1 w-full sm:w-72" wire:model.live.debounce.350ms="search" icon="magnifying-glass" :placeholder="__('orders.center.search')" size="sm" />
            <flux:select class="w-32" wire:model.live="statusFilter" size="sm" :aria-label="__('orders.fields.status_filter')">
                <flux:select.option value="">{{ __('orders.fields.all_statuses') }}</flux:select.option>
                <flux:select.option value="pending">{{ __('orders.statuses.pending') }}</flux:select.option>
                <flux:select.option value="completed">{{ __('orders.statuses.completed') }}</flux:select.option>
                <flux:select.option value="cancelled">{{ __('orders.statuses.cancelled') }}</flux:select.option>
            </flux:select>
            <flux:select class="w-36" wire:model.live="sourceTypeFilter" size="sm" :aria-label="__('orders.fields.source_filter')">
                <flux:select.option value="">{{ __('orders.fields.all_sources') }}</flux:select.option>
                <flux:select.option value="agent">{{ __('orders.sources.agent') }}</flux:select.option>
                <flux:select.option value="direct">{{ __('orders.sources.direct') }}</flux:select.option>
            </flux:select>
            @if ($sourceTypeFilter === 'direct' && $options['owners'] !== [])
                <flux:select class="w-44" wire:model.live="ownerIdFilter" size="sm" :aria-label="__('orders.fields.owner_filter')">
                    <flux:select.option value="">{{ __('orders.fields.all_owners') }}</flux:select.option>
                    @foreach ($options['owners'] as $owner)
                        <flux:select.option value="{{ $owner['id'] }}">{{ $owner['name'] }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
            <flux:select class="w-36" wire:model.live="dateField" size="sm" :aria-label="__('orders.fields.date_field')">
                <flux:select.option value="created_at">{{ __('orders.fields.created_date') }}</flux:select.option>
                <flux:select.option value="occurred_on">{{ __('orders.fields.business_date') }}</flux:select.option>
            </flux:select>
            <div class="grid w-full grid-cols-2 gap-2 sm:flex sm:w-auto sm:items-center">
                <flux:input class="min-w-0 sm:w-36" type="date" wire:model.live="dateFrom" size="sm" :aria-label="__('orders.fields.date_from')" />
                <flux:input class="min-w-0 sm:w-36" type="date" wire:model.live="dateTo" size="sm" :aria-label="__('orders.fields.date_to')" />
            </div>
            <flux:dropdown>
                <flux:button class="rounded-full bg-zinc-100 dark:bg-zinc-800" variant="ghost" size="sm" icon:trailing="chevron-down">{{ $selectedInstitution['name'] ?? __('orders.center.all_institutions') }}</flux:button>
                <flux:menu class="max-h-72 overflow-y-auto">
                    <flux:menu.item wire:click="$set('institutionFilter', '')">{{ __('orders.center.all_institutions') }}</flux:menu.item>
                    @foreach ($options['institutions'] as $institution)
                        <flux:menu.item wire:click="$set('institutionFilter', '{{ $institution['id'] }}')">{{ $institution['name'] }}</flux:menu.item>
                    @endforeach
                </flux:menu>
            </flux:dropdown>
            @if ($options['agents'] !== [])
            <flux:dropdown>
                <flux:button class="rounded-full bg-zinc-100 dark:bg-zinc-800" variant="ghost" size="sm" icon:trailing="chevron-down">{{ $selectedAgent['name'] ?? __('orders.center.all_agents') }}</flux:button>
                <flux:menu class="max-h-72 overflow-y-auto">
                    <flux:menu.item wire:click="$set('agentFilter', '')">{{ __('orders.center.all_agents') }}</flux:menu.item>
                    @foreach ($options['agents'] as $agent)
                        <flux:menu.item wire:click="$set('agentFilter', '{{ $agent['id'] }}')">{{ $agent['name'] }}</flux:menu.item>
                    @endforeach
                </flux:menu>
            </flux:dropdown>
            @endif
            <flux:dropdown>
                <flux:button class="rounded-full bg-zinc-100 dark:bg-zinc-800" variant="ghost" size="sm" icon:trailing="chevron-down">{{ __('orders.fields.per_page', ['count' => $perPage]) }}</flux:button>
                <flux:menu>
                    @foreach ([20, 50, 100] as $size)
                        <flux:menu.item wire:click="$set('perPage', {{ $size }})">{{ __('orders.fields.per_page', ['count' => $size]) }}</flux:menu.item>
                    @endforeach
                </flux:menu>
            </flux:dropdown>
            @if ($hasFilters)
                <flux:button wire:click="clearFilters" variant="ghost" size="sm" icon="x-mark">{{ __('orders.center.clear') }}</flux:button>
            @endif
        </div>

        @error('dateTo')
            <p class="mt-2 text-sm text-red-600" role="alert">{{ $message }}</p>
        @enderror
        <div class="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
            @forelse ($orders as $order)
                <a wire:key="order-card-{{ $order['id'] }}" href="{{ route('orders.show', $order['id']) }}" wire:navigate aria-label="{{ __('orders.fields.order') }} #{{ $order['id'] }}: {{ $order['project_name'] }}" class="group flex min-h-[230px] min-w-0 flex-col rounded-xl border border-zinc-300 bg-zinc-50/50 p-3 shadow-sm transition hover:border-teal-500 hover:shadow-md dark:border-zinc-600 dark:bg-zinc-800/40">
                    <div class="flex min-w-0 items-start justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <div class="text-xs font-medium text-zinc-600 dark:text-zinc-300">{{ $order['customer_code'] }}</div>
                            <div class="mt-1 line-clamp-2 break-words text-lg font-bold leading-6 text-teal-700 group-hover:underline dark:text-teal-300" title="{{ $order['customer_name'] }}">{{ $order['customer_name'] }}</div>
                        </div>
                        <span class="crm-pill shrink-0 {{ $order['status'] === 'completed' ? 'tone-green' : ($order['status'] === 'cancelled' ? 'tone-red' : 'tone-amber') }}">{{ ['pending' => __('orders.statuses.pending'), 'completed' => __('orders.statuses.completed'), 'cancelled' => __('orders.statuses.cancelled')][$order['status']] ?? $order['status'] }}</span>
                    </div>
                    <div class="mt-1 flex min-w-0 items-start justify-between gap-2">
                        <div class="flex min-w-0 items-start gap-1.5 text-sm font-medium text-teal-700 dark:text-teal-300">
                            <flux:icon.building-office class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                            <span class="line-clamp-2 break-words" title="{{ $order['institution'] }}">{{ $order['institution'] }}</span>
                        </div>
                        @if ($order['occurred_on'])
                            <time datetime="{{ $order['occurred_on'] }}" class="shrink-0 text-right text-sm tabular-nums text-zinc-600 dark:text-zinc-300">
                                <span class="sr-only">{{ __('orders.fields.occurred_on') }}</span>{{ $order['occurred_on'] }}
                            </time>
                        @endif
                    </div>
                    <div class="mt-1 break-words text-xs font-medium text-zinc-600 dark:text-zinc-300">{{ $order['source_type'] === 'direct' ? __('orders.sources.direct') : __('orders.sources.agent') }}{{ $order['source'] ? ' · '.$order['source'] : '' }}</div>

                    <div class="mt-3 border-t border-zinc-200 pt-3 dark:border-zinc-700">
                        <div class="text-xs text-zinc-500">{{ __('orders.fields.project_name') }}</div>
                        <div class="mt-1 line-clamp-2 break-words font-medium leading-5 text-zinc-900 dark:text-zinc-50" title="{{ $order['project_name'] }}">{{ $order['project_name'] }}</div>
                    </div>

                    <div class="mt-auto flex flex-wrap items-end justify-between gap-x-3 gap-y-2 pt-3">
                        <div class="min-w-0">
                            <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('orders.fields.transaction_amount') }}</div>
                            <div class="mt-1 whitespace-nowrap text-lg font-bold tabular-nums text-zinc-900 dark:text-zinc-50">₩ {{ number_format($order['amount_krw']) }}</div>
                        </div>
                        <div class="min-w-0 shrink-0 whitespace-nowrap text-left text-xs sm:text-right">
                            @if ($order['settlement_date'])
                                <div class="text-zinc-500 dark:text-zinc-400">{{ $order['settlement_date']['state'] === 'expected' ? __('orders.fields.expected_settlement_date') : __('orders.fields.settlement_date') }}</div>
                                <div class="mt-1 font-semibold tabular-nums text-red-700 dark:text-red-400">{{ $order['settlement_date']['date'] ?? __('orders.fields.unverified_settlement_date') }}</div>
                            @elseif ($order['status'] !== 'completed' && ! $order['occurred_on'] && $order['created_at'])
                                <div class="text-xs text-zinc-500 dark:text-zinc-300">{{ __('orders.fields.created_at') }}</div>
                                <div class="mt-1 tabular-nums text-zinc-800 dark:text-zinc-200">{{ $order['created_at'] }}</div>
                            @endif
                        </div>
                    </div>
                    <div class="mt-2 flex items-center justify-between border-t border-zinc-200 pt-2 text-xs text-zinc-500 dark:border-zinc-700 dark:text-zinc-400">
                        <span>{{ __('orders.fields.order') }} #{{ $order['id'] }}</span>
                        <span class="text-lg leading-none transition group-hover:translate-x-0.5 group-hover:text-teal-700 dark:group-hover:text-teal-300" aria-hidden="true">→</span>
                    </div>
                </a>
            @empty
                <div class="col-span-full py-10 text-center text-zinc-500">{{ __('orders.center.no_orders') }}</div>
            @endforelse
        </div>
        <div class="mt-5">{{ $orders->links() }}</div>
    </section>
</div>
