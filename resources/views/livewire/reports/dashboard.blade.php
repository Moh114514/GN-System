<div
    class="crm-dashboard"
    wire:poll.{{ $refreshSeconds }}s="refreshDashboard"
>
    <section class="crm-dashboard-controls" aria-label="{{ __('dashboard.controls.actions') }}">
        <div class="crm-dashboard-range">
            <flux:select wire:model.live="preset" size="sm" aria-label="{{ __('dashboard.controls.range') }}" class="crm-dashboard-preset">
                <option value="today">{{ __('dashboard.ranges.today') }}</option>
                <option value="week">{{ __('dashboard.ranges.week') }}</option>
                <option value="month">{{ __('dashboard.ranges.month') }}</option>
                <option value="quarter">{{ __('dashboard.ranges.quarter') }}</option>
                <option value="year">{{ __('dashboard.ranges.year') }}</option>
                <option value="custom">{{ __('dashboard.ranges.custom') }}</option>
            </flux:select>
            @if ($preset === 'custom')
                <div class="crm-dashboard-custom-range" role="group" aria-label="{{ __('dashboard.controls.custom_range') }}">
                    <x-date-time-picker
                        id="dashboard-custom-from"
                        wire:model="customFrom"
                        :value="$customFrom"
                        :label="__('dashboard.controls.start_date')"
                        class="crm-dashboard-date-input"
                        size="sm"
                    />
                    <span class="crm-dashboard-date-separator" aria-hidden="true">—</span>
                    <x-date-time-picker
                        id="dashboard-custom-to"
                        wire:model="customTo"
                        :value="$customTo"
                        :label="__('dashboard.controls.end_date')"
                        class="crm-dashboard-date-input"
                        size="sm"
                    />
                    <flux:button wire:click="applyCustomRange" size="sm" variant="primary">{{ __('dashboard.controls.apply') }}</flux:button>
                </div>
            @endif
            @if ($snapshot !== [])
                <span class="crm-dashboard-updated">
                    {{ $snapshot['range']['label'] }} ·
                    {{ \Carbon\CarbonImmutable::parse($snapshot['generated_at'])->setTimezone('Asia/Shanghai')->format('Y-m-d H:i:s') }}
                </span>
            @endif
        </div>
        <div class="flex flex-wrap gap-1.5">
            <flux:button wire:click="refreshDashboard" size="sm" variant="ghost" icon="arrow-path">{{ __('dashboard.controls.refresh') }}</flux:button>
            @if ($accessContext->allows('dashboard.export'))
                <flux:button wire:click="export('pdf')" size="sm" variant="ghost">PDF</flux:button>
                <flux:button wire:click="export('html')" size="sm" variant="ghost">HTML</flux:button>
            @endif
        </div>
        @if ($rangeError)<p class="crm-dashboard-error">{{ $rangeError }}</p>@endif
        @php
            $missingOccurredOn = data_get($snapshot, 'diagnostics.missing_occurred_on');
        @endphp
        @if (is_array($missingOccurredOn) && ((int) ($missingOccurredOn['orders'] ?? 0)) > 0)
            <p class="mt-2 w-full rounded-xl border border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100" data-test="missing-occurred-on-notice">
                {{ __('dashboard.panels.missing_occurred_on', [
                    'orders' => number_format((int) $missingOccurredOn['orders']),
                    'amount' => number_format((int) ($missingOccurredOn['amount_krw'] ?? 0)),
                ]) }}
            </p>
        @endif
    </section>

    @if ($snapshot !== [])
        @php
            $visibility = $snapshot['visibility'] ?? [];
            $snapshotMetrics = $snapshot['metrics'] ?? [];
            $snapshotCharts = $snapshot['charts'] ?? [];
            $snapshotPanels = $snapshot['panels'] ?? [];
            $metricDefinitions = [];
            if (array_key_exists('revenue', $snapshotMetrics)) {
                $metricDefinitions[] = ['revenue', __('dashboard.metrics.revenue'), true, 'banknotes', 'teal'];
            }
            if (($visibility['online_revenue'] ?? false) && array_key_exists('online_revenue', $snapshotMetrics)) {
                $metricDefinitions[] = ['online_revenue', __('dashboard.metrics.online_revenue'), true, 'globe-alt', 'green'];
            }
            if (($visibility['offline_revenue'] ?? false) && array_key_exists('offline_revenue', $snapshotMetrics)) {
                $metricDefinitions[] = ['offline_revenue', __('dashboard.metrics.offline_revenue'), true, 'building-storefront', 'blue'];
            }
            if (array_key_exists('completed_orders', $snapshotMetrics)) {
                $metricDefinitions[] = ['completed_orders', __('dashboard.metrics.completed_orders'), false, 'clipboard-document-list', 'blue'];
            }
            if (array_key_exists('new_customers', $snapshotMetrics)) {
                $metricDefinitions[] = ['new_customers', __('dashboard.metrics.new_customers'), false, 'users', 'teal'];
            }
            if (array_key_exists('completed_customers', $snapshotMetrics)) {
                $metricDefinitions[] = ['completed_customers', __('dashboard.metrics.customer_count'), false, 'users', 'teal'];
            }
            if (array_key_exists('repurchase_rate', $snapshotCharts)) {
                $metricDefinitions[] = ['repurchase_rate', __('dashboard.metrics.repurchase_rate'), false, 'arrow-path', 'purple'];
            }
            if (($visibility['agent_finance'] ?? false) && array_key_exists('promotion_fee', $snapshotPanels)) {
                $metricDefinitions[] = ['promotion_fee', __('dashboard.metrics.promotion_fee'), true, 'briefcase', 'blue'];
            }
            if (($visibility['direct_commission'] ?? false) && array_key_exists('direct_commission', $snapshotMetrics)) {
                $metricDefinitions[] = ['direct_commission', __('dashboard.metrics.direct_commission'), true, 'banknotes', 'green'];
            }
            $ranking = array_slice($snapshot['charts']['agent_sales_ranking'] ?? [], 0, 5);
            $rankingTotal = array_sum(array_column($ranking, 'value'));
            $rankingMax = max(1, ...array_column($ranking ?: [['value' => 0]], 'value'));
            $settlement = $snapshot['panels']['settlement_progress'] ?? null;
            $rangeFrom = \Carbon\CarbonImmutable::parse($snapshot['range']['from'])->setTimezone('Asia/Shanghai')->toDateString();
            $rangeTo = \Carbon\CarbonImmutable::parse($snapshot['range']['to'])->setTimezone('Asia/Shanghai')->toDateString();
            $reportRange = ['dateField' => 'occurred_on', 'dateFrom' => $rangeFrom, 'dateTo' => $rangeTo];
            $institutionRevenue = $snapshot['charts']['institution_revenue'] ?? [];
            $institutionRevenueTotal = array_sum(array_column($institutionRevenue, 'value'));
            $institutionRevenueMax = max(1, ...array_column($institutionRevenue ?: [['value' => 0]], 'value'));
            $institutionMonth = substr($rangeFrom, 0, 7) === substr($rangeTo, 0, 7) ? substr($rangeFrom, 0, 7) : null;
            $customerChannelShare = $snapshot['panels']['customer_channel_share'] ?? null;
            $customerSources = $customerChannelShare['sources'] ?? [];
            $customerCountBreakdown = $snapshot['panels']['customer_count_breakdown'] ?? null;
            $sourceColorPalette = ['var(--crm-primary)', 'var(--crm-blue)', 'var(--crm-purple)', 'var(--crm-amber)', 'var(--crm-green)'];
            $sourceColors = [];
            $sourceGradientSegments = [];
            $sourceTooltipLines = [];
            $sourceOffset = 0.0;
            foreach ($customerSources as $sourceIndex => $source) {
                $color = $sourceColorPalette[$sourceIndex % count($sourceColorPalette)];
                $sourceColors[] = $color;
                $sourceLabel = __('dashboard.panels.customer_source_types.'.$source['key']);
                $sourceCount = (int) $source['count'];
                if ($customerChannelShare['total'] > 0 && $sourceCount > 0) {
                    $sourceEnd = $sourceOffset + ($sourceCount / $customerChannelShare['total'] * 100);
                    $sourceGradientSegments[] = $color.' '.number_format($sourceOffset, 4, '.', '').'% '.number_format($sourceEnd, 4, '.', '').'%';
                    $sourceOffset = $sourceEnd;
                }
                $sourceTooltipLines[] = $sourceLabel.'：'.number_format($sourceCount).' '.__('dashboard.panels.customer_unit').'，'.__('dashboard.panels.customer_share_percentage', ['percentage' => number_format((float) $source['percentage'], 1)]);
            }
            $sourceChartStyle = $sourceGradientSegments === []
                ? ''
                : 'background: conic-gradient('.implode(', ', $sourceGradientSegments).')';
            $sourceChartTooltip = implode("\n", $sourceTooltipLines);
            $customerListRoute = ($accessContext->allows('offline.customers.view') && $accessContext->allows('direct.customers.view'))
                ? 'customers.all'
                : ($accessContext->allows('offline.customers.view')
                    ? 'customers.index'
                    : ($accessContext->allows('direct.customers.view') ? 'direct-customers.index' : null));
            $canQueryReports = $accessContext->allows('reports.query');
            $metricLinks = [
                'revenue' => $canQueryReports ? route('reports.search', $reportRange) : null,
                'new_customers' => $customerListRoute === null ? null : route($customerListRoute, ['createdFrom' => $rangeFrom, 'createdTo' => $rangeTo]),
                'promotion_fee' => $accessContext->allows('settlements.view') ? route('settlements.index') : null,
                'repurchase_rate' => $canQueryReports ? route('reports.search', $reportRange) : null,
            ];
        @endphp

        <div
            class="crm-dashboard-snapshot"
        >
            <section class="crm-metrics" aria-label="{{ __('dashboard.metrics.core') }}">
                @foreach ($metricDefinitions as [$key, $label, $money, $icon, $tone])
                    @php
                        $metric = match ($key) {
                            'promotion_fee' => [
                                'value' => -abs($snapshotPanels['promotion_fee']),
                                'change' => null,
                            ],
                            'online_revenue', 'offline_revenue' => $snapshotMetrics[$key],
                            'repurchase_rate' => [
                                'value' => data_get($snapshot, 'charts.repurchase_rate.0.value', 0),
                                'change' => null,
                            ],
                            default => $snapshotMetrics[$key],
                        };
                        $metricChange = $metric['change'];
                        $isFlatChange = $metricChange !== null && abs((float) $metricChange) < 0.005;
                        $deltaClass = $metricChange === null || $isFlatChange
                            ? ''
                            : ((float) $metricChange > 0 ? 'is-positive' : 'is-negative');
                        $metricLink = $metricLinks[$key] ?? null;
                        $metricBreakdown = $key === 'completed_customers' ? $customerCountBreakdown : null;
                    @endphp
                    @if ($metricLink)
                        <a class="crm-metric" href="{{ $metricLink }}" wire:navigate aria-label="{{ $label }}">
                    @else
                        <article class="crm-metric">
                    @endif
                        <span class="crm-metric-icon tone-{{ $tone }}"><flux:icon :name="$icon" /></span>
                        <span class="crm-metric-label">{{ $label }} <span title="{{ __('dashboard.metrics.actual') }}">ⓘ</span></span>
                        <strong class="crm-number {{ $key === 'promotion_fee' ? 'is-expense' : '' }}">
                            @if ($key === 'repurchase_rate')
                                {{ number_format($metric['value'], 1) }}%
                            @elseif ($money)
                                ₩ {{ number_format($metric['value']) }}
                            @else
                                {{ number_format($metric['value']) }}
                            @endif
                        </strong>
                        <span class="crm-delta {{ $deltaClass }}">
                            {{ __('dashboard.metrics.period_change') }}
                            @if ($metricChange === null)
                                —
                            @elseif ($isFlatChange)
                                0.00%
                            @else
                                <b>{{ (float) $metricChange > 0 ? '↑' : '↓' }}</b>
                                {{ number_format(abs((float) $metricChange), 2) }}%
                            @endif
                        </span>
                        @if ($metricBreakdown !== null)
                            <span class="crm-metric-breakdown" data-test="customer-count-breakdown">
                                {{ __('dashboard.metrics.customer_count_breakdown', ['direct' => number_format($metricBreakdown['direct']), 'agent' => number_format($metricBreakdown['agent'])]) }}
                            </span>
                        @endif
                    @if ($metricLink)
                        </a>
                    @else
                        </article>
                    @endif
                @endforeach
            </section>

            @if (($visibility['customer_channel_share'] ?? false) && is_array($customerChannelShare))
                <section class="crm-card crm-customer-share" aria-labelledby="customer-channel-share-title" data-test="customer-source-share">
                    <header class="crm-customer-share-header">
                        <h2 id="customer-channel-share-title">{{ __('dashboard.panels.customer_channel_share') }}</h2>
                    </header>
                    <div class="crm-customer-share-main">
                        <div class="crm-customer-share-chart">
                            <div
                                class="crm-customer-share-ring {{ $customerChannelShare['total'] === 0 ? 'is-empty' : '' }}"
                                @if ($sourceChartStyle !== '') style="{{ $sourceChartStyle }}" @endif
                                role="group"
                                aria-label="{{ __('dashboard.panels.customer_channel_share') }}: {{ $sourceChartTooltip }}"
                                title="{{ $sourceChartTooltip }}"
                            >
                                <a class="crm-customer-share-center" href="{{ route('customers.all', ['createdFrom' => $rangeFrom, 'createdTo' => $rangeTo]) }}" wire:navigate aria-label="{{ __('dashboard.panels.customer_count_center') }} {{ number_format($customerChannelShare['total']) }} {{ __('dashboard.panels.customer_unit') }}">
                                    <strong>{{ number_format($customerChannelShare['total']) }}</strong>
                                    <span>{{ __('dashboard.panels.customer_count_center') }}</span>
                                </a>
                            </div>
                        </div>

                        <div class="crm-customer-share-rows" role="list">
                            @foreach ($customerSources as $sourceIndex => $source)
                                @php
                                    $sourceLabel = __('dashboard.panels.customer_source_types.'.$source['key']);
                                    $sourceCount = (int) $source['count'];
                                    $sourceShare = (float) $source['percentage'];
                                @endphp
                                <a
                                    class="crm-customer-share-row"
                                    role="listitem"
                                    data-test="customer-source-row-{{ $source['key'] }}"
                                    href="{{ route('customers.all', ['sourceType' => $source['key'], 'createdFrom' => $rangeFrom, 'createdTo' => $rangeTo]) }}"
                                    wire:navigate
                                    title="{{ $sourceLabel }}：{{ number_format($sourceCount) }} {{ __('dashboard.panels.customer_unit') }}，{{ __('dashboard.panels.customer_share_percentage', ['percentage' => number_format($sourceShare, 1)]) }}"
                                >
                                    <span class="crm-customer-share-row-label">
                                        <i class="crm-customer-share-dot" style="background-color: {{ $sourceColors[$sourceIndex] }}" aria-hidden="true"></i>
                                        <strong>{{ $sourceLabel }}</strong>
                                    </span>
                                    <span class="crm-customer-share-row-values">
                                        <strong>{{ number_format($sourceCount) }} {{ __('dashboard.panels.customer_unit') }}</strong>
                                        <span>{{ __('dashboard.panels.customer_share_percentage', ['percentage' => number_format($sourceShare, 1)]) }}</span>
                                    </span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                </section>
            @endif

            <section class="crm-dashboard-grid crm-dashboard-grid-top">
                @if (array_key_exists('monthly_revenue_orders', $snapshotPanels))
                <article class="crm-card crm-trend-card">
                    <header class="crm-card-header">
                        <h2>{{ __('dashboard.panels.trend') }}</h2>
                    </header>
                    @if ($canQueryReports)
                        <a class="crm-card-link" href="{{ route('reports.search', $reportRange) }}" wire:navigate>{{ __('dashboard.panels.view_details') }} <span>›</span></a>
                    @endif
                    <div class="crm-chart-legend">
                        <span><i class="tone-teal"></i>{{ __('dashboard.panels.revenue_krw') }}</span>
                        <span><i class="tone-blue is-round"></i>{{ __('dashboard.panels.orders_count') }}</span>
                    </div>
                    @if ($snapshotPanels['monthly_revenue_orders'] !== [])
                        <div
                            class="crm-chart"
                            wire:key="dashboard-trend-{{ $snapshot['generated_at'] }}"
                            data-dashboard-chart="monthly_revenue_orders"
                            data-series-labels="{{ json_encode([__('dashboard.panels.revenue_krw'), __('dashboard.panels.orders_count')], JSON_UNESCAPED_UNICODE) }}"
                            data-chart-values="{{ json_encode($snapshotPanels['monthly_revenue_orders'], JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT) }}"
                        ></div>
                    @else
                        <div class="crm-panel-empty"><flux:icon name="chart-bar" />{{ __('dashboard.panels.no_transactions') }}</div>
                    @endif
                </article>
                @endif

                @if ($visibility['agent_finance'] ?? false)
                <article class="crm-card">
                    <header class="crm-card-header">
                        <h2>{{ __('dashboard.panels.agent_sales_ranking') }}</h2>
                        @if ($accessContext->allows('offline.agents.view'))
                            <a class="crm-card-link" href="{{ route('agents.index') }}" wire:navigate>{{ __('dashboard.panels.view_all') }} <span>›</span></a>
                        @endif
                    </header>
                    <div class="crm-rank-list">
                        @forelse ($ranking as $index => $agent)
                            @php
                                $percentage = $rankingTotal === 0 ? 0 : $agent['value'] / $rankingTotal * 100;
                                $width = $agent['value'] / $rankingMax * 100;
                                $tones = ['teal', 'blue', 'amber', 'purple', 'green'];
                            @endphp
                            <div class="crm-rank-item">
                                <span class="crm-rank-number {{ $index < 3 ? 'is-top' : '' }}">{{ $index + 1 }}</span>
                                <span class="crm-mini-logo tone-{{ $tones[$index % count($tones)] }}">{{ mb_substr($agent['key'], 0, 1) }}</span>
                                <span class="crm-rank-name">
                                    @if (isset($agent['id']) && $accessContext->canAccess('offline.agents.view', agentId: (int) $agent['id']))
                                        <a class="font-semibold text-teal-700 hover:underline" href="{{ route('agents.show', $agent['id']) }}" wire:navigate>{{ $agent['key'] }}</a>
                                    @else
                                        <strong>{{ $agent['key'] }}</strong>
                                    @endif
                                    <span><i style="width: {{ number_format($width, 1, '.', '') }}%"></i></span>
                                </span>
                                <span class="crm-rank-value">
                                    <strong class="crm-number">{{ number_format($agent['value']) }}</strong>
                                    <small>{{ number_format($percentage, 1) }}%</small>
                                </span>
                            </div>
                        @empty
                            <div class="crm-panel-empty"><flux:icon name="briefcase" />{{ __('dashboard.panels.no_agent_sales') }}</div>
                        @endforelse
                    </div>
                </article>
                @endif

                @if ($visibility['institution_revenue'] ?? false)
                <article class="crm-card" data-test="institution-revenue-panel">
                    <header class="crm-card-header">
                        <h2>{{ __('dashboard.panels.institution_revenue_range') }}</h2>
                        @if ($institutionMonth !== null && $accessContext->allows('institutions.sales.view'))
                            <a class="crm-card-link" href="{{ route('reports.institution-sales', ['month' => $institutionMonth]) }}" wire:navigate>{{ __('dashboard.panels.view_details') }} <span>›</span></a>
                        @endif
                    </header>
                    <div class="space-y-4" data-institution-revenue>
                        @forelse ($institutionRevenue as $institution)
                            @php
                                $share = $institutionRevenueTotal === 0 ? 0 : $institution['value'] / $institutionRevenueTotal * 100;
                                $width = $institution['value'] / $institutionRevenueMax * 100;
                                $institutionUrl = ($institutionMonth === null || ! $accessContext->allows('institutions.sales.detail'))
                                    ? null
                                    : route('reports.institution-sales.show', ['institution' => $institution['id'], 'month' => $institutionMonth]);
                            @endphp
                            @if ($institutionUrl !== null)
                            <a class="group block" data-institution-revenue-row href="{{ $institutionUrl }}" wire:navigate>
                            @else
                            <div class="block" data-institution-revenue-row>
                            @endif
                                <div class="flex items-center justify-between gap-3 text-xs">
                                    <span class="truncate font-semibold text-zinc-700 {{ $institutionUrl !== null ? 'group-hover:text-teal-700 dark:group-hover:text-teal-300' : '' }} dark:text-zinc-200">{{ $institution['key'] }}</span>
                                    <span class="shrink-0 tabular-nums text-zinc-500 dark:text-zinc-400">₩ {{ number_format($institution['value']) }} · {{ number_format($share, 1) }}%</span>
                                </div>
                                <div class="mt-1.5 h-2 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800" aria-hidden="true">
                                    <span class="block h-full rounded-full bg-teal-500 transition-all" style="width: {{ number_format($width, 2, '.', '') }}%"></span>
                                </div>
                            @if ($institutionUrl !== null)
                            </a>
                            @else
                            </div>
                            @endif
                        @empty
                            <div class="crm-panel-empty"><flux:icon name="building-office" />{{ __('dashboard.panels.no_institution_revenue_range') }}</div>
                        @endforelse
                    </div>
                </article>
                @endif

            </section>

            <section class="crm-dashboard-grid crm-dashboard-grid-bottom">
                @if (($visibility['settlement_progress'] ?? false) && is_array($settlement))
                <article class="crm-card">
                    <header class="crm-card-header">
                        <h2>{{ __('dashboard.panels.settlement') }}</h2>
                        @if ($accessContext->allows('settlements.view'))
                            <a class="crm-card-link" href="{{ route('settlements.index', ['selectedPeriodEnd' => $settlement['period_end']]) }}" wire:navigate>{{ __('dashboard.panels.view_details') }} <span>›</span></a>
                        @endif
                    </header>
                    @php
                        $hasPositivePayable = ((int) ($settlement['positive_expected_amount'] ?? 0)) > 0;
                        $hasNegativeCarry = ((int) ($settlement['negative_carry_amount'] ?? 0)) < 0;
                    @endphp
                    <div class="crm-settlement">
                        <div class="crm-progress-ring">
                            <svg viewBox="0 0 130 130" aria-hidden="true">
                                <circle cx="65" cy="65" r="55" class="crm-ring-track" />
                                <circle
                                    cx="65"
                                    cy="65"
                                    r="55"
                                    class="crm-ring-value"
                                    style="stroke-dashoffset: {{ number_format(345.6 * (1 - min(100, max(0, $settlement['percentage'])) / 100), 2, '.', '') }}"
                                />
                            </svg>
                            @if (! $hasPositivePayable && $hasNegativeCarry)
                                <span><strong class="crm-number" data-test="settlement-no-positive-payable">—</strong><small>{{ __('dashboard.panels.no_positive_payable') }}</small></span>
                            @else
                                <span><strong class="crm-number">{{ number_format($settlement['percentage'], 1) }}%</strong><small>{{ __('dashboard.panels.positive_payable_progress') }}</small></span>
                            @endif
                        </div>
                        <dl>
                            <div><dt>{{ __('dashboard.panels.settled_fee') }}</dt><dd class="crm-number">₩ {{ number_format($settlement['settled_amount']) }}</dd></div>
                            <div><dt>{{ __('dashboard.panels.review_fee') }}</dt><dd class="crm-number">₩ {{ number_format($settlement['review_amount']) }}</dd></div>
                            <div><dt>{{ __('dashboard.panels.pending_fee') }}</dt><dd class="crm-number">₩ {{ number_format($settlement['pending_amount']) }}</dd></div>
                            @if ($hasNegativeCarry)
                                <div><dt>{{ __('dashboard.panels.negative_carry_fee') }}</dt><dd class="crm-number is-expense">₩ {{ number_format((int) $settlement['negative_carry_amount']) }}</dd></div>
                            @endif
                            <div><dt>{{ __('dashboard.panels.total_fee') }}</dt><dd class="crm-number is-primary">₩ {{ number_format($settlement['expected_amount']) }}</dd></div>
                        </dl>
                    </div>
                    <div class="crm-settlement-foot">
                        <span>{{ __('dashboard.panels.settlement_period', ['from' => $settlement['period_start'], 'to' => $settlement['period_end']]) }}</span>
                        <span>{{ __('dashboard.panels.snapshot_basis') }}<strong>{{ __('dashboard.panels.real_settlement_records') }}</strong></span>
                    </div>
                </article>
                @endif
            </section>

            <footer class="crm-dashboard-footer">
                <span>
                    {{ __('dashboard.panels.updated_at') }}
                    {{ \Carbon\CarbonImmutable::parse($snapshot['generated_at'])->setTimezone('Asia/Shanghai')->format('Y-m-d H:i:s') }}
                </span>
            </footer>
        </div>
    @endif
</div>
