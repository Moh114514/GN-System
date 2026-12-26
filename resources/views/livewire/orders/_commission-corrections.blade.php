@if (($corrections ?? []) !== [])
    <div class="mt-5 border-t border-zinc-200 pt-4 dark:border-zinc-700">
        <h4 class="text-sm font-semibold">{{ __('orders.detail.correction_history') }}</h4>
        <ol class="mt-3 space-y-3">
            @foreach ($corrections as $correction)
                <li class="rounded-lg bg-zinc-50 p-3 text-sm dark:bg-zinc-800/60">
                    <div class="flex flex-wrap justify-between gap-2"><span>{{ __('orders.detail.correction_period', ['date' => $correction['eligible_period_start']]) }}</span><span>{{ __('orders.detail.correction_delta', ['amount' => number_format($correction['delta_commission_krw'])]) }}</span></div>
                    <p class="mt-1 text-zinc-600 dark:text-zinc-300">{{ $correction['reason'] }}</p>
                    <p class="mt-1 text-xs text-zinc-500">{{ __('orders.detail.correction_actor', ['id' => $correction['actor_id'] ?? __('orders.values.empty')]) }}</p>
                    <p class="mt-1 text-xs text-zinc-500">{{ __('orders.detail.correction_settlement', ['id' => $correction['target_settlement_id'] ?? __('orders.detail.correction_pending')]) }}</p>
                </li>
            @endforeach
        </ol>
    </div>
@endif
