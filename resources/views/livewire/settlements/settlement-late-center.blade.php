<div>
    <x-page-back :href="route('settlements.index')" :label="__('settlements.late.back')" class="mb-4" />
    <section class="crm-section-header">
        <div>
            <h2 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-zinc-50">{{ __('settlements.late.title') }}</h2>
            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('settlements.late.description') }}</p>
        </div>
    </section>

    @if (! $lateEnabled)
        <section class="mb-5 rounded-xl border border-amber-300 bg-amber-50 px-5 py-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-100" data-test="late-write-disabled">
            {{ __('settlements.late.detail.feature_disabled') }}
        </section>
    @endif

    <section class="mb-6 rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-end gap-3">
            <flux:select wire:model.live="selectedPeriodEnd" :label="__('settlements.late.period')" class="sm:min-w-72" data-test="late-period-select">
                @foreach ($periodOptions as $value => $label)
                    <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="classificationFilter" :label="__('settlements.late.columns.classification')" class="sm:min-w-56">
                @foreach ($classificationOptions as $value => $label)
                    <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:button type="button" variant="primary" wire:click="inspect" wire:loading.attr="disabled" data-test="late-inspect-button">{{ __('settlements.late.inspect') }}</flux:button>
            @if ($canExport)
                <a class="inline-flex items-center rounded-lg border border-zinc-300 px-3 py-2 text-sm font-medium text-zinc-700 hover:bg-zinc-50 dark:border-zinc-600 dark:text-zinc-200 dark:hover:bg-zinc-800" href="{{ route('settlements.late.export', array_filter(['period_end' => $selectedPeriodEnd, 'classification' => $classificationFilter !== 'all' ? $classificationFilter : null])) }}" data-test="late-export-link">{{ __('settlements.late.actions.export') }}</a>
            @endif
        </div>

        @if ($inspection !== [])
            @php($summary = is_array($inspection['summary'] ?? null) ? $inspection['summary'] : [])
            <p class="mt-3 text-xs text-zinc-500" data-test="late-checked-at">{{ __('settlements.late.checked_at', ['time' => \Carbon\CarbonImmutable::parse($inspection['checked_at'])->format('Y-m-d H:i:s')]) }} · {{ $inspection['period_start'] }} {{ __('settlements.labels.date_to') }} {{ $inspection['period_end'] }}</p>
            <div class="mt-3 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4 lg:grid-cols-8" data-test="late-summary">
                @foreach (['total', 'covered', 'candidate', 'case', 'manual', 'conflict', 'reverse', 'missing_bill'] as $key)
                    <div class="rounded-xl bg-zinc-50 px-3 py-2 dark:bg-zinc-800/60" data-test="late-summary-{{ $key }}">
                        <div class="text-xs text-zinc-500">{{ __('settlements.late.summary.'.$key) }}</div>
                        <div class="font-semibold">{{ (int) ($summary[$key] ?? 0) }}</div>
                    </div>
                @endforeach
            </div>

            @if (! empty($inspection['missing_bills']))
                <div class="mt-4 rounded-xl border border-amber-200 p-3 text-sm dark:border-amber-800" data-test="late-missing-bills">
                    <h4 class="font-semibold">{{ __('settlements.late.summary.missing_bill') }}</h4>
                    <ul class="mt-2 space-y-1">
                        @foreach ($inspection['missing_bills'] as $missing)
                            <li>
                                {{ $missing['agent']['code'] }} {{ $missing['agent']['name'] }} · #{{ implode(', #', $missing['order_ids']) }} ·
                                @if ($missing['route'] === 'supplement_original')
                                    <a class="font-semibold text-teal-700 hover:underline" href="{{ route('settlements.index', ['selectedPeriodEnd' => $inspection['period_end']]) }}" wire:navigate>{{ __('settlements.late.actions.open_reconciliation') }}</a>
                                @else
                                    {{ __('settlements.late.classification.manual_review') }}
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="crm-table-wrap mt-4">
                <table class="crm-table" data-test="late-coverage-table">
                    <thead><tr>
                        <th>{{ __('settlements.late.columns.order') }}</th>
                        <th>{{ __('settlements.late.columns.agent') }}</th>
                        <th>{{ __('settlements.late.columns.period') }}</th>
                        <th>{{ __('settlements.late.columns.occurred_on') }}</th>
                        <th>{{ __('settlements.late.columns.amount') }}/{{ __('settlements.late.columns.commission') }}</th>
                        <th>{{ __('settlements.late.columns.classification') }}</th>
                        <th>{{ __('settlements.late.columns.evidence') }}</th>
                        <th>{{ __('settlements.late.columns.case') }}</th>
                        <th>{{ __('settlements.late.columns.action') }}</th>
                    </tr></thead>
                    <tbody>
                    @forelse ($rows as $row)
                        <tr wire:key="late-coverage-{{ $row['order_id'] }}" data-test="late-row-{{ $row['order_id'] }}" data-classification="{{ $row['classification'] }}">
                            <td class="font-semibold">#{{ $row['order_id'] }}</td>
                            <td>{{ $row['agent']['code'] }} {{ $row['agent']['name'] }}</td>
                            <td>{{ $inspection['period_start'] }} ~ {{ $inspection['period_end'] }}</td>
                            <td>{{ $row['occurred_on'] ?? '—' }}<div class="text-xs text-zinc-500">{{ $row['registered_at'] ?? '—' }}</div></td>
                            <td class="tabular-nums">₩{{ number_format((int) ($row['amount_krw'] ?? 0)) }} / ₩{{ number_format((int) ($row['commission_krw'] ?? 0)) }}</td>
                            <td>
                                <span class="font-semibold">{{ __('settlements.late.classification.'.$row['classification']) }}</span>
                                @foreach (($row['issues'] ?? []) as $issue)
                                    <div class="text-xs text-zinc-500">{{ $issue }}</div>
                                @endforeach
                            </td>
                            <td>
                                @forelse (($row['evidence'] ?? []) as $ev)
                                    <div class="text-xs text-zinc-500">{{ $ev['type'] }} @if (isset($ev['settlement_id'])) #{{ $ev['settlement_id'] }}@endif @if (isset($ev['adjustment_id'])) #{{ $ev['adjustment_id'] }}@endif</div>
                                @empty
                                    <span class="text-xs text-zinc-400">—</span>
                                @endforelse
                            </td>
                            <td>
                                @if ($row['case'] !== null)
                                    @php($caseProgress = $row['case']['posting_progress'] ?? null)
                                    <a class="font-semibold text-teal-700 hover:underline" href="{{ route('settlements.late.show', ['lateCase' => $row['case']['id']]) }}" wire:navigate data-test="late-case-link-{{ $row['order_id'] }}"><span data-test="late-case-progress-{{ $row['order_id'] }}">#{{ $row['case']['id'] }} · {{ $caseProgress !== null ? __($caseProgress['label_key']) : __('settlements.late.statuses.'.$row['case']['derived_status']) }}</span></a>
                                    @if ($caseProgress !== null && count($caseProgress['targets']) > 1)
                                        <div class="text-xs text-zinc-500" data-test="late-case-targets-{{ $row['order_id'] }}">
                                            @foreach ($caseProgress['targets'] as $progressTarget)
                                                #{{ $progressTarget['settlement_id'] }} {{ $progressTarget['period_start'] }} ~ {{ $progressTarget['period_end'] }}@if (! $loop->last) · @endif
                                            @endforeach
                                        </div>
                                    @endif
                                @else
                                    <span class="text-xs text-zinc-400">—</span>
                                @endif
                            </td>
                            <td>
                                @if (($row['selectable'] ?? false) === true && $row['case'] === null)
                                    @if ($canSubmit[$row['order_id']] ?? false)
                                        <flux:button type="button" size="sm" variant="primary" wire:click="openSubmit({{ $row['order_id'] }})" data-test="late-open-submit-{{ $row['order_id'] }}">{{ __('settlements.late.actions.submit') }}</flux:button>
                                    @else
                                        <span class="text-xs text-amber-700">{{ $lateEnabled ? __('settlements.late.permissions.submit') : __('settlements.late.detail.feature_disabled') }}</span>
                                    @endif
                                @endif
                            </td>
                        </tr>
                        @if ($submittingOrderId === (int) $row['order_id'])
                            <tr class="bg-amber-50/60 dark:bg-amber-950/20" data-test="late-submit-panel">
                                <td colspan="9" class="space-y-2">
                                    <flux:textarea wire:model="submitReason" :label="__('settlements.late.detail.reason')" rows="2" required data-test="late-submit-reason" />
                                    <flux:input wire:model="submitEvidence" :label="__('settlements.late.detail.evidence')" data-test="late-submit-evidence" />
                                    <div class="flex gap-2">
                                        <flux:button type="button" variant="primary" wire:click="confirmSubmit" data-test="late-submit-confirm">{{ __('settlements.late.actions.submit') }}</flux:button>
                                        <flux:button type="button" variant="ghost" wire:click="closeSubmit">{{ __('settlements.reconciliation.confirm.cancel') }}</flux:button>
                                    </div>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="9" class="py-6 text-center text-zinc-500">{{ __('settlements.late.detail.no_events') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
