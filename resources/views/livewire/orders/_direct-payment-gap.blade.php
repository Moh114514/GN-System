@php
    $gapContext = $context ?? null;
@endphp
<div class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700 dark:border-slate-700 dark:bg-slate-900/40 dark:text-slate-300" data-test="direct-payment-gap-hint"@if ($gapContext !== null) data-payment-gap-context="{{ $gapContext }}"@endif>
    <p class="font-medium">{{ __($titleKey) }}</p>
    <p class="mt-1">{{ __($hintKey) }}</p>
</div>
