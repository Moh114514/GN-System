<div>
    @php
        $settlementCenterQuery = request()->filled('selectedPeriodEnd')
            ? ['selectedPeriodEnd' => request()->query('selectedPeriodEnd')]
            : [];
    @endphp
    <x-page-back :href="$isHistoricalArchive ? route('settlements.history') : route('settlements.index', $settlementCenterQuery)" :label="$isHistoricalArchive ? __('settlements.detail.back_history') : __('settlements.detail.back')" class="mb-4" />

    @php
        $canRegenerateGeneration = in_array($settlement->generation_status, ['pending', 'unverified'], true);
        $needsRegeneration = in_array($settlement->status, ['pending_review', 'rejected']) && $canRegenerateGeneration && $settlement->settlement_run_id !== null;
        $generationUnverified = $settlement->generation_status === 'unverified';
        $generationNotApplicable = $settlement->generation_status === 'not_applicable';
        $generationRecoveryRequired = $generationUnverified && $settlement->settlement_run_id === null;
        $historicalImportDraft = $settlement->status === 'draft'
            && $settlement->generation_status === 'not_applicable'
            && $settlement->settlement_run_id === null
            && $settlement->import_batch_id !== null
            && data_get($settlement->snapshot, 'source') === 'historical_import';
        $refreshableGeneratedSettlement = in_array($settlement->status, ['pending_review', 'rejected'], true)
            && $settlement->generation_status === 'generated';
        $isTerminalSettlement = in_array($settlement->status, ['settled', 'paid', 'reconciled'], true);
        $missingCommissionOrderIds = collect($reconciliationRow['issues'] ?? [])
            ->where('code', 'missing_commission_snapshot')
            ->map(static fn ($issue) => (int) data_get($issue, 'parameters.order_id'))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $hasMissingCommission = $missingCommissionOrderIds !== [];
        $reconciliationChanged = (bool) ($reconciliationRow['changes_detected'] ?? false);
        $reconciliationAction = $reconciliationRow['action'] ?? null;
        $canRefresh = ($refreshableGeneratedSettlement || $historicalImportDraft)
            && ($freshness?->isStale() || $reconciliationChanged)
            && ! $hasMissingCommission
            && ($reconciliationRow === null || in_array($reconciliationAction, ['refresh', 'historical_refresh'], true));
        $requiresControlledCorrection = $settlement->status === 'approved' && ($freshness?->isStale() || $reconciliationChanged);
    @endphp
    @if ($isTerminalSettlement)
        <section id="settlement-settled-review" data-test="settlement-settled-review" class="mb-5 rounded-xl border border-zinc-300 bg-zinc-50 px-5 py-4 text-zinc-800 dark:border-zinc-700 dark:bg-zinc-950/30 dark:text-zinc-100">
            <h3 class="font-semibold">{{ __('settlements.detail.settled_review_heading') }}</h3>
            <p class="mt-1 text-sm">{{ __('settlements.detail.settled_review_description') }}</p>
            <div class="mt-3 flex flex-wrap gap-3 text-sm">
                <a class="font-semibold text-teal-700 hover:underline" href="{{ route('settlements.late.index', ['selectedPeriodEnd' => $settlement->period_end->toDateString()]) }}" wire:navigate data-test="settled-review-link">{{ __('settlements.detail.settled_review_link') }}</a>
            </div>
        </section>
    @elseif ($requiresControlledCorrection)
        <section id="settlement-freshness-alert" data-business-alert tabindex="-1" class="scroll-mt-20 mb-5 rounded-xl border border-amber-300 bg-amber-50 px-5 py-4 text-amber-900 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-100" data-test="settlement-approved-correction-alert">
            <h3 class="font-semibold">{{ __('settlements.detail.approved_correction_heading') }}</h3>
            <p class="mt-1 text-sm">{{ __('settlements.detail.approved_correction_description') }}</p>
            @if (! $canRollbackToReview)
                <p class="mt-2 text-sm font-semibold text-red-700 dark:text-red-300">{{ __('settlements.detail.rollback_unavailable') }}</p>
            @endif
        </section>
    @elseif ($hasMissingCommission)
        <section id="settlement-freshness-alert" data-business-alert data-test="settlement-missing-commission-alert" tabindex="-1" class="scroll-mt-20 mb-5 rounded-xl border border-red-300 bg-red-50 px-5 py-4 text-red-900 dark:border-red-700 dark:bg-red-950/30 dark:text-red-100">
            <h3 class="font-semibold">{{ __('settlements.detail.missing_commission_heading') }}</h3>
            <p class="mt-1 text-sm">{{ __('settlements.detail.missing_commission_description') }}</p>
            <p class="mt-2 text-sm font-semibold">#{{ implode(', #', $missingCommissionOrderIds) }}</p>
        </section>
    @elseif (($freshness?->isStale() || $reconciliationChanged) && ! $can['refresh'])
        <section id="settlement-freshness-alert" data-business-alert tabindex="-1" class="scroll-mt-20 mb-5 rounded-xl border border-amber-300 bg-amber-50 px-5 py-4 text-amber-900 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-100" data-test="settlement-freshness-permission">
            <h3 class="font-semibold">{{ __('settlements.detail.freshness_heading') }}</h3>
            <p class="mt-1 text-sm">{{ __('settlements.detail.freshness_permission_description') }}</p>
        </section>
    @elseif ($canRefresh && $can['refresh'])
        <section id="settlement-freshness-alert" data-business-alert tabindex="-1" class="scroll-mt-20 mb-5 rounded-xl border border-amber-300 bg-amber-50 px-5 py-4 text-amber-900 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-100">
            <h3 class="font-semibold">{{ __('settlements.detail.freshness_heading') }}</h3>
            <p class="mt-1 text-sm">{{ __('settlements.detail.freshness_description') }}</p>
            <div class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                <div class="rounded-lg bg-white/60 p-3 dark:bg-zinc-900/40"><strong>{{ __('settlements.detail.current_settlement') }}</strong><br>{{ $freshness?->settlementItemCount ?? $settlement->item_count }} {{ __('settlements.detail.orders_count') }} · ₩{{ number_format((int) ($freshness?->settlementConsumptionKrw ?? $settlement->total_consumption_krw)) }} · {{ __('settlements.detail.commission') }} ₩{{ number_format((int) ($freshness?->settlementCommissionKrw ?? $settlement->total_commission_krw)) }}</div>
                <div class="rounded-lg bg-white/60 p-3 dark:bg-zinc-900/40"><strong>{{ __('settlements.detail.current_orders') }}</strong><br>{{ $reconciliationRow['after']['item_count'] ?? ($freshness?->currentItemCount ?? 0) }} {{ __('settlements.detail.orders_count') }} · ₩{{ number_format((int) ($reconciliationRow['after']['consumption_krw'] ?? $freshness?->currentConsumptionKrw ?? 0)) }} · {{ __('settlements.detail.commission') }} ₩{{ number_format((int) ($reconciliationRow['after']['commission_krw'] ?? $freshness?->currentCommissionKrw ?? 0)) }}</div>
            </div>
            <form wire:submit="refreshSettlement" class="mt-4 space-y-3">
                <flux:textarea wire:model="refreshReason" :label="__('settlements.detail.refresh_reason')" rows="2" required />
                <flux:button type="submit" wire:loading.attr="disabled" wire:target="refreshSettlement" variant="primary">{{ __('settlements.detail.refresh_settlement') }}</flux:button>
            </form>
        </section>
    @elseif ($freshness?->isStale() || $reconciliationChanged)
        <section id="settlement-freshness-alert" data-business-alert tabindex="-1" class="scroll-mt-20 mb-5 rounded-xl border border-amber-300 bg-amber-50 px-5 py-4 text-amber-900 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-100">
            <h3 class="font-semibold">{{ __('settlements.detail.freshness_heading') }}</h3>
            <p class="mt-1 text-sm">{{ __('settlements.detail.freshness_locked_description') }}</p>
        </section>
    @endif
    @if ($needsRegeneration)
        <section id="{{ $needsRegeneration ? 'settlement-generation-alert' : 'settlement-generation-regeneration-note' }}" data-business-alert data-business-alert-key="{{ $settlement->id }}-{{ $settlement->generation_status }}-regeneration" tabindex="-1" class="scroll-mt-20 mb-5 rounded-xl border border-amber-300 bg-amber-50 px-5 py-4 text-amber-900 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-100">
            <h3 class="font-semibold">{{ __('settlements.detail.generation_pending_heading') }}</h3>
            <p class="mt-1 text-sm">{{ __('settlements.detail.generation_pending_description') }}</p>
            @if ($can['generation.regenerate'])
                <flux:button class="mt-3" wire:click="regenerateSettlement" wire:loading.attr="disabled" wire:target="regenerateSettlement" variant="primary" data-test="regenerate-settlement">{{ __('settlements.detail.regenerate_settlement') }}</flux:button>
            @endif
        </section>
    @endif
    @if ($generationUnverified)
        <section id="{{ $needsRegeneration ? 'settlement-generation-unverified-note' : 'settlement-generation-alert' }}" data-business-alert data-business-alert-key="{{ $settlement->id }}-{{ $settlement->generation_status }}-unverified" tabindex="-1" class="scroll-mt-20 mb-5 rounded-xl border border-red-300 bg-red-50 px-5 py-4 text-red-900 dark:border-red-700 dark:bg-red-950/30 dark:text-red-100">
            <h3 class="font-semibold">{{ __('settlements.detail.generation_unverified_heading') }}</h3>
            <p class="mt-1 text-sm">{{ __('settlements.detail.generation_unverified_description') }}</p>
            @if ($generationRecoveryRequired && ($can['recovery.batch'] || $can['recovery.historical']))
                <form wire:submit="createRecoveryBatch" class="mt-4 space-y-3">
                    <flux:textarea wire:model="generationRecoveryBasis" :label="__('settlements.detail.recovery_basis')" rows="3" required />
                    <div class="flex flex-wrap gap-2">
                        @if ($can['recovery.batch'] && auth()->user()?->isSuperAdmin())
                            <flux:button type="submit" wire:loading.attr="disabled" wire:target="createRecoveryBatch" variant="primary">{{ __('settlements.detail.create_recovery_batch') }}</flux:button>
                        @endif
                        @if ($can['recovery.historical'])
                            <flux:button type="button" wire:click="recoverUnverifiedAsHistorical" wire:loading.attr="disabled" wire:target="recoverUnverifiedAsHistorical" variant="ghost">{{ __('settlements.detail.recover_as_historical') }}</flux:button>
                        @endif
                    </div>
                </form>
            @elseif ($settlement->settlement_run_id !== null)
                <p class="mt-2 text-sm">{{ __('settlements.detail.recovery_batch_exists') }}</p>
            @endif
        </section>
    @endif
    @if ($generationNotApplicable)
        <section class="mb-5 rounded-xl border border-zinc-300 bg-zinc-50 px-5 py-4 text-zinc-800 dark:border-zinc-700 dark:bg-zinc-950/30 dark:text-zinc-100">
            <h3 class="font-semibold">{{ __('settlements.detail.historical_heading') }}</h3>
            <p class="mt-1 text-sm">{{ __('settlements.detail.historical_description') }}</p>
        </section>
    @endif

    <section class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div><p class="text-xs font-medium text-zinc-400">{{ __('settlements.detail.eyebrow') }}</p><h2 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-zinc-50">{{ $agentDisplay['code'] }} {{ $agentDisplay['name'] }}</h2><p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ $settlement->period_start->format('Y-m-d') }} {{ __('settlements.labels.date_to') }} {{ $settlement->period_end->format('Y-m-d') }}</p><p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ __('settlements.detail.payment_due_on') }}：{{ $settlement->payment_due_on?->format('Y-m-d') ?? __('settlements.labels.pending') }}</p></div>
            <div class="flex flex-wrap items-center justify-end gap-3">
                <div class="flex items-center gap-2" aria-label="{{ __('settlements.detail.batch_navigation') }}">
                    @if ($previousSettlement)
                        <a class="text-sm font-semibold text-teal-700 hover:underline" href="{{ route('settlements.show', ['settlement' => $previousSettlement->id] + $settlementCenterQuery) }}" wire:navigate>{{ __('settlements.detail.previous') }}</a>
                    @else
                        <span class="text-sm text-zinc-400">{{ __('settlements.detail.previous') }}</span>
                    @endif
                    @if ($nextSettlement)
                        <a class="text-sm font-semibold text-teal-700 hover:underline" href="{{ route('settlements.show', ['settlement' => $nextSettlement->id] + $settlementCenterQuery) }}" wire:navigate>{{ __('settlements.detail.next') }}</a>
                    @else
                        <span class="text-sm text-zinc-400">{{ __('settlements.detail.next') }}</span>
                    @endif
                </div>
                <span class="crm-pill tone-blue">{{ __('settlements.settlement_statuses.'.$settlement->status) }}</span>
            </div>
        </div>
        <dl class="mt-5 grid gap-4 sm:grid-cols-3"><div><dt class="text-xs text-zinc-500">{{ __('settlements.detail.consumption_total') }}</dt><dd class="font-semibold">₩ {{ number_format($settlement->total_consumption_krw) }}</dd></div><div><dt class="text-xs text-zinc-500">{{ __('settlements.detail.commission_total') }}</dt><dd class="font-semibold">₩ {{ number_format($settlement->total_commission_krw) }}</dd></div><div><dt class="text-xs text-zinc-500">{{ $settlementCurrency === 'KRW' ? __('settlements.detail.payable_krw') : __('settlements.detail.payable_cny') }}</dt><dd class="font-semibold">@if ($settlementCurrency === 'KRW')₩ {{ number_format($settlement->total_commission_krw) }}@elseif ($settlement->exchange_rate_krw_per_cny)¥ {{ number_format($settlement->total_commission_krw / (float) $settlement->exchange_rate_krw_per_cny, 2) }}@else{{ __('settlements.labels.pending') }}@endif</dd></div></dl>
    </section>

    @if (($can['approve'] || $can['reject']) && in_array($settlement->status, ['pending_review', 'rejected']) && ! $generationNotApplicable && ! $generationRecoveryRequired)
        <section class="mt-6 grid gap-5 lg:grid-cols-2">
            @if ($can['approve'])
            <form wire:submit="approve" class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
                <h3 class="font-semibold">{{ __('settlements.detail.approve_heading') }}</h3>
                <flux:select wire:model.live="settlementCurrency" class="mt-3" :label="__('settlements.detail.currency')" required><flux:select.option value="KRW">KRW</flux:select.option><flux:select.option value="CNY">CNY</flux:select.option></flux:select>
                @if ($settlementCurrency === 'KRW')
                    <p class="mt-2 text-sm text-zinc-500">{{ __('settlements.detail.krw_no_conversion_hint') }}</p>
                @endif
                @if ($settlementCurrency === 'CNY')
                @if ($settlement->exchange_rate_quote_error)
                    <p class="mt-2 text-sm text-amber-700 dark:text-amber-300">{{ __('settlements.detail.quote_unavailable_hint') }}{{ __($settlement->exchange_rate_quote_error_key ?: 'settlements.quote_failures.unavailable', $settlement->exchange_rate_quote_error_parameters ?? []) }}</p>
                @elseif ($settlement->exchange_rate_quote_status === 'available')
                    <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('settlements.detail.quote_filled_hint', ['time' => $settlement->exchange_rate_quoted_at?->format('Y-m-d H:i')]) }}</p>
                @else
                    <p class="mt-2 text-sm text-amber-700 dark:text-amber-300">{{ __('settlements.detail.quote_empty_hint') }}</p>
                @endif
                <div class="mt-3 flex items-end gap-3">
                    <flux:input wire:model.live="exchangeRate" class="flex-1" type="number" step="0.000001" min="0.000001" :label="__('settlements.detail.exchange_rate')" required />
                    @if ($can['exchange_rate.manage'])
                        <flux:button type="button" wire:click="refreshExchangeRateQuote" wire:loading.attr="disabled" wire:target="refreshExchangeRateQuote" variant="ghost">{{ __('settlements.detail.refresh_quote') }}</flux:button>
                    @endif
                </div>
                @if ($settlement->exchange_rate_krw_per_cny)
                    @php
                        $quoteSource = $settlement->exchange_rate_quote_source ?: ($settlement->exchange_rate_source ?: __('settlements.detail.manual_source'));
                        $quoteTime = $settlement->exchange_rate_quoted_at?->format('Y-m-d H:i') ?: __('settlements.labels.pending');
                        $estimatedPayout = (float) $settlement->total_commission_krw / (float) $settlement->exchange_rate_krw_per_cny;
                    @endphp
                    <div class="mt-3 rounded-lg bg-zinc-50 px-3 py-2 text-sm text-zinc-600 dark:bg-zinc-800/70 dark:text-zinc-300">
                        <p>{{ __('settlements.detail.quote_snapshot', ['rate' => number_format((float) $settlement->exchange_rate_krw_per_cny, 6), 'source' => $quoteSource, 'time' => $quoteTime]) }}</p>
                        <p class="mt-1 font-semibold">{{ __('settlements.detail.estimated_payable') }}: ¥ {{ number_format($estimatedPayout, 2) }}</p>
                    </div>
                @endif
                @endif
                <flux:button class="mt-3" type="submit" variant="primary" :disabled="$needsRegeneration || $generationUnverified || $generationNotApplicable">{{ __('settlements.detail.approve_generate') }}</flux:button>
            </form>
            @endif
            @if ($can['reject'])
                <form wire:submit="reject" class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900"><h3 class="font-semibold">{{ __('settlements.detail.reject_heading') }}</h3><flux:textarea wire:model="rejectionReason" class="mt-3" :label="__('settlements.detail.rejection_reason')" rows="2" required /><flux:button class="mt-3" type="submit" variant="danger">{{ __('settlements.detail.reject_settlement') }}</flux:button></form>
            @endif
        </section>
    @elseif ($can['payment.record'] && $settlement->status === 'approved')
        <div class="mt-6"><flux:button wire:click="settle" variant="primary">{{ __('settlements.detail.settle') }}</flux:button></div>
    @endif

    @if ($can['status.correct'] && $settlement->status === 'approved')
        <section class="mt-6 rounded-2xl border border-amber-200 bg-amber-50 p-5 dark:border-amber-900 dark:bg-amber-950/30" data-test="controlled-correction-section">
            <h3 class="font-semibold">{{ __('settlements.detail.controlled_correction') }}</h3><p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ __('settlements.detail.controlled_correction_description') }}</p>
            @if (! $canRollbackToReview)
                <p class="mt-2 text-sm font-semibold text-red-700 dark:text-red-300">{{ __('settlements.detail.rollback_unavailable') }}</p>
            @else
                <div class="mt-2 rounded-lg bg-white/70 p-3 text-xs text-zinc-700 dark:bg-zinc-900/40 dark:text-zinc-300" data-test="rollback-impact">
                    <div>{{ __('settlements.detail.rollback_impact', ['items' => $items->count(), 'documents' => $documents->count(), 'adjustments' => $adjustments->count()]) }}</div>
                    @if ($adjustments->isNotEmpty())<div class="mt-1">{{ __('settlements.detail.rollback_reserved_adjustments', ['ids' => implode(', ', $adjustments->map(static fn ($a) => '#'.$a->id)->all())]) }}</div>@endif
                    @if ($documents->isNotEmpty())<div class="mt-1">{{ __('settlements.detail.rollback_documents', ['files' => implode(', ', $documents->map(static fn ($d) => $d->format.'#'.$d->id.' '.substr($d->sha256, 0, 12))->all())]) }}</div>@endif
                </div>
            @endif
            <form wire:submit="correctStatus" class="mt-3 grid gap-3 sm:grid-cols-2"><flux:select wire:model="correctionTarget" :label="__('settlements.detail.target_status')" required>@if ($canRollbackToReview)<flux:select.option value="pending_review">{{ __('settlements.settlement_statuses.pending_review') }}</flux:select.option>@endif<flux:select.option value="settled">{{ __('settlements.settlement_statuses.settled') }}</flux:select.option></flux:select><flux:textarea wire:model="correctionReason" :label="__('settlements.detail.correction_reason')" rows="2" required data-test="correction-reason" /><div class="sm:col-span-2"><flux:button type="submit" variant="danger" :disabled="! $canRollbackToReview && $correctionTarget === 'pending_review'" data-test="submit-correction">{{ __('settlements.detail.submit_correction') }}</flux:button></div></form>
        </section>
    @endif

    <section class="mt-6 rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-center justify-between gap-3"><h3 class="font-semibold">{{ __('settlements.detail.settlement_items') }}</h3><div class="flex flex-wrap items-center gap-2">@if ($can['generation.regenerate'] && $needsRegeneration)<flux:button wire:click="regenerateSettlement" size="sm" variant="primary">{{ __('settlements.detail.regenerate_settlement') }}</flux:button>@elseif ($can['documents.regenerate'] && (in_array($settlement->status, ['approved', 'settled']) || (in_array($settlement->status, ['paid', 'reconciled']) && $settlement->generation_status === 'not_applicable')))<flux:button wire:click="regenerateDocuments" size="sm" variant="ghost">{{ __('settlements.detail.documents_regenerate') }}</flux:button>@endif @if ($documents->isNotEmpty())<details class="relative"><summary class="cursor-pointer list-none rounded-lg border border-zinc-300 px-3 py-1.5 text-sm font-semibold text-teal-700">{{ __('settlements.detail.export') }}</summary><div class="absolute right-0 z-10 mt-2 flex min-w-36 flex-col rounded-lg border border-zinc-200 bg-white p-1 shadow-lg">@foreach ($documents as $document)<a class="rounded px-2 py-1.5 text-sm font-semibold text-teal-700 hover:bg-zinc-50" href="{{ route('settlements.documents.download', $document->id) }}">{{ __('settlements.detail.download_document', ['format' => strtoupper($document->format)]) }}</a>@endforeach</div></details>@endif</div></div>
        @if ($settlement->generation_status === 'generated' && $items->isEmpty())
            <p class="mt-3 text-sm text-zinc-500">{{ __('settlements.detail.zero_order_hint') }}</p>
        @endif
        <div class="crm-table-wrap mt-4"><table class="crm-table"><thead><tr><th>{{ __('settlements.detail.order') }}</th><th>{{ __('settlements.detail.project_date') }}</th><th>{{ __('settlements.detail.consumption') }}</th><th>{{ __('settlements.detail.rate') }}</th><th>{{ __('settlements.detail.commission') }}</th></tr></thead><tbody>
            @forelse ($items as $item)
                @php
                    $snapshot = is_string($item->rule_snapshot) ? json_decode($item->rule_snapshot, true) : (array) $item->rule_snapshot;
                    $orderId = (int) data_get($snapshot, 'order.id');
                @endphp
                <tr>
                    <td>
                        @if (in_array($orderId, $existingOrderIds, true))
                            <a class="font-semibold text-teal-700 hover:underline" href="{{ route('orders.show', $orderId) }}" wire:navigate>#{{ $orderId }}</a>
                        @else
                            <span class="font-semibold">#{{ $orderId }}</span><div class="text-xs text-zinc-500">{{ __('settlements.archive.archived_order') }}</div>
                        @endif
                    </td>
                    <td class="w-[32rem] max-w-[32rem]">
                        @if (in_array($orderId, $existingOrderIds, true))
                            <a class="line-clamp-2 overflow-hidden whitespace-normal break-words font-semibold leading-5 text-teal-700 hover:underline" href="{{ route('orders.show', $orderId) }}" wire:navigate title="{{ data_get($snapshot, 'order.project_name') }}">{{ data_get($snapshot, 'order.project_name') }}</a>
                        @else
                            <div class="line-clamp-2 overflow-hidden whitespace-normal break-words" title="{{ data_get($snapshot, 'order.project_name') }}">{{ data_get($snapshot, 'order.project_name') }}</div>
                        @endif
                        <div class="mt-1 text-xs text-zinc-500">{{ data_get($snapshot, 'order.completed_on') }}</div>
                    </td>
                    <td>₩ {{ number_format($item->consumption_krw) }}</td><td>{{ number_format(data_get($snapshot, 'rate_bps', 0) / 100, 2) }}%</td><td>₩ {{ number_format($item->commission_krw) }}</td>
                </tr>
            @empty<tr><td colspan="5" class="py-8 text-center text-zinc-500">{{ __('settlements.detail.items_empty') }}</td></tr>@endforelse
        </tbody></table></div>
        @if ($adjustments->isNotEmpty())
            <div class="mt-6">
                <h4 class="font-semibold">{{ __('settlements.detail.adjustments') }}</h4>
                <div class="crm-table-wrap mt-3"><table class="crm-table"><thead><tr><th>{{ __('settlements.detail.adjustment_source') }}</th><th>{{ __('settlements.detail.adjustment_reason') }}</th><th>{{ __('settlements.detail.adjustment_actor') }}</th><th>{{ __('settlements.detail.consumption_delta') }}</th><th>{{ __('settlements.detail.commission_delta') }}</th></tr></thead><tbody>
                    @foreach ($adjustments as $adjustment)
                        <tr wire:key="settlement-adjustment-{{ $adjustment->id }}">
                            <td>
                                @if ($adjustment->source_order_id && in_array((int) $adjustment->source_order_id, $existingOrderIds, true))
                                    <a class="font-semibold text-teal-700 hover:underline" href="{{ route('orders.show', $adjustment->source_order_id) }}" wire:navigate>#{{ $adjustment->source_order_id }}</a>
                                @elseif ($adjustment->source_order_id)
                                    #{{ $adjustment->source_order_id }}
                                @else
                                    {{ __('settlements.detail.negative_balance_carry') }}
                                @endif
                                <div class="text-xs text-zinc-500">{{ $adjustment->adjustment_key }}</div>
                            </td>
                            <td>{{ $adjustment->reason }}</td>
                            <td>{{ data_get($adjustment->snapshot, 'actor_id') ? __('settlements.detail.actor_id', ['id' => data_get($adjustment->snapshot, 'actor_id')]) : ($adjustment->created_by ? __('settlements.detail.actor_id', ['id' => $adjustment->created_by]) : __('settlements.detail.system_actor')) }}</td>
                            <td>₩ {{ number_format($adjustment->consumption_delta_krw) }}</td>
                            <td>₩ {{ number_format($adjustment->commission_delta_krw) }}</td>
                        </tr>
                    @endforeach
                </tbody></table></div>
            </div>
        @endif
    </section>

</div>
