<div class="mx-auto max-w-6xl space-y-6">
    <x-page-back :href="$backHref" :label="$backLabel" />

    <section class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-xs font-semibold uppercase tracking-[0.2em] text-teal-600">{{ __('orders.institution_return.eyebrow') }}</p>
                <h1 class="mt-2 text-2xl font-semibold">{{ __('orders.institution_return.title') }}</h1>
                <p class="mt-2 max-w-3xl text-sm text-zinc-500">{{ __('orders.institution_return.description') }}</p>
            </div>
            <span class="crm-pill tone-blue">{{ __('orders.institution_return.version') }}</span>
        </div>
    </section>

    <section class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        <div class="grid gap-5 md:grid-cols-2">
            <flux:select wire:model.live="institutionId" :label="__('orders.fields.institution')" required>
                <flux:select.option value="">{{ __('orders.fields.select') }}</flux:select.option>
                @foreach ($institutions as $institution)
                    <flux:select.option value="{{ $institution['id'] }}">{{ $institution['code'] }} · {{ $institution['name'] }}</flux:select.option>
                @endforeach
            </flux:select>

            <div>
                <flux:input wire:model.live.debounce.300ms="customerSearch" :label="__('orders.institution_return.customer')" :placeholder="__('orders.center.customer_placeholder')" />
                @if ($selectedCustomer)
                    <div class="mt-2 flex items-center justify-between rounded-xl bg-teal-50 px-3 py-2 text-sm dark:bg-teal-950/30">
                        <span>{{ $selectedCustomer['code'] }} · {{ $selectedCustomer['name'] }}</span>
                        @if ($hasPendingUploads)
                            <flux:button wire:click="clearCustomer" :wire:confirm="__('orders.institution_return.switch_clears_uploads_confirm')" variant="ghost" size="sm">{{ __('orders.center.reselect_customer') }}</flux:button>
                        @else
                            <flux:button wire:click="clearCustomer" variant="ghost" size="sm">{{ __('orders.center.reselect_customer') }}</flux:button>
                        @endif
                    </div>
                @elseif ($customerCandidates !== [])
                    <div class="mt-2 divide-y divide-zinc-200 rounded-xl border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                        @foreach ($customerCandidates as $customer)
                            <button type="button" wire:click="selectCustomer({{ $customer['id'] }})" class="block w-full px-3 py-2 text-left text-sm hover:bg-zinc-50 dark:hover:bg-zinc-800">
                                <span class="font-medium">{{ $customer['name'] }}</span>
                                <span class="ml-2 text-xs text-zinc-500">{{ $customer['code'] }}</span>
                            </button>
                        @endforeach
                    </div>
                @endif
                @error('customerId') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
        </div>

        @php
            $canDownloadTemplate = (bool) ($capabilities['can_download_template'] ?? false);
            $canUploadEvidence = (bool) ($capabilities['can_upload_evidence'] ?? false);
            $canProcessReturn = (bool) ($capabilities['can_process_return'] ?? false);
            $canUploadEvidenceInputs = $canUploadEvidence && $canProcessReturn;
        @endphp

        @if (! $canDownloadTemplate)
            <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200" data-test="missing-template-permission-notice">
                {{ __('orders.registration.missing_template_permission') }}
            </div>
        @endif

        <div class="mt-6 flex flex-wrap items-center gap-3">
            <span class="{{ $canDownloadTemplate ? '' : 'cursor-not-allowed opacity-50' }}">
                <flux:button wire:click="downloadTemplate" variant="ghost" icon="arrow-down-tray" :disabled="! $canDownloadTemplate" data-test="institution-return-download-template">{{ __('orders.institution_return.download_template') }}</flux:button>
            </span>
            <span class="text-xs text-zinc-500">{{ __('orders.institution_return.download_hint') }}</span>
        </div>
    </section>

    <form wire:submit="uploadReturn" class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
        <h2 class="text-lg font-semibold">{{ __('orders.institution_return.upload_title') }}</h2>
        <p class="mt-1 text-sm text-zinc-500">{{ __('orders.institution_return.upload_description') }}</p>
        @if (! $canUploadEvidence)
            <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200" data-test="missing-evidence-permission-notice">
                {{ __('orders.registration.missing_evidence_permission') }}
            </div>
        @endif
        @if (! $canProcessReturn)
            <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200" data-test="missing-return-permission-notice">
                {{ __('orders.registration.missing_return_permission') }}
            </div>
        @endif
        @if ($uploadsClearedNotice)
            <p class="mt-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-100" data-test="institution-return-uploads-cleared-notice">{{ __('orders.institution_return.uploads_cleared_notice') }}</p>
        @endif
        <div wire:key="institution-return-uploads-{{ $uploadResetKey }}">
            <div class="mt-5 max-w-xl">
                <flux:input type="file" wire:model="upload" accept=".xlsx,.xlsm,.xls" :label="__('orders.institution_return.file')" :disabled="! $canProcessReturn" required />
            </div>
            <p class="mt-5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-100" data-test="institution-return-evidence-hint">{{ __('orders.institution_return.evidence_hint') }}</p>
            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <div>
                    <flux:input type="file" wire:model="communicationScreenshots" accept=".jpg,.jpeg,.png,.webp,.pdf" multiple :label="__('orders.registration.communication_screenshot')" :disabled="! $canUploadEvidenceInputs" />
                    @error('communicationScreenshots') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    @error('communicationScreenshots.*') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <flux:input type="file" wire:model="settlementReceipts" accept=".jpg,.jpeg,.png,.webp,.pdf" multiple :label="__('orders.registration.settlement_receipt')" :disabled="! $canUploadEvidenceInputs" />
                    @error('settlementReceipts') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    @error('settlementReceipts.*') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>
        </div>
        <div class="mt-5 flex justify-end">
            <flux:button type="submit" variant="primary" :disabled="! $canProcessReturn" data-test="institution-return-submit">{{ __('orders.institution_return.submit') }}</flux:button>
        </div>
    </form>

    <p class="text-xs text-zinc-500">{{ __('orders.institution_return.security_hint') }}</p>
</div>
