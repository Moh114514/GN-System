@php
    $canViewDashboard = app(\App\Modules\Auth\Application\Contracts\AccessContextResolver::class)->current()->allows('dashboard.view');
@endphp
<div class="relative mb-6 w-full scroll-mt-20 pt-1">
    <x-page-back
        :href="$canViewDashboard ? route('dashboard') : route('access.index')"
        :label="$canViewDashboard ? __('config.settings_heading.back') : __('config.settings_heading.back_to_access')"
        class="mb-4"
    />
    <flux:heading size="xl" level="1">{{ __('config.settings_heading.title') }}</flux:heading>
    <flux:subheading size="lg" class="mb-6">{{ __('config.settings_heading.description') }}</flux:subheading>
    <flux:separator variant="subtle" />
</div>
