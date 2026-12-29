<div>
    <x-page-back :href="$backUrl" :label="__('settlements.late.detail.back')" class="mb-4" />

    @if (! $detail['late_write_enabled'])
        <section class="mb-5 rounded-xl border border-amber-300 bg-amber-50 px-5 py-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-100" data-test="late-write-disabled">
            {{ __('settlements.late.detail.feature_disabled') }}
        </section>
    @endif

    <section class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-sm dark:border-zinc-700 dark:bg-zinc-900" data-test="late-case-detail">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-xs font-medium text-zinc-400">{{ __('settlements.late.detail.title') }} #{{ $case['id'] }}</p>
                <h2 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-zinc-50">{{ $case['agent']['code'] }} {{ $case['agent']['name'] }}</h2>
                <p class="mt-2 text-sm text-zinc-500">{{ __('settlements.late.detail.source_order') }}：<a class="font-semibold text-teal-700 hover:underline" href="{{ route('orders.show', $case['source_order_id']) }}" wire:navigate>#{{ $case['source_order_id'] }}</a> · {{ __('settlements.late.detail.source_period') }}：{{ $case['source_period_start'] }} ~ {{ $case['source_period_end'] }}</p>
            </div>
            <div class="flex flex-col items-end gap-1">
                <span class="crm-pill tone-blue" data-test="late-case-status">{{ __('settlements.late.statuses.'.$case['derived_status']) }}</span>
                <span class="text-xs text-zinc-500">{{ __('settlements.late.detail.revision') }}：{{ $case['revision'] }}</span>
            </div>
        </div>
        <dl class="mt-5 grid gap-4 sm:grid-cols-4">
            <div><dt class="text-xs text-zinc-500">{{ __('settlements.late.detail.consumption') }}</dt><dd class="font-semibold tabular-nums">₩{{ number_format($case['confirmed_consumption_krw']) }}</dd></div>
            <div><dt class="text-xs text-zinc-500">{{ __('settlements.late.detail.commission') }}</dt><dd class="font-semibold tabular-nums">₩{{ number_format($case['confirmed_commission_krw']) }}</dd></div>
            <div><dt class="text-xs text-zinc-500">{{ __('settlements.late.detail.source_bill') }}</dt><dd class="font-semibold">{{ $case['source_settlement_id'] ? '#'.$case['source_settlement_id'] : '—' }}</dd></div>
            <div><dt class="text-xs text-zinc-500">{{ __('settlements.late.detail.target') }}</dt><dd class="font-semibold">{{ $detail['target'] ? '#'.$detail['target']['id'].' · '.$detail['target']['period_start'].' ~ '.$detail['target']['period_end'] : '—' }}</dd></div>
        </dl>
        @if ($case['evidence_reference'])
            <p class="mt-4 text-sm text-zinc-600 dark:text-zinc-300" data-test="late-evidence">{{ __('settlements.late.detail.evidence') }}：{{ $case['evidence_reference'] }}</p>
        @endif
        @if ($case['return_reason'])
            <p class="mt-2 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800 dark:bg-red-950/30 dark:text-red-200" data-test="late-return-reason">{{ __('settlements.late.detail.return_reason') }}：{{ $case['return_reason'] }}</p>
        @endif
        @if ($case['review_note'])
            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">{{ __('settlements.late.detail.review_note') }}：{{ $case['review_note'] }}</p>
        @endif
        @if ($case['skip_reason'])
            <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300" data-test="late-skip-reason">{{ __('settlements.late.detail.skip_reason') }}：{{ $case['skip_reason'] }}</p>
        @endif
        @if ($case['derived_status'] === 'offline_paid')
            <div class="mt-4 rounded-xl border border-zinc-200 p-3 text-sm dark:border-zinc-700" data-test="late-offline-summary">
                <h3 class="font-semibold">{{ __('settlements.late.detail.payment.title') }}</h3>
                <p class="mt-1">{{ __('settlements.late.detail.payment.date') }}：{{ $case['offline_payment']['date'] }} · {{ __('settlements.late.detail.payment.currency') }}：{{ $case['offline_payment']['currency'] }} · {{ __('settlements.late.detail.payment.amount') }}：{{ $case['offline_payment']['amount'] }} @if ($case['offline_payment']['exchange_rate']) · {{ __('settlements.late.detail.payment.exchange_rate') }}：{{ $case['offline_payment']['exchange_rate'] }} @endif · {{ __('settlements.late.detail.payment.payee') }}：{{ $case['offline_payment']['payee'] }}</p>
                <p class="mt-1 text-xs text-zinc-500">{{ __('settlements.late.detail.payment.evidence') }}：{{ $case['evidence_reference'] }}</p>
            </div>
        @endif
    </section>

    @if ($detail['late_write_enabled'] && $case['derived_status'] === 'returned' && $detail['can']['resubmit'])
        <section class="mt-6 rounded-2xl border border-amber-200 bg-amber-50 p-5 dark:border-amber-900 dark:bg-amber-950/30" data-test="late-resubmit-panel">
            <h3 class="font-semibold">{{ __('settlements.late.actions.resubmit') }}</h3>
            <div class="mt-3 space-y-3">
                <flux:textarea wire:model="resubmitReason" :label="__('settlements.late.detail.reason')" rows="2" required />
                <flux:input wire:model="resubmitEvidence" :label="__('settlements.late.detail.evidence')" />
                <flux:button type="button" variant="primary" wire:click="resubmit" data-test="late-resubmit-button">{{ __('settlements.late.actions.resubmit') }}</flux:button>
            </div>
        </section>
    @endif

    @if ($detail['late_write_enabled'] && $case['derived_status'] === 'submitted' && $detail['can']['review'])
        <section class="mt-6 grid gap-5 lg:grid-cols-3" data-test="late-review-panel">
            <form wire:submit="approve" class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
                <h3 class="font-semibold">{{ __('settlements.late.actions.approve') }}</h3>
                <flux:textarea wire:model="reviewNote" :label="__('settlements.late.detail.review_note')" rows="2" class="mt-3" data-test="late-approve-note" />
                <flux:button type="submit" variant="primary" class="mt-3" wire:loading.attr="disabled" data-test="late-approve-button">{{ __('settlements.late.actions.approve') }}</flux:button>
            </form>
            <form wire:submit="returnCase" class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
                <h3 class="font-semibold">{{ __('settlements.late.actions.return') }}</h3>
                <flux:textarea wire:model="reviewReason" :label="__('settlements.late.detail.return_reason')" rows="2" required class="mt-3" />
                <flux:button type="submit" variant="danger" class="mt-3" wire:loading.attr="disabled" data-test="late-return-button">{{ __('settlements.late.actions.return') }}</flux:button>
            </form>
            <form wire:submit="confirmOfflinePaid" class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
                <h3 class="font-semibold">{{ __('settlements.late.actions.offline_paid') }}</h3>
                <p class="mt-1 text-xs text-zinc-500">{{ __('settlements.late.detail.payment.title') }}</p>
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <flux:input wire:model="offlineDate" type="date" :label="__('settlements.late.detail.payment.date')" required data-test="late-offline-date" />
                    <flux:select wire:model.live="offlineCurrency" :label="__('settlements.late.detail.payment.currency')" required><flux:select.option value="KRW">KRW</flux:select.option><flux:select.option value="CNY">CNY</flux:select.option></flux:select>
                    <flux:input wire:model="offlineAmount" type="number" step="0.01" min="0.01" :label="__('settlements.late.detail.payment.amount')" required data-test="late-offline-amount" />
                    @if ($offlineCurrency === 'CNY')
                        <flux:input wire:model="offlineRate" type="number" step="0.000001" min="0.000001" :label="__('settlements.late.detail.payment.exchange_rate')" required />
                    @endif
                    <flux:input wire:model="offlinePayee" :label="__('settlements.late.detail.payment.payee')" required data-test="late-offline-payee" />
                    <flux:input wire:model="offlineEvidence" :label="__('settlements.late.detail.payment.evidence')" required data-test="late-offline-evidence" />
                </div>
                <label class="mt-3 flex items-start gap-2 text-sm"><input type="checkbox" wire:model="offlinePayeeMatches" class="mt-1 rounded border-zinc-300" data-test="late-offline-payee-matches"><span>{{ __('settlements.late.detail.payment.payee_matches_agent') }}</span></label>
                <flux:textarea wire:model="reviewNote" :label="__('settlements.late.detail.review_note')" rows="2" class="mt-3" />
                <flux:button type="submit" variant="primary" class="mt-3" wire:loading.attr="disabled" data-test="late-offline-confirm-button">{{ __('settlements.late.actions.offline_paid') }}</flux:button>
            </form>
        </section>
    @endif

    @if ($case['derived_status'] === 'awaiting_target' && $detail['late_write_enabled'])
        <section class="mt-6 space-y-4 rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900" data-test="late-target-panel">
            <h3 class="font-semibold">{{ __('settlements.late.detail.target_candidates') }}</h3>
            <p class="text-sm text-zinc-500">{{ __('settlements.late.detail.earlier_exists') }}</p>
            @if ($detail['target_candidates'] === [])
                <p class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:bg-amber-950/30 dark:text-amber-100" data-test="late-no-target">{{ __('settlements.late.errors.target_not_available') }}</p>
            @else
                <flux:input wire:model="skipReason" :label="__('settlements.late.detail.skip_reason')" />
                <div class="crm-table-wrap"><table class="crm-table"><thead><tr>
                    <th>{{ __('settlements.late.detail.target') }}</th><th>{{ __('settlements.late.columns.period') }}</th><th>{{ __('settlements.late.detail.status') }}</th><th>₩</th><th></th>
                </tr></thead><tbody>
                    @foreach ($detail['target_candidates'] as $candidate)
                        <tr data-test="late-target-candidate-{{ $candidate['settlement_id'] }}">
                            <td class="font-semibold">#{{ $candidate['settlement_id'] }} @if ($candidate['is_earliest'])<span class="text-xs text-teal-700">{{ __('settlements.late.detail.recommended') }}</span>@endif @if ($candidate['selected'])<span class="text-xs text-teal-700">{{ __('settlements.reconciliation.selected_count', ['count' => 1]) }}</span>@endif</td>
                            <td>{{ $candidate['period_start'] }} ~ {{ $candidate['period_end'] }}</td>
                            <td>{{ __('settlements.settlement_statuses.'.$candidate['status']) }}</td>
                            <td class="tabular-nums">₩{{ number_format($candidate['total_commission_krw']) }}</td>
                            <td class="space-x-2">
                                @if ($detail['can']['post'])
                                    <flux:button type="button" size="sm" variant="ghost" wire:click="selectTarget({{ $candidate['settlement_id'] }})" data-test="late-select-target-{{ $candidate['settlement_id'] }}">{{ __('settlements.late.actions.select_target') }}</flux:button>
                                    <flux:button type="button" size="sm" variant="primary" wire:click="previewPost({{ $candidate['settlement_id'] }})" data-test="late-preview-post-{{ $candidate['settlement_id'] }}">{{ __('settlements.late.actions.preview_post') }}</flux:button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody></table></div>
            @endif
        </section>
    @endif

    @if ($postPreview !== null)
        <section class="mt-6 space-y-4 rounded-2xl border border-amber-300 bg-amber-50 p-5 dark:border-amber-800 dark:bg-amber-950/30" data-test="late-post-preview">
            <h3 class="font-semibold">{{ __('settlements.late.detail.preview_title') }}</h3>
            <p class="text-xs text-zinc-500">{{ __('settlements.reconciliation.confirm.expires_at', ['time' => \Carbon\CarbonImmutable::parse($postPreview['expires_at'])->format('Y-m-d H:i:s')]) }}</p>
            <div class="grid gap-3 text-sm sm:grid-cols-3">
                <div class="rounded-lg bg-white/70 p-3 dark:bg-zinc-900/40"><strong>{{ __('settlements.late.detail.before') }}</strong><br>#{{ $postPreview['target_settlement_id'] }} ₩{{ number_format($postPreview['before']['consumption_krw']) }} / ₩{{ number_format($postPreview['before']['commission_krw']) }} · {{ $postPreview['before']['item_count'] }}</div>
                <div class="rounded-lg bg-white/70 p-3 dark:bg-zinc-900/40"><strong>{{ __('settlements.late.detail.after') }}</strong><br>₩{{ number_format($postPreview['after']['consumption_krw']) }} / ₩{{ number_format($postPreview['after']['commission_krw']) }} · {{ $postPreview['after']['item_count'] }}</div>
                <div class="rounded-lg bg-white/70 p-3 dark:bg-zinc-900/40"><strong>{{ __('settlements.late.detail.delta') }}</strong><br>₩{{ number_format($postPreview['delta']['consumption_krw']) }} / ₩{{ number_format($postPreview['delta']['commission_krw']) }}</div>
            </div>
            <div class="text-sm">
                <strong>{{ __('settlements.late.detail.new_adjustment') }}</strong>：{{ $postPreview['new_adjustment']['key'] }} · {{ $postPreview['new_adjustment']['kind'] }} · ₩{{ number_format($postPreview['new_adjustment']['consumption_delta_krw']) }} / ₩{{ number_format($postPreview['new_adjustment']['commission_delta_krw']) }}
            </div>
            @if ($postPreview['downstream']['carry_exists'])
                <div class="text-sm">{{ __('settlements.late.detail.downstream') }}：₩{{ number_format((int) $postPreview['downstream']['carry_before_krw']) }} → ₩{{ number_format((int) $postPreview['downstream']['carry_after_krw']) }}</div>
            @endif
            <flux:textarea wire:model="postReason" :label="__('settlements.late.detail.reason')" rows="2" required data-test="late-post-reason" />
            <div class="flex gap-2">
                <flux:button type="button" variant="primary" wire:click="confirmPost" wire:loading.attr="disabled" data-test="late-confirm-post">{{ __('settlements.late.actions.post') }}</flux:button>
                <flux:button type="button" variant="ghost" wire:click="cancelPostPreview">{{ __('settlements.reconciliation.confirm.cancel') }}</flux:button>
            </div>
        </section>
    @endif

    @if ($detail['late_write_enabled'] && in_array($case['derived_status'], ['posted_awaiting_review', 'posted_awaiting_payment', 'target_settled'], true) && $detail['can']['reverse'])
        <section class="mt-6 grid gap-5 lg:grid-cols-2" data-test="late-revision-panel">
            <form wire:submit="revise" class="rounded-2xl border border-amber-200 bg-amber-50 p-5 dark:border-amber-900 dark:bg-amber-950/30">
                <h3 class="font-semibold">{{ __('settlements.late.detail.revision_form') }}</h3>
                <p class="mt-1 text-xs text-zinc-500">{{ __('settlements.late.detail.target_locked_hint') }}</p>
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <flux:input wire:model="newConsumption" type="number" min="0" step="1" :label="__('settlements.late.detail.new_consumption')" required />
                    <flux:input wire:model="newCommission" type="number" min="0" step="1" :label="__('settlements.late.detail.new_commission')" required />
                </div>
                <flux:textarea wire:model="revisionReason" :label="__('settlements.late.detail.reason')" rows="2" required class="mt-3" />
                <flux:button type="submit" variant="primary" class="mt-3" wire:loading.attr="disabled" data-test="late-revise-button">{{ __('settlements.late.actions.revise') }}</flux:button>
            </form>
            <form wire:submit="reverse" class="rounded-2xl border border-red-200 bg-red-50 p-5 dark:border-red-900 dark:bg-red-950/30">
                <h3 class="font-semibold">{{ __('settlements.late.actions.reverse') }}</h3>
                <p class="mt-1 text-xs text-zinc-500">{{ __('settlements.late.detail.target_locked_hint') }}</p>
                <flux:textarea wire:model="reverseReason" :label="__('settlements.late.detail.reason')" rows="2" required class="mt-3" />
                <label class="mt-3 flex items-start gap-2 text-sm"><input type="checkbox" wire:model="reverseConfirmed" class="mt-1 rounded border-zinc-300"><span>{{ __('settlements.reconciliation.confirm.explicit_confirm') }}</span></label>
                <flux:button type="submit" variant="danger" class="mt-3" wire:loading.attr="disabled" data-test="late-reverse-button">{{ __('settlements.late.actions.reverse') }}</flux:button>
            </form>
        </section>
    @endif

    <section class="mt-6 rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900" data-test="late-adjustments">
        <h3 class="font-semibold">{{ __('settlements.late.detail.adjustments') }}</h3>
        @if ($detail['adjustments'] === [])
            <p class="mt-2 text-sm text-zinc-500">{{ __('settlements.late.detail.no_adjustments') }}</p>
        @else
            <div class="crm-table-wrap mt-3"><table class="crm-table"><thead><tr>
                <th>#</th><th>Key</th><th>Kind</th><th>{{ __('settlements.late.detail.revision') }}</th><th>{{ __('settlements.late.detail.target') }}</th><th>{{ __('settlements.late.detail.consumption') }}/{{ __('settlements.late.detail.commission') }}</th><th>{{ __('settlements.late.detail.reason') }}</th>
            </tr></thead><tbody>
                @foreach ($detail['adjustments'] as $adjustment)
                    <tr data-test="late-adjustment-{{ $adjustment['id'] }}">
                        <td>#{{ $adjustment['id'] }}</td>
                        <td class="text-xs">{{ $adjustment['key'] }}</td>
                        <td>{{ $adjustment['kind'] }}</td>
                        <td>{{ $adjustment['revision'] }}</td>
                        <td>{{ $adjustment['target_settlement_id'] ? '#'.$adjustment['target_settlement_id'] : '—' }}<div class="text-xs text-zinc-500">{{ $adjustment['eligible_period_start'] }}</div></td>
                        <td class="tabular-nums">₩{{ number_format($adjustment['consumption_delta_krw']) }} / ₩{{ number_format($adjustment['commission_delta_krw']) }}</td>
                        <td>{{ $adjustment['reason'] }}</td>
                    </tr>
                @endforeach
                <tr class="font-semibold"><td colspan="5">{{ __('settlements.late.summary.total') }}</td><td class="tabular-nums">₩{{ number_format($detail['recorded_net']['consumption_krw']) }} / ₩{{ number_format($detail['recorded_net']['commission_krw']) }}</td><td></td></tr>
            </tbody></table></div>
        @endif
    </section>

    <section class="mt-6 rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900" data-test="late-timeline">
        <h3 class="font-semibold">{{ __('settlements.late.detail.timeline') }}</h3>
        @if ($detail['events'] === [])
            <p class="mt-2 text-sm text-zinc-500">{{ __('settlements.late.detail.no_events') }}</p>
        @else
            <div class="crm-table-wrap mt-3"><table class="crm-table"><thead><tr>
                <th>#</th><th>{{ __('settlements.late.detail.status') }}</th><th>{{ __('settlements.late.detail.revision') }}</th><th>{{ __('settlements.late.detail.reason') }}</th><th></th><th></th>
            </tr></thead><tbody>
                @foreach ($detail['events'] as $event)
                    <tr data-test="late-event-{{ $event['id'] }}">
                        <td>#{{ $event['id'] }}</td>
                        <td>{{ __('settlements.late.detail.events.'.$event['event']) }}</td>
                        <td>{{ $event['revision'] ?? '—' }}</td>
                        <td>{{ $event['reason'] ?? '—' }}</td>
                        <td>{{ $event['actor_id'] ? '#'.$event['actor_id'] : '—' }}</td>
                        <td class="text-xs text-zinc-500">{{ $event['created_at'] }}</td>
                    </tr>
                @endforeach
            </tbody></table></div>
        @endif
    </section>
</div>
