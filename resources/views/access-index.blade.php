<x-layouts::app :title="__('permissions.no_access_title')">
    <section class="rounded-2xl border border-zinc-200 bg-white p-8 dark:border-zinc-700 dark:bg-zinc-900">
        <h1 class="text-xl font-semibold">{{ __('permissions.no_access_title') }}</h1>
        <p class="mt-3 text-zinc-600 dark:text-zinc-400">{{ __('permissions.no_access_description') }}</p>
        <a href="{{ route('profile.edit') }}" class="mt-6 inline-block text-teal-700 dark:text-teal-300" wire:navigate>{{ __('permissions.account_settings') }}</a>
    </section>
</x-layouts::app>
