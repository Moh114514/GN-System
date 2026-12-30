@props([
    'href',
    'label' => null,
])

<flux:button
    {{ $attributes->class(['shrink-0 self-start scroll-mt-20']) }}
    :href="$href"
    data-page-back
    data-page-back-path="{{ parse_url($href, PHP_URL_PATH) }}"
    data-page-back-drilldown-label="{{ __('common.back_to_previous_page') }}"
    variant="primary"
    color="blue"
    size="base"
    icon="arrow-left"
    wire:navigate
>
    <span data-page-back-label>{{ $label ?? __('common.back_to_parent') }}</span>
</flux:button>
