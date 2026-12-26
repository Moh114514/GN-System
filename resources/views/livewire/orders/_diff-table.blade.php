@if ($diff['available'] && $diff['changed'])
    @if ($diff['rows'] !== [])
        <div class="mt-2 overflow-x-auto">
            <table class="crm-table text-sm">
                <thead>
                    <tr>
                        <th>{{ __('orders.preview.values.diff_field') }}</th>
                        <th>{{ __('orders.preview.values.diff_before') }}</th>
                        <th>{{ __('orders.preview.values.diff_after') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($diff['rows'] as $row)
                        <tr>
                            <td class="font-medium">{{ $row['label'] }}</td>
                            <td class="tabular-nums">{{ $row['before'] }}</td>
                            <td class="tabular-nums">{{ $row['after'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if ($diff['flags'] !== [])
        <ul class="mt-2 list-disc pl-5 text-xs text-zinc-600 dark:text-zinc-300">
            @foreach ($diff['flags'] as $flag)
                <li>{{ $flag }}</li>
            @endforeach
        </ul>
    @endif
@elseif ($diff['available'])
    <p class="mt-2 text-sm text-zinc-500">{{ __('orders.detail.snapshot_diff_same') }}</p>
@endif
