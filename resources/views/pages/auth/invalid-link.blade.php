<x-layouts::auth :title="__('auth.invalid_link.title')">
    <div class="flex flex-col gap-6 text-center">
        <x-auth-header :title="__('auth.invalid_link.title')" :description="__('auth.invalid_link.description')" />

        <flux:button :href="route('login')" variant="primary" class="w-full" wire:navigate>
            {{ __('auth.invalid_link.back_to_login') }}
        </flux:button>
    </div>
</x-layouts::auth>
