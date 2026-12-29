<div>
    <x-page-back :href="route('orders.index')" :label="__('orders.detail.back')" class="mb-4" />

    <section class="crm-section-header mb-6 flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between" data-test="order-header">
        <div class="min-w-0 flex-1">
            <p class="text-xs font-medium text-zinc-400">{{ __('orders.detail.eyebrow', ['id' => $order['id']]) }}</p>
            <div class="mt-1 flex flex-wrap items-center gap-2">
                <h2 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-zinc-50">{{ $order['project_name'] }}</h2>
                <span class="crm-pill {{ $deleted ? 'tone-red' : $statusTone }}" data-test="order-status-badge" data-status="{{ $deleted ? 'deleted' : $status }}">{{ $deleted ? __('orders.detail.deleted') : $statusLabel }}</span>
                @if ($deleted)
                    <span class="crm-pill {{ $statusTone }}" data-test="original-status-badge" data-status="{{ $status }}">{{ __('orders.detail.original_status', ['status' => $statusLabel]) }}</span>
                @else
                    @if ($settlementLabel !== '')
                        <span class="crm-pill {{ $settlementTone }}" data-test="settlement-badge" data-settlement-state="{{ $settlementKey }}">{{ $settlementLabel }}@if ($settlementDetail !== '')<span class="ml-1 opacity-80">· {{ $settlementDetail }}</span>@endif</span>
                    @endif
                    <span class="crm-pill {{ $locked ? 'tone-red' : 'tone-gray' }}" data-test="lock-badge" data-locked="{{ $locked ? '1' : '0' }}">{{ $locked ? __('orders.detail.lock_badge_locked') : __('orders.detail.lock_badge_unlocked') }}</span>
                @endif
            </div>
            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('orders.detail.description') }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2 lg:shrink-0" data-test="order-header-actions">
            @if ($canEdit)
                <flux:button href="{{ route('orders.edit', $order['id']) }}" wire:navigate variant="ghost" icon="pencil-square" data-test="edit-order-action">{{ __('orders.detail.edit_completed') }}</flux:button>
            @endif
            @if ($canChangeStatus)
                <flux:button type="button" wire:click="openStatusModal" variant="primary" icon="arrow-path" data-test="change-status-action">{{ __('orders.detail.change_status_action') }}</flux:button>
            @endif
            @if ($moreMenuVisible)
                <flux:dropdown position="bottom" align="end">
                    <flux:button type="button" variant="ghost" icon:trailing="chevron-down" data-test="order-more-actions">{{ __('orders.detail.more_actions') }}</flux:button>
                    <flux:menu data-test="order-more-menu">
                        @if ($deleteVisible)
                            <flux:menu.item wire:click="openDeleteModal" icon="trash" variant="danger" data-test="delete-order-trigger">{{ $deleteActionLabel }}</flux:menu.item>
                        @endif
                        @if ($canRestore)
                            <flux:menu.item wire:click="restoreOrder" icon="arrow-uturn-left" data-test="restore-order-action">{{ __('orders.actions.restore') }}</flux:menu.item>
                        @endif
                        @if ($restoreOriginalVisible)
                            <flux:menu.item wire:click="openRestoreModal" icon="arrow-path" data-test="restore-original-trigger">{{ __('orders.actions.restore_completion') }}</flux:menu.item>
                        @endif
                    </flux:menu>
                </flux:dropdown>
            @endif
        </div>
    </section>

    @if (! empty($stalePage))
        <div class="mb-6 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200" data-test="state-changed-notice">{{ __('orders.detail.state_changed_refresh_required') }}</div>
    @endif

    @if ($locked)
        <div class="mb-6 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200" data-test="lock-reasons">
            <p class="font-medium">{{ __('orders.detail.lock_reasons_title') }}</p>
            <ul class="mt-2 list-disc space-y-1 pl-5">
                @foreach ($lockReasons as $reasonLine)
                    <li data-test="lock-reason">{{ $reasonLine }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($deleted)
        <div class="mb-6 rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-sm dark:border-zinc-700 dark:bg-zinc-800/50" data-test="deleted-info">
            <div class="flex flex-wrap items-center gap-x-6 gap-y-2">
                <p><span class="text-zinc-500">{{ __('orders.detail.deletion_reason_label') }}</span> <span class="font-medium">{{ $order['deletion_reason'] ?: __('orders.detail.no_reason') }}</span></p>
                <p><span class="text-zinc-500">{{ __('orders.detail.deleted_at_label') }}</span> <span class="font-medium tabular-nums">{{ $order['deleted_at'] ?: __('orders.values.empty') }}</span></p>
            </div>
            <p class="mt-2 text-xs text-zinc-500">{{ __('orders.detail.deleted_actions_hint') }}</p>
        </div>
    @endif

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1.35fr)_minmax(18rem,0.65fr)]">
        <div class="space-y-6">
            <section class="crm-card" data-test="order-info">
                <div>
                    <h3 class="font-semibold">{{ __('orders.detail.order_info') }}</h3>
                    <p class="mt-1 text-sm text-zinc-500">{{ __('orders.detail.order_info_description') }}</p>
                </div>
                <dl class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <dt class="text-xs text-zinc-500">{{ __('orders.fields.customer') }}</dt>
                        <dd class="mt-1 font-semibold"><a class="text-teal-700 hover:underline dark:text-teal-300" href="{{ route('customers.show', $order['customer']['id']) }}" wire:navigate>{{ $order['customer']['name'] }}</a><span class="ml-1 text-xs font-normal text-zinc-500">{{ $order['customer']['code'] }}</span></dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="text-xs text-zinc-500">{{ __('orders.fields.institution') }}</dt>
                        <dd class="mt-1 break-words font-medium">{{ $order['institution']['name'] ?? __('orders.values.unknown_institution') }}</dd>
                        <dd class="mt-1 break-words text-xs font-medium text-zinc-600 dark:text-zinc-300">
                            @if (($order['source_type'] ?? '') === 'direct')
                                {{ __('orders.sources.direct') }}{{ $order['customer']['direct_channel_name'] ? ' · '.$order['customer']['direct_channel_name'] : '' }}
                            @else
                                {{ __('orders.sources.agent') }} · {{ $order['agent']['name'] ?? __('orders.values.unknown_agent') }}
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-xs text-zinc-500">{{ __('orders.fields.occurred_on') }}</dt>
                        <dd class="mt-1 tabular-nums" data-test="order-occurred-on">{{ $order['occurred_on'] ?? __('orders.values.empty') }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-zinc-500">{{ __('orders.fields.transaction_amount') }}</dt>
                        <dd class="mt-1 font-semibold tabular-nums" data-test="order-amount">₩ {{ number_format((int) $order['amount_krw']) }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-zinc-500">{{ __('orders.fields.owner') }}</dt>
                        <dd class="mt-1 font-medium">{{ $ownerLabel }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-zinc-500">{{ __('orders.fields.created_at') }}</dt>
                        <dd class="mt-1 tabular-nums">{{ $order['created_at'] ?? __('orders.values.empty') }}</dd>
                    </div>
                    <div data-test="order-completed-at">
                        <dt class="text-xs text-zinc-500">{{ __('orders.detail.completed_time') }}</dt>
                        <dd class="mt-1 tabular-nums">
                            @if (($order['completed_at'] ?? null) !== null && $order['completed_at'] !== '')
                                {{ $order['completed_at'] }}
                                <span class="crm-pill tone-gray ml-1" data-test="completion-precision">{{ $precisionLabel }}</span>
                            @else
                                {{ __('orders.values.empty') }}
                            @endif
                        </dd>
                    </div>
                    @if ($order['settlement_date'])
                        <div>
                            <dt class="text-xs text-zinc-500 dark:text-zinc-300">{{ $order['settlement_date']['state'] === 'expected' ? __('orders.fields.expected_settlement_date') : __('orders.fields.settlement_date') }}</dt>
                            <dd class="mt-1 font-medium tabular-nums text-red-600 dark:text-red-400">{{ $order['settlement_date']['date'] ?? __('orders.fields.unverified_settlement_date') }}</dd>
                        </div>
                    @endif
                    <div>
                        <dt class="text-xs text-zinc-500">{{ __('orders.fields.translation') }}</dt>
                        <dd class="mt-1">{{ $order['translator_name'] ?: __('orders.values.empty') }}{{ $order['translator_language'] ? ' · '.$order['translator_language'] : '' }}</dd>
                    </div>
                    <div class="sm:col-span-2 lg:col-span-3">
                        <dt class="text-xs text-zinc-500">{{ __('orders.fields.notes') }}</dt>
                        <dd class="mt-1 whitespace-pre-wrap">{{ $order['notes'] ?: __('orders.values.empty') }}</dd>
                    </div>
                </dl>
            </section>

            <section class="crm-card" data-test="order-items">
                <div>
                    <h3 class="font-semibold">{{ __('orders.detail.order_items') }}</h3>
                    <p class="mt-1 text-sm text-zinc-500">{{ __('orders.detail.order_items_description') }}</p>
                </div>
                @if ($items !== [])
                    <div class="crm-table-wrap mt-4">
                        <table class="crm-table">
                            <thead>
                                <tr>
                                    <th>{{ __('orders.detail.item_project') }}</th>
                                    <th>{{ __('orders.detail.item_specification') }}</th>
                                    <th class="text-right">{{ __('orders.detail.item_quantity') }}</th>
                                    <th class="text-right">{{ __('orders.detail.item_unit_price') }}</th>
                                    <th class="text-right">{{ __('orders.detail.item_amount') }}</th>
                                    <th>{{ __('orders.detail.item_notes') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($items as $item)
                                    <tr data-test="order-item-row">
                                        <td class="font-medium">{{ $item['project_name'] ?? __('orders.values.empty') }}</td>
                                        <td>{{ ($item['specification'] ?? null) ?: __('orders.values.empty') }}</td>
                                        <td class="text-right tabular-nums">{{ $item['quantity'] ?? '' }}</td>
                                        <td class="text-right tabular-nums">₩ {{ number_format((int) ($item['unit_price_krw'] ?? 0)) }}</td>
                                        <td class="text-right tabular-nums">₩ {{ number_format((int) ($item['amount_krw'] ?? 0)) }}</td>
                                        <td>{{ ($item['notes'] ?? null) ?: __('orders.values.empty') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td colspan="4" class="text-right font-medium">{{ __('orders.detail.items_total') }}</td>
                                    <td class="text-right font-semibold tabular-nums">₩ {{ number_format((int) $order['amount_krw']) }}</td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @else
                    <p class="mt-4 text-sm text-zinc-500">{{ __('orders.detail.no_items') }}</p>
                @endif
            </section>

            @if ($status === 'completed' && ! $deleted && ($order['source_type'] ?? '') === 'agent')
                <section class="crm-card" data-test="agent-commission-card">
                    <h3 class="font-semibold">{{ __('orders.detail.promotion_and_settlement') }}</h3>
                    @if (($financial['commission'] ?? null) !== null)
                        <dl class="mt-4 grid gap-4 sm:grid-cols-3">
                            <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.promotion_fee') }}</dt><dd class="mt-1 font-semibold tabular-nums">₩ {{ number_format((int) $financial['commission']['amount_krw']) }}</dd></div>
                            <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.commission_rate') }}</dt><dd class="mt-1 tabular-nums">{{ number_format(((int) $financial['commission']['rate_bps']) / 100, 2) }}%</dd></div>
                            <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.settlement_status') }}</dt><dd class="mt-1">{{ $settlementLabel !== '' ? $settlementLabel : __('orders.detail.settlement_pending') }}</dd></div>
                        </dl>
                        <p class="mt-4 text-xs text-zinc-500">{{ __('orders.detail.promotion_snapshot_description') }}</p>
                        @include('livewire.orders._commission-corrections', ['corrections' => $corrections])
                        @if (($financial['late_cases'] ?? []) !== [])
                            <div class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-100" data-test="late-case-notice">
                                <h4 class="font-semibold">{{ __('orders.detail.late_case_notice_title') }}</h4>
                                <ul class="mt-2 space-y-1">
                                    @foreach ($financial['late_cases'] as $lateCase)
                                        <li data-test="late-case-item">
                                            <a class="font-semibold underline" href="{{ route('settlements.late.show', $lateCase['id']) }}" wire:navigate>#{{ $lateCase['id'] }}</a>
                                            · <span data-test="late-case-progress">{{ ($lateCase['posting_progress'] ?? null) !== null ? __($lateCase['posting_progress']['label_key']) : __('settlements.late.statuses.'.$lateCase['derived_status']) }}</span>
                                            · ₩{{ number_format((int) $lateCase['confirmed_commission_krw']) }}
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    @else
                        <p class="mt-4 text-sm text-zinc-500">{{ __('orders.detail.no_promotion_snapshot') }}</p>
                    @endif
                </section>
            @endif

            <section class="crm-card" data-test="related-reminders">
                <h3 class="font-semibold">{{ __('orders.detail.related_reminders') }}</h3>
                @forelse (($order['reminders'] ?? []) as $reminder)
                    @php
                        $reminderStatus = (string) ($reminder['status'] ?? '');
                        $reminderKey = 'reminders.statuses.'.$reminderStatus;
                        if ($reminderStatus !== '' && \Illuminate\Support\Facades\Lang::has($reminderKey)) {
                            $reminderLabel = __($reminderKey);
                        } elseif (\Illuminate\Support\Facades\Lang::has('reminders.statuses.unknown')) {
                            $reminderLabel = __('reminders.statuses.unknown', ['status' => $reminderStatus]);
                        } else {
                            $reminderLabel = __('orders.detail.reminder_unknown_status', ['status' => $reminderStatus]);
                        }
                        $reminderTone = match ($reminderStatus) {
                            'completed' => 'tone-green',
                            'cancelled' => 'tone-red',
                            'pending' => 'tone-amber',
                            'snoozed', 'transferred' => 'tone-blue',
                            'overdue' => 'tone-red',
                            default => 'tone-gray',
                        };
                    @endphp
                    <div class="mt-4 flex flex-wrap items-start justify-between gap-3 border-b border-zinc-100 pb-3 last:border-0 last:pb-0 dark:border-zinc-800" wire:key="order-reminder-{{ $reminder['id'] ?? $loop->index }}">
                        <div><p class="font-medium">{{ $reminder['title'] }}</p><p class="mt-1 text-sm text-zinc-500">{{ $reminder['due_at'] }} · {{ $reminder['notes'] ?: __('orders.values.no_note') }}</p></div>
                        <span class="crm-pill {{ $reminderTone }}" data-test="reminder-status" data-reminder-status="{{ $reminderStatus }}">{{ $reminderLabel }}</span>
                    </div>
                @empty
                    <p class="mt-4 text-sm text-zinc-500">{{ __('orders.detail.no_reminders') }}</p>
                @endforelse
            </section>

            @if (($order['evidence'] ?? []) !== [])
                <section class="crm-card" data-test="order-evidence">
                    <h3 class="font-semibold">{{ __('orders.registration.evidence') }}</h3>
                    <div class="mt-4 space-y-3">
                        @foreach ($order['evidence'] as $evidence)
                            <a class="flex items-center justify-between gap-3 rounded-xl bg-zinc-50 px-3 py-2 text-sm text-teal-700 hover:underline dark:bg-zinc-800/60 dark:text-teal-300" href="{{ route('orders.evidence.download', $evidence['id']) }}">
                                <span>{{ $evidence['original_name'] }}</span>
                                <span class="text-xs text-zinc-500">{{ $evidence['type'] === 'communication_screenshot' ? __('orders.registration.communication_screenshot') : __('orders.registration.settlement_receipt') }}</span>
                            </a>
                        @endforeach
                    </div>
                </section>
            @elseif ($evidenceCount > 0)
                <section class="crm-card" data-test="order-evidence">
                    <h3 class="font-semibold">{{ __('orders.registration.evidence') }}</h3>
                    <p class="mt-3 text-sm text-zinc-500">{{ __('orders.detail.evidence_hidden', ['count' => $evidenceCount]) }}</p>
                </section>
            @endif
        </div>

        <aside class="space-y-6">
            @if (! $deleted && $status === 'cancelled')
                <section class="rounded-2xl border border-zinc-200 bg-zinc-50 p-5 dark:border-zinc-700 dark:bg-zinc-800/50" data-test="cancel-info">
                    <h3 class="font-semibold">{{ __('orders.detail.cancel_info') }}</h3>
                    <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">{{ $order['cancellation_reason'] ?: __('orders.detail.no_reason') }}</p>
                    @if ($order['cancelled_at'] ?? null)
                        <p class="mt-1 text-xs tabular-nums text-zinc-500">{{ $order['cancelled_at'] }}</p>
                    @endif
                </section>
            @endif

            <section class="crm-card" data-test="order-audit">
                <h3 class="font-semibold">{{ __('orders.detail.audit') }}</h3>
                <div class="mt-4 space-y-4">
                    @forelse (($order['audit'] ?? []) as $entry)
                        @php $auditReason = trim((string) ($entry['properties']['reason'] ?? '')); @endphp
                        <div class="border-l-2 border-teal-200 pl-3 dark:border-teal-800"><p class="font-medium">{{ $entry['description'] }}</p><p class="mt-1 text-xs text-zinc-500">{{ $entry['occurred_at'] }} · {{ __('orders.values.system') }} #{{ $entry['causer_id'] ?? '' }}</p>@if ($auditReason !== '')<p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ __('orders.detail.audit_reason', ['reason' => $auditReason]) }}</p>@endif</div>
                    @empty
                        <p class="text-sm text-zinc-500">{{ __('orders.detail.no_audit') }}</p>
                    @endforelse
                </div>
            </section>
        </aside>
    </div>

    {{-- Unified status transition modal: body only renders after opening or selecting a target. --}}
    @if (! $deleted)
        <flux:modal name="order-status-modal" class="max-w-3xl" @close="resetStatusForm">
            @if ($statusBodyVisible)
                <div class="space-y-5" data-test="order-status-modal">
                    <div>
                        <flux:heading size="lg">{{ __('orders.detail.status_panel_title') }}</flux:heading>
                        <flux:subheading class="mt-2">{{ __('orders.detail.status_modal_description') }}</flux:subheading>
                    </div>

                    <div class="flex flex-wrap items-center gap-2" data-test="status-current">
                        <span class="crm-pill {{ $statusTone }}">{{ __('orders.detail.status_current', ['status' => $statusLabel]) }}</span>
                    </div>

                    @if ($errors->has('targetStatus') && $statusTarget === null)
                        <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/30 dark:text-red-300" data-test="status-target-error">{{ $errors->first('targetStatus') }}</div>
                    @endif

                    @if ($statusLocked)
                        <div class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200" data-test="status-modal-locked">
                            <p class="font-medium">{{ __('orders.detail.status_locked_title') }}</p>
                            <ul class="mt-2 list-disc space-y-1 pl-5">
                                @foreach ($lockReasons as $reasonLine)
                                    <li>{{ $reasonLine }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @elseif ($statusTarget === null)
                        @if ($statusTargetCards !== [])
                            <section data-test="status-target-picker">
                                <p class="text-sm text-zinc-500">{{ __('orders.detail.status_target_picker_hint') }}</p>
                                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                    @foreach ($statusTargetCards as $card)
                                        <button type="button" wire:click="selectTargetStatus('{{ $card['status'] }}')" class="flex items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-white px-4 py-3 text-left transition hover:border-teal-400 hover:bg-teal-50/50 dark:border-zinc-700 dark:bg-zinc-900/40 dark:hover:border-teal-700" data-test="status-target-option" data-status="{{ $card['status'] }}">
                                            <span>
                                                <span class="block text-sm font-semibold">{{ $card['label'] }}</span>
                                                <span class="mt-1 block text-xs text-zinc-500" data-test="status-target-action">{{ $card['action_label'] }}</span>
                                            </span>
                                            <flux:icon name="chevron-right" class="size-4 shrink-0 text-zinc-400" />
                                        </button>
                                    @endforeach
                                </div>
                            </section>
                        @else
                            <p class="text-sm text-zinc-500" data-test="status-no-targets">{{ __('orders.detail.status_no_targets_hint') }}</p>
                        @endif
                    @else
                        <div class="space-y-5" data-test="status-modal-form">
                            <div class="flex flex-wrap items-center gap-2 rounded-xl bg-zinc-50 px-4 py-3 text-sm dark:bg-zinc-800/60" data-test="status-selected-target">
                                <span class="crm-pill {{ $statusSelectedTone }}">{{ __('orders.detail.status_selected_target', ['status' => $statusSelectedLabel]) }}</span>
                                @if ($statusActionLabel !== '')
                                    <span class="text-zinc-500">·</span>
                                    <span class="font-medium" data-test="status-selected-action">{{ $statusActionLabel }}</span>
                                @endif
                            </div>

                            @if ($statusHardBlockers !== [])
                                <div class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200" data-test="status-hard-blockers">
                                    <p class="font-medium">{{ __('orders.detail.status_hard_blockers_title') }}</p>
                                    <ul class="mt-2 list-disc space-y-1 pl-5">
                                        @foreach ($statusHardBlockers as $message)
                                            <li>{{ $message }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif

                            @if ($statusLegacyInspector !== null)
                                <div class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200" data-test="status-legacy-inspector">
                                    <p class="font-medium">{{ __('orders.detail.status_legacy_inspector_title') }}</p>
                                    <p class="mt-1 text-xs">{{ __('orders.detail.status_legacy_inspector_hint') }}</p>
                                    <dl class="mt-3 grid gap-2 text-xs sm:grid-cols-2">
                                        <div><dt class="opacity-80">{{ __('orders.detail.status_legacy_classification') }}</dt><dd class="font-medium">{{ $statusLegacyInspector['classification'] }}</dd></div>
                                        <div><dt class="opacity-80">{{ __('orders.detail.status_legacy_occurred_on') }}</dt><dd class="font-medium">{{ $statusLegacyInspector['occurred_on'] }}</dd></div>
                                        <div><dt class="opacity-80">{{ __('orders.detail.status_legacy_completed_at') }}</dt><dd class="font-medium">{{ $statusLegacyInspector['completed_at'] }}</dd></div>
                                        <div><dt class="opacity-80">{{ __('orders.detail.status_legacy_missing') }}</dt><dd class="font-medium">{{ $statusLegacyInspector['missing'] !== [] ? implode(', ', $statusLegacyInspector['missing']) : __('orders.values.empty') }}</dd></div>
                                    </dl>
                                    <p class="mt-2 text-xs">{{ $statusLegacyInspector['review_step'] }}</p>
                                </div>
                            @endif

                            @if ($statusAllowed)
                            @if ($statusReasonVisible)
                                <section class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" data-test="status-reason-section">
                                    <h4 class="text-sm font-semibold">{{ __('orders.detail.status_reason_section_title') }}</h4>
                                    @if ($statusReasonRequired)
                                        <div data-test="status-reason-code-field">
                                            <flux:select wire:model.live="reasonCode" :label="__('orders.fields.reason_code')" data-test="status-reason-code">
                                                <flux:select.option value="">{{ __('orders.fields.select') }}</flux:select.option>
                                                @foreach ($statusReasonCodes as $code)
                                                    <flux:select.option value="{{ $code }}">{{ __('order_lifecycle.reasons.'.$code) }}</flux:select.option>
                                                @endforeach
                                            </flux:select>
                                        </div>
                                    @endif
                                    <div>
                                        <flux:textarea wire:model="reason" :label="$statusReasonLabel" rows="3" :placeholder="__('orders.detail.reason_placeholder')" data-test="{{ $statusReasonRequired ? 'status-reason-text' : 'status-backfill-reason' }}" />
                                        @if ($statusBackfillMode && ! $statusReasonRequired)
                                            <p class="mt-1 text-xs text-amber-700 dark:text-amber-300" data-test="status-backfill-reason-hint">{{ __('orders.detail.reason_required_badge') }}: {{ __('orders.detail.status_backfill_reason_hint') }}</p>
                                        @elseif ($statusReasonRequired)
                                            @if ($statusReasonMandatory)
                                                <p class="mt-1 text-xs text-amber-700 dark:text-amber-300" data-test="status-reason-required-hint">{{ __('orders.detail.reason_required_badge') }}: {{ __('orders.detail.status_reason_required_hint') }}</p>
                                            @else
                                                <p class="mt-1 text-xs text-zinc-500" data-test="status-reason-optional-hint">{{ __('orders.detail.reason_optional_badge') }}: {{ __('orders.detail.status_reason_optional_hint') }}</p>
                                            @endif
                                        @endif
                                    </div>
                                </section>
                            @endif

                            @if ($statusRequiresAppointment)
                                <section class="rounded-xl border border-teal-200 bg-teal-50/50 p-4 dark:border-teal-900 dark:bg-teal-950/20" data-test="status-appointment">
                                    <h4 class="text-sm font-semibold">{{ __('orders.detail.appointment_record') }}</h4>
                                    @if ($statusCurrentAppointment !== null)
                                        <p class="mt-2 text-xs text-zinc-600 dark:text-zinc-300">{{ __('orders.detail.current_appointment', ['id' => $statusCurrentAppointment['id'] ?? '', 'arrived_at' => $statusCurrentAppointment['arrived_at'] ?? __('orders.values.empty')]) }}</p>
                                    @endif
                                    @if ($statusAppointmentCandidates !== [])
                                        <p class="mt-2 text-xs font-medium {{ count($statusAppointmentCandidates) === 1 ? 'text-teal-700 dark:text-teal-300' : 'text-amber-700 dark:text-amber-300' }}" data-test="{{ count($statusAppointmentCandidates) === 1 ? 'appointment-unique-match' : 'appointment-multiple-match' }}">
                                            {{ count($statusAppointmentCandidates) === 1 ? __('orders.detail.appointment_unique_selected') : __('orders.detail.appointment_multiple_matches') }}
                                        </p>
                                        <div class="mt-3 space-y-2">
                                            @foreach ($statusAppointmentCandidates as $candidate)
                                                <label class="flex cursor-pointer items-start gap-2 rounded-md border border-zinc-200 bg-white/70 p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900/40" data-test="appointment-candidate" data-value="{{ $candidate['id'] ?? '' }}">
                                                    <input type="radio" wire:model.live="selectedAppointmentId" value="{{ $candidate['id'] ?? '' }}" class="mt-0.5 rounded-full border-zinc-300 text-teal-600 focus:ring-teal-500">
                                                    <span>
                                                        <span class="font-medium">#{{ $candidate['id'] ?? '' }}</span>
                                                        · {{ $candidate['arrived_at_display'] ?? ($candidate['arrived_at'] ?? '-') }}
                                                        · {{ __('orders.detail.appointment_status_'.($candidate['status'] ?? 'arrived')) }}
                                                        @if (($candidate['is_current'] ?? false) === true)
                                                            <span class="ml-1 text-xs text-teal-700 dark:text-teal-300">{{ __('orders.detail.current_appointment_badge') }}</span>
                                                        @endif
                                                    </span>
                                                </label>
                                            @endforeach
                                        </div>
                                    @else
                                        <p class="mt-2 text-xs text-amber-800 dark:text-amber-200" data-test="appointment-no-match">{{ __('orders.detail.appointment_no_match') }}</p>
                                        <div class="mt-3 max-w-sm">
                                            <flux:input wire:model.live="appointmentArrivedAt" type="datetime-local" :label="__('orders.detail.appointment_arrived_at')" data-test="appointment-arrived-at" />
                                        </div>
                                        <p class="mt-1 text-xs text-zinc-500" data-test="appointment-backfill-hint">{{ __('orders.detail.appointment_backfill_hint') }}</p>
                                        <p class="mt-1 text-xs text-zinc-500" data-test="appointment-backfill-fact-hint">{{ __('orders.detail.appointment_backfill_fact_hint') }}</p>
                                    @endif
                                    @error('appointment') <p class="mt-2 text-sm text-red-600" data-test="appointment-error">{{ $message }}</p> @enderror
                                    @error('selectedAppointmentId') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </section>
                            @endif

                            @if ($statusRequiresOccurredOn)
                                <div class="max-w-sm" data-test="status-occurred-on-section">
                                    <flux:input wire:model.live="occurredOn" type="date" :label="__('orders.fields.occurred_on')" :disabled="$statusOccurredOnLocked" data-test="status-occurred-on" />
                                    <p class="mt-1 text-xs text-zinc-500" data-test="status-occurred-on-hint">{{ $statusOccurredOnLocked ? __('orders.detail.occurred_on_restore_hint') : __('orders.detail.occurred_on_hint') }}</p>
                                </div>
                            @endif

                            @if ($statusRequiresOccurredOn)
                                <section class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" data-test="status-evidence">
                                    <h4 class="text-sm font-semibold">{{ __('orders.registration.evidence') }}</h4>
                                    <p class="mt-2 text-xs {{ $statusEvidenceCount > 0 ? 'text-teal-700 dark:text-teal-300' : 'text-amber-700 dark:text-amber-300' }}" data-test="evidence-existing">
                                        {{ $statusEvidenceCount > 0 ? __('orders.detail.evidence_existing', ['count' => $statusEvidenceCount]) : __('orders.detail.evidence_none') }}
                                    </p>
                                    @if ($statusRequiresEvidence)
                                        <p class="mt-1 text-xs text-amber-700 dark:text-amber-300" data-test="evidence-required-hint">{{ __('orders.detail.evidence_required_hint') }}</p>
                                    @endif
                                    @if (! $statusCanUploadEvidence)
                                        <p class="mt-2 text-xs text-zinc-500" data-test="evidence-no-upload-permission">{{ __('orders.detail.evidence_no_upload_permission') }}</p>
                                    @else
                                        @if ($statusEvidenceToggleVisible)
                                            <div class="mt-3">
                                                <flux:button type="button" size="sm" variant="ghost" icon="arrow-up-tray" wire:click="$toggle('showEvidenceUpload')" data-test="evidence-upload-toggle">{{ $showEvidenceUpload ? __('orders.detail.evidence_toggle_hide') : __('orders.detail.evidence_toggle_show') }}</flux:button>
                                            </div>
                                        @endif
                                        @if ($statusEvidencePanelVisible)
                                            <div class="mt-3 space-y-3" data-test="evidence-upload-panel">
                                                <div>
                                                    <flux:input type="file" wire:model="communicationScreenshots" accept=".jpg,.jpeg,.png,.webp,.pdf" multiple :label="__('orders.registration.communication_screenshot')" data-test="communication-screenshots" />
                                                </div>
                                                <div>
                                                    <flux:input type="file" wire:model="settlementReceipts" accept=".jpg,.jpeg,.png,.webp,.pdf" multiple :label="__('orders.registration.settlement_receipt')" data-test="settlement-receipts" />
                                                </div>
                                                <p class="text-xs text-zinc-500">{{ __('orders.detail.evidence_upload_description') }}</p>
                                            </div>
                                        @endif
                                    @endif
                                    @error('evidence') <p class="mt-2 text-sm text-red-600" data-test="evidence-error">{{ $message }}</p> @enderror
                                </section>
                            @endif

                            @if ($statusImpact !== [])
                                <div class="rounded-lg border border-zinc-200 bg-white/60 p-4 dark:border-zinc-700 dark:bg-zinc-900/40" data-test="status-impact">
                                    <p class="text-sm font-semibold">{{ __('orders.detail.status_impact_title') }}</p>
                                    <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                                        @foreach ($statusImpact as $row)
                                            <div data-test="impact-row" data-impact-key="{{ $row['key'] ?? '' }}">
                                                <dt class="text-xs text-zinc-500">{{ $row['label'] ?? '' }}</dt>
                                                <dd class="mt-0.5 font-medium">{{ $row['value'] ?? '' }}</dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                </div>
                            @endif

                            @if ($statusDirectCommissionAffected)
                                @include('livewire.orders._direct-payment-gap', [
                                    'titleKey' => 'orders.detail.direct_payment_gap_title',
                                    'hintKey' => 'orders.detail.direct_payment_gap_hint',
                                    'context' => 'status',
                                ])
                            @endif
                            @endif

                            @if ($statusTransitionError !== '')
                                <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/30 dark:text-red-300" data-test="status-transition-error">{{ $statusTransitionError }}</div>
                            @endif

                            <div class="flex flex-wrap items-center justify-end gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                                <flux:button type="button" variant="ghost" wire:click="closeStatusModal" data-test="status-cancel">{{ __('orders.detail.cancel') }}</flux:button>
                                <flux:button type="button" wire:click="changeOrderStatus" wire:loading.attr="disabled" wire:target="changeOrderStatus" variant="primary" :disabled="! $statusAllowed" data-test="status-change-submit" data-allowed="{{ $statusAllowed ? '1' : '0' }}">{{ __('orders.detail.status_submit') }}</flux:button>
                            </div>
                            <p class="text-right text-xs text-zinc-500">{{ __('orders.detail.status_change_hint') }}</p>
                        </div>
                    @endif
                </div>
            @endif
        </flux:modal>
    @endif

    {{-- Independent delete confirmation modal; body only renders while open. --}}
    @if ($deleteVisible)
        <flux:modal name="delete-order-modal" class="max-w-2xl" @close="resetDeleteForm">
            @if ($deleteModalOpen)
                <div class="space-y-5" data-test="delete-order-modal">
                    <div>
                        <flux:heading size="lg">{{ $deleteActionLabel }}</flux:heading>
                        <flux:subheading class="mt-2">{{ $deleteDescription }}</flux:subheading>
                    </div>

                    @if ($deleteHardBlockers !== [])
                        <div class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200" data-test="delete-hard-blockers">
                            <p class="font-medium">{{ __('orders.detail.status_hard_blockers_title') }}</p>
                            <ul class="mt-2 list-disc space-y-1 pl-5">
                                @foreach ($deleteHardBlockers as $message)
                                    <li>{{ $message }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if ($deleteImpact !== [])
                        <div class="rounded-lg border border-zinc-200 bg-white/60 p-4 dark:border-zinc-700 dark:bg-zinc-900/40" data-test="delete-impact">
                            <p class="text-sm font-semibold">{{ __('orders.detail.status_impact_title') }}</p>
                            <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                                @foreach ($deleteImpact as $row)
                                    @php
                                        $impactKey = (string) ($row['key'] ?? '');
                                        $recoveryHintRow = in_array($impactKey, ['snapshot', 'recovery'], true) && $deleteRecoveryHint;
                                    @endphp
                                    <div data-test="{{ $recoveryHintRow ? 'delete-recovery-hint' : 'impact-row' }}" data-impact-key="{{ $impactKey }}">
                                        <dt class="text-xs text-zinc-500">{{ $row['label'] ?? '' }}</dt>
                                        <dd class="mt-0.5 font-medium">{{ $recoveryHintRow ? __('orders.detail.delete_recovery_appointment_hint') : ($row['value'] ?? '') }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </div>
                    @endif

                    @if ($deleteDirectCommissionAffected)
                        @include('livewire.orders._direct-payment-gap', [
                            'titleKey' => 'orders.detail.direct_payment_gap_title',
                            'hintKey' => 'orders.detail.direct_payment_gap_hint',
                            'context' => 'delete',
                        ])
                    @endif

                    @if ($deleteAllowed)
                    <section class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" data-test="delete-reason-section">
                        <h4 class="text-sm font-semibold">{{ __('orders.detail.delete_reason_section_title') }}</h4>
                        <div data-test="delete-reason-code-field">
                            <flux:select wire:model.live="deleteReasonCode" :label="__('orders.fields.reason_code')" data-test="delete-reason-code">
                                <flux:select.option value="">{{ __('orders.fields.select') }}</flux:select.option>
                                @foreach ($deleteReasonCodes as $code)
                                    <flux:select.option value="{{ $code }}">{{ __('order_lifecycle.reasons.'.$code) }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                        <div>
                            <flux:textarea wire:model="deleteReason" :label="__('orders.fields.reason')" rows="3" :placeholder="__('orders.detail.reason_placeholder')" data-test="delete-reason-text" />
                            @if ($deleteDescriptionRequired)
                                <p class="mt-1 text-xs text-amber-700 dark:text-amber-300" data-test="delete-reason-required-hint">{{ __('orders.detail.reason_required_badge') }}: {{ __('orders.detail.reason_other_required_hint') }}</p>
                            @else
                                <p class="mt-1 text-xs text-zinc-500" data-test="delete-reason-optional-hint">{{ __('orders.detail.reason_optional_badge') }}: {{ __('orders.detail.reason_optional_hint') }}</p>
                            @endif
                        </div>
                    </section>
                    @endif

                    @if ($deleteError !== '')
                        <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/30 dark:text-red-300" data-test="delete-error">{{ $deleteError }}</div>
                    @endif

                    <div class="flex flex-wrap items-center justify-end gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                        <flux:button type="button" variant="ghost" wire:click="closeDeleteModal" data-test="delete-cancel">{{ __('orders.detail.cancel') }}</flux:button>
                        <flux:button type="button" wire:click="deleteOrder" wire:loading.attr="disabled" wire:target="deleteOrder" variant="danger" :disabled="! $deleteAllowed" data-test="delete-order-confirm" data-allowed="{{ $deleteAllowed ? '1' : '0' }}">{{ __('orders.detail.delete_confirm') }}</flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>
    @endif

    {{-- Restore original completion modal for deleted orders. --}}
    @if ($restoreOriginalVisible)
        <flux:modal name="restore-completion-modal" class="max-w-2xl" @close="resetRestoreForm">
            @if ($restoreModalOpen)
                <div class="space-y-5" data-test="restore-completion-modal">
                    <div>
                        <flux:heading size="lg">{{ __('orders.actions.restore_completion') }}</flux:heading>
                        <flux:subheading class="mt-2">{{ __('orders.detail.restore_modal_description') }}</flux:subheading>
                    </div>

                    @if ($restoreHardBlockers !== [])
                        <div class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200" data-test="restore-hard-blockers">
                            <p class="font-medium">{{ __('orders.detail.status_hard_blockers_title') }}</p>
                            <ul class="mt-2 list-disc space-y-1 pl-5">
                                @foreach ($restoreHardBlockers as $message)
                                    <li>{{ $message }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if ($restoreImpact !== [])
                        <div class="rounded-lg border border-zinc-200 bg-white/60 p-4 dark:border-zinc-700 dark:bg-zinc-900/40" data-test="restore-impact">
                            <p class="text-sm font-semibold">{{ __('orders.detail.status_impact_title') }}</p>
                            <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                                @foreach ($restoreImpact as $row)
                                    <div data-test="impact-row" data-impact-key="{{ $row['key'] ?? '' }}">
                                        <dt class="text-xs text-zinc-500">{{ $row['label'] ?? '' }}</dt>
                                        <dd class="mt-0.5 font-medium">{{ $row['value'] ?? '' }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        </div>
                    @endif

                    @if ($restoreDirectCommissionAffected)
                        @include('livewire.orders._direct-payment-gap', [
                            'titleKey' => 'orders.detail.direct_payment_gap_restore_title',
                            'hintKey' => 'orders.detail.direct_payment_gap_restore_hint',
                            'context' => 'restore',
                        ])
                    @endif

                    @if ($restoreAllowed)
                    <section class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" data-test="restore-reason-section">
                        <h4 class="text-sm font-semibold">{{ __('orders.detail.restore_reason_section_title') }}</h4>
                        <div data-test="restore-reason-code-field">
                            <flux:select wire:model.live="restoreReasonCode" :label="__('orders.fields.reason_code')" data-test="restore-reason-code">
                                <flux:select.option value="">{{ __('orders.fields.select') }}</flux:select.option>
                                @foreach ($restoreReasonCodes as $code)
                                    <flux:select.option value="{{ $code }}">{{ __('order_lifecycle.reasons.'.$code) }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                        <div>
                            <flux:textarea wire:model="restoreReason" :label="__('orders.fields.reason')" rows="3" :placeholder="__('orders.detail.reason_placeholder')" data-test="restore-reason-text" />
                            @if ($restoreDescriptionRequired)
                                <p class="mt-1 text-xs text-amber-700 dark:text-amber-300" data-test="restore-reason-required-hint">{{ __('orders.detail.reason_required_badge') }}: {{ __('orders.detail.reason_other_required_hint') }}</p>
                            @else
                                <p class="mt-1 text-xs text-zinc-500" data-test="restore-reason-optional-hint">{{ __('orders.detail.reason_optional_badge') }}: {{ __('orders.detail.reason_optional_hint') }}</p>
                            @endif
                        </div>
                    </section>
                    @endif

                    @if ($restoreError !== '')
                        <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/30 dark:text-red-300" data-test="restore-error">{{ $restoreError }}</div>
                    @endif

                    <div class="flex flex-wrap items-center justify-end gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                        <flux:button type="button" variant="ghost" wire:click="closeRestoreModal" data-test="restore-cancel">{{ __('orders.detail.cancel') }}</flux:button>
                        <flux:button type="button" wire:click="restoreOriginal" wire:loading.attr="disabled" wire:target="restoreOriginal" variant="primary" :disabled="! $restoreAllowed" data-test="restore-original-confirm" data-allowed="{{ $restoreAllowed ? '1' : '0' }}">{{ __('orders.detail.restore_confirm') }}</flux:button>
                    </div>
                </div>
            @endif
        </flux:modal>
    @endif
</div>
