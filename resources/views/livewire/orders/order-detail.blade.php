<div>
    <x-page-back :href="route('orders.index')" :label="__('orders.detail.back')" class="mb-4" />

    @php
        $deleted = ($order['deleted_at'] ?? null) !== null;
        $status = (string) ($order['status'] ?? 'pending');
        $statusLabels = ['pending' => __('orders.statuses.pending'), 'completed' => __('orders.statuses.completed'), 'cancelled' => __('orders.statuses.cancelled')];
        $statusTone = ['pending' => 'tone-amber', 'completed' => 'tone-green', 'cancelled' => 'tone-red'];
        $allowed = fn (string $key): bool => (bool) ($actions[$key]['allowed'] ?? false);
        $canEdit = (bool) ($order['can_edit'] ?? false);
        $reasonCodes = ['duplicate', 'misentry', 'test', 'wrong_link', 'other'];
        $snapshotAvailable = (bool) ($snapshot['available'] ?? false);
        $snapshotStatusLabel = $snapshot['original_status'] === null
            ? __('orders.values.empty')
            : (\Illuminate\Support\Facades\Lang::has('orders.statuses.'.$snapshot['original_status'])
                ? __('orders.statuses.'.$snapshot['original_status'])
                : $snapshot['original_status']);
        $hasActionButton = ! $deleted && (
            ($status === 'pending' && ($allowed('cancel') || $allowed('delete_with_effects') || $showCompletePanel || ($snapshotAvailable && $allowed('restore_completion'))))
            || ($status === 'completed' && ($allowed('rollback_completed') || $allowed('void_completed') || $allowed('delete_with_effects')))
            || ($status === 'cancelled' && ($allowed('reopen') || $allowed('soft_delete') || $allowed('delete_with_effects')))
        );
        if ($deleted) {
            $hasActionButton = $allowed('restore') || $allowed('restore_original');
        }
        $showCompletedHint = $status === 'completed' && ! $deleted && (
            $allowed('rollback_completed') || $allowed('void_completed') || $allowed('delete_with_effects') || $blockers !== []
        );
        $financial = is_array($order['financial'] ?? null) ? $order['financial'] : [];
        $corrections = is_array($financial['corrections'] ?? null) ? $financial['corrections'] : [];
    @endphp

    <section class="crm-section-header">
        <div>
            <p class="text-xs font-medium text-zinc-400">{{ __('orders.detail.eyebrow', ['id' => $order['id']]) }}</p>
            <h2 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-zinc-50">{{ $order['project_name'] }}</h2>
            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('orders.detail.description') }}</p>
        </div>
        <span class="crm-pill {{ $deleted ? 'tone-red' : ($statusTone[$status] ?? 'tone-blue') }}">{{ $deleted ? __('orders.detail.deleted') : ($statusLabels[$status] ?? $status) }}</span>
    </section>

    <section id="status-editor" class="crm-card mb-6" data-test="order-actions">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h3 class="font-semibold">{{ __('orders.detail.actions_title') }}</h3>
                <p class="mt-1 text-sm text-zinc-500">{{ __('orders.detail.actions_description') }}</p>
            </div>
            <div class="flex flex-wrap gap-2">
                @if (! $deleted && $canEdit)
                    <flux:button href="{{ route('orders.edit', $order['id']) }}" wire:navigate variant="ghost" size="sm" icon="pencil-square">{{ $status === 'completed' ? __('orders.detail.edit_completed') : __('orders.detail.edit') }}</flux:button>
                @endif
            </div>
        </div>

        @if ($deleted)
            <div class="mt-4 space-y-2 text-sm text-zinc-600 dark:text-zinc-300" data-test="deleted-hint">
                <p>{{ __('orders.detail.deleted_actions_hint') }}</p>
                @if ($snapshotAvailable)
                    <p class="text-amber-800 dark:text-amber-200">{{ __('orders.detail.deleted_snapshot_hint') }}</p>
                    <p class="text-xs text-zinc-500">{{ __('orders.detail.snapshot_meta', ['status' => $snapshotStatusLabel, 'captured_at' => $snapshot['captured_at'] ?? __('orders.values.empty')]) }}</p>
                    @if ($snapshotOriginal !== null)
                        <p class="text-xs text-zinc-500">{{ __('orders.detail.snapshot_original_record', ['occurred_on' => $snapshotOriginal['occurred_on'], 'amount_krw' => $snapshotOriginal['amount_krw']]) }}</p>
                    @endif
                @endif
            </div>
        @elseif ($status === 'pending')
            @if ($snapshotAvailable)
                <div class="mt-4 space-y-2 text-sm text-amber-800 dark:text-amber-200" data-test="pending-snapshot-hint">
                    <p>{{ __('orders.detail.pending_snapshot_hint') }}</p>
                    <p class="text-xs text-zinc-500">{{ __('orders.detail.snapshot_meta', ['status' => $snapshotStatusLabel, 'captured_at' => $snapshot['captured_at'] ?? __('orders.values.empty')]) }}</p>
                    @if ($snapshotOriginal !== null)
                        <p class="text-xs text-zinc-500">{{ __('orders.detail.snapshot_original_record', ['occurred_on' => $snapshotOriginal['occurred_on'], 'amount_krw' => $snapshotOriginal['amount_krw']]) }}</p>
                    @endif
                </div>
            @else
                <p class="mt-4 text-sm text-zinc-600 dark:text-zinc-300" data-test="pending-first-hint">{{ __('orders.detail.pending_first_hint') }}</p>
            @endif
        @elseif ($status === 'completed')
            @if ($showCompletedHint)
                <p class="mt-4 text-sm text-zinc-600 dark:text-zinc-300" data-test="completed-hint">{{ __('orders.detail.completed_actions_hint') }}</p>
            @endif
        @elseif ($status === 'cancelled')
            <div class="mt-4 space-y-2 text-sm text-zinc-600 dark:text-zinc-300" data-test="cancelled-hint">
                @if ($snapshotAvailable)
                    <p class="text-amber-800 dark:text-amber-200">{{ __('orders.detail.cancelled_snapshot_hint') }}</p>
                    @if ($snapshotOriginal !== null)
                        <p class="text-xs text-zinc-500">{{ __('orders.detail.snapshot_original_record', ['occurred_on' => $snapshotOriginal['occurred_on'], 'amount_krw' => $snapshotOriginal['amount_krw']]) }}</p>
                    @endif
                @else
                    <p>{{ __('orders.detail.cancelled_hint') }}</p>
                @endif
            </div>
        @endif

        @if ($snapshotAvailable && $snapshotDiff['changed'])
            <div class="mt-3 rounded-lg border border-amber-300 bg-amber-50/70 p-3 text-sm dark:border-amber-800 dark:bg-amber-950/20" data-test="snapshot-diff">
                <p class="font-medium text-amber-900 dark:text-amber-200">{{ __('orders.detail.snapshot_diff_changed') }}</p>
                @include('livewire.orders._diff-table', ['diff' => $snapshotDiff])
            </div>
        @endif

        @if ($blockers !== [])
            <div class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200" data-test="action-blockers">
                <p class="font-medium">{{ __('orders.detail.blocked_reasons') }}</p>
                <ul class="mt-1 list-disc space-y-1 pl-5">
                    @foreach ($blockers as $blocker)
                        <li>{{ $blocker }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if (! $deleted && ($statusPanel['available'] ?? false))
            <section class="mt-5 rounded-xl border border-indigo-200 bg-indigo-50/50 p-4 dark:border-indigo-900 dark:bg-indigo-950/20" data-test="status-transition-panel">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h4 class="font-semibold">{{ __('orders.detail.status_panel_title') }}</h4>
                        <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ __('orders.detail.status_panel_description') }}</p>
                    </div>
                    <span class="text-xs text-zinc-500">{{ __('orders.detail.status_current', ['status' => $statusLabels[$status] ?? $status]) }}</span>
                </div>

                @if (($order['source_type'] ?? null) === 'direct')
                    <div class="mt-3 rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700 dark:border-slate-700 dark:bg-slate-900/40 dark:text-slate-300" data-test="status-direct-warning">
                        <p class="font-medium">{{ __('orders.detail.direct_payment_gap_title') }}</p>
                        <p class="mt-1">{{ __('orders.detail.direct_payment_gap_hint') }}</p>
                    </div>
                @endif

                @if (($statusPanel['locked'] ?? false) === true)
                    <div class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200" data-test="status-transition-locked">
                        <p class="font-medium">{{ __('orders.detail.status_locked_title') }}</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            @foreach ($statusLockedMessages as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                        <p class="mt-2 text-xs">{{ __('orders.detail.status_locked_hint') }}</p>
                    </div>
                @else
                    <div class="mt-4 grid gap-4 md:grid-cols-[16rem_minmax(0,1fr)]">
                        <div>
                            <flux:select wire:model.live="targetStatus" :label="__('orders.fields.status')" data-test="status-target-select">
                                <flux:select.option value="">{{ __('orders.detail.status_target_placeholder') }}</flux:select.option>
                                @foreach ($statusPanel['targets'] as $targetKey => $targetInfo)
                                    @if (! ($targetInfo['is_current'] ?? false))
                                        <flux:select.option value="{{ $targetKey }}">{{ $statusLabels[$targetKey] ?? $targetKey }}</flux:select.option>
                                    @endif
                                @endforeach
                            </flux:select>
                            @error('targetStatus') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="text-sm text-zinc-600 dark:text-zinc-300">
                            @if ($statusTargetSelected)
                                <p class="font-medium text-zinc-800 dark:text-zinc-100">{{ __('orders.detail.status_selected_target', ['status' => $statusLabels[$statusTarget['status']] ?? $statusTarget['status']]) }}</p>
                                @if (($statusTarget['action'] ?? null) !== null)
                                    <p class="mt-1 text-xs text-zinc-500">{{ __('orders.detail.status_action_hint', ['action' => __('orders.actions.'.($statusTarget['action'] === 'complete_existing' && $snapshotAvailable ? 'reconfirm' : $statusTarget['action'])), 'status' => $statusLabels[$statusTarget['status']] ?? $statusTarget['status']]) }}</p>
                                @endif
                            @else
                                <p class="text-zinc-500">{{ __('orders.detail.status_target_hint') }}</p>
                            @endif
                        </div>
                    </div>
                @endif

                @if ($statusTargetSelected && ! ($statusPanel['locked'] ?? false))
                    <div class="mt-4 space-y-4 border-t border-indigo-100 pt-4 dark:border-indigo-900/60" data-test="status-transition-form">
                        @if ($statusBlockerMessages !== [])
                            <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200" data-test="status-transition-blockers">
                                <p class="font-medium">{{ __('orders.detail.blocked_reasons') }}</p>
                                <ul class="mt-1 list-disc space-y-1 pl-5">
                                    @foreach ($statusBlockerMessages as $message)
                                        <li>{{ $message }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if (is_array($statusTarget['legacy_inspector'] ?? null))
                            <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200" data-test="status-legacy-inspector">
                                <p class="font-medium">{{ __('orders.detail.status_legacy_inspector_title') }}</p>
                                <p class="mt-1 text-xs">{{ __('orders.detail.status_legacy_inspector_hint') }}</p>
                                <dl class="mt-2 grid gap-2 text-xs sm:grid-cols-2">
                                    <div><dt class="text-amber-700/80">{{ __('orders.detail.status_legacy_classification') }}</dt><dd class="font-medium">{{ $statusTarget['legacy_inspector']['classification'] ?? __('orders.values.empty') }}</dd></div>
                                    <div><dt class="text-amber-700/80">{{ __('orders.detail.status_legacy_occurred_on') }}</dt><dd class="font-medium">{{ $statusTarget['legacy_inspector']['candidate']['occurred_on'] ?? __('orders.values.empty') }}</dd></div>
                                    <div><dt class="text-amber-700/80">{{ __('orders.detail.status_legacy_completed_at') }}</dt><dd class="font-medium">{{ $statusTarget['legacy_inspector']['candidate']['completed_at'] ?? __('orders.values.empty') }}</dd></div>
                                    <div><dt class="text-amber-700/80">{{ __('orders.detail.status_legacy_missing') }}</dt><dd class="font-medium">{{ implode('、', $statusTarget['legacy_inspector']['missing'] ?? []) ?: __('orders.values.empty') }}</dd></div>
                                </dl>
                                <p class="mt-2 text-xs">{{ __('orders.detail.status_legacy_command_hint', ['id' => $order['id']]) }}</p>
                            </div>
                        @endif

                        @if (($statusTarget['allowed'] ?? false) === true)
                            <div class="grid gap-4 md:grid-cols-[14rem_minmax(0,1fr)]" data-test="status-transition-reason">
                                <div>
                                    <flux:select wire:model="reasonCode" :label="__('orders.fields.reason_code')" required>
                                        @foreach ($reasonCodes as $code)
                                            <flux:select.option value="{{ $code }}">{{ __('orders.reasons.'.$code) }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    @error('reasonCode') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <flux:textarea wire:model="reason" :label="__('orders.fields.reason')" rows="2" :placeholder="__('orders.detail.reason_placeholder')" required />
                                    @error('reason') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                    <p class="mt-1 text-xs text-zinc-500">{{ __('orders.detail.reason_hint') }}</p>
                                </div>
                            </div>

                            @if ($targetStatus === 'completed')
                                <div class="grid gap-4 md:grid-cols-2" data-test="status-transition-completion">
                                    <div>
                                        <flux:input wire:model.live="occurredOn" type="date" :label="__('orders.fields.occurred_on')" />
                                        <p class="mt-1 text-xs text-zinc-500">{{ __('orders.detail.occurred_on_hint') }}</p>
                                        @error('occurredOn') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                        <p class="mt-3 text-xs {{ $evidenceCount > 0 ? 'text-teal-700 dark:text-teal-300' : 'text-amber-700 dark:text-amber-300' }}">
                                            {{ $evidenceCount > 0 ? __('orders.detail.evidence_existing', ['count' => $evidenceCount]) : __('orders.detail.evidence_none') }}
                                        </p>
                                    </div>
                                    <div class="space-y-3">
                                        <div>
                                            <flux:input type="file" wire:model="communicationScreenshots" accept=".jpg,.jpeg,.png,.webp,.pdf" multiple :label="__('orders.registration.communication_screenshot')" />
                                            @error('communicationScreenshots') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                            @error('communicationScreenshots.*') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                        </div>
                                        <div>
                                            <flux:input type="file" wire:model="settlementReceipts" accept=".jpg,.jpeg,.png,.webp,.pdf" multiple :label="__('orders.registration.settlement_receipt')" />
                                            @error('settlementReceipts') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                            @error('settlementReceipts.*') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                        </div>
                                        <p class="text-xs text-zinc-500">{{ __('orders.detail.evidence_upload_description') }}</p>
                                        @error('evidence') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                    </div>
                                </div>
                            @endif

                            @if (($statusTarget['requires_appointment'] ?? false) === true)
                                <div class="rounded-lg border border-teal-200 bg-teal-50/50 p-3 dark:border-teal-900 dark:bg-teal-950/20" data-test="status-appointment">
                                    <p class="text-sm font-medium">{{ __('orders.detail.appointment_association_title') }}</p>
                                    <p class="mt-1 text-xs text-zinc-600 dark:text-zinc-300">{{ __('orders.detail.appointment_association_hint') }}</p>
                                    @if (($statusPanel['current_appointment'] ?? null) !== null)
                                        <p class="mt-2 text-xs text-zinc-600 dark:text-zinc-300">{{ __('orders.detail.current_appointment', ['id' => $statusPanel['current_appointment']['id'], 'arrived_at' => $statusPanel['current_appointment']['arrived_at'] ?? __('orders.values.empty')]) }}</p>
                                    @endif
                                    @if (($statusPanel['appointment_candidates'] ?? []) !== [])
                                        <p class="mt-3 text-xs font-medium {{ count($statusPanel['appointment_candidates']) === 1 ? 'text-teal-700 dark:text-teal-300' : 'text-amber-700 dark:text-amber-300' }}">
                                            {{ count($statusPanel['appointment_candidates']) === 1 ? __('orders.detail.appointment_unique_match') : __('orders.detail.appointment_multiple_matches') }}
                                        </p>
                                        <div class="mt-2 space-y-2">
                                            @foreach ($statusPanel['appointment_candidates'] as $candidate)
                                                <label class="flex cursor-pointer items-start gap-2 rounded-md border border-zinc-200 bg-white/70 p-2 text-sm dark:border-zinc-700 dark:bg-zinc-900/40">
                                                    <input type="radio" wire:model.live="selectedAppointmentId" value="{{ $candidate['id'] }}" class="mt-0.5 rounded-full border-zinc-300 text-teal-600 focus:ring-teal-500">
                                                    <span>
                                                        <span class="font-medium">#{{ $candidate['id'] }}</span>
                                                        · {{ $candidate['arrived_at_display'] ?? ($candidate['arrived_at'] ?? '-') }}
                                                        · {{ __('orders.detail.appointment_status_'.($candidate['status'] ?? 'arrived')) }}
                                                        @if (($candidate['is_current'] ?? false) === true)
                                                            <span class="ml-1 text-xs text-teal-700">{{ __('orders.detail.current_appointment_badge') }}</span>
                                                        @endif
                                                    </span>
                                                </label>
                                            @endforeach
                                        </div>
                                        @if (count($statusPanel['appointment_candidates']) === 1)
                                            <p class="mt-2 text-xs text-zinc-500">{{ __('orders.detail.appointment_unique_confirm_hint') }}</p>
                                        @endif
                                    @else
                                        <p class="mt-3 text-xs text-amber-800 dark:text-amber-200">{{ __('orders.detail.appointment_no_match') }}</p>
                                        <div class="mt-2 max-w-sm">
                                            <flux:input wire:model="appointmentArrivedAt" type="datetime-local" :label="__('orders.detail.appointment_arrived_at')" />
                                        </div>
                                        <p class="mt-1 text-xs text-zinc-500">{{ __('orders.detail.appointment_backfill_hint') }}</p>
                                    @endif
                                    @error('appointment') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                    @error('appointmentArrivedAt') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                    @error('selectedAppointmentId') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                                </div>
                            @endif

                            @if ($statusImpactRows !== [])
                                <div class="rounded-lg border border-zinc-200 bg-white/60 p-3 dark:border-zinc-700 dark:bg-zinc-900/40" data-test="status-transition-impact">
                                    <p class="text-sm font-medium">{{ __('orders.detail.status_impact_title') }}</p>
                                    <dl class="mt-2 grid gap-3 text-sm sm:grid-cols-2 xl:grid-cols-3">
                                        @foreach ($statusImpactRows as $row)
                                            <div>
                                                <dt class="text-xs text-zinc-500">{{ $row['label'] }}</dt>
                                                <dd class="mt-0.5 font-medium tabular-nums">{{ $row['value'] }}</dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                </div>
                            @endif

                            @if ($statusTransitionError !== '')
                                <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/30 dark:text-red-300" data-test="status-transition-error">{{ $statusTransitionError }}</div>
                            @endif

                            <div class="flex flex-wrap items-center gap-2">
                                <flux:button type="button" wire:click="changeOrderStatus" wire:loading.attr="disabled" wire:target="changeOrderStatus" variant="primary" wire:confirm="{{ __('orders.detail.status_change_confirm') }}" data-test="status-change-submit">{{ __('orders.detail.apply_status_change') }}</flux:button>
                                <span class="text-xs text-zinc-500">{{ __('orders.detail.status_change_hint') }}</span>
                            </div>
                        @else
                            @if ($statusTransitionError !== '')
                                <div class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/30 dark:text-red-300" data-test="status-transition-error">{{ $statusTransitionError }}</div>
                            @endif
                            <p class="text-sm text-amber-800 dark:text-amber-200" data-test="status-target-blocked">{{ __('orders.detail.status_target_blocked') }}</p>
                        @endif
                    </div>
                @endif
            </section>
        @endif

        @if ($needsReason && ! $statusTargetSelected)
            <div class="mt-5 grid gap-4 rounded-xl border border-zinc-200 bg-zinc-50/70 p-4 md:grid-cols-[14rem_minmax(0,1fr)] dark:border-zinc-700 dark:bg-zinc-800/40" data-test="action-reason">
                <div>
                    <flux:select wire:model="reasonCode" :label="__('orders.fields.reason_code')" required>
                        @foreach ($reasonCodes as $code)
                            <flux:select.option value="{{ $code }}">{{ __('orders.reasons.'.$code) }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    @error('reasonCode') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <flux:textarea wire:model="reason" :label="__('orders.fields.reason')" rows="2" :placeholder="__('orders.detail.reason_placeholder')" required />
                    @error('reason') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-zinc-500">{{ __('orders.detail.reason_hint') }}</p>
                </div>
            </div>
        @endif

        @if ($hasActionButton && ! $statusTargetSelected)
            <div class="mt-5 flex flex-wrap items-center gap-2" data-test="action-buttons">
                @if (! $deleted)
                    @if ($status === 'pending')
                        @if ($snapshotAvailable && $allowed('restore_completion'))
                            <flux:button type="button" wire:click="preview('restore_completion')" wire:loading.attr="disabled" wire:target="preview" variant="primary" icon="arrow-uturn-left">{{ __('orders.actions.restore_completion') }}</flux:button>
                        @endif
                        @if ($allowed('cancel'))
                            <flux:button type="button" wire:click="cancel" wire:loading.attr="disabled" wire:target="cancel" variant="ghost" wire:confirm="{{ __('orders.detail.cancel_confirm') }}">{{ __('orders.actions.cancel') }}</flux:button>
                        @endif
                        @if ($allowed('delete_with_effects'))
                            <flux:button type="button" wire:click="preview('delete_with_effects')" wire:loading.attr="disabled" wire:target="preview" variant="danger" icon="trash">{{ __('orders.actions.delete_with_effects') }}</flux:button>
                        @endif
                    @elseif ($status === 'completed')
                        @if ($allowed('rollback_completed'))
                            <flux:button type="button" wire:click="preview('rollback_completed')" wire:loading.attr="disabled" wire:target="preview" variant="primary" icon="arrow-uturn-left">{{ __('orders.actions.rollback_completed') }}</flux:button>
                        @endif
                        @if ($allowed('void_completed'))
                            <flux:button type="button" wire:click="preview('void_completed')" wire:loading.attr="disabled" wire:target="preview" variant="danger">{{ __('orders.actions.void_completed') }}</flux:button>
                        @endif
                        @if ($allowed('delete_with_effects'))
                            <flux:button type="button" wire:click="preview('delete_with_effects')" wire:loading.attr="disabled" wire:target="preview" variant="danger" icon="trash">{{ __('orders.actions.delete_with_effects') }}</flux:button>
                        @endif
                    @elseif ($status === 'cancelled')
                        @if ($allowed('reopen'))
                            <flux:button type="button" wire:click="reopen" wire:loading.attr="disabled" wire:target="reopen" variant="primary" icon="arrow-uturn-left" wire:confirm="{{ __('orders.detail.reopen_confirm') }}">{{ __('orders.actions.reopen') }}</flux:button>
                        @endif
                        @if ($allowed('delete_with_effects'))
                            <flux:button type="button" wire:click="preview('delete_with_effects')" wire:loading.attr="disabled" wire:target="preview" variant="danger" icon="trash">{{ __('orders.actions.delete_with_effects') }}</flux:button>
                        @elseif ($allowed('soft_delete'))
                            <flux:button type="button" wire:click="softDelete" wire:loading.attr="disabled" wire:target="softDelete" variant="danger" icon="trash" wire:confirm="{{ __('orders.detail.soft_delete_confirm') }}">{{ __('orders.actions.soft_delete') }}</flux:button>
                        @endif
                    @endif
                @else
                    @if ($allowed('restore'))
                        <flux:button type="button" wire:click="restore" wire:loading.attr="disabled" wire:target="restore" variant="primary" icon="arrow-uturn-left" wire:confirm="{{ __('orders.detail.restore_confirm') }}">{{ __('orders.actions.restore') }}</flux:button>
                    @endif
                    @if ($allowed('restore_original'))
                        <flux:button type="button" wire:click="preview('restore_original')" wire:loading.attr="disabled" wire:target="preview" variant="primary" icon="arrow-path">{{ __('orders.actions.restore_original') }}</flux:button>
                    @endif
                @endif
            </div>
        @elseif ($blockers === [] && ! $deleted && ! $canEdit)
            <p class="mt-4 text-sm text-zinc-500" data-test="no-actions">{{ __('orders.detail.no_actions_hint') }}</p>
        @endif

        @if ($showCompletePanel && ! $statusTargetSelected)
            <div class="mt-5 rounded-xl border border-teal-200 bg-teal-50/60 p-4 dark:border-teal-900 dark:bg-teal-950/30" data-test="complete-panel">
                <h4 class="font-semibold">{{ $snapshotAvailable ? __('orders.detail.reconfirm_panel_title') : __('orders.detail.complete_panel_title') }}</h4>
                <p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ $snapshotAvailable ? __('orders.detail.reconfirm_panel_description') : __('orders.detail.complete_panel_description') }}</p>
                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <div>
                        @if (trim((string) ($order['occurred_on'] ?? '')) === '')
                            <flux:input wire:model="occurredOn" type="date" :label="__('orders.fields.occurred_on')" required />
                            <p class="mt-1 text-xs text-zinc-500">{{ __('orders.detail.occurred_on_hint') }}</p>
                        @else
                            <p class="text-xs text-zinc-500">{{ __('orders.fields.occurred_on') }}</p>
                            <p class="mt-1 font-medium tabular-nums">{{ $order['occurred_on'] }}</p>
                        @endif
                        @error('occurredOn') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        <p class="mt-3 text-xs {{ $evidenceCount > 0 ? 'text-teal-700 dark:text-teal-300' : 'text-amber-700 dark:text-amber-300' }}">
                            {{ $evidenceCount > 0 ? __('orders.detail.evidence_existing', ['count' => $evidenceCount]) : __('orders.detail.evidence_none') }}
                        </p>
                    </div>
                    <div class="space-y-3">
                        <div>
                            <flux:input type="file" wire:model="communicationScreenshots" accept=".jpg,.jpeg,.png,.webp,.pdf" multiple :label="__('orders.registration.communication_screenshot')" />
                            @error('communicationScreenshots') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                            @error('communicationScreenshots.*') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <flux:input type="file" wire:model="settlementReceipts" accept=".jpg,.jpeg,.png,.webp,.pdf" multiple :label="__('orders.registration.settlement_receipt')" />
                            @error('settlementReceipts') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                            @error('settlementReceipts.*') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <p class="text-xs text-zinc-500">{{ __('orders.detail.evidence_upload_description') }}</p>
                        @error('evidence') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>
                <div class="mt-4 flex flex-wrap items-center gap-2">
                    <flux:button type="button" wire:click="completeExisting" wire:loading.attr="disabled" wire:target="completeExisting" variant="primary" wire:confirm="{{ $snapshotAvailable ? __('orders.detail.reconfirm_confirm') : __('orders.detail.complete_existing_confirm') }}">{{ $snapshotAvailable ? __('orders.actions.reconfirm') : __('orders.actions.complete_existing') }}</flux:button>
                    <span class="text-xs text-zinc-500">{{ __('orders.detail.complete_existing_hint') }}</span>
                </div>
            </div>
        @endif

        @if ($previewError !== '')
            <div class="mt-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/30 dark:text-red-300" data-test="preview-error">
                <p class="font-medium">{{ __('orders.detail.preview_unavailable') }}</p>
                <p class="mt-1">{{ $previewError }}</p>
                <div class="mt-3">
                    <flux:button type="button" wire:click="cancelPreview" variant="ghost" size="sm">{{ __('orders.detail.preview_cancel') }}</flux:button>
                </div>
            </div>
        @endif

        @if ($preview !== [] && ! $statusTargetSelected)
            <section class="mt-5 rounded-xl border border-blue-200 bg-blue-50/60 p-4 dark:border-blue-900 dark:bg-blue-950/30" data-test="action-preview">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h4 class="font-semibold">{{ __('orders.detail.preview_title') }} · {{ $preview['label'] }}</h4>
                        <p class="mt-1 text-xs text-zinc-500">{{ __('orders.detail.preview_order', ['id' => $order['id']]) }} · {{ __('orders.detail.preview_hint') }}</p>
                    </div>
                    <flux:button type="button" wire:click="cancelPreview" variant="ghost" size="sm">{{ __('orders.detail.preview_cancel') }}</flux:button>
                </div>

                @if ($preview['blockers'] !== [])
                    <div class="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-900 dark:bg-red-950/30 dark:text-red-300" data-test="preview-blockers">
                        <p class="font-medium">{{ __('orders.detail.blocked_reasons') }}</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            @foreach ($preview['blockers'] as $blocker)
                                <li>{{ $blocker }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($preview['rows'] !== [])
                    <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2 xl:grid-cols-3">
                        @foreach ($preview['rows'] as $row)
                            <div>
                                <dt class="text-xs text-zinc-500">{{ $row['label'] }}</dt>
                                <dd class="mt-0.5 font-medium tabular-nums">{{ $row['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif

                @if ($preview['diff']['available'])
                    <div class="mt-3 rounded-lg border border-blue-200/70 bg-white/60 p-3 dark:border-blue-900 dark:bg-zinc-900/40">
                        <p class="text-xs font-medium text-zinc-500">{{ __('orders.preview.fields.diff') }}</p>
                        @include('livewire.orders._diff-table', ['diff' => $preview['diff']])
                    </div>
                @endif

                @if ($preview['confirm_method'] !== null)
                    <div class="mt-4 flex flex-wrap items-center gap-2">
                        <flux:button type="button" wire:click="{{ $preview['confirm_method'] }}" wire:loading.attr="disabled" wire:target="{{ $preview['confirm_method'] }}" variant="primary">{{ __('orders.detail.preview_confirm') }}</flux:button>
                        <flux:button type="button" wire:click="cancelPreview" variant="ghost">{{ __('orders.detail.preview_cancel') }}</flux:button>
                        <span class="text-xs text-zinc-500">{{ __('orders.detail.preview_confirm_hint') }}</span>
                    </div>
                @endif
            </section>
        @endif
    </section>

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1.35fr)_minmax(18rem,0.65fr)]">
        <div class="space-y-6">
            <section class="crm-card">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div><h3 class="font-semibold">{{ __('orders.detail.order_info') }}</h3><p class="mt-1 text-sm text-zinc-500">{{ __('orders.detail.order_info_description') }}</p></div>
                </div>
                <dl class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.customer') }}</dt><dd class="mt-1 font-semibold"><a class="text-teal-700 hover:underline" href="{{ route('customers.show', $order['customer']['id']) }}" wire:navigate>{{ $order['customer']['name'] }}</a><span class="ml-1 text-xs font-normal text-zinc-500">{{ $order['customer']['code'] }}</span></dd></div>
                    <div class="flex min-w-0 items-start justify-between gap-3 sm:col-span-2">
                        <div class="min-w-0">
                            <dt class="text-xs text-zinc-500">{{ __('orders.fields.institution') }}</dt>
                            <dd class="mt-1 break-words font-medium">{{ $order['institution']['name'] ?? __('orders.values.unknown_institution') }}</dd>
                            <dd class="mt-1 break-words text-xs font-medium text-zinc-600 dark:text-zinc-300">
                                @if ($order['source_type'] === 'direct')
                                    {{ __('orders.sources.direct') }}{{ $order['customer']['direct_channel_name'] ? ' · '.$order['customer']['direct_channel_name'] : '' }}
                                @else
                                    {{ __('orders.sources.agent') }} · {{ $order['agent']['name'] ?? __('orders.values.unknown_agent') }}
                                @endif
                            </dd>
                        </div>
                        <div class="shrink-0 text-right">
                            <dt class="text-xs text-zinc-500">{{ __('orders.fields.occurred_on') }}</dt>
                            <dd class="mt-1 tabular-nums">{{ $order['occurred_on'] ?? __('orders.values.empty') }}</dd>
                        </div>
                    </div>
                    <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.transaction_amount') }}</dt><dd class="mt-1 font-semibold">₩ {{ number_format($order['amount_krw']) }}</dd></div>
                    @if ($order['settlement_date'])
                        <div><dt class="text-xs text-zinc-500 dark:text-zinc-300">{{ $order['settlement_date']['state'] === 'expected' ? __('orders.fields.expected_settlement_date') : __('orders.fields.settlement_date') }}</dt><dd class="mt-1 font-medium tabular-nums text-red-600 dark:text-red-400">{{ $order['settlement_date']['date'] ?? __('orders.fields.unverified_settlement_date') }}</dd></div>
                    @endif
                    <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.created_at') }}</dt><dd class="mt-1">{{ $order['created_at'] ?? __('orders.values.empty') }}</dd></div>
                    <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.translation') }}</dt><dd class="mt-1">{{ $order['translator_name'] ?: __('orders.values.empty') }}{{ $order['translator_language'] ? ' · '.$order['translator_language'] : '' }}</dd></div>
                    <div class="sm:col-span-2"><dt class="text-xs text-zinc-500">{{ __('orders.fields.notes') }}</dt><dd class="mt-1 whitespace-pre-wrap">{{ $order['notes'] ?: __('orders.values.empty') }}</dd></div>
                </dl>
            </section>

            @if ($status === 'completed' && $order['source_type'] === 'agent' && ! $deleted)
                <section class="crm-card" data-test="agent-commission-card">
                    <h3 class="font-semibold">{{ __('orders.detail.promotion_and_settlement') }}</h3>
                    @if ($financial['commission'] ?? null)
                        <dl class="mt-4 grid gap-4 sm:grid-cols-3">
                            <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.promotion_fee') }}</dt><dd class="mt-1 font-semibold">₩ {{ number_format($financial['commission']['amount_krw']) }}</dd></div>
                            <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.commission_rate') }}</dt><dd class="mt-1">{{ number_format($financial['commission']['rate_bps'] / 100, 2) }}%</dd></div>
                            <div><dt class="text-xs text-zinc-500">{{ __('orders.fields.settlement_status') }}</dt><dd class="mt-1">{{ ($financial['settlement'] ?? null) ? $financial['settlement']['status'] : __('orders.detail.settlement_pending') }}</dd></div>
                        </dl>
                        <p class="mt-4 text-xs text-zinc-500">{{ __('orders.detail.promotion_snapshot_description') }}</p>
                        @include('livewire.orders._commission-corrections', ['corrections' => $corrections])
                    @else
                        <p class="mt-4 text-sm text-zinc-500">{{ __('orders.detail.no_promotion_snapshot') }}</p>
                    @endif
                </section>
            @endif

            <section class="crm-card">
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
                <section class="crm-card">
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
                <section class="crm-card">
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
                        <p class="mt-1 text-xs text-zinc-500 tabular-nums">{{ $order['cancelled_at'] }}</p>
                    @endif
                </section>
            @endif

            @if ($deleted)
                <section class="rounded-2xl border border-zinc-200 bg-zinc-50 p-5 dark:border-zinc-700 dark:bg-zinc-800/50" data-test="deleted-info">
                    <h3 class="font-semibold">{{ __('orders.detail.deleted_info') }}</h3>
                    <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">{{ $order['deletion_reason'] ?: __('orders.detail.no_reason') }}</p>
                    @if ($order['deleted_at'] ?? null)
                        <p class="mt-1 text-xs text-zinc-500 tabular-nums">{{ $order['deleted_at'] }}</p>
                    @endif
                </section>
            @endif

            <section class="crm-card">
                <h3 class="font-semibold">{{ __('orders.detail.audit') }}</h3>
                <div class="mt-4 space-y-4">
                    @forelse (($order['audit'] ?? []) as $entry)
                        <div class="border-l-2 border-teal-200 pl-3 dark:border-teal-800"><p class="font-medium">{{ $entry['description'] }}</p><p class="mt-1 text-xs text-zinc-500">{{ $entry['occurred_at'] }} · {{ __('orders.values.system') }} #{{ $entry['causer_id'] ?? '' }}</p>@if (isset($entry['properties']['reason']))<p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ __('orders.detail.audit_reason', ['reason' => $entry['properties']['reason']]) }}</p>@endif</div>
                    @empty
                        <p class="text-sm text-zinc-500">{{ __('orders.detail.no_audit') }}</p>
                    @endforelse
                </div>
            </section>
        </aside>
    </div>
</div>
