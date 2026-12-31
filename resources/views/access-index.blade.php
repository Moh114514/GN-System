<x-layouts::app :title="__('permissions.no_access_title')">
    @php
        $accessContext = app(\App\Modules\Auth\Application\Contracts\AccessContextResolver::class)->current();
    @endphp
    <section class="rounded-2xl border border-zinc-200 bg-white p-8 dark:border-zinc-700 dark:bg-zinc-900">
        <h1 class="text-xl font-semibold">{{ __('permissions.no_access_title') }}</h1>
        <p class="mt-3 text-zinc-600 dark:text-zinc-400">{{ __('permissions.no_access_description') }}</p>
        <div class="mt-6 flex flex-wrap items-center gap-4">
            @if ($accessContext->allows('audit.view'))
                <a href="{{ route('audit-logs.index') }}" class="inline-flex items-center gap-1 font-semibold text-teal-700 hover:underline dark:text-teal-300" data-test="access-audit-logs-link" wire:navigate>
                    {{ __('permissions.audit_logs') }}
                    <flux:icon.arrow-right class="size-4" aria-hidden="true" />
                </a>
            @endif
            <a href="{{ route('profile.edit') }}" class="inline-block text-teal-700 dark:text-teal-300" wire:navigate>{{ __('permissions.account_settings') }}</a>
        </div>
    </section>
</x-layouts::app>
