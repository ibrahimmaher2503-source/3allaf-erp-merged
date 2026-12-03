@props(['store', 'label' => __('Warehouse')])

<div>
    <span class="block text-sm font-medium">{{ $label }}</span>
    @if($store)
        <strong class="mt-1 flex min-h-10 items-center gap-2 rounded-lg bg-surface-muted px-3 text-sm">
            {{ \App\Support\HumanName::name($store) }} <bdi>{{ $store->code }}</bdi>
        </strong>
    @else
        <p class="mt-1 text-sm text-rose-700 dark:text-rose-300">{{ __('The default warehouse is unavailable for this operation.') }}</p>
    @endif
</div>
