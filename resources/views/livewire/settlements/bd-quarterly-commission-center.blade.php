<div class="space-y-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="text-sm text-zinc-500">{{ __('settlements.bd_commission.eyebrow') }}</p>
            <h1 class="text-2xl font-semibold">{{ __('settlements.bd_commission.title') }}</h1>
            <p class="mt-1 text-sm text-zinc-600">{{ __('settlements.bd_commission.description') }}</p>
        </div>
        <div class="flex flex-wrap items-end gap-2">
            <flux:input type="date" wire:model.live="quarterStart" label="{{ __('settlements.bd_commission.quarter') }}" />
            @if ($canPreview)
                <flux:button wire:click="preview" variant="ghost">{{ __('settlements.bd_commission.preview') }}</flux:button>
            @endif
            @if ($canManageQuarter)
                <flux:button wire:click="generate" variant="primary">{{ __('settlements.bd_commission.generate') }}</flux:button>
            @endif
        </div>
    </div>

    @if ($error)<p class="rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ $error }}</p>@endif

    @if ($previewData !== [])
        @if (! empty($previewData['has_drift']))
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-100" data-test="bd-commission-preview-drift">
                {{ __(($previewData['period_status'] ?? null) === 'reviewed' ? 'settlements.bd_commission.drift_reviewed_notice' : 'settlements.bd_commission.drift_preview_notice', [
                    'stored' => number_format((int) ($previewData['stored_commission_krw'] ?? 0)),
                    'current' => number_format((int) ($previewData['total_commission_krw'] ?? 0)),
                    'delta' => number_format((int) ($previewData['commission_delta_krw'] ?? 0)),
                ]) }}
            </div>
        @endif
        @if (((int) ($previewData['carried_commission_krw'] ?? 0)) !== 0 || ! empty($previewData['carried_adjustments']))
            <div class="rounded-xl border border-teal-200 bg-teal-50/70 p-4 text-sm text-teal-900 dark:border-teal-800 dark:bg-teal-950/30 dark:text-teal-100" data-test="bd-commission-preview-carried">
                {{ __('settlements.bd_commission.preview_carried_notice', [
                    'stored' => number_format((int) ($previewData['stored_commission_krw'] ?? 0)),
                    'carried' => number_format((int) ($previewData['carried_commission_krw'] ?? 0)),
                ]) }}
            </div>
        @endif
        <section class="grid gap-4 md:grid-cols-4" aria-label="{{ __('settlements.bd_commission.preview_title') }}">
            <div class="rounded-xl border bg-white p-4"><span class="text-sm text-zinc-500">{{ __('settlements.bd_commission.item_count') }}</span><strong class="mt-1 block text-xl">{{ number_format($previewData['item_count']) }}</strong></div>
            <div class="rounded-xl border bg-white p-4"><span class="text-sm text-zinc-500">{{ __('settlements.bd_commission.basis') }}</span><strong class="mt-1 block text-xl">₩ {{ number_format($previewData['basis_krw']) }}</strong></div>
            <div class="rounded-xl border bg-white p-4"><span class="text-sm text-zinc-500">{{ __('settlements.bd_commission.adjustment') }}</span><strong class="mt-1 block text-xl">₩ {{ number_format($previewData['adjustment_krw']) }}</strong></div>
            <div class="rounded-xl border bg-white p-4"><span class="text-sm text-zinc-500">{{ __('settlements.bd_commission.total') }}</span><strong class="mt-1 block text-xl">₩ {{ number_format($previewData['total_commission_krw']) }}</strong></div>
        </section>
    @endif

    <section class="rounded-xl border bg-white p-5">
        <h2 class="text-lg font-semibold">{{ __('settlements.bd_commission.periods') }}</h2>
        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full text-left text-sm">
                <thead><tr class="border-b text-zinc-500"><th class="p-2">{{ __('settlements.bd_commission.quarter') }}</th><th class="p-2">{{ __('settlements.bd_commission.status') }}</th><th class="p-2">{{ __('settlements.bd_commission.total') }}</th><th class="p-2">{{ __('settlements.bd_commission.actions') }}</th></tr></thead>
                <tbody>
                    @forelse ($periods as $period)
                        <tr class="border-b"><td class="p-2">{{ $period->quarter_start->format('Y-m-d') }} — {{ $period->quarter_end->format('Y-m-d') }}</td><td class="p-2">{{ __('settlements.bd_commission.statuses.'.$period->status) }}</td><td class="p-2">₩ {{ number_format($period->total_commission_krw) }}</td><td class="p-2"><flux:button size="sm" wire:click="$set('selectedPeriodId', {{ $selectedPeriodId === $period->id ? 'null' : $period->id }})">{{ $selectedPeriodId === $period->id ? __('settlements.bd_commission.collapse') : __('settlements.bd_commission.view') }}</flux:button></td></tr>
                    @empty
                        <tr><td colspan="4" class="p-4 text-center text-zinc-500">{{ __('settlements.bd_commission.empty') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($detail)
        <section class="rounded-xl border bg-white p-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-lg font-semibold">{{ __('settlements.bd_commission.detail') }}</h2>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($canFilterBd && count($availableBdUsers) > 0)
                        <flux:select wire:model.live="selectedBdUserId" aria-label="{{ __('settlements.bd_commission.bd') }}">
                            <flux:select.option value="">{{ __('settlements.bd_commission.allocation') }}</flux:select.option>
                            @foreach ($availableBdUsers as $bd)
                                <flux:select.option value="{{ $bd['id'] }}">{{ $bd['name'] }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                    @if (count($monthOptions) > 0)
                        <flux:select wire:model.live="selectedMonth" aria-label="{{ __('settlements.bd_commission.month_filter') }}">
                            <flux:select.option value="">{{ __('settlements.bd_commission.all_months') }}</flux:select.option>
                            @foreach ($monthOptions as $monthOption)
                                <flux:select.option value="{{ $monthOption }}">{{ $monthOption }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                    @if ($canExportBdCommissions && $selectedBdUserId !== '' && ($detail['period']->items->isNotEmpty() || $detail['period']->adjustments->isNotEmpty()))
                        @php
                            $exportBdId = (int) $selectedBdUserId;
                        @endphp
                        @if ($exportBdId !== null)
                            <details class="relative">
                                <summary class="cursor-pointer list-none rounded-lg border border-zinc-300 px-3 py-1.5 text-sm font-semibold text-teal-700">{{ __('settlements.detail.export') }}</summary>
                                <div class="absolute right-0 z-10 mt-2 flex min-w-28 flex-col rounded-lg border border-zinc-200 bg-white p-1 shadow-lg">
                                    <a class="rounded px-2 py-1.5 text-sm font-semibold text-teal-700 hover:bg-zinc-50" href="{{ route('bd-commissions.documents.download', ['period' => $detail['period']->id, 'bdUserId' => $exportBdId, 'format' => 'xlsx']) }}">Excel</a>
                                    <a class="rounded px-2 py-1.5 text-sm font-semibold text-teal-700 hover:bg-zinc-50" href="{{ route('bd-commissions.documents.download', ['period' => $detail['period']->id, 'bdUserId' => $exportBdId, 'format' => 'pdf']) }}">PDF</a>
                                </div>
                            </details>
                        @endif
                    @endif
                    <span class="rounded-full bg-zinc-100 px-3 py-1 text-sm">{{ __('settlements.bd_commission.statuses.'.$detail['period']->status) }}</span>
                    <flux:button size="sm" variant="ghost" wire:click="$set('selectedPeriodId', null)">{{ __('settlements.bd_commission.collapse') }}</flux:button>
                </div>
            </div>
            <div class="mt-6 rounded-xl border border-teal-100 bg-teal-50/60 p-4 dark:border-teal-900 dark:bg-teal-950/20">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h3 class="font-semibold">{{ __('settlements.bd_commission.monthly_performance') }}</h3>
                        <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-300">{{ __('settlements.bd_commission.monthly_snapshot_note') }}</p>
                    </div>
                    @if ($detail['period']->total_adjustment_krw !== 0)
                        <span class="text-sm text-zinc-600">{{ __('settlements.bd_commission.quarter_adjustments') }}：₩ {{ number_format($detail['period']->total_adjustment_krw) }}</span>
                    @endif
                </div>
                <div class="mt-3 overflow-x-auto"><table class="min-w-full text-left text-sm"><thead><tr class="border-b text-zinc-500"><th class="p-2">{{ __('settlements.bd_commission.month_filter') }}</th><th class="p-2">{{ __('settlements.bd_commission.bd') }}</th><th class="p-2">{{ __('settlements.bd_commission.item_count') }}</th><th class="p-2">{{ __('settlements.bd_commission.basis') }}</th><th class="p-2">{{ __('settlements.bd_commission.commission') }}</th></tr></thead><tbody>
                    @forelse ($monthlyPerformance as $monthRow)
                        <tr class="border-b"><td class="p-2">{{ $monthRow['month'] }}</td><td class="p-2">{{ $monthRow['bd_name'] }}</td><td class="p-2">{{ number_format($monthRow['orders']) }}</td><td class="p-2">₩ {{ number_format($monthRow['basis_krw']) }}</td><td class="p-2">₩ {{ number_format($monthRow['commission_krw']) }}</td></tr>
                    @empty
                        <tr><td colspan="5" class="p-4 text-center text-zinc-500">{{ __('settlements.bd_commission.empty_items') }}</td></tr>
                    @endforelse
                </tbody></table></div>
            </div>
            <div class="mt-4 overflow-x-auto"><table class="min-w-full text-left text-sm"><thead><tr class="border-b text-zinc-500"><th class="p-2">{{ __('settlements.bd_commission.order') }}</th><th class="p-2">{{ __('settlements.bd_commission.bd') }}</th><th class="p-2">{{ __('settlements.bd_commission.occurred_on') }}</th><th class="p-2">{{ __('settlements.bd_commission.basis') }}</th><th class="p-2">{{ __('settlements.bd_commission.rate') }}</th><th class="p-2">{{ __('settlements.bd_commission.commission') }}</th></tr></thead><tbody>
                @forelse ($visibleItems as $item)<tr class="border-b"><td class="p-2">#{{ $item['order_id'] }}</td><td class="p-2">{{ $item['bd_name'] }}</td><td class="p-2">{{ $item['occurred_on'] }}</td><td class="p-2">₩ {{ number_format($item['basis_krw']) }}</td><td class="p-2">{{ number_format($item['rate_bps'] / 100, 2) }}%</td><td class="p-2">₩ {{ number_format($item['commission_krw']) }}</td></tr>@empty<tr><td colspan="6" class="p-4 text-center text-zinc-500">{{ __('settlements.bd_commission.empty_items') }}</td></tr>@endforelse
            </tbody></table></div>
            @if ($detail['adjustments'] !== [])
                <div class="mt-4 overflow-x-auto" data-test="bd-commission-adjustments-list">
                    <h3 class="mb-2 text-sm font-semibold text-zinc-700 dark:text-zinc-200">{{ __('settlements.bd_commission.adjustments_list_title') }}</h3>
                    <table class="min-w-full text-left text-sm">
                        <thead><tr class="border-b text-zinc-500"><th class="p-2">{{ __('settlements.bd_commission.bd') }}</th><th class="p-2">{{ __('settlements.bd_commission.status') }}</th><th class="p-2">{{ __('settlements.bd_commission.adjustment_amount') }}</th><th class="p-2">{{ __('settlements.bd_commission.reason') }}</th></tr></thead>
                        <tbody>
                            @foreach ($detail['adjustments'] as $adj)
                                <tr class="border-b"><td class="p-2">{{ $adj['bd_name'] }}</td><td class="p-2">{{ __('settlements.bd_commission.adjustment_sources.'.$adj['source']) }}</td><td class="p-2">₩ {{ number_format($adj['amount_krw']) }}</td><td class="p-2">{{ $adj['reason'] }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @if ($canManageQuarter && in_array($signoffPeriod->status, ['draft', 'generated'], true))
                <div class="mt-5 grid gap-3 md:grid-cols-4"><flux:select wire:model="adjustmentBdUserId" label="{{ __('settlements.bd_commission.bd') }}"><option value="">{{ __('settlements.bd_commission.allocation') }}</option>@foreach ($users as $user)<option value="{{ $user['id'] }}">{{ $user['name'] }}</option>@endforeach</flux:select><flux:input type="number" wire:model="adjustmentAmountKrw" label="{{ __('settlements.bd_commission.adjustment_amount') }}" /><flux:input wire:model="adjustmentReason" label="{{ __('settlements.bd_commission.reason') }}" /><div class="flex items-end"><flux:button wire:click="addAdjustment" variant="primary" class="w-auto">{{ __('settlements.bd_commission.add_adjustment') }}</flux:button></div></div>
            @endif
            @if ($canManageQuarter && $signoffPeriod !== null)
                @php
                    $hasDetailDrift = ! empty($detailDrift['has_drift']) || $detailDriftError !== null;
                    $disableSignoff = $hasDetailDrift || ! $quarterMatchesSelection;
                    $carriedRows = $detailDrift['carried_adjustments'] ?? [];
                    $unresolvedDeltas = $detailDrift['unresolved_deltas'] ?? [];
                @endphp
                @if ($carriedRows !== [])
                    <div class="mt-4 rounded-xl border border-teal-200 bg-teal-50/70 p-4 text-sm text-teal-900 dark:border-teal-800 dark:bg-teal-950/30 dark:text-teal-100" data-test="bd-commission-carried-drift">
                        <h3 class="font-semibold">{{ __('settlements.bd_commission.carried_drift_title') }}</h3>
                        <div class="mt-2 overflow-x-auto">
                            <table class="min-w-full text-left text-xs">
                                <thead><tr class="border-b border-teal-200 dark:border-teal-800"><th class="p-2">{{ __('settlements.bd_commission.order') }}</th><th class="p-2">{{ __('settlements.bd_commission.bd') }}</th><th class="p-2">{{ __('settlements.bd_commission.adjustment_amount') }}</th><th class="p-2">{{ __('settlements.bd_commission.carried_drift_target') }}</th><th class="p-2">{{ __('settlements.bd_commission.reason') }}</th></tr></thead>
                                <tbody>
                                    @foreach ($carriedRows as $row)
                                        <tr class="border-b border-teal-100 dark:border-teal-900"><td class="p-2">#{{ $row['source_order_id'] }}</td><td class="p-2">{{ $row['bd_name'] }}</td><td class="p-2">₩ {{ number_format((int) $row['amount_krw']) }}</td><td class="p-2">{{ $row['target_quarter_start'] }} — {{ $row['target_quarter_end'] }}</td><td class="p-2">{{ $row['reason'] }}</td></tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif
                @if ($detailDriftError !== null)
                    <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-100" data-test="bd-commission-detail-drift">{{ $detailDriftError }}</div>
                @elseif (! empty($detailDrift['has_drift']))
                    <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-100" data-test="bd-commission-detail-drift">
                        {{ __($signoffPeriod->status === 'reviewed' ? 'settlements.bd_commission.drift_reviewed_notice' : 'settlements.bd_commission.drift_preview_notice', [
                            'stored' => number_format((int) $detailDrift['stored_commission_krw']),
                            'current' => number_format((int) $detailDrift['live_commission_krw']),
                            'delta' => number_format((int) $detailDrift['commission_delta_krw']),
                        ]) }}
                    </div>
                    @if ($signoffPeriod->status === 'reviewed' && $unresolvedDeltas !== [])
                        <div class="mt-3 rounded-xl border border-amber-200 bg-white p-4 dark:border-amber-800 dark:bg-zinc-900" data-test="bd-commission-carry-drift-panel">
                            <p class="text-sm font-semibold text-zinc-900 dark:text-zinc-100">{{ __('settlements.bd_commission.carry_drift_title') }}</p>
                            <div class="mt-3 grid gap-3 md:grid-cols-4 md:items-end">
                                <div class="md:col-span-3"><flux:input wire:model="driftCarryReason" label="{{ __('settlements.bd_commission.carry_drift_reason') }}" /></div>
                                <div><flux:button wire:click="carryReviewedDrift" variant="primary" :disabled="! $quarterMatchesSelection" data-test="bd-commission-carry-drift-button">{{ __('settlements.bd_commission.carry_drift_button') }}</flux:button></div>
                            </div>
                        </div>
                    @endif
                @endif
                <div class="mt-4 flex flex-wrap items-center justify-between gap-2">
                    <span class="text-xs text-zinc-500" data-test="bd-commission-signoff-target">{{ __('settlements.bd_commission.signoff_target', ['start' => $signoffPeriod->quarter_start->format('Y-m-d'), 'end' => $signoffPeriod->quarter_end->format('Y-m-d'), 'total' => number_format((int) $signoffPeriod->total_commission_krw)]) }}</span>
                    <div class="flex flex-wrap justify-end gap-2">
                        @if ($signoffPeriod->status === 'generated')<flux:button wire:click="submitReview" :disabled="$disableSignoff" data-test="bd-commission-review-button">{{ __('settlements.bd_commission.review') }}</flux:button>@endif
                        @if ($signoffPeriod->status === 'reviewed')<flux:button wire:click="confirm" variant="primary" :disabled="$disableSignoff" data-test="bd-commission-confirm-button">{{ __('settlements.bd_commission.confirm') }}</flux:button>@endif
                    </div>
                </div>
            @endif
        </section>
    @endif

    @if ($canManageRules)
        <section class="rounded-xl border bg-white p-5">
            <h2 class="text-lg font-semibold">{{ __('settlements.bd_commission.rules') }}</h2>
            <p class="mt-1 text-sm text-zinc-600">{{ __('settlements.bd_commission.rule_assumption') }}</p>
            <div class="mt-4 grid gap-3 md:grid-cols-12 md:items-end">
                <div class="md:col-span-3"><flux:input class="w-full" type="date" wire:model="ruleEffectiveFrom" label="{{ __('settlements.bd_commission.effective_from') }}" /></div>
                <div class="md:col-span-3"><flux:input class="w-full" type="number" wire:model="ruleRateBps" label="{{ __('settlements.bd_commission.rate_bps') }}" /></div>
                <div class="md:col-span-4"><flux:input class="w-full" wire:model="ruleReason" label="{{ __('settlements.bd_commission.reason') }}" /></div>
                <div class="flex items-end md:col-span-2"><flux:button class="w-auto whitespace-nowrap" wire:click="saveRule" variant="primary">{{ __('settlements.bd_commission.save_rule') }}</flux:button></div>
            </div>
            <ul class="mt-4 space-y-1 text-sm">@foreach ($rules as $rule)<li>{{ $rule->effective_from->format('Y-m-d') }} · {{ number_format($rule->rate_bps / 100, 2) }}% · {{ $rule->reason }}</li>@endforeach</ul>
        </section>
    @endif
</div>
