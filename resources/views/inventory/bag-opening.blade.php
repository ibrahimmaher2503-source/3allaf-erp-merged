@php
    $name = fn ($product) => $product ? \App\Support\HumanName::name($product) : '';
    $quantity = fn ($value) => \App\Support\ProductQuantity::format($value);
    $title = $settings ? __('Bag opening rules') : __('Open a bag');
@endphp

<x-layouts.app :title="$title">
    <main class="mx-auto max-w-4xl space-y-5 px-4 py-6 sm:px-6">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <flux:heading size="xl">{{ $title }}</flux:heading>
            <div class="flex flex-wrap gap-2">
                <flux:button :href="route('inventory.adjustments')" variant="subtle" size="sm">{{ __('Adjustments') }}</flux:button>
                @if($settings)
                    @if(auth()->user()->can('inventory_stock_card.open_bag'))
                        <flux:button :href="route('inventory.bag-opening')" size="sm">{{ __('Open a bag') }}</flux:button>
                    @endif
                @else
                    @can('products_categories_brands.edit')
                        <flux:button :href="route('inventory.bag-opening', ['settings' => 1, 'store_id' => $store?->id, 'bag_product_id' => $bag?->id])" size="sm">{{ __('Bag opening rules') }}</flux:button>
                    @endcan
                @endif
            </div>
        </header>

        @if(session('success'))
            <p role="status" class="rounded-xl bg-emerald-50 p-3 text-emerald-800">{{ session('success') }}</p>
        @endif
        @if($errors->any() || $previewError)
            <p role="alert" class="rounded-xl bg-rose-50 p-3 text-rose-800">{{ $errors->first() ?: $previewError }}</p>
        @endif

        @if($stores->isEmpty())
            <p class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">{{ __('No active inventory stores are available to you.') }}</p>
        @else
            <form method="GET" action="{{ route('inventory.bag-opening') }}" class="grid items-end gap-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700 md:grid-cols-2">
                @if($settings)<input type="hidden" name="settings" value="1">@endif
                <flux:select id="bag-opening-store" name="store_id" :label="__('Store')" required>
                    <option value="">{{ __('Select store') }}</option>
                    @foreach($stores as $candidate)
                        <option value="{{ $candidate->id }}" @selected($store?->id === $candidate->id)>{{ $name($candidate) }} — {{ $candidate->code }}</option>
                    @endforeach
                </flux:select>
                <x-product-line-lookup name="bag_product_id" :label="__('Bag product')" :value="$bag?->id" :display="$name($bag)" :bag-lookup="$settings ? 'bag_rule' : 'bag_opening'" source-store-selector="#bag-opening-store" required />
                @unless($settings)
                    <flux:input type="number" dir="ltr" name="bag_count" :label="__('Number of bags')" min="1" max="999999" step="1" :value="$bagCount" required />
                @endunless
                <div><flux:button type="submit">{{ $settings ? __('Load bag rule') : __('Preview conversion') }}</flux:button></div>
            </form>
        @endif

        @if($settings && $bag && $store)
            <form method="POST" action="{{ route('inventory.bag-opening.rules.save') }}" class="space-y-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                @csrf
                <input type="hidden" id="bag-rule-store" name="store_id" value="{{ $store->id }}">
                <input type="hidden" name="bag_product_id" value="{{ $bag->id }}">
                <div>
                    <flux:heading>{{ $name($bag) }} · {{ $bag->item_code }}</flux:heading>
                    <flux:text>{{ __('This rule applies to the company of the selected store.') }}</flux:text>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <x-product-line-lookup name="loose_product_id" :label="__('Product stocked in kilograms')" :value="$rule?->loose_product_id" :display="$name($rule?->looseProduct)" bag-lookup="bag_rule" source-store-selector="#bag-rule-store" required />
                    <flux:input type="number" dir="ltr" name="kilograms_per_bag" :label="__('Kilograms per bag')" min="0.000001" max="999999" step="0.000001" :value="old('kilograms_per_bag', $rule ? $quantity($rule->kilograms_per_bag) : '')" required />
                </div>
                <flux:button type="submit" variant="primary">{{ __('Save bag rule') }}</flux:button>
            </form>
        @elseif($settings && request()->filled('bag_product_id'))
            <p class="text-sm" role="status">{{ __('The selected bag product is unavailable in this store.') }}</p>
        @endif

        @if($preview)
            <section aria-labelledby="bag-preview-heading" class="space-y-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading id="bag-preview-heading">{{ __('Stock movement preview') }} · {{ $name($store) }}</flux:heading>
                <dl class="grid gap-3 sm:grid-cols-2">
                    <div class="rounded-lg bg-zinc-100 p-3 dark:bg-zinc-800">
                        <dt class="text-sm">{{ __('Deduct') }}</dt>
                        <dd><bdi class="font-semibold">−{{ $bagCount }}</bdi> {{ $name($bag) }} · <bdi>{{ $bag->item_code }}</bdi></dd>
                    </div>
                    <div class="rounded-lg bg-zinc-100 p-3 dark:bg-zinc-800">
                        <dt class="text-sm">{{ __('Add') }}</dt>
                        <dd><bdi class="font-semibold">+{{ $preview['kilograms'] }}</bdi> {{ __('kg') }} · {{ $name($rule->looseProduct) }} · <bdi>{{ $rule->looseProduct->item_code }}</bdi></dd>
                    </div>
                </dl>
                <form method="POST" action="{{ route('inventory.bag-opening.submit') }}">
                    @csrf
                    <input type="hidden" name="preview_token" value="{{ $preview['token'] }}">
                    <flux:button type="submit" variant="primary">{{ auth()->user()->canBypassApproval() ? __('Confirm and post bag opening') : __('Confirm and send for approval') }}</flux:button>
                </form>
            </section>
        @endif
    </main>
</x-layouts.app>
