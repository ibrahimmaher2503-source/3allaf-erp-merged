@php($currency = $store?->company?->currency_code ?? $store?->branch?->currency ?? 'EGP')
<section class="flex min-h-56 min-w-0 max-h-[calc(100dvh-17rem)] flex-col overflow-hidden bg-surface-muted text-text-primary" aria-labelledby="pos-cart-heading">
    <header class="border-b border-border px-3 py-2">
        <div class="mt-2 flex items-center justify-between"><h2 id="pos-cart-heading" class="text-sm font-extrabold">{{ __('Cart') }} <span class="text-text-muted">({{ $cart->count() + ($giftCardSale ? 1 : 0) }})</span></h2>@if($cart->isNotEmpty())<button wire:click="clear" wire:confirm="{{ __('Clear every item from this cart?') }}" class="rounded px-2 py-1 text-xs font-semibold text-rose-700 hover:bg-rose-50 focus-visible:outline-2 focus-visible:outline-rose-600 dark:text-rose-300 dark:hover:bg-rose-950/50">{{ __('Clear cart') }}</button>@endif</div>
    </header>
    @if($errors->has('cart') || $error)<div class="px-3 pt-2"><p class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-700 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-200">{{ $errors->first('cart') ?: $error }}</p></div>@endif
    <div wire:loading.delay.class="cursor-wait" wire:key="pos-cart-scroll-{{ $activeOrder?->uuid ?? 'disabled' }}" data-pos-cart-scroll class="min-h-0 flex-1 space-y-2 overflow-y-auto p-2.5" @if(count($lines) > 1) style="max-height: min(48dvh, 32rem); overflow-y: scroll; scrollbar-gutter: stable; overscroll-behavior: contain;" role="region" tabindex="0" aria-label="{{ __('Cart items') }}" @endif>
        @if($giftCardSale)
            <article class="rounded-lg border border-emerald-300 bg-white p-3 text-sm dark:bg-zinc-900" data-gift-card-cart-line>
                <div class="flex items-start justify-between gap-3"><div><strong>{{ __('Gift Card') }}</strong><p class="font-mono text-xs" dir="ltr">{{ $giftCardSale->identifier }}</p><span class="text-xs text-emerald-700">{{ __('Unsold') }} · {{ __('Quantity') }} 1</span></div><div class="text-end"><x-money :amount="$giftCardSale->issued_value" :currency="$currency" /><button type="button" wire:click="removeGiftCard" class="mt-1 block text-xs text-rose-700">{{ __('Remove') }}</button></div></div>
            </article>
        @endif
        {{-- Lines arrive newest first from the open order (PosCartSnapshot). --}}
        @foreach($lines as $index => $line)
            @php($product = $line['product'])
            @php($family = $product->family())
            @php($image = $product->effectiveMainImage())
            @php($computed = $preview['lines'][$index] ?? null)
            @php($up = bcadd($line['quantity'], '1', 6))
            @php($down = bcsub($line['quantity'], '1', 6))
            @php($display = \App\Support\ProductQuantity::format($line['quantity']))
            @php($ar = str_starts_with(app()->getLocale(), 'ar'))
            @php($hasCustomPrice = isset($line['cart']['open_price_amount']))
            @php($hasLineDiscount = bccomp((string) ($line['discount_amount'] ?? '0.00'), '0.00', 2) > 0)
            <div wire:key="pos-cart-line-{{ $product->id }}-{{ $line['cart']['product_unit_id'] ?? 'base' }}" data-pos-cart-line-wrapper>
            <div class="flex flex-wrap items-center justify-between gap-1 px-1 text-[10px] font-semibold {{ ($line['price']->price_source ?? null) === 'quantity_tier_price_list' ? 'rounded bg-emerald-50 py-0.5 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-200' : 'text-cyan-700' }}" data-pos-price-badge>
                <span>{{ __($line['price']->price_label) }}</span>
                <span class="flex items-center gap-2">
                    @if(($line['price']->price_source ?? null) === 'quantity_tier_price_list' && ($line['price']->standard_amount ?? null) !== null)
                        <span class="line-through opacity-75" dir="ltr">{{ number_format((float) $line['price']->standard_amount, 2) }} {{ __('ج.م') }}</span>
                    @endif
                    @if($line['price']->minimum_selling_price !== null)<span dir="ltr">{{ __('الحد الأدنى') }} {{ $line['price']->minimum_selling_price }} {{ __('ج.م') }}</span>@endif
                </span>
            </div>
            <article class="border-b border-border bg-surface p-2 text-text-primary" data-cart-line="{{ $product->id }}"><div class="flex gap-2">@if($image)<img src="{{ route('pos.products.thumbnail', ['product'=>$image->product_id,'attachment'=>$image->attachment_id]) }}" alt="" width="80" height="80" loading="lazy" class="size-11 shrink-0 rounded-md object-cover">@else<div class="flex size-11 shrink-0 items-center justify-center rounded-md bg-surface-muted"><flux:icon name="cube" class="size-5 text-text-muted" /></div>@endif<div class="min-w-0 flex-1"><div class="flex items-start justify-between gap-2"><div class="min-w-0"><span class="block text-[9px] font-semibold text-text-muted">{{ __('Product') }}</span><h3 class="truncate text-xs font-bold">{{ \App\Support\HumanName::name($family) }}</h3><p class="truncate font-mono text-[10px] text-text-muted">{{ $product->item_code }}@if($product->isVariant()) · {{ $product->localizedVariationLabel() }}@endif</p></div><div class="shrink-0 text-end"><span class="block text-[9px] font-semibold text-text-muted">{{ __('Line total') }}</span><strong class="text-xs"><x-money :amount="$computed['net_amount'] ?? '0.00'" :currency="$currency" /></strong></div></div>@if($hasCustomPrice || $hasLineDiscount)<div class="mt-1 flex flex-wrap gap-1.5 text-[10px] font-semibold">@if($hasCustomPrice)<span class="rounded bg-cyan-50 px-1.5 py-0.5 text-cyan-800 dark:bg-cyan-950/50 dark:text-cyan-200">{{ $ar ? 'سعر معدّل' : 'Custom price' }}@if(bccomp((string) $line['unit_price'], (string) $line['price']->amount, 4) !== 0) (<span class="line-through opacity-70" dir="ltr">{{ number_format((float) $line['price']->amount, 2) }}</span>)@endif</span>@endif @if($hasLineDiscount)<span class="rounded bg-amber-50 px-1.5 py-0.5 text-amber-800 dark:bg-amber-950/50 dark:text-amber-200">{{ $ar ? 'خصم السطر' : 'Line discount' }}: − <x-money :amount="$line['discount_amount']" :currency="$currency" /></span>@endif</div>@endif<div class="mt-1.5 flex items-end justify-between"><div>@if($product->productUnits->where('is_sale_unit', true)->isNotEmpty())<select wire:change="unit({{ $product->id }}, $event.target.value)" class="mb-1 h-7 rounded-md border-border bg-surface text-[10px]" aria-label="{{ __('Unit') }}">@foreach($product->productUnits->where('is_sale_unit', true) as $productUnit)<option value="{{ $productUnit->id }}" @selected((int)($line['cart']['product_unit_id']??0)===$productUnit->id)>{{ str_starts_with(app()->getLocale(), 'ar')?$productUnit->unit->name_ar:$productUnit->unit->name_en }}</option>@endforeach</select>@endif<span class="block text-[9px] font-semibold text-text-muted">{{ __('Quantity') }}</span><div class="inline-grid grid-cols-[2rem_3.5rem_2rem] overflow-hidden border border-border bg-surface" wire:key="pos-quantity-{{ $product->id }}-{{ $display }}" x-data="{ draft: @js($display), initial: @js($display), busy: false, async commit(value = this.draft) { if (this.busy || value === this.initial) return; this.busy = true; try { const canonical = await $wire.quantity({{ $product->id }}, value); this.draft = canonical; this.initial = canonical } finally { this.busy = false } }, step(delta) { const current = Number.parseInt(this.initial, 10); if (!Number.isInteger(current)) return; this.commit(String(Math.max(1, current + delta))) } }"><button type="button" x-on:pointerdown.prevent x-on:click="commit('{{ $down }}')" @disabled(bccomp($down,'0',6)<=0) x-bind:disabled="busy || {{ bccomp($down, '0', 6) <= 0 ? 'true' : 'false' }}" class="h-8 text-text-primary hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-primary disabled:text-text-muted" aria-label="{{ __('Decrease quantity') }}">−</button><input type="text" x-model="draft" x-on:keydown.enter.prevent="commit()" x-on:blur="commit()" inputmode="decimal" aria-label="{{ __('Quantity') }}" class="h-8 w-full border-x border-border bg-surface p-0 text-center text-xs font-bold text-text-primary tabular-nums focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"><button type="button" x-on:pointerdown.prevent x-on:click="commit('{{ $up }}')" @disabled(bccomp($line['quantity'], $line['available_quantity'], 6) >= 0) x-bind:disabled="busy || {{ bccomp($line['quantity'], $line['available_quantity'], 6) >= 0 ? 'true' : 'false' }}" class="h-8 text-text-primary hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-primary disabled:cursor-not-allowed disabled:text-text-muted disabled:hover:bg-transparent" aria-label="{{ __('Increase quantity') }}">+</button></div></div><div class="text-end"><span class="block text-[9px] font-semibold text-text-muted">{{ __('Unit price') }}</span><strong class="text-xs"><x-money :amount="$line['unit_price']" :currency="$currency" /></strong></div><button wire:click="remove({{ $product->id }})" title="{{ __('Remove') }}" aria-label="{{ __('Remove') }}" class="flex size-7 items-center justify-center rounded text-rose-700 hover:bg-rose-50 focus-visible:outline-2 focus-visible:outline-rose-600 dark:text-rose-300 dark:hover:bg-rose-950/50"><flux:icon name="trash" class="size-3.5" /></button></div></div></div>
                @if(auth()->user()->can('pos_sales.open_price') || auth()->user()->can('pos_sales.apply_discount'))<details wire:ignore.self data-pos-discount-access class="mt-1.5 border-t border-border pt-1.5"><summary class="cursor-pointer text-[11px] font-bold text-primary focus-visible:outline-2 focus-visible:outline-primary">{{ $ar ? 'تعديل السعر أو الخصم' : __('Adjust price or discount') }}</summary><div class="mt-2 grid gap-2">@can('pos_sales.open_price')<form wire:key="pos-line-price-{{ $product->id }}-{{ (int) ($line['cart']['pricing_revision'] ?? 0) }}" x-data="{ amount: @js(number_format((float) $line['unit_price'], 2, '.', '')), reason: @js((string) ($line['cart']['open_price_reason'] ?? '')), busy: false, async submit() { if (this.busy) return; this.busy = true; try { await $wire.applyLinePrice({{ $product->id }}, String(this.amount ?? ''), String(this.reason ?? '')) } finally { this.busy = false } } }" x-on:submit.prevent="submit()" class="space-y-1"><span class="block text-[10px] font-bold text-text-muted">{{ $ar ? 'تعديل سعر الوحدة' : __('Unit selling price') }}</span><div class="flex flex-wrap gap-1.5"><input x-model="amount" type="number" min="0.0001" step="any" required class="h-8 min-w-24 flex-1 rounded-md border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20" aria-label="{{ __('Unit selling price') }}" placeholder="{{ __('Unit selling price') }}"><input x-model="reason" type="text" class="h-8 min-w-24 flex-1 rounded-md border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20" placeholder="{{ $ar ? 'السبب (اختياري)' : 'Reason (optional)' }}"><button type="submit" x-bind:disabled="busy" class="h-8 rounded-md bg-cyan-700 px-2.5 text-xs font-bold text-white hover:bg-cyan-800 disabled:opacity-60">{{ __('Apply') }}</button>@if($hasCustomPrice)<button type="button" wire:click="resetLinePrice({{ $product->id }})" class="h-8 rounded-md border border-border px-2 text-xs font-semibold text-text-primary hover:bg-surface-muted">{{ $ar ? 'استعادة السعر' : 'Reset price' }}</button>@endif</div></form>@endcan @can('pos_sales.apply_discount')<form wire:key="pos-line-discount-{{ $product->id }}-{{ (int) ($line['cart']['discount_revision'] ?? 0) }}" x-data="{ discount: @js($hasLineDiscount ? number_format((float) $line['discount_amount'], 2, '.', '') : ''), reason: @js((string) ($line['cart']['discount_reason'] ?? '')), busy: false, async submit() { if (this.busy) return; this.busy = true; try { await $wire.applyLineDiscount({{ $product->id }}, String(this.discount ?? ''), String(this.reason ?? '')) } finally { this.busy = false } } }" x-on:submit.prevent="submit()" class="space-y-1"><span class="block text-[10px] font-bold text-text-muted">{{ $ar ? 'خصم على الصنف' : __('Discount amount') }}</span><div class="flex flex-wrap gap-1.5"><input x-model="discount" type="number" min="0.01" step="any" required class="h-8 min-w-24 flex-1 rounded-md border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20" placeholder="{{ __('Discount amount') }}"><input x-model="reason" type="text" class="h-8 min-w-24 flex-1 rounded-md border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20" placeholder="{{ $ar ? 'السبب (اختياري)' : 'Reason (optional)' }}"><button type="submit" x-bind:disabled="busy" class="h-8 rounded-md bg-cyan-700 px-2.5 text-xs font-bold text-white hover:bg-cyan-800 disabled:opacity-60">{{ __('Apply') }}</button>@if($hasLineDiscount)<button type="button" wire:click="removeLineDiscount({{ $product->id }})" class="h-8 rounded-md border border-rose-300 px-2 text-xs font-semibold text-rose-700 hover:bg-rose-50 dark:border-rose-900 dark:text-rose-300">{{ __('Remove') }}</button>@endif</div></form>@endcan</div></details>@endif
            </article>
            </div>
        @endforeach
        @if($lines === [] && ! $giftCardSale)
            <div class="flex min-h-36 flex-col items-center justify-center px-4 text-center text-text-muted"><flux:icon name="shopping-cart" class="size-7" /><div class="mt-2 flex items-center gap-2"><p class="text-sm font-bold text-text-primary">{{ __('Cart is empty') }}</p><x-context-help :title="__('Cart is empty')" :label="__('Open contextual help')"><p>{{ __('Scan a barcode or select a product.') }}</p></x-context-help></div></div>
        @endif
    </div>
    @if($giftCardSale && ! $preview)<footer class="shrink-0 border-t border-border bg-surface px-3 py-2"><div class="flex items-center justify-between"><span class="text-xs font-semibold text-text-muted">{{ __('Cart total') }}</span><strong class="text-lg"><x-money :amount="$giftCardSale->issued_value" :currency="$currency" /></strong></div></footer>@endif
    @if($preview)<footer class="max-h-[45vh] shrink-0 overflow-y-auto border-t border-border bg-surface px-3 py-2">
        @if(! $giftCardSale) @can('pos_sales.apply_discount')
            <details wire:ignore.self class="mb-2 text-xs" data-cart-discount><summary class="cursor-pointer font-bold text-primary">{{ $discountType ? (str_starts_with(app()->getLocale(), 'ar') ? 'تعديل خصم السلة' : 'Edit cart discount') : (str_starts_with(app()->getLocale(), 'ar') ? 'إضافة خصم' : 'Add discount') }}</summary>
                <div class="mt-2 flex flex-wrap items-end gap-2"><label class="min-w-24 flex-1">{{ __('Discount type') }}<select wire:model="invoiceDiscountType" class="mt-1 w-full rounded border border-border bg-surface p-1"><option value="fixed">{{ str_starts_with(app()->getLocale(), 'ar') ? 'مبلغ ثابت' : 'Fixed amount' }}</option><option value="percentage">{{ __('Percentage') }} %</option></select></label><label class="min-w-24 flex-1">{{ str_starts_with(app()->getLocale(), 'ar') ? 'قيمة الخصم' : 'Discount value' }}<input wire:model="invoiceDiscountValue" type="number" min="0" max="{{ $invoiceDiscountType === 'percentage' ? 100 : '' }}" step="0.01" class="mt-1 w-full rounded border border-border bg-surface p-1" placeholder="{{ $discountType ? $discountValue : '0.00' }}"></label><button type="button" wire:click="saveInvoiceDiscount" class="rounded bg-primary px-3 py-1.5 font-bold text-white">{{ __('Apply') }}</button>@if($discountType)<button type="button" wire:click="removeInvoiceDiscount" class="rounded border border-rose-300 px-3 py-1.5 text-rose-700">{{ __('Remove') }}</button>@endif</div>
                @error('invoiceDiscountValue')<p role="alert" class="mt-1 text-rose-700">{{ $message }}</p>@enderror
                @if($discountType)<p class="mt-1 text-text-muted">{{ str_starts_with(app()->getLocale(), 'ar') ? 'خصم السلة' : 'Cart discount' }}: <x-money :amount="$preview['invoice_discount']" :currency="$currency" /></p>@endif
            </details>
        @endcan
        @can('pos_sales.create')
            @php($isAr = str_starts_with(app()->getLocale(), 'ar'))
            @php($chargeLabels = \App\Modules\Retail\Support\SaleChargeTypes::labels())
            <details wire:ignore.self class="mb-2 text-xs" data-cart-charges>
                <summary class="cursor-pointer font-bold text-cyan-700 dark:text-cyan-300">
                    {{ $isAr ? 'بنود إضافية (مشال / نقل / تصحيح يدوي)' : 'Extra charges (porterage / transport / manual)' }}
                    @if(($orderCharges ?? collect())->isNotEmpty())
                        <span class="ms-1 rounded bg-cyan-100 px-1.5 py-0.5 text-[10px] font-bold text-cyan-900 dark:bg-cyan-900/50 dark:text-cyan-100">{{ $orderCharges->count() }}</span>
                    @endif
                </summary>
                <div class="mt-2 space-y-2">
                    @if(($orderCharges ?? collect())->isNotEmpty())
                        <ul class="space-y-1">
                            @foreach($orderCharges as $charge)
                                <li wire:key="pos-charge-{{ $charge->id }}" class="flex items-center justify-between gap-2 rounded border border-border bg-surface-muted px-2 py-1">
                                    <div class="min-w-0">
                                        <span class="font-semibold">{{ \App\Modules\Retail\Support\SaleChargeTypes::label($charge->charge_type) }}</span>
                                        @if(filled($charge->notes))<span class="text-text-muted"> · {{ $charge->notes }}</span>@endif
                                    </div>
                                    <div class="flex shrink-0 items-center gap-2">
                                        <strong class="tabular-nums {{ bccomp((string) $charge->amount, '0', 2) < 0 ? 'text-rose-700 dark:text-rose-300' : '' }}"><x-money :amount="$charge->amount" :currency="$currency" /></strong>
                                        <button type="button" wire:click="removeCharge({{ $charge->id }})" class="text-[11px] font-bold text-rose-700 hover:underline dark:text-rose-300" aria-label="{{ __('Remove') }}">×</button>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <div class="grid gap-1.5 sm:grid-cols-2">
                        <label class="block">
                            <span class="text-[10px] font-semibold text-text-muted">{{ $isAr ? 'نوع البند' : 'Charge type' }}</span>
                            <select wire:model.live="newChargeType" class="mt-0.5 w-full rounded border border-border bg-surface p-1 text-xs">
                                @foreach($chargeLabels as $typeKey => $typeLabel)
                                    <option value="{{ $typeKey }}">{{ $typeLabel }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="block">
                            <span class="text-[10px] font-semibold text-text-muted">{{ $newChargeType === 'manual_adjustment' ? ($isAr ? 'المبلغ (+ أو -)' : 'Amount (+ or -)') : ($isAr ? 'المبلغ' : 'Amount') }}</span>
                            <input wire:model="newChargeAmount" type="number" step="0.01" @if($newChargeType !== 'manual_adjustment') min="0.01" @endif class="mt-0.5 w-full rounded border border-border bg-surface p-1 text-xs" placeholder="{{ $newChargeType === 'manual_adjustment' ? '+/- 0.00' : '0.00' }}">
                        </label>
                    </div>
                    <div class="flex gap-1.5">
                        <input wire:model="newChargeNotes" type="text" maxlength="255" class="min-w-0 flex-1 rounded border border-border bg-surface px-2 py-1 text-xs" placeholder="{{ $isAr ? 'ملاحظة (اختياري)' : 'Note (optional)' }}">
                        <button type="button" wire:click="addCharge" class="shrink-0 rounded bg-cyan-700 px-3 py-1 font-bold text-white hover:bg-cyan-800">{{ $isAr ? 'إضافة' : __('Add') }}</button>
                    </div>
                    @if($newChargeType === 'manual_adjustment')
                        <p class="text-[10px] text-text-muted">{{ $isAr ? 'التصحيح اليدوي يقبل قيمة موجبة (إضافة) أو سالبة (خصم).' : 'Manual correction accepts positive (addition) or negative (deduction) values.' }}</p>
                    @endif
                    @error('newChargeAmount')<p role="alert" class="text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
                </div>
            </details>
        @endcan @endif
        @if(bccomp((string) ($preview['charges_total'] ?? '0'), '0', 2) !== 0)
            <div class="mb-1 flex items-center justify-between text-xs"><span class="text-text-muted">{{ str_starts_with(app()->getLocale(), 'ar') ? 'بنود إضافية' : 'Extra charges' }}</span><strong class="tabular-nums"><x-money :amount="$preview['charges_total']" :currency="$currency" /></strong></div>
        @endif
        <div class="flex items-center justify-between"><span class="text-xs font-semibold text-text-muted">{{ __('Cart total') }}</span><strong class="text-lg text-text-primary"><x-money :amount="$preview['total']" :currency="$currency" /></strong></div></footer>@endif
</section>
