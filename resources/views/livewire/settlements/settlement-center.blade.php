<div>
    @php($canManageSettlements = auth()->user()?->isSuperAdmin())
    @php($canPreviewSettlements = auth()->user()?->hasPermission('settlements.preview') ?? false)
    @php($centerPeriodQuery = $selectedPeriodEnd !== '' ? ['selectedPeriodEnd' => $selectedPeriodEnd] : [])
    <section class="crm-section-header">
        <div>
            <h2 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-zinc-50">{{ __('settlements.titles.center') }}</h2>
            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('settlements.center.description') }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($canManageSettlements)<flux:button wire:click="generate" icon="play" variant="primary">{{ __('settlements.center.generate_latest') }}</flux:button>@endif
            @if (auth()->user()?->hasPermission('settlements.view'))
                <flux:button wire:click="inspect" icon="magnifying-glass" variant="ghost" data-test="settlement-inspect-button">{{ __('settlements.reconciliation.check') }}</flux:button>
                <a class="rounded-lg border border-zinc-300 px-3 py-2 text-sm font-semibold text-teal-700 hover:bg-zinc-50" href="{{ route('settlements.late.index', $selectedPeriodEnd !== '' ? ['selectedPeriodEnd' => $selectedPeriodEnd] : []) }}" wire:navigate data-test="settlement-late-link">{{ __('settlements.late.title') }}</a>
            @endif
        </div>
    </section>

    @if ($periodUnavailableNotice)
        <div class="mb-6 rounded-2xl border border-amber-300 bg-amber-50 px-5 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-100" data-test="settlement-period-unavailable-notice">
            {{ __('settlements.reconciliation.period_unavailable') }}
        </div>
    @endif

    @if ($selectionChangedNotice)
        <div class="mb-6 rounded-2xl border border-amber-300 bg-amber-50 px-5 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-100" data-test="settlement-selection-changed-notice">
            {{ __('settlements.reconciliation.selection_changed') }}
        </div>
    @endif

    @if (! empty($inspection))
        <section class="mb-6 space-y-4 rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900" data-test="settlement-inspection-panel">
            <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
                <div>
                    <h3 class="text-lg font-semibold">{{ __('settlements.reconciliation.title') }}</h3>
                    <p class="mt-1 text-sm text-zinc-500">{{ __('settlements.reconciliation.description') }}</p>
                    <p class="mt-1 text-xs text-zinc-500" data-test="settlement-inspection-checked-at">{{ __('settlements.reconciliation.checked_at', ['time' => \Carbon\CarbonImmutable::parse($inspection['checked_at'])->format('Y-m-d H:i:s')]) }} · {{ $inspection['period_start'] }} {{ __('settlements.labels.date_to') }} {{ $inspection['period_end'] }}</p>
                    @if (auth()->user()?->hasPermission('settlements.reconciliation.export'))
                        <a class="mt-1 inline-block text-xs font-semibold text-teal-700 hover:underline" href="{{ route('settlements.reconciliation.export', array_filter(['period_end' => $inspection['period_end'], 'run_id' => $inspection['run_id'] ?? null])) }}" data-test="settlement-export-link">{{ __('settlements.reconciliation.export.button') }}</a>
                    @endif
                </div>
                <div class="grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                    <div class="rounded-xl bg-amber-50 px-3 py-2 dark:bg-amber-950/30" data-test="inspection-summary-refresh"><div class="text-xs text-zinc-500">{{ __('settlements.reconciliation.summary.refresh') }}</div><div class="font-semibold">{{ (int) ($inspectionSummary['refresh_count'] ?? 0) }}</div></div>
                    <div class="rounded-xl bg-teal-50 px-3 py-2 dark:bg-teal-950/30" data-test="inspection-summary-supplement"><div class="text-xs text-zinc-500">{{ __('settlements.reconciliation.summary.supplement') }}</div><div class="font-semibold">{{ (int) ($inspectionSummary['supplement_count'] ?? 0) }}</div><div class="text-xs text-zinc-500">{{ __('settlements.reconciliation.summary.zero_order', ['count' => (int) ($inspectionSummary['zero_order_supplement_count'] ?? 0)]) }}</div></div>
                    <div class="rounded-xl bg-red-50 px-3 py-2 dark:bg-red-950/30" data-test="inspection-summary-review"><div class="text-xs text-zinc-500">{{ __('settlements.reconciliation.summary.review') }}</div><div class="font-semibold">{{ (int) ($inspectionSummary['review_count'] ?? 0) }}</div></div>
                    <div class="rounded-xl bg-zinc-100 px-3 py-2 dark:bg-zinc-800" data-test="inspection-summary-locked"><div class="text-xs text-zinc-500">{{ __('settlements.reconciliation.summary.locked') }}</div><div class="font-semibold">{{ (int) ($inspectionSummary['locked_count'] ?? 0) }}</div></div>
                </div>
            </div>

            <div class="flex flex-wrap items-end gap-3">
                <flux:select wire:model.live="inspectionActionFilter" :label="__('settlements.reconciliation.filter_action')" class="sm:min-w-52">
                    @foreach ($inspectionActionGroups as $value => $label)
                        <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model.live.debounce.300ms="inspectionAgentFilter" :label="__('settlements.reconciliation.filter_agent')" class="sm:min-w-60" />
                @if ($canSelectAnyInspection)
                    <flux:button type="button" size="sm" variant="ghost" wire:click="selectAction('refresh')">{{ __('settlements.reconciliation.summary.refresh') }}</flux:button>
                    <flux:button type="button" size="sm" variant="ghost" wire:click="selectAction('supplement')">{{ __('settlements.reconciliation.actions.supplement') }}</flux:button>
                    <flux:button type="button" size="sm" variant="ghost" wire:click="selectAction('link')">{{ __('settlements.reconciliation.actions.link') }}</flux:button>
                    <flux:button type="button" size="sm" variant="ghost" wire:click="clearSelection">{{ __('settlements.reconciliation.select_none') }}</flux:button>
                    <span class="text-sm text-zinc-500" data-test="inspection-selected-count">{{ __('settlements.reconciliation.selected_count', ['count' => count($selectedAgents)]) }}</span>
                @endif
            </div>

            @if ($canSelectAnyInspection)
                <div class="flex flex-wrap gap-2">
                    <flux:button type="button" size="sm" variant="primary" wire:click="openPreview('refresh')" :disabled="count($selectedAgents) === 0" data-test="open-preview-refresh">{{ __('settlements.reconciliation.actions.refresh') }}</flux:button>
                    <flux:button type="button" size="sm" variant="primary" wire:click="openPreview('supplement')" :disabled="count($selectedAgents) === 0" data-test="open-preview-supplement">{{ __('settlements.reconciliation.actions.supplement') }}</flux:button>
                    <flux:button type="button" size="sm" variant="primary" wire:click="openPreview('link')" :disabled="count($selectedAgents) === 0" data-test="open-preview-link">{{ __('settlements.reconciliation.actions.link') }}</flux:button>
                </div>
            @endif

            <div class="crm-table-wrap">
                <table class="crm-table" data-test="settlement-inspection-table">
                    <thead><tr>
                        <th>{{ __('settlements.reconciliation.columns.select') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.agent') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.before_orders') }}/{{ __('settlements.reconciliation.columns.after_orders') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.before_consumption') }}/{{ __('settlements.reconciliation.columns.after_consumption') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.before_commission') }}/{{ __('settlements.reconciliation.columns.after_commission') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.adjustments') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.net_change_consumption') }}/{{ __('settlements.reconciliation.columns.net_change_commission') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.status') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.action') }}</th>
                    </tr></thead>
                    <tbody>
                    @forelse ($inspectionRows as $row)
                        @php($rowAgentId = (int) $row['agent_id'])
                        @php($selectable = ($row['can_execute'] ?? false) === true && in_array($row['action'], ['refresh', 'historical_refresh', 'supplement', 'link'], true))
                        <tr wire:key="inspection-row-{{ $rowAgentId }}" data-test="inspection-row-{{ $rowAgentId }}">
                            <td>
                                @if ($selectable)
                                    <input type="checkbox" wire:model.live="selectedAgents" value="{{ $rowAgentId }}" aria-label="{{ __('settlements.reconciliation.columns.select') }}" class="rounded border-zinc-300">
                                @else
                                    <span class="text-zinc-400">—</span>
                                @endif
                            </td>
                            <td>
                                <button type="button" class="text-left font-semibold text-teal-700 hover:underline" wire:click="toggleDetail({{ $rowAgentId }})" data-test="inspection-detail-toggle-{{ $rowAgentId }}">
                                    {{ $row['agent']['code'] }} {{ $row['agent']['name'] }}
                                </button>
                                @if (($row['settlement']['id'] ?? null) !== null && ($row['can']['detail'] ?? false) === true)
                                    <div><a class="text-xs text-teal-700 hover:underline" href="{{ route('settlements.show', ['settlement' => $row['settlement']['id']] + $centerPeriodQuery) }}" wire:navigate data-test="inspection-settlement-link-{{ $rowAgentId }}">#{{ $row['settlement']['id'] }}</a></div>
                                @endif
                            </td>
                            <td class="tabular-nums">{{ (int) $row['before']['order_count'] }} / {{ (int) $row['after']['order_count'] }}</td>
                            <td class="tabular-nums">₩{{ number_format((int) $row['before']['consumption_krw']) }} / @if ($row['after']['computable'] && $row['after']['consumption_krw'] !== null)₩{{ number_format((int) $row['after']['consumption_krw']) }}@else{{ __('settlements.reconciliation.detail.not_computable') }}@endif</td>
                            <td class="tabular-nums">₩{{ number_format((int) $row['before']['commission_krw']) }} / @if ($row['after']['computable'] && $row['after']['commission_krw'] !== null)₩{{ number_format((int) $row['after']['commission_krw']) }}@else{{ __('settlements.reconciliation.detail.not_computable') }}@endif</td>
                            <td class="tabular-nums">{{ (int) $row['before']['adjustment_count'] }}/{{ (int) $row['after']['adjustment_count'] }}</td>
                            <td class="tabular-nums">
                                @if ($row['net_change_consumption_krw'] !== null)₩{{ number_format((int) $row['net_change_consumption_krw']) }}@else{{ __('settlements.reconciliation.detail.not_computable') }}@endif
                                /
                                @if ($row['net_change_commission_krw'] !== null)₩{{ number_format((int) $row['net_change_commission_krw']) }}@else{{ __('settlements.reconciliation.detail.not_computable') }}@endif
                            </td>
                            <td>
                                @if ($row['settlement'] !== null)
                                    <span>{{ __('settlements.settlement_statuses.'.$row['settlement']['status']) }}</span>
                                    <div class="text-xs text-zinc-500">{{ $row['settlement']['generation_status'] }}</div>
                                @else
                                    <span>—</span>
                                    @if (($row['run']['status'] ?? null) !== null)<div class="text-xs text-zinc-500">{{ __('settlements.run_statuses.'.$row['run']['status']) }}</div>@endif
                                @endif
                            </td>
                            <td>
                                <span class="font-semibold">{{ __($row['action_label_key']) }}</span>
                                @if (($row['can_execute'] ?? false) !== true && ! empty($row['blocked_reason_key']))
                                    <div class="text-xs text-amber-700">{{ __($row['blocked_reason_key']) }}</div>
                                @endif
                                @foreach (array_slice($row['issues'] ?? [], 0, 2) as $issue)
                                    <div class="text-xs text-red-700">{{ __('settlements.reconciliation.issues.'.$issue['code'], $issue['parameters'] ?? []) }}</div>
                                @endforeach
                            </td>
                        </tr>
                        @if ($detailAgentId === $rowAgentId)
                            <tr class="bg-zinc-50/70 dark:bg-zinc-800/40" wire:key="inspection-detail-{{ $rowAgentId }}" data-test="inspection-detail-{{ $rowAgentId }}">
                                <td colspan="9" class="space-y-3 text-sm">
                                    <div class="font-semibold">{{ __('settlements.reconciliation.detail.title') }}</div>
                                    @if ($row['issues'] !== [])
                                        <div><span class="font-semibold">{{ __('settlements.reconciliation.detail.issues') }}：</span>
                                            <ul class="mt-1 list-disc pl-5 text-red-700">
                                                @foreach ($row['issues'] as $issue)<li>{{ __('settlements.reconciliation.issues.'.$issue['code'], $issue['parameters'] ?? []) }}</li>@endforeach
                                            </ul>
                                        </div>
                                    @endif
                                    @if ($row['changes']['added_orders'] !== [])
                                        <div><span class="font-semibold">{{ __('settlements.reconciliation.detail.added_orders') }}：</span>
                                            <ul class="mt-1 space-y-1">
                                                @foreach ($row['changes']['added_orders'] as $order)
                                                    <li>#{{ $order['order_id'] }} · {{ $order['project_name'] }} · {{ __('settlements.reconciliation.detail.occurred_on') }} {{ $order['occurred_on'] ?? __('settlements.reconciliation.detail.order_date_missing') }} · {{ __('settlements.reconciliation.detail.registered_at') }} {{ $order['registered_at'] ?? '—' }} · ₩{{ number_format((int) $order['consumption_krw']) }} / ₩{{ number_format((int) $order['commission_krw']) }}</li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @endif
                                    @if ($row['changes']['removed_orders'] !== [])
                                        <div><span class="font-semibold text-red-700">{{ __('settlements.reconciliation.detail.removed_orders') }}：</span>
                                            <ul class="mt-1 space-y-1">
                                                @foreach ($row['changes']['removed_orders'] as $order)
                                                    <li>#{{ $order['order_id'] }} · {{ $order['reason'] }} · ₩{{ number_format((int) $order['consumption_krw']) }} / ₩{{ number_format((int) $order['commission_krw']) }} · {{ $order['occurred_on'] ?? '—' }}</li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @endif
                                    @if ($row['changes']['changed_orders'] !== [])
                                        <div><span class="font-semibold">{{ __('settlements.reconciliation.detail.changed_orders') }}：</span>
                                            <ul class="mt-1 space-y-1">
                                                @foreach ($row['changes']['changed_orders'] as $order)
                                                    <li>#{{ $order['order_id'] }} · {{ $order['reason'] }} ·
                                                        @foreach ($order['fields'] as $field => $change){{ $field }}: {{ is_array($change['before']) ? json_encode($change['before']) : $change['before'] }} → {{ is_array($change['after']) ? json_encode($change['after']) : $change['after'] }}; @endforeach
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @endif
                                    @if ($row['after']['to_claim_adjustments'] !== [])
                                        <div><span class="font-semibold">{{ __('settlements.reconciliation.detail.to_claim') }}：</span>
                                            <ul class="mt-1 space-y-1">
                                                @foreach ($row['after']['to_claim_adjustments'] as $adj)
                                                    <li>#{{ $adj['id'] }} {{ $adj['key'] }} ({{ $adj['kind'] }}) · ₩{{ number_format((int) $adj['consumption_delta_krw']) }} / ₩{{ number_format((int) $adj['commission_delta_krw']) }} · {{ $adj['reason'] }}</li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @endif
                                    @if (($row['carry']['target_settlement_id'] ?? null) !== null)
                                        <div data-test="inspection-downstream-{{ $rowAgentId }}">
                                            <span class="font-semibold">{{ __('settlements.reconciliation.detail.downstream') }}：</span>
                                            {{ __('settlements.reconciliation.detail.downstream_target', ['id' => $row['carry']['target_settlement_id'], 'status' => $row['carry']['target_status'] ?? '—']) }}
                                        </div>
                                    @endif
                                    @if ($row['changes']['added_orders'] === [] && $row['changes']['removed_orders'] === [] && $row['changes']['changed_orders'] === [] && $row['after']['to_claim_adjustments'] === [])
                                        <div class="text-zinc-500">{{ __('settlements.reconciliation.detail.no_changes') }}</div>
                                    @endif
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="9" class="py-6 text-center text-zinc-500">{{ __('settlements.reconciliation.detail.no_changes') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>

            @if (! empty($inspection['anomalies']))
                <details class="rounded-xl border border-zinc-200 p-3 dark:border-zinc-700" data-test="settlement-inspection-anomalies">
                    <summary class="cursor-pointer font-semibold">{{ __('settlements.reconciliation.anomalies.title') }}（{{ count($inspection['anomalies']) }}）</summary>
                    <p class="mt-1 text-xs text-zinc-500">{{ __('settlements.reconciliation.anomalies.description') }}</p>
                    <ul class="mt-2 space-y-1 text-xs">
                        @foreach ($inspection['anomalies'] as $anomaly)
                            <li>#{{ $anomaly['order_id'] }} · {{ $anomaly['agent']['code'] ?? '' }} {{ $anomaly['agent']['name'] ?? __('settlements.reconciliation.anomalies.reasons.missing_agent') }} · {{ __('settlements.reconciliation.anomalies.reasons.'.$anomaly['reason']) }} · {{ $anomaly['occurred_on'] ?? '—' }} · {{ $anomaly['registered_at'] ?? '—' }} · ₩{{ number_format((int) $anomaly['amount_krw']) }}</li>
                        @endforeach
                    </ul>
                </details>
            @endif
        </section>
    @endif

    @if ($pendingPreview !== null && $pendingAction !== null)
        <section class="mb-6 space-y-4 rounded-2xl border border-amber-300 bg-amber-50 p-5 shadow-sm dark:border-amber-800 dark:bg-amber-950/30" data-test="settlement-confirm-panel" x-data x-init="$el.scrollIntoView({ block: 'start' })">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h3 class="text-lg font-semibold">{{ __('settlements.reconciliation.confirm.title', ['action' => __('settlements.reconciliation.actions.'.$pendingAction), 'count' => count($pendingPreview['rows'])]) }}@if (! empty($pendingPreview['period_end'] ?? $selectedPeriodEnd)) · {{ $pendingPreview['period_end'] ?? $selectedPeriodEnd }}@endif</h3>
                    <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ __('settlements.reconciliation.confirm.scope_hint') }}</p>
                    <p class="mt-1 text-xs text-zinc-500">{{ __('settlements.reconciliation.confirm.expires_at', ['time' => \Carbon\CarbonImmutable::parse($pendingPreview['expires_at'])->format('Y-m-d H:i:s')]) }}</p>
                </div>
                <flux:button type="button" size="sm" variant="ghost" wire:click="cancelPreview" data-test="cancel-preview-button">{{ __('settlements.reconciliation.confirm.cancel') }}</flux:button>
            </div>
            @if ($pendingPreview['requires_confirmation'])
                <div class="rounded-xl bg-white/70 p-3 text-sm dark:bg-zinc-900/40" data-test="confirm-reasons">
                    <div class="font-semibold">{{ __('settlements.reconciliation.confirm.reasons_title') }}：</div>
                    <ul class="mt-1 list-disc pl-5">
                        @foreach ($pendingPreview['confirm_reasons'] as $reason)
                            <li>{{ __('settlements.reconciliation.reasons.'.$reason) }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <p class="text-sm" data-test="confirm-totals">{{ __('settlements.reconciliation.confirm.totals', [
                'consumption' => $pendingPreview['totals']['after_consumption_krw'] === null ? __('settlements.reconciliation.detail.not_computable') : '₩'.number_format((int) $pendingPreview['totals']['after_consumption_krw']),
                'commission' => $pendingPreview['totals']['after_commission_krw'] === null ? __('settlements.reconciliation.detail.not_computable') : '₩'.number_format((int) $pendingPreview['totals']['after_commission_krw']),
                'net_consumption' => $pendingPreview['totals']['net_change_consumption_krw'] === null ? __('settlements.reconciliation.detail.not_computable') : '₩'.number_format((int) $pendingPreview['totals']['net_change_consumption_krw']),
                'net_commission' => $pendingPreview['totals']['net_change_commission_krw'] === null ? __('settlements.reconciliation.detail.not_computable') : '₩'.number_format((int) $pendingPreview['totals']['net_change_commission_krw']),
            ]) }}</p>
            <div class="text-sm">
                @if ($pendingPreview['adjustment_ids'] !== [])
                    {{ __('settlements.reconciliation.confirm.adjustments', ['ids' => implode(', ', array_map(static fn ($id) => '#'.$id, $pendingPreview['adjustment_ids']))]) }}
                @else
                    {{ __('settlements.reconciliation.confirm.no_adjustments') }}
                @endif
            </div>
            @if ($pendingPreview['downstream'] !== [])
                <div class="text-sm">
                    <span class="font-semibold">{{ __('settlements.reconciliation.detail.downstream') }}：</span>
                    @foreach ($pendingPreview['downstream'] as $downstream)
                        <span class="mr-3">{{ __('settlements.reconciliation.detail.downstream_target', ['id' => $downstream['target_settlement_id'], 'status' => $downstream['target_status'] ?? '—']) }} (₩{{ number_format((int) $downstream['before_delta_krw']) }} → ₩{{ number_format((int) $downstream['after_delta_krw']) }})</span>
                    @endforeach
                </div>
            @endif
            <div class="crm-table-wrap">
                <table class="crm-table">
                    <thead><tr>
                        <th>{{ __('settlements.reconciliation.columns.agent') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.before_orders') }}/{{ __('settlements.reconciliation.columns.after_orders') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.before_consumption') }}/{{ __('settlements.reconciliation.columns.after_consumption') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.before_commission') }}/{{ __('settlements.reconciliation.columns.after_commission') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.net_change_consumption') }}/{{ __('settlements.reconciliation.columns.net_change_commission') }}</th>
                        <th>{{ __('settlements.reconciliation.detail.to_claim') }}</th>
                        <th>{{ __('settlements.reconciliation.confirm.reasons_title') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($pendingPreview['rows'] as $previewRow)
                        @php($prow = $previewRow['row'])
                        <tr data-test="confirm-row-{{ $prow['agent_id'] }}">
                            <td class="font-semibold">{{ $prow['agent']['code'] }} {{ $prow['agent']['name'] }}</td>
                            <td>{{ (int) $prow['before']['order_count'] }} / {{ (int) $prow['after']['order_count'] }}</td>
                            <td>₩{{ number_format((int) $prow['before']['consumption_krw']) }} / @if ($prow['after']['consumption_krw'] !== null)₩{{ number_format((int) $prow['after']['consumption_krw']) }}@else{{ __('settlements.reconciliation.detail.not_computable') }}@endif</td>
                            <td>₩{{ number_format((int) $prow['before']['commission_krw']) }} / @if ($prow['after']['commission_krw'] !== null)₩{{ number_format((int) $prow['after']['commission_krw']) }}@else{{ __('settlements.reconciliation.detail.not_computable') }}@endif</td>
                            <td>@if ($prow['net_change_consumption_krw'] !== null)₩{{ number_format((int) $prow['net_change_consumption_krw']) }}@else{{ __('settlements.reconciliation.detail.not_computable') }}@endif / @if ($prow['net_change_commission_krw'] !== null)₩{{ number_format((int) $prow['net_change_commission_krw']) }}@else{{ __('settlements.reconciliation.detail.not_computable') }}@endif</td>
                            <td>@forelse ($prow['after']['to_claim_adjustments'] as $adj)#{{ $adj['id'] }} (₩{{ number_format((int) $adj['consumption_delta_krw']) }}/₩{{ number_format((int) $adj['commission_delta_krw']) }})@if (! $loop->last), @endif @empty — @endforelse</td>
                            <td>@forelse ($previewRow['confirm_reasons'] as $reason){{ __('settlements.reconciliation.reasons.'.$reason) }}@if (! $loop->last); @endif @empty — @endforelse</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if (collect($pendingPreview['rows'])->contains(static fn ($r) => ! empty($r['row']['historical_import_draft'])))
                <p class="text-xs text-zinc-500">{{ __('settlements.reconciliation.confirm.history_draft_note') }}</p>
            @endif
            <div class="space-y-3">
                <flux:textarea wire:model="operationReason" :label="__('settlements.reconciliation.confirm.reason')" rows="2" required data-test="operation-reason" />
                @if ($pendingPreview['requires_confirmation'])
                    <label class="flex items-start gap-2 text-sm" data-test="operation-confirm-checkbox">
                        <input type="checkbox" wire:model="operationConfirmed" class="mt-1 rounded border-zinc-300">
                        <span>{{ __('settlements.reconciliation.confirm.explicit_confirm') }}</span>
                    </label>
                @endif
                <flux:button type="button" variant="primary" wire:click="confirmSubmit" wire:loading.attr="disabled" wire:target="confirmSubmit" data-test="confirm-submit-button">{{ __('settlements.reconciliation.confirm.submit') }}</flux:button>
            </div>
        </section>
    @endif

    @if ($operationResult !== [])
        <section class="mb-6 space-y-4 rounded-2xl border border-teal-200 bg-teal-50 p-5 shadow-sm dark:border-teal-900 dark:bg-teal-950/30" data-test="settlement-operation-result" wire:poll.2s="refreshOperationResult" x-data x-init="$el.scrollIntoView({ block: 'start' })">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h3 class="text-lg font-semibold">{{ __('settlements.reconciliation.execute.results_title', ['id' => $operationResult['operation']['id']]) }}</h3>
                    <p class="mt-1 text-sm" data-test="operation-status">{{ __('settlements.reconciliation.execute.overall_status', ['status' => __('settlements.reconciliation.operation_statuses.'.$operationResult['operation']['status'])]) }}</p>
                    <p class="mt-1 text-xs text-zinc-500">{{ __('settlements.reconciliation.execute.note') }}</p>
                    <div class="mt-2 grid grid-cols-2 gap-2 text-xs sm:grid-cols-4" data-test="operation-counts">
                        <div class="rounded-lg bg-white/70 px-2 py-1 dark:bg-zinc-900/40" data-test="operation-count-succeeded">{{ __('settlements.reconciliation.result_statuses.succeeded') }}: {{ (int) ($operationResult['operation']['counts']['succeeded'] ?? 0) }}</div>
                        <div class="rounded-lg bg-white/70 px-2 py-1 dark:bg-zinc-900/40" data-test="operation-count-unchanged">{{ __('settlements.reconciliation.result_statuses.unchanged') }}: {{ (int) ($operationResult['operation']['counts']['unchanged'] ?? 0) }}</div>
                        <div class="rounded-lg bg-white/70 px-2 py-1 dark:bg-zinc-900/40" data-test="operation-count-stale">{{ __('settlements.reconciliation.result_statuses.stale') }}: {{ (int) ($operationResult['operation']['counts']['stale'] ?? 0) }}</div>
                        <div class="rounded-lg bg-white/70 px-2 py-1 dark:bg-zinc-900/40" data-test="operation-count-failed">{{ __('settlements.reconciliation.result_statuses.failed') }}: {{ (int) ($operationResult['operation']['counts']['failed'] ?? 0) }}</div>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <flux:button type="button" size="sm" variant="ghost" wire:click="refreshOperationResult" data-test="refresh-operation-result">{{ __('settlements.reconciliation.execute.refresh_results') }}</flux:button>
                    <flux:button type="button" size="sm" variant="ghost" wire:click="retryFailedItems" data-test="retry-failed-items-button">{{ __('settlements.reconciliation.execute.retry_failed') }}</flux:button>
                    <flux:button type="button" size="sm" variant="ghost" wire:click="closeOperationResult">{{ __('settlements.reconciliation.execute.close') }}</flux:button>
                </div>
            </div>
            <div class="crm-table-wrap">
                <table class="crm-table">
                    <thead><tr>
                        <th>{{ __('settlements.reconciliation.columns.agent') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.action') }}</th>
                        <th>{{ __('settlements.reconciliation.columns.status') }}</th>
                        <th>{{ __('settlements.reconciliation.detail.reason') }}</th>
                    </tr></thead>
                    <tbody>
                    @foreach ($operationResult['items'] as $item)
                        <tr data-test="operation-item-{{ $item['agent_id'] }}">
                            <td class="font-semibold">{{ $item['agent_code'] }} {{ $item['agent_name'] }}</td>
                            <td>{{ __('settlements.reconciliation.actions.'.$item['action']) }}</td>
                            <td>{{ __('settlements.reconciliation.result_statuses.'.$item['status']) }}</td>
                            <td>
                                @if ($item['outcome_code'] !== null)
                                    {{ __('settlements.reconciliation.outcomes.'.$item['outcome_code']) }}
                                @endif
                                @if ($item['error_message_key'] !== null)
                                    <div class="text-xs text-red-700">{{ __($item['error_message_key'], $item['error_parameters'] ?? []) }}</div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($canManageSettlements)<section class="mb-6 rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        <h3 class="font-semibold">{{ __('settlements.center.cycle_configuration') }}</h3>
        <p class="mt-1 text-sm text-zinc-500">{{ __('settlements.center.cycle_description') }}</p>
        <form wire:submit="saveConfiguration" class="mt-4 grid items-end gap-3 sm:grid-cols-3">
            <div class="rounded-xl border border-zinc-200 px-3 py-2 dark:border-zinc-700">
                <div class="text-xs text-zinc-500">{{ __('settlements.center.period_natural_month') }}</div>
                <div class="mt-1 font-semibold">{{ __('settlements.center.generation_day') }}</div>
            </div>
            <x-date-time-picker wire:model="triggerTime" :value="$triggerTime" mode="time" :label="__('settlements.center.trigger_time')" required />
            <flux:checkbox wire:model="confirmConfigurationChange" :label="__('settlements.center.confirm_old_config')" />
            <flux:button type="submit">{{ __('settlements.center.save_next_config') }}</flux:button>
        </form>
    </section>

    <section class="mb-6 rounded-2xl border border-amber-200 bg-amber-50 p-5 shadow-sm dark:border-amber-900 dark:bg-amber-950/30">
        <h3 class="font-semibold text-amber-900 dark:text-amber-100">{{ __('settlements.center.historical_heading') }}</h3>
        <p class="mt-1 text-sm text-amber-800 dark:text-amber-200">{{ __('settlements.center.historical_description') }}</p>
        <form wire:submit="generateHistorical" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end">
            <flux:select class="sm:min-w-96" wire:model="historicalPeriodEnd" :label="__('settlements.center.historical_period')" required>
                <flux:select.option value="">{{ __('settlements.center.select_period') }}</flux:select.option>
                @foreach ($historicalPeriods as $period)
                    <flux:select.option value="{{ $period->end->toDateString() }}">{{ $period->start->format('Y-m-d') }} {{ __('settlements.labels.date_to') }} {{ $period->end->format('Y-m-d') }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:button class="sm:mt-6" type="submit" variant="primary">{{ __('settlements.center.generate_historical') }}</flux:button>
        </form>
        @error('historicalPeriodEnd')<p class="mt-2 text-sm text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
    </section>@endif

    @if ($previewResults !== [])
        <section class="mb-6 rounded-2xl border border-teal-200 bg-teal-50 p-5 shadow-sm dark:border-teal-900 dark:bg-teal-950/30">
            <h3 class="font-semibold">{{ __('settlements.center.preview_title') }}</h3>
            <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ __('settlements.center.preview_description') }}</p>
            <div class="crm-table-wrap mt-4"><table class="crm-table"><thead><tr><th>{{ __('settlements.center.agent') }}</th><th>{{ __('settlements.center.orders') }}</th><th>{{ __('settlements.center.consumption') }}</th><th>{{ __('settlements.center.commission') }}</th><th>{{ __('settlements.center.status') }}</th></tr></thead><tbody>
                @foreach ($previewResults as $preview)
                    <tr><td>{{ $preview['agent'] }}</td><td>{{ $preview['order_count'] ?? __('settlements.reconciliation.detail.not_computable') }}</td><td>@if ($preview['consumption_krw'] !== null)₩ {{ number_format($preview['consumption_krw']) }}@else{{ __('settlements.reconciliation.detail.not_computable') }}@endif</td><td>@if ($preview['commission_krw'] !== null)₩ {{ number_format($preview['commission_krw']) }}@else{{ __('settlements.reconciliation.detail.not_computable') }}@endif</td><td>{{ $preview['error'] ?? __('settlements.center.preview_ready') }}</td></tr>
                @endforeach
            </tbody></table></div>
        </section>
    @endif

    <section class="rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900" wire:poll.10s>
        <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div class="flex items-center gap-3"><h3 class="font-semibold">{{ __('settlements.center.runs') }}</h3>@if ($canPreviewSettlements)<flux:button wire:click="preview" size="sm" variant="ghost">{{ __('settlements.center.preview') }}</flux:button>@endif</div>
            @if ($availablePeriods->isNotEmpty())
                <flux:select class="sm:min-w-80" wire:model.live="selectedPeriodEnd" :label="__('settlements.center.selected_period')" size="sm">
                    @foreach ($availablePeriods as $period)
                        <flux:select.option value="{{ $period->period_end->toDateString() }}">{{ $period->period_start->format('Y-m-d') }} {{ __('settlements.labels.date_to') }} {{ $period->period_end->format('Y-m-d') }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
        </div>
        <div class="crm-table-wrap mt-4"><table class="crm-table">
            <thead><tr><th>{{ __('settlements.center.period') }}</th><th>{{ __('settlements.center.progress') }}</th><th>{{ __('settlements.center.consumption_commission') }}</th><th>{{ __('settlements.center.status') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($runs as $run)
                @php($isCollapsed = in_array((string) $run->id, $collapsedRunIds, true))
                @php($queueState = $queueStates[(string) $run->id] ?? ['anomalous' => false, 'pending_members' => 0, 'failed_jobs' => 0, 'pending_jobs' => 0])
                <tr wire:key="settlement-run-{{ $run->id }}" class="cursor-pointer" wire:click="toggleRun('{{ $run->id }}')" wire:keydown.enter="toggleRun('{{ $run->id }}')" wire:keydown.space.prevent="toggleRun('{{ $run->id }}')" tabindex="0" role="button" aria-label="{{ __($isCollapsed ? 'settlements.center.expand' : 'settlements.center.collapse') }}{{ __('settlements.center.runs') }}">
                    <td>{{ $run->period_start->format('Y-m-d') }} {{ __('settlements.labels.date_to') }} {{ $run->period_end->format('Y-m-d') }}<div class="text-xs text-zinc-500">{{ ['manual' => __('settlements.center.manual'), 'historical' => __('settlements.center.historical_manual'), 'scheduled' => __('settlements.center.scheduled')][$run->trigger_source] ?? $run->trigger_source }}</div></td>
                    <td>{{ $run->processed_agents + $run->existing_agents + $run->failed_agents }}/{{ $run->total_agents }}<div class="text-xs text-zinc-500">{{ __('settlements.center.generated_count', ['count' => $run->processed_agents]) }} · {{ __('settlements.center.existing_count', ['count' => $run->existing_agents]) }}</div><div class="text-xs text-red-600">{{ __('settlements.center.failed_count', ['count' => $run->failed_agents]) }}</div></td>
                    <td>₩{{ number_format($run->total_consumption_krw) }}<div class="text-xs text-zinc-500">{{ __('settlements.detail.commission') }} ₩{{ number_format($run->total_commission_krw) }}</div></td>
                    <td>{{ $queueState['anomalous'] ? __('settlements.queue_recovery.status') : __('settlements.run_statuses.'.$run->status) }}<div class="text-xs text-zinc-500">{{ __('settlements.center.dingtalk', ['status' => __('settlements.notification_statuses.'.$run->notification_status)]) }}</div></td>
                    <td class="space-x-2" x-on:keydown.stop>
                        <button type="button" class="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-sm font-semibold text-zinc-700 hover:bg-zinc-100" wire:click.stop="toggleRun('{{ $run->id }}')" aria-expanded="{{ $isCollapsed ? 'false' : 'true' }}">
                            <flux:icon :name="$isCollapsed ? 'chevron-right' : 'chevron-down'" class="size-4" aria-hidden="true" />
                            <span>{{ __($isCollapsed ? 'settlements.center.expand' : 'settlements.center.collapse') }}</span>
                        </button>
                        @if ($canManageSettlements && $queueState['anomalous'] && $queueState['pending_members'] > 0)
                            <span class="text-sm font-semibold text-amber-700">{{ __('settlements.queue_recovery.batch_failed', ['count' => $queueState['failed_jobs']]) }}</span>
                            <flux:button wire:click.stop="redispatchPending('{{ $run->id }}')" size="sm" variant="ghost">{{ __('settlements.queue_recovery.redispatch_pending') }}</flux:button>
                        @endif
                        @if ($run->failed_agents > 0)
                            @if ($canViewSettlementFailures)
                                <a class="text-sm font-semibold text-red-700 hover:underline" href="{{ route('settlements.runs.failures', $run->id) }}" wire:navigate x-on:click.stop>{{ __('settlements.center.view_failures', ['count' => $run->failed_agents]) }}</a>
                            @endif
                            @if ($canManageSettlements)
                                <flux:button wire:click.stop="retry('{{ $run->id }}')" size="sm" variant="ghost">{{ __('settlements.center.retry_failed') }}</flux:button>
                            @endif
                        @endif
                        @if ($canManageSettlements && in_array($run->notification_status, ['failed', 'disabled'], true))<flux:button wire:click.stop="retryNotification('{{ $run->id }}')" size="sm" variant="ghost">{{ __('settlements.center.retry_dingtalk') }}</flux:button>@endif
                        @if ($canArchiveSettlementDocuments && ($documentCounts[(string) $run->id] ?? 0) > 0)<a class="text-sm font-semibold text-teal-700" href="{{ route('settlements.archive', $run->id) }}" x-on:click.stop>{{ __('settlements.center.download_documents', ['count' => $documentCounts[(string) $run->id]]) }}</a>@endif
                    </td>
                </tr>
                @if (! $isCollapsed)
                    @if ($run->members->isNotEmpty())
                        @foreach ($run->members as $member)
                            @php($settlement = $member->settlement)
                            @php($agentDisplay = $memberDisplays[(string) $run->id][$member->id] ?? null)
                            <tr class="bg-zinc-50/70 dark:bg-zinc-800/40">
                                <td colspan="2">
                                    @if ($settlement)
                                        <a class="font-semibold text-teal-700 hover:underline" href="{{ route('settlements.show', ['settlement' => $settlement->id] + $centerPeriodQuery) }}" wire:navigate>{{ $agentDisplay['code'] ?? '' }} {{ $agentDisplay['name'] ?? __('settlements.labels.unknown_agent').' #'.$member->agent_id }}</a>
                                    @else
                                        <span class="font-semibold">{{ $agentDisplay['code'] ?? '' }} {{ $agentDisplay['name'] ?? __('settlements.labels.unknown_agent').' #'.$member->agent_id }}</span>
                                    @endif
                                </td>
                                <td>{{ __('settlements.center.outcome_'.$member->outcome) }}</td>
                                <td>{{ $settlement ? __('settlements.detail.commission').' ₩'.number_format($settlement->total_commission_krw) : ($member->error_message_key ? __($member->error_message_key, $member->error_parameters ?? []) : '—') }}</td>
                                <td>
                                    {{ __('settlements.center.member_status_'.$member->outcome) }}
                                    @if ($settlement)
                                        @php($documents = $documentsBySettlement[(string) $settlement->id] ?? [])
                                        <div class="mt-1 flex flex-wrap gap-2">
                                            @foreach ($documents as $document)
                                                <a class="text-xs font-semibold text-teal-700 hover:underline" href="{{ route('settlements.documents.download', $document->id) }}" x-on:click.stop>{{ __('settlements.detail.download_document', ['format' => strtoupper($document->format)]) }}</a>
                                            @endforeach
                                            @if (in_array((int) $settlement->id, $canRegenerateDocuments, true) && count($documents) < 2 && (in_array($settlement->status, ['approved', 'settled'], true) || (in_array($settlement->status, ['paid', 'reconciled'], true) && $settlement->generation_status === 'not_applicable')))
                                                <flux:button wire:click.stop="regenerateDocuments({{ $settlement->id }})" size="sm" variant="ghost">{{ __('settlements.detail.documents_regenerate') }}</flux:button>
                                            @endif
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    @else
                        @foreach ($run->settlements as $settlement)
                            <tr class="bg-zinc-50/70 dark:bg-zinc-800/40">
                                @php($agentDisplay = $legacyDisplays[$settlement->id] ?? ['code' => '', 'name' => __('settlements.labels.unknown_agent').' #'.$settlement->agent_id])
                                <td colspan="2"><a class="font-semibold text-teal-700 hover:underline" href="{{ route('settlements.show', ['settlement' => $settlement->id] + $centerPeriodQuery) }}" wire:navigate>{{ $agentDisplay['code'] }} {{ $agentDisplay['name'] }}</a></td>
                                <td>{{ __('settlements.center.outcome_generated') }}</td>
                                <td>{{ __('settlements.detail.commission') }} ₩{{ number_format($settlement->total_commission_krw) }}</td>
                                <td>
                                    {{ __('settlements.center.member_status_generated') }}
                                    @php($documents = $documentsBySettlement[(string) $settlement->id] ?? [])
                                    <div class="mt-1 flex flex-wrap gap-2">
                                        @foreach ($documents as $document)
                                            <a class="text-xs font-semibold text-teal-700 hover:underline" href="{{ route('settlements.documents.download', $document->id) }}" x-on:click.stop>{{ __('settlements.detail.download_document', ['format' => strtoupper($document->format)]) }}</a>
                                        @endforeach
                                        @if (in_array((int) $settlement->id, $canRegenerateDocuments, true) && count($documents) < 2 && (in_array($settlement->status, ['approved', 'settled'], true) || (in_array($settlement->status, ['paid', 'reconciled'], true) && $settlement->generation_status === 'not_applicable')))
                                            <flux:button wire:click.stop="regenerateDocuments({{ $settlement->id }})" size="sm" variant="ghost">{{ __('settlements.detail.documents_regenerate') }}</flux:button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    @endif
                @endif
            @empty<tr><td colspan="5" class="py-8 text-center text-zinc-500">{{ __('settlements.center.empty') }}</td></tr>@endforelse
            </tbody>
        </table></div>
        <div class="mt-8 flex flex-col gap-4 border-t border-zinc-200 pt-5 dark:border-zinc-700 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h4 class="font-semibold">{{ __('settlements.archive.center_heading') }}</h4>
                <p class="mt-1 text-sm text-zinc-500">{{ __('settlements.archive.center_description') }}</p>
                <p class="mt-2 text-sm text-zinc-500">{{ __('settlements.archive.center_count', ['count' => $historicalSettlementCount]) }}</p>
            </div>
            <a class="shrink-0 text-sm font-semibold text-teal-700 hover:underline" href="{{ route('settlements.history') }}" wire:navigate>{{ __('settlements.archive.view_all') }}</a>
        </div>
    </section>
</div>
