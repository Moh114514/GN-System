<div wire:key="customer-order-registration-{{ $customerId }}">
    <flux:modal name="customer-order-registration" class="max-w-3xl" @close="resetRegistration">
        @if ($status === 'success' && $successResult)
            <div class="space-y-6">
                <div>
                    <div class="flex items-center gap-2 text-teal-700 dark:text-teal-300">
                        <span class="inline-flex h-8 w-8 items-center justify-center rounded-full bg-teal-100 text-lg dark:bg-teal-950/50">✓</span>
                        <flux:heading size="lg">{{ __('orders.registration.success_title') }}</flux:heading>
                    </div>
                    <flux:subheading class="mt-2">{{ __('orders.registration.success_description') }}</flux:subheading>
                </div>

                <dl class="grid gap-4 rounded-2xl bg-zinc-50 p-5 sm:grid-cols-2 dark:bg-zinc-800/60">
                    <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.order') }}</dt><dd class="mt-1 font-semibold">#{{ $successResult['id'] }} <span class="crm-pill tone-green ml-2">{{ __('orders.statuses.completed') }}</span></dd></div>
                    <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.treatment_project') }}</dt><dd class="mt-1 font-medium">{{ $successResult['project_name'] }}</dd></div>
                    <div><dt class="text-xs text-zinc-500">{{ __('orders.registration.item_count') }}</dt><dd class="mt-1 font-medium">{{ $successResult['item_count'] }}</dd></div>
                    <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.institution') }}</dt><dd class="mt-1 font-medium">{{ $successResult['institution'] }}</dd></div>
                    <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.occurred_on') }}</dt><dd class="mt-1 font-medium">{{ $successResult['occurred_on'] ?: __('orders.values.empty') }}</dd></div>
                    <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.transaction_amount') }}</dt><dd class="mt-1 font-medium">₩ {{ number_format((int) $successResult['amount_krw']) }}</dd></div>
                </dl>

                <div class="flex justify-end">
                    <flux:modal.close>
                        <flux:button wire:click="completeRegistration" variant="primary">{{ __('orders.registration.done') }}</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        @else
            <form wire:submit="registerOrder" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('orders.registration.title') }}</flux:heading>
                    <flux:subheading class="mt-2">{{ __('orders.registration.description') }}</flux:subheading>
                </div>

                <section class="rounded-2xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <h3 class="text-sm font-semibold">{{ __('orders.registration.customer_context') }}</h3>
                    <dl class="mt-4 grid gap-4 sm:grid-cols-2">
                        <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.customer') }}</dt><dd class="mt-1 font-semibold">{{ $context['customer']['name'] }} · {{ $context['customer']['code'] }}</dd></div>
                        <div><dt class="text-xs text-zinc-500">{{ __('customers.detail.profile.agent') }}</dt><dd class="mt-1 font-medium">{{ $context['agent']['name'] ?? __('customers.fallback.unknown_agent') }}</dd></div>
                        <div><dt class="text-xs text-zinc-500">{{ __('orders.registration.status') }}</dt><dd class="mt-1 font-medium">{{ $context['customer']['current_status'] ?: __('customers.fallback.unset') }}</dd></div>
                        <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.occurred_on') }}</dt><dd class="mt-1 font-medium">{{ $context['visit_arrived_at'] ? \Illuminate\Support\Carbon::parse($context['visit_arrived_at'])->format('Y-m-d') : __('customers.fallback.unset') }}</dd></div>
                    </dl>
                </section>

                @if (! ($context['can_register'] ?? false))
                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200">
                        {{ __('orders.errors.customer_not_arrived') }}
                    </div>
                @endif
                @if ($status === 'draft_saved')
                    <p class="text-sm text-teal-700 dark:text-teal-300">{{ __('orders.registration.draft_saved') }}</p>
                @endif

                <section class="space-y-4 rounded-2xl border border-teal-200 bg-teal-50/50 p-4 dark:border-teal-900/60 dark:bg-teal-950/20">
                    <div>
                        <div>
                            <h3 class="text-sm font-semibold">{{ __('orders.registration.manual_title') }}</h3>
                            <p class="mt-1 text-xs text-zinc-500">{{ __('orders.registration.manual_description') }}</p>
                        </div>
                    </div>

                    @if ($context['institution_locked'] ?? false)
                        <div class="rounded-xl bg-white px-4 py-3 text-sm dark:bg-zinc-900">
                            <span class="font-medium">{{ $context['institution']['name'] }}</span>
                            <span class="ml-2 text-xs text-zinc-500">{{ $context['institution']['code'] }}</span>
                        </div>
                    @else
                        <flux:select wire:model.live="institutionId" :label="__('orders.fields.institution')" required>
                            <flux:select.option value="">{{ __('orders.fields.select') }}</flux:select.option>
                            @foreach ($context['institutions'] as $institution)
                                <flux:select.option value="{{ $institution['id'] }}">{{ $institution['code'] }} · {{ $institution['name'] }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                    @error('institutionId') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                    @if ($commissionPreviewError)
                        <div class="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900/60 dark:bg-red-950/30 dark:text-red-300">{{ $commissionPreviewError }}</div>
                    @elseif ($commissionPreview)
                        <div class="rounded-xl border border-teal-200 bg-white p-3 text-sm dark:border-teal-900/60 dark:bg-zinc-900">
                            <span class="font-medium">{{ __('orders.registration.commission_ready') }}</span>
                            @if ($commissionPreview['source_type'] === 'agent')
                                <span class="ml-2">{{ $commissionPreview['agent_name'] }} · {{ $commissionPreview['grade_name'] }}</span>
                            @else
                                <span class="ml-2">{{ __('orders.sources.direct') }}</span>
                            @endif
                            <span class="ml-2">{{ number_format($commissionPreview['rate_bps'] / 100, 2) }}%</span>
                            <span class="ml-2 text-zinc-500">{{ __('orders.registration.commission_effective_month', ['month' => substr($commissionPreview['effective_month'], 0, 7)]) }}</span>
                        </div>
                    @endif

                    <div class="space-y-3">
                        @foreach ($items as $index => $item)
                            <div class="grid gap-3 sm:grid-cols-[minmax(0,1fr)_12rem_auto] sm:items-end">
                                <flux:input wire:model="items.{{ $index }}.project_name" :label="__('orders.fields.project_name')" required />
                                <flux:input wire:model="items.{{ $index }}.amount_krw" type="number" min="1" step="1" :label="__('orders.fields.amount')" required />
                                @if (count($items) > 1)
                                    <flux:button type="button" wire:click="removeItem({{ $index }})" variant="ghost" size="sm">{{ __('orders.registration.remove_item') }}</flux:button>
                                @endif
                            </div>
                            @error("items.{$index}.project_name") <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                            @error("items.{$index}.amount_krw") <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                        @endforeach
                        <flux:button type="button" wire:click="addItem" variant="ghost" icon="plus">{{ __('orders.registration.add_item') }}</flux:button>
                    </div>
                </section>

                @php
                    $canRegisterStatus = (bool) ($context['can_register'] ?? false);
                    $canCreateOrder = (bool) ($capabilities['can_create_order'] ?? false);
                    $canDownloadTemplate = $canRegisterStatus && $canCreateOrder && (bool) ($capabilities['can_download_template'] ?? false);
                    $canUploadEvidenceNow = $canRegisterStatus && $canCreateOrder && $canUploadEvidence;
                    $canSubmitManualOrder = $canUploadEvidenceNow;
                    $canSubmitReturnUpload = $canRegisterStatus && $canUploadInstitutionReturn;
                @endphp

                <section class="space-y-4">
                    <div>
                        <h3 class="text-sm font-semibold">{{ __('orders.registration.evidence_title') }}</h3>
                        <p class="mt-1 text-xs text-zinc-500">{{ __('orders.registration.evidence_description') }}</p>
                    </div>
                    @if ($canRegisterStatus && ! $canUploadEvidence)
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200" data-test="missing-evidence-permission-notice">
                            {{ __('orders.registration.missing_evidence_permission') }}
                        </div>
                    @endif
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <flux:input type="file" wire:model="communicationScreenshots" accept=".jpg,.jpeg,.png,.webp,.pdf" multiple :label="__('orders.registration.communication_screenshot')" :disabled="! $canUploadEvidenceNow" />
                            @error('communicationScreenshots') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                            @error('communicationScreenshots.*') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <flux:input type="file" wire:model="settlementReceipts" accept=".jpg,.jpeg,.png,.webp,.pdf" multiple :label="__('orders.registration.settlement_receipt')" :disabled="! $canUploadEvidenceNow" />
                            @error('settlementReceipts') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                            @error('settlementReceipts.*') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    @if ($status === 'error' && $errorMessage)
                        <p class="text-sm text-red-600">{{ $errorMessage }}</p>
                    @endif
                </section>

                <section class="space-y-3 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                    <div>
                        <h3 class="text-sm font-semibold">{{ __('orders.registration.excel_title') }}</h3>
                        <p class="mt-1 text-xs text-zinc-500">{{ __('orders.registration.excel_description') }}</p>
                    </div>
                    @if ($canRegisterStatus && ! ($capabilities['can_download_template'] ?? false))
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200" data-test="missing-template-permission-notice">
                            {{ __('orders.registration.missing_template_permission') }}
                        </div>
                    @endif
                    @if ($canRegisterStatus && ! $canUploadInstitutionReturn)
                        <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200" data-test="missing-return-permission-notice">
                            {{ __('orders.registration.missing_return_permission') }}
                        </div>
                    @endif
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="{{ $canDownloadTemplate ? '' : 'cursor-not-allowed opacity-50' }}">
                            <flux:button type="button" wire:click="downloadTemplate" variant="ghost" icon="arrow-down-tray" :disabled="! $canDownloadTemplate" data-test="download-template-button">{{ __('orders.registration.download_template') }}</flux:button>
                        </span>
                        @if (! $canRegisterStatus)
                            <span class="text-xs text-zinc-400 dark:text-zinc-500">{{ __('orders.registration.unavailable_hint') }}</span>
                        @endif
                        <span class="text-xs text-zinc-500">{{ __('orders.registration.download_hint') }}</span>
                    </div>
                    <label class="flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-zinc-300 px-6 py-6 text-center transition dark:border-zinc-600 {{ $canSubmitReturnUpload ? 'cursor-pointer hover:border-teal-500 hover:bg-teal-50/50 dark:hover:bg-teal-950/20' : 'cursor-not-allowed opacity-50' }}">
                        <span class="text-sm font-medium">{{ __('orders.registration.drop_file') }}</span>
                        <span class="mt-1 text-xs text-zinc-500">.xlsx / .xlsm / .xls · {{ __('orders.registration.max_file') }}</span>
                        <input type="file" wire:model="upload" accept=".xlsx,.xlsm,.xls" class="sr-only" @disabled(! $canSubmitReturnUpload) />
                    </label>
                    @if ($upload)
                        <p class="text-sm text-zinc-600 dark:text-zinc-300">{{ $upload->getClientOriginalName() }}</p>
                    @endif
                    @error('upload') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                    <div class="flex justify-end">
                        <flux:button type="button" wire:click="uploadReturn" variant="ghost" :disabled="! $canSubmitReturnUpload" wire:loading.attr="disabled" data-test="upload-return-submit">{{ __('orders.registration.upload_submit') }}</flux:button>
                    </div>
                </section>

                <div class="flex justify-end gap-2">
                    @if ($canManageDrafts)
                        <flux:button type="button" wire:click="saveDraft" variant="ghost" wire:loading.attr="disabled">{{ __('orders.registration.save_draft') }}</flux:button>
                    @endif
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost">{{ __('orders.registration.cancel') }}</flux:button>
                    </flux:modal.close>
                    <div class="flex flex-col items-end gap-1">
                        <span class="{{ $canSubmitManualOrder ? '' : 'cursor-not-allowed opacity-50' }}">
                            <flux:button type="submit" variant="primary" :disabled="! $canSubmitManualOrder" wire:loading.attr="disabled">{{ __('orders.registration.confirm') }}</flux:button>
                        </span>
                        @if (! $canRegisterStatus)
                            <span class="text-xs text-zinc-400 dark:text-zinc-500">{{ __('orders.registration.unavailable_hint') }}</span>
                        @endif
                    </div>
                </div>
            </form>
        @endif
    </flux:modal>
</div>
