<x-layouts::pos :title="__('POS Checkout')" :store="$store ?? $shift?->store" :shift="$shift" :show-close-shift="$context->isReady() && (int) $shift?->cashier_id === auth()->id()">
    <div class="mx-auto w-full max-w-[118rem]" x-data="{ mobileZone: 'products' }" @can('returns.create')@can('returns.submit')x-on:keydown.f7.window="if (!$event.altKey && !$event.ctrlKey && !$event.metaKey) { $event.preventDefault(); window.Livewire?.dispatch('open-pos-refund') }"@endcan @endcan data-pos-workstation>
        @if(!$context->isReady())<div class="mb-2 rounded border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-100">{{ $context->disabledReason }}
            @can('shifts_cash_movements.view')
                <a class="ms-2 font-bold underline" href="{{ route('pos.shift') }}">{{ str_starts_with(app()->getLocale(), 'ar') ? 'إدارة الوردية' : 'Manage shift' }}</a>
            @endcan
        </div>@endif
        @if($context->isReady() && $context->stockStore === null)
            <div role="alert" class="mb-2 rounded border border-amber-200 bg-amber-50 p-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-100">{{ __('The default warehouse is unavailable for this selling outlet.') }}</div>
        @elseif($context->stockStore && $context->stockStore->id !== $store?->id)
            <p class="mb-2 text-xs text-text-muted" data-pos-inventory-location>
                {{ __('Stock warehouse') }} · {{ \App\Support\HumanName::name($context->stockStore) }} <bdi>{{ $context->stockStore->code }}</bdi>
            </p>
        @endif
        @if(session('success'))<div role="status" class="mb-2 rounded border border-emerald-200 bg-emerald-50 p-2 text-xs font-bold text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-100">{{ session('success') }} @if(session('pos_customer_code'))<span dir="ltr">{{ session('pos_customer_code') }}</span>@endif</div>@endif
        @if($errors->any())<div role="alert" class="mb-2 rounded border border-rose-200 bg-rose-50 p-2 text-xs font-bold text-rose-800 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-100">{{ $errors->first() }}</div>@elseif($previewError)<div role="alert" class="mb-2 rounded border border-rose-200 bg-rose-50 p-2 text-xs font-bold text-rose-800 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-100">{{ $previewError }}</div>@endif
        <div class="mb-2 grid {{ auth()->user()->can('returns.create') && auth()->user()->can('returns.submit') ? 'grid-cols-3' : 'grid-cols-2' }} gap-1 rounded bg-indigo-950 p-1 text-white lg:hidden" aria-label="{{ __('POS workspace') }}"><button type="button" x-on:click="mobileZone='products'" x-bind:class="mobileZone==='products' ? 'bg-indigo-700' : ''" class="rounded px-2 py-2 text-xs font-bold">{{ __('Products') }}</button><button type="button" x-on:click="mobileZone='transaction'" x-bind:class="mobileZone==='transaction' ? 'bg-indigo-700' : ''" class="rounded px-2 py-2 text-xs font-bold">{{ __('Current order') }}</button>@can('returns.create') @can('returns.submit')<button type="button" x-on:click="window.Livewire?.dispatch('open-pos-refund')" title="مرتجع (F7)" class="inline-flex items-center justify-center gap-1 rounded bg-rose-700 px-2 py-2 text-xs font-bold"><flux:icon name="arrow-uturn-left" class="size-4" />{{ str_starts_with(app()->getLocale(), 'ar') ? 'مرتجع' : 'Returns' }}</button>@endcan @endcan</div>
        <main dir="ltr" class="grid min-w-0 gap-0 border border-border bg-surface text-text-primary lg:grid-cols-[minmax(0,1.6fr)_minmax(22rem,1fr)]" aria-label="{{ __('Point of sale workspace') }}">
            <section dir="{{ str_starts_with(app()->getLocale(), 'ar') ? 'rtl' : 'ltr' }}" class="min-w-0 lg:border-e lg:border-border" x-bind:class="mobileZone==='products' ? '' : 'hidden lg:block'" data-pos-products-zone>
                @php
                    $isAr = str_starts_with(app()->getLocale(), 'ar');
                @endphp
                <div class="flex min-h-12 flex-wrap items-center gap-1.5 border-b border-border bg-surface px-2 py-1.5 text-xs font-bold text-text-primary" data-pos-lookup-tabs>
                    <a href="{{ route('pos', ['lookup' => 'products']) }}" class="inline-flex h-9 items-center gap-1.5 rounded-lg px-3 transition {{ $lookup === 'products' ? 'bg-primary text-white shadow-sm' : 'bg-surface-muted text-text-primary hover:bg-border' }}">
                        <flux:icon name="cube" class="size-4" />
                        <span>{{ $isAr ? 'المنتجات' : __('Products') }}</span>
                    </a>
                    @can('customers.view')
                        <a href="{{ route('pos', ['lookup' => 'customers']) }}" class="inline-flex h-9 items-center gap-1.5 rounded-lg px-3 transition {{ $lookup === 'customers' ? 'bg-primary text-white shadow-sm' : 'bg-surface-muted text-text-primary hover:bg-border' }}">
                            <flux:icon name="user" class="size-4" />
                            <span>{{ $isAr ? 'العملاء' : __('Customers') }}</span>
                        </a>
                    @endcan
                    <a href="{{ route('pos', ['lookup' => 'invoices']) }}" class="inline-flex h-9 items-center gap-1.5 rounded-lg px-3 transition {{ $lookup === 'invoices' ? 'bg-primary text-white shadow-sm' : 'bg-surface-muted text-text-primary hover:bg-border' }}">
                        <flux:icon name="document-text" class="size-4" />
                        <span>{{ $isAr ? 'الفواتير' : __('Invoices') }}</span>
                    </a>
                    @if($lookup !== 'products')
                        <a href="{{ route('pos', ['lookup' => 'products']) }}" class="ms-auto inline-flex h-9 items-center gap-1 rounded-lg border border-border bg-surface px-3 text-xs font-bold text-primary hover:bg-surface-muted">
                            <span>{{ $isAr ? '← رجوع للمنتجات' : '← Back to products' }}</span>
                        </a>
                    @endif
                </div>
                @if($lookup==='customers')
                    <div class="min-h-[34rem] bg-surface-muted p-3" data-pos-customer-lookup x-data="{ query: @js($customerQuery), results: @js($customerSearchResults->map(fn($customer) => ['id'=>$customer->id,'name'=>str_starts_with(app()->getLocale(),'ar')?($customer->name_ar ?: $customer->name_en):($customer->name_en ?: $customer->name_ar),'phone'=>$customer->phone_display,'code'=>$customer->customer_code,'is_credit'=>in_array($customer->customer_type, ['credit', 'both'], true)])->values()), loading: false, timer: null, requestId: 0, init() { if (this.results.length === 0) { this.fetchNow(); } }, async fetchNow() { const id = ++this.requestId; this.loading = true; try { const response = await fetch(@js(route('pos.customers.search')) + '?q=' + encodeURIComponent(this.query.trim()), {headers: {'Accept':'application/json'}, cache:'no-store'}); if (!response.ok) throw new Error('search'); const body = await response.json(); if (id === this.requestId) this.results = body.data; } catch { if (id === this.requestId) this.results = []; } finally { if (id === this.requestId) this.loading = false; } }, search() { clearTimeout(this.timer); this.timer = setTimeout(() => this.fetchNow(), 180); }, clear() { this.query = ''; this.fetchNow(); this.$refs.fullCustomerInput?.focus(); } }">
                        <div class="mb-2 flex gap-2">
                            <label for="pos-customer-search" class="sr-only">{{ __('Search customer by name, phone, code, or email') }}</label>
                            <div class="relative min-w-0 flex-1">
                                <flux:icon name="magnifying-glass" class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-text-muted" />
                                <input id="pos-customer-search" x-ref="fullCustomerInput" x-model="query" x-on:input="search()" autocomplete="off" autofocus dir="auto" class="h-11 w-full rounded-lg border border-border bg-surface ps-9 pe-9 text-sm font-semibold text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20" placeholder="{{ $isAr ? 'اكتب اسم العميل أو رقم الموبايل…' : __('Search customer by name, phone, code, or email') }}">
                                <button type="button" x-cloak x-show="query.length > 0" x-on:click="clear()" aria-label="{{ __('Clear') }}" class="absolute end-2 top-1/2 flex size-7 -translate-y-1/2 items-center justify-center rounded-md text-text-muted hover:bg-surface-muted hover:text-text-primary"><flux:icon name="x-mark" class="size-4" /></button>
                            </div>
                            @can('customers.create')<button type="button" onclick="document.getElementById('pos-new-customer').showModal()" class="inline-flex h-11 shrink-0 items-center justify-center gap-1.5 rounded-lg bg-green-700 px-4 text-sm font-black text-white hover:bg-green-800 focus-visible:outline-2 focus-visible:outline-green-400"><flux:icon name="plus" class="size-4" /><span>{{ $isAr ? 'عميل جديد' : __('Add New Customer') }}</span></button>@endcan
                        </div>
                        <p x-show="loading" class="p-3 text-xs font-semibold text-text-muted">{{ __('Searching…') }}</p>
                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-3" data-customer-search-results>
                            <template x-for="candidate in results" :key="candidate.id">
                                <form method="POST" action="{{ route('pos.customer.select') }}">
                                    @csrf<input type="hidden" name="customer_id" :value="candidate.id">
                                    <button type="submit" class="flex w-full min-w-0 flex-col items-start gap-1 rounded-lg border border-border bg-surface p-3 text-start text-text-primary shadow-sm transition hover:border-primary hover:bg-primary-soft/30 focus-visible:outline-2 focus-visible:outline-primary">
                                        <div class="flex w-full items-center justify-between gap-2">
                                            <strong class="truncate text-sm font-extrabold" x-text="candidate.name"></strong>
                                            <span x-show="candidate.is_credit" class="shrink-0 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-900 dark:bg-amber-950/60 dark:text-amber-200">{{ $isAr ? 'آجل' : 'Credit' }}</span>
                                        </div>
                                        <span dir="ltr" class="truncate text-xs font-semibold text-text-muted" x-text="candidate.phone || '—'"></span>
                                        <span class="mt-1 text-xs font-bold text-primary">{{ $isAr ? 'اضغط للاختيار ←' : __('Select') }}</span>
                                    </button>
                                </form>
                            </template>
                            <p x-show="!loading && results.length === 0" class="col-span-full p-4 text-center text-sm font-semibold text-text-muted">{{ __('No customer matched this search.') }}</p>
                        </div>
                    </div>
                @elseif($lookup==='invoices')
                    <div class="min-h-[34rem] bg-surface-muted p-3" data-pos-invoice-lookup><form method="GET" action="{{ route('pos') }}" class="flex gap-2"><input type="hidden" name="lookup" value="invoices"><input name="invoice_q" value="{{ $invoiceQuery }}" dir="ltr" autofocus class="h-10 min-w-0 flex-1 border border-border bg-surface px-3 text-sm text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20" placeholder="{{ __('Invoice number or reference') }}"><button class="bg-indigo-800 px-4 text-xs font-bold text-white focus-visible:outline-2 focus-visible:outline-indigo-400">{{ __('Search') }}</button></form>
                        <div class="mt-3 space-y-2">@forelse($invoiceResults as $invoice)<article class="border border-border bg-surface p-3 text-xs text-text-primary"><div class="flex items-start justify-between gap-2"><div><strong dir="ltr" class="text-sm">{{ $invoice->document_number }}</strong><p class="mt-1">{{ $invoice->customer ? \App\Support\HumanName::name($invoice->customer) : __('Walk-in customer') }} · {{ $invoice->approved_at?->format('Y-m-d') }}</p><p class="text-text-muted">{{ str_starts_with(app()->getLocale(), 'ar') ? $invoice->branch?->name_ar : $invoice->branch?->name_en }} · {{ str_starts_with(app()->getLocale(), 'ar') ? $invoice->store?->name_ar : $invoice->store?->name_en }}</p></div><strong><x-money :amount="$invoice->total" :currency="$invoice->currency_code" /></strong></div><ul class="mt-2 border-t border-border pt-2">@foreach($invoice->lines as $line)<li class="flex justify-between gap-2"><span>{{ str_starts_with(app()->getLocale(), 'ar') ? $line->name_ar : $line->name_en }} <span class="text-text-muted" dir="ltr">× {{ \App\Support\ProductQuantity::format($line->quantity) }}</span></span><span><x-money :amount="$line->net_amount" :currency="$invoice->currency_code" /></span></li>@endforeach</ul><div class="mt-2 flex items-center justify-between border-t border-border pt-2"><span>{{ __('Returns') }}: {{ $invoice->retail_returns_count }} @foreach($invoice->retailReturns as $return)<span class="ms-1 rounded bg-surface-muted px-1">{{ __($return->status) }}</span>@endforeach</span><div class="flex gap-3"><a href="{{ route('sales.show',$invoice) }}" target="_blank" class="font-bold text-primary">{{ __('Invoice details') }}</a>@can('returns.create')@can('returns.submit')<button type="button" x-on:click="window.Livewire?.dispatch('open-pos-refund', { invoiceNumber: @js($invoice->document_number) })" class="font-bold text-rose-700 dark:text-rose-300">{{ __('Start return') }}</button>@endcan @endcan</div></div></article>@empty<p class="p-4 text-sm text-text-muted">{{ $invoiceQuery!=='' ? __('No invoice matched this reference.') : __('Search by invoice number to inspect a sale.') }}</p>@endforelse</div>
                    </div>
                @else
<livewire:pos.scale-receiver :key="'scale-'.($activeOrder?->uuid ?? 'disabled')" />
<livewire:pos.product-browser :order-uuid="$activeOrder?->uuid" :key="'products-'.($activeOrder?->uuid ?? 'disabled')" />@endif
            </section>
            {{-- Plain CSS (not new Tailwind classes) so no asset rebuild is needed: on wide screens the order column
                 stays in view while the product grid scrolls, and the totals sit right under the cart. --}}
            <style>@media (min-width: 64rem) { [data-pos-transaction-zone] { position: sticky; top: 0; align-self: start; max-height: 100dvh; overflow-y: auto; } }</style>
            <aside dir="{{ str_starts_with(app()->getLocale(), 'ar') ? 'rtl' : 'ltr' }}" class="relative flex min-w-0 flex-col bg-surface-muted text-text-primary" x-bind:class="mobileZone==='transaction' ? '' : 'hidden lg:flex'" data-pos-transaction-zone aria-label="{{ __('Current transaction') }}">
                <header class="bg-[#454b79] text-white" data-pos-ticket-header><div class="flex min-h-12 items-center gap-1 border-b border-indigo-300/20 px-2"><span class="text-xs font-black">{{ __('Current order') }} #{{ $activeOrder?->sequence_number ?? '—' }}</span>@can('returns.create')@can('returns.submit')<button type="button" x-on:click="window.Livewire?.dispatch('open-pos-refund')" title="مرتجع (F7)" aria-label="{{ str_starts_with(app()->getLocale(), 'ar') ? 'مرتجع (F7)' : 'Returns (F7)' }}" class="inline-flex min-h-9 items-center gap-1 rounded bg-rose-700 px-2 text-xs font-bold text-white hover:bg-rose-800"><flux:icon name="arrow-uturn-left" class="size-4" /><span>{{ str_starts_with(app()->getLocale(), 'ar') ? 'مرتجع' : 'Returns' }}</span><kbd class="text-[10px]">F7</kbd></button>@endcan @endcan<div class="ms-auto flex max-w-[65%] gap-1 overflow-x-auto" data-open-order-tabs>@foreach($openOrders as $openOrder)<form method="POST" action="{{ route('pos.orders.switch') }}">@csrf<input type="hidden" name="open_order_uuid" value="{{ $openOrder->uuid }}"><button type="submit" class="whitespace-nowrap px-2 py-1 text-[11px] font-bold {{ $activeOrder?->id===$openOrder->id ? 'bg-sky-700' : 'bg-indigo-800' }}">#{{ $openOrder->sequence_number }}</button></form>@endforeach</div><form method="POST" action="{{ route('pos.orders.store') }}">@csrf<input type="hidden" name="creation_token" value="{{ (string) \Illuminate\Support\Str::uuid() }}"><button type="submit" title="{{ __('New order') }}" aria-label="{{ __('New order') }}" class="flex size-10 items-center justify-center bg-green-700 text-white"><flux:icon name="plus" class="size-6" /></button></form><details class="pos-action-menu"><summary class="flex size-10 cursor-pointer list-none items-center justify-center bg-indigo-800 text-lg font-black text-white" aria-label="{{ __('Actions') }}">⋯</summary><div class="absolute inset-x-0 top-12 z-40 grid grid-cols-2 gap-2 bg-slate-950/85 p-2 text-center shadow-xl" data-pos-order-actions>
@if(($openOrders->firstWhere('id', $activeOrder?->id)?->lines_count ?? 0) > 0)<form method="POST" action="{{ route('pos.suspend') }}">@csrf<button class="flex min-h-28 w-full flex-col items-center justify-center gap-2 bg-amber-400 p-2 text-sm font-black text-white"><flux:icon name="pause-circle" class="size-6" />{{ __('Hold order') }}</button></form>@endif
@if($activeOrder)<form method="POST" action="{{ route('pos.orders.cancel') }}" onsubmit="return window.confirm({{ \Illuminate\Support\Js::from(__('Cancel this open order? Its draft will be closed without posting a sale.')) }})">@csrf<input type="hidden" name="open_order_uuid" value="{{ $activeOrder->uuid }}"><button class="flex min-h-28 w-full flex-col items-center justify-center gap-2 bg-red-600 p-2 text-sm font-black text-white"><flux:icon name="x-mark" class="size-6" />{{ __('Cancel') }}</button></form>@endif
<a href="{{ route('pos',['lookup'=>'invoices']) }}" class="flex min-h-28 flex-col items-center justify-center gap-2 bg-blue-600 p-2 text-sm font-black text-white"><flux:icon name="document-text" class="size-6" />{{ __('Invoice lookup') }}</a>
@if(($openOrders->firstWhere('id', $activeOrder?->id)?->lines_count ?? 0) > 0)<form method="POST" action="{{ route('pos.cart.clear') }}">@csrf<button class="flex min-h-28 w-full flex-col items-center justify-center gap-2 bg-white p-2 text-sm font-black text-slate-900"><flux:icon name="trash" class="size-6" />{{ __('Clear cart') }}</button></form>@endif
@can('customers.view')<a href="{{ route('pos',['lookup'=>'customers']) }}" class="flex min-h-28 flex-col items-center justify-center gap-2 bg-white p-2 text-sm font-black text-slate-900"><flux:icon name="user" class="size-6" />{{ __('Customer lookup') }}</a>@endcan
<form method="POST" action="{{ route('pos.orders.store') }}">@csrf<input type="hidden" name="creation_token" value="{{ (string) \Illuminate\Support\Str::uuid() }}"><button class="flex min-h-28 w-full flex-col items-center justify-center gap-2 bg-emerald-600 p-2 text-sm font-black text-white"><flux:icon name="plus" class="size-6" />{{ __('New order') }}</button></form>
</div></details></div><div class="flex min-h-10 items-center gap-2 px-3 text-xs"><strong class="truncate">{{ $selectedCustomer ? (str_starts_with(app()->getLocale(), 'ar') ? $selectedCustomer->name_ar : $selectedCustomer->name_en) : __('Walk-in customer') }}</strong><span class="ms-auto">{{ __('Order :number',['number'=>$activeOrder?->sequence_number ?? '—']) }}</span>@if(($openOrders->firstWhere('id', $activeOrder?->id)?->lines_count ?? 0) > 0)<form method="POST" action="{{ route('pos.suspend') }}">@csrf<button class="text-white/90" aria-label="{{ __('Hold order') }}"><flux:icon name="pause-circle" class="size-4" /></button></form>@endif @if($activeOrder)<form method="POST" action="{{ route('pos.orders.cancel') }}" onsubmit="return window.confirm({{ \Illuminate\Support\Js::from(__('Cancel this open order? Its draft will be closed without posting a sale.')) }})">@csrf<input type="hidden" name="open_order_uuid" value="{{ $activeOrder->uuid }}"><button class="text-white/80" aria-label="{{ __('Cancel order :number', ['number'=>$activeOrder->sequence_number]) }}">×</button></form>@endif</div></header>
                @can('customers.view')
                    <section class="relative border-b border-border bg-surface px-3 py-2 text-text-primary" aria-labelledby="pos-customer-heading"
                        x-data="{
                            editing: {{ $selectedCustomer ? 'false' : 'true' }},
                            open: false,
                            query: '',
                            results: [],
                            loading: false,
                            loadedOnce: false,
                            timer: null,
                            requestId: 0,
                            async fetchCustomers() {
                                const id = ++this.requestId;
                                this.loading = true;
                                try {
                                    const res = await fetch(@js(route('pos.customers.search')) + '?q=' + encodeURIComponent(this.query.trim()), { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
                                    if (!res.ok) throw new Error('search');
                                    const body = await res.json();
                                    if (id === this.requestId) { this.results = body.data || []; this.loadedOnce = true; }
                                } catch {
                                    if (id === this.requestId) this.results = [];
                                } finally {
                                    if (id === this.requestId) this.loading = false;
                                }
                            },
                            onFocus() {
                                this.open = true;
                                if (!this.loadedOnce) this.fetchCustomers();
                            },
                            onInput() {
                                this.open = true;
                                clearTimeout(this.timer);
                                this.timer = setTimeout(() => this.fetchCustomers(), 160);
                            },
                            clearInput() {
                                this.query = '';
                                this.open = true;
                                this.fetchCustomers();
                                this.$refs.quickCustomerInput?.focus();
                            }
                        }"
                        x-on:click.outside="open = false"
                        x-on:keydown.escape.window="open = false">
                        <div class="flex items-center justify-between gap-2">
                            <h2 id="pos-customer-heading" class="text-xs font-black text-text-primary">{{ __('Customer') }}</h2>
                            <div class="flex items-center gap-2">
                                @if($selectedCustomer)
                                    <button type="button" x-on:click="editing = !editing; if (editing) { $nextTick(() => { $refs.quickCustomerInput?.focus(); onFocus(); }); }" class="text-xs font-bold text-primary hover:underline">{{ $isAr ? 'تغيير العميل' : 'Change' }}</button>
                                    <form method="POST" action="{{ route('pos.customer.clear') }}">@csrf<button class="text-xs font-bold text-rose-700 hover:underline dark:text-rose-300">{{ $isAr ? 'عميل نقدي' : __('Remove') }}</button></form>
                                @endif
                                @can('customers.create')<button type="button" onclick="document.getElementById('pos-new-customer').showModal()" class="rounded bg-green-700 px-2 py-0.5 text-[11px] font-bold text-white hover:bg-green-800">+ {{ $isAr ? 'جديد' : __('New') }}</button>@endcan
                            </div>
                        </div>
                        @if($selectedCustomer)
                            <div class="mt-1.5 flex items-center justify-between gap-2 rounded-lg border border-primary/30 bg-primary-soft/30 px-2.5 py-1.5 text-xs">
                                <div class="min-w-0">
                                    <strong class="block truncate text-text-primary">{{ $isAr ? ($selectedCustomer->name_ar ?: $selectedCustomer->name_en) : ($selectedCustomer->name_en ?: $selectedCustomer->name_ar) }}</strong>
                                    <span class="text-[11px] text-text-muted" dir="ltr">{{ $selectedCustomer->phone_display ?: $selectedCustomer->customer_code }}</span>
                                </div>
                                @if(in_array($selectedCustomer->customer_type, ['credit', 'both'], true))
                                    <span class="shrink-0 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-900 dark:bg-amber-950/60 dark:text-amber-200">{{ $isAr ? 'آجل' : 'Credit' }}</span>
                                @endif
                            </div>
                        @endif
                        <div x-show="editing" x-cloak class="relative mt-1.5">
                            <div class="relative">
                                <flux:icon name="magnifying-glass" class="pointer-events-none absolute start-2.5 top-1/2 size-4 -translate-y-1/2 text-text-muted" />
                                <input type="text" x-ref="quickCustomerInput" x-model="query" x-on:focus="onFocus()" x-on:input="onInput()" autocomplete="off" dir="auto"
                                    placeholder="{{ $isAr ? 'ابحث عن عميل بالاسم أو الموبايل…' : 'Search customer by name or phone…' }}"
                                    class="h-9 w-full rounded-lg border border-border bg-surface-muted ps-8 pe-8 text-xs font-semibold text-text-primary placeholder:text-text-muted focus:border-primary focus:bg-surface focus:outline-none focus:ring-2 focus:ring-primary/20"
                                    data-pos-inline-customer-search>
                                <button type="button" x-cloak x-show="query.length > 0" x-on:click="clearInput()" aria-label="{{ __('Clear') }}" class="absolute end-1.5 top-1/2 flex size-6 -translate-y-1/2 items-center justify-center rounded text-text-muted hover:bg-surface-muted hover:text-text-primary"><flux:icon name="x-mark" class="size-3.5" /></button>
                            </div>
                            <div x-cloak x-show="open" class="absolute inset-x-0 top-10 z-50 max-h-64 overflow-y-auto rounded-lg border border-border bg-surface shadow-xl" data-pos-inline-customer-results>
                                <p x-show="loading" class="px-3 py-2 text-xs text-text-muted">{{ __('Searching…') }}</p>
                                <template x-for="candidate in results" :key="candidate.id">
                                    <form method="POST" action="{{ route('pos.customer.select') }}" class="border-b border-border last:border-b-0">
                                        @csrf<input type="hidden" name="customer_id" :value="candidate.id">
                                        <button type="submit" class="flex w-full items-center justify-between gap-2 px-3 py-2 text-start text-xs transition hover:bg-primary-soft/40 focus:bg-primary-soft/40 focus:outline-none">
                                            <span class="min-w-0">
                                                <strong class="block truncate font-bold text-text-primary" x-text="candidate.name"></strong>
                                                <span dir="ltr" class="block truncate text-[11px] text-text-muted" x-text="candidate.phone || candidate.code"></span>
                                            </span>
                                            <span x-show="candidate.is_credit" class="shrink-0 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-900 dark:bg-amber-950/60 dark:text-amber-200">{{ $isAr ? 'آجل' : 'Credit' }}</span>
                                        </button>
                                    </form>
                                </template>
                                <p x-show="!loading && results.length === 0" class="px-3 py-2.5 text-center text-xs text-text-muted">{{ $isAr ? 'لا يوجد عميل مطابق — يمكنك إضافة عميل جديد.' : __('No customer matched this search.') }}</p>
                            </div>
                        </div>
                    </section>
                @endcan
                <livewire:pos.cart :key="'cart-'.($activeOrder?->uuid ?? 'disabled')" />
                {{-- Totals sit right under the cart; the column stays in view while products scroll (no mt-auto push to the bottom). --}}<div><livewire:pos.checkout-panel :key="'checkout-'.($activeOrder?->uuid ?? 'disabled')" /></div>
            </aside>
        </main>
    </div>
    @can('customers.create')
        @include('pages.pos.customer-modal')
    @endcan
    @can('returns.create')@can('returns.submit')<livewire:pos.refund-wizard />@endcan @endcan
    @if($completedSale)<dialog open id="pos-sale-success" class="m-auto w-[min(94vw,31rem)] rounded-xl border border-border bg-surface p-4 text-center text-text-primary shadow-2xl backdrop:bg-zinc-950/75"><h2 class="font-black">{{ __('Sale completed successfully') }}</h2><span class="sr-only">{{ __('Invoice / order number') }}</span><p class="my-2 font-mono">{{ $completedSale->document_number }}</p>@if(session('pos.invoice_delivery_warning'))<p role="alert" class="mb-2 border border-amber-200 bg-amber-50 p-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-100">{{ session('pos.invoice_delivery_warning') }}</p>@endif<div class="flex justify-center gap-2">@can('pos_sales.print')<a href="{{ route('pos.receipt.preview',$completedSale) }}" target="_blank" class="bg-green-600 p-2 text-xs font-bold text-white">{{ __('Print receipt') }}</a>@endcan<form method="POST" action="{{ route('pos.orders.store') }}">@csrf<input type="hidden" name="creation_token" value="{{ (string) \Illuminate\Support\Str::uuid() }}"><button class="border border-border bg-surface-muted p-2 text-xs font-bold text-text-primary">{{ __('New order') }}</button></form></div></dialog>@endif
</x-layouts::pos>
