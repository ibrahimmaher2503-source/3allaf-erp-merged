@php
    $isArabic = str_starts_with(app()->getLocale(), 'ar');
    $tr = fn (string $ar, string $en): string => $isArabic ? $ar : $en;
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
            <div role="status" class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-emerald-50 p-3 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200">
                <span>{{ session('success') }}</span>
                @if($settings && $bag && auth()->user()->can('inventory_stock_card.open_bag'))
                    <flux:button :href="route('inventory.bag-opening', ['bag_product_id' => $bag->id, 'bag_count' => 1])" size="sm" variant="primary" wire:navigate>{{ $tr('فتح شكارة من هذا الصنف الآن', 'Open a bag of this product now') }}</flux:button>
                @endif
            </div>
        @endif
        @if($errors->any() || $previewError)
            <div role="alert" class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-rose-50 p-3 text-rose-800 dark:bg-rose-950/40 dark:text-rose-200">
                <span>{{ $errors->first() ?: $previewError }}</span>
                @if(! $settings && $store && $bag && $rule === null)
                    @can('products_categories_brands.edit')
                        <flux:button :href="route('inventory.bag-opening', ['settings' => 1, 'store_id' => $store->id, 'bag_product_id' => $bag->id])" size="sm" variant="primary" wire:navigate>{{ $tr('إعداد ربط هذه الشكارة الآن', 'Configure rule for this bag now') }}</flux:button>
                    @endcan
                @endif
            </div>
        @endif

        @if(! $store)
            <x-fixed-warehouse :store="null" />
        @else
            <form method="GET" action="{{ route('inventory.bag-opening') }}" class="grid items-end gap-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700 md:grid-cols-2">
                @if($settings)<input type="hidden" name="settings" value="1">@endif
                <input type="hidden" id="bag-opening-store" value="{{ $store->id }}">
                <x-fixed-warehouse :store="$store" />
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
                    <flux:text class="mt-1 text-xs">{{ $tr('حفظ القاعدة يضبط نسبة التحويل فقط ولا يخصم أو يضيف رصيداً حتى تقوم بعملية «فتح شكارة».', 'Saving the rule only configures the conversion ratio and does not deduct or add stock until you perform a bag opening.') }}</flux:text>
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
                <div role="status" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm font-medium text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200">
                    {{ $tr('هذه معاينة فقط — لم يتأثر المخزون بعد؛ اضغط «تأكيد وترحيل فتح الشكارة» لتنفيذ الخصم والإضافة فعلياً.', 'Preview only — stock has not changed yet. Click "Confirm and post bag opening" to update warehouse stock.') }}
                </div>
                <dl class="grid gap-3 sm:grid-cols-2">
                    <div class="rounded-lg bg-zinc-100 p-3 dark:bg-zinc-800">
                        <dt class="text-sm">{{ __('Deduct') }}</dt>
                        <dd><bdi class="font-semibold">−{{ $bagCount }}</bdi> {{ $name($bag) }} · <bdi>{{ $bag->item_code }}</bdi></dd>
                        <dd class="mt-1 text-xs text-zinc-600 dark:text-zinc-300">{{ $tr('الرصيد في المخزن:', 'Warehouse balance:') }} <span class="font-mono font-semibold" dir="ltr">{{ $preview['bag_before'] }} → {{ $preview['bag_after'] }}</span></dd>
                    </div>
                    <div class="rounded-lg bg-zinc-100 p-3 dark:bg-zinc-800">
                        <dt class="text-sm">{{ __('Add') }}</dt>
                        <dd><bdi class="font-semibold">+{{ $preview['kilograms'] }}</bdi> {{ __('kg') }} · {{ $name($rule->looseProduct) }} · <bdi>{{ $rule->looseProduct->item_code }}</bdi></dd>
                        <dd class="mt-1 text-xs text-zinc-600 dark:text-zinc-300">{{ $tr('الرصيد في المخزن:', 'Warehouse balance:') }} <span class="font-mono font-semibold" dir="ltr">{{ $preview['loose_before'] }} → {{ $preview['loose_after'] }}</span></dd>
                    </div>
                </dl>
                <form method="POST" action="{{ route('inventory.bag-opening.submit') }}">
                    @csrf
                    <input type="hidden" name="preview_token" value="{{ $preview['token'] }}">
                    <flux:button type="submit" variant="primary">{{ __('Confirm and post bag opening') }}</flux:button>
                </form>
            </section>
        @endif

        @if($store)
            @if(! $settings)
                @if($configuredRules->isEmpty())
                    <section class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200">
                        <div>
                            <div class="font-semibold">{{ $tr('لم يتم ربط أي شكارة بصنف فك بالكيلو بعد', 'No bag-to-kilogram conversion rules are configured yet') }}</div>
                            <div class="mt-0.5 text-xs">{{ $tr('ابحث عن الشكارة أعلاه أو افتح إعداد ربط الشكاير لتحديد عدد الكيلوجرامات لكل شكارة قبل الفتح.', 'Search for a bag above or open Bag opening rules to define how many kilograms each bag yields before opening.') }}</div>
                        </div>
                        @can('products_categories_brands.edit')
                            <flux:button :href="route('inventory.bag-opening', ['settings' => 1, 'store_id' => $store->id])" size="sm" variant="primary" wire:navigate>{{ __('Bag opening rules') }}</flux:button>
                        @endcan
                    </section>
                @else
                    <section class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                        <flux:heading>{{ $tr('الشكاير المربوطة الجاهزة للفتح', 'Configured bags ready to open') }} ({{ $configuredRules->count() }})</flux:heading>
                        <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
                            @foreach($configuredRules as $configuredRule)
                                @php($ruleBag = $configuredRule->bagProduct)
                                @php($ruleLoose = $configuredRule->looseProduct)
                                @continue(! $ruleBag || ! $ruleLoose)
                                @php($ruleStock = $quantity($ruleBagBalances->get($configuredRule->bag_product_id) ?? '0'))
                                <div class="flex flex-wrap items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0">
                                    <div class="text-sm">
                                        <div class="font-semibold">{{ $name($ruleBag) }} <span class="font-mono text-xs text-zinc-500" dir="ltr">· {{ $ruleBag->item_code }}</span></div>
                                        <div class="mt-0.5 text-xs text-zinc-600 dark:text-zinc-300">
                                            1 → <span class="font-mono font-semibold" dir="ltr">{{ $quantity($configuredRule->kilograms_per_bag) }}</span> {{ __('kg') }} ({{ $name($ruleLoose) }})
                                            · {{ $tr('الرصيد:', 'Stock:') }} <span class="font-mono font-semibold" dir="ltr">{{ $ruleStock }}</span>
                                        </div>
                                    </div>
                                    <flux:button :href="route('inventory.bag-opening', ['bag_product_id' => $configuredRule->bag_product_id, 'bag_count' => 1])" size="sm" variant="subtle" wire:navigate>{{ $tr('معاينة / فتح', 'Preview / Open') }}</flux:button>
                                </div>
                            @endforeach
                        </div>
                    </section>
                @endif
            @elseif($configuredRules->isNotEmpty())
                <section class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <flux:heading>{{ $tr('قواعد ربط الشكاير الحالية', 'Existing bag opening rules') }} ({{ $configuredRules->count() }})</flux:heading>
                    <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @foreach($configuredRules as $configuredRule)
                            @php($ruleBag = $configuredRule->bagProduct)
                            @php($ruleLoose = $configuredRule->looseProduct)
                            @continue(! $ruleBag || ! $ruleLoose)
                            <div class="flex flex-wrap items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0">
                                <div class="text-sm">
                                    <div class="font-semibold">{{ $name($ruleBag) }} <span class="font-mono text-xs text-zinc-500" dir="ltr">· {{ $ruleBag->item_code }}</span></div>
                                    <div class="mt-0.5 text-xs text-zinc-600 dark:text-zinc-300">
                                        1 → <span class="font-mono font-semibold" dir="ltr">{{ $quantity($configuredRule->kilograms_per_bag) }}</span> {{ __('kg') }} ({{ $name($ruleLoose) }})
                                    </div>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <flux:button :href="route('inventory.bag-opening', ['settings' => 1, 'store_id' => $store->id, 'bag_product_id' => $configuredRule->bag_product_id])" size="sm" variant="subtle" wire:navigate>{{ __('Edit') }}</flux:button>
                                    @if(auth()->user()->can('inventory_stock_card.open_bag'))
                                        <flux:button :href="route('inventory.bag-opening', ['bag_product_id' => $configuredRule->bag_product_id, 'bag_count' => 1])" size="sm" variant="primary" wire:navigate>{{ __('Open a bag') }}</flux:button>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
        @endif
    </main>
</x-layouts.app>
