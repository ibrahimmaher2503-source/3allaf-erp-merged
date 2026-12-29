@php
    $isArabic = str_starts_with(app()->getLocale(), 'ar');
    $tr = static fn (string $ar, string $en): string => $isArabic ? $ar : __($en);
    $customerDisplay = $sale->customer
        ? ($isArabic ? ($sale->customer->name_ar ?: $sale->customer->name_en) : ($sale->customer->name_en ?: $sale->customer->name_ar))
        : $tr('عميل نقدي (بدون اسم)', 'Walk-in customer');
@endphp

<x-layouts::app :title="__('Sale :number', ['number' => $sale->document_number ?: $sale->id])">
    <div class="mx-auto w-full max-w-6xl space-y-4 p-4 sm:p-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="flex items-center gap-2">
                <flux:heading size="xl">{{ $sale->document_number ?: __('Sale #:id', ['id' => $sale->id]) }}</flux:heading>
                <x-context-help :title="$sale->document_number ?: __('Sale #:id', ['id' => $sale->id])" :label="__('Open contextual help')">
                    <p>{{ __('Retail sale source, financial snapshots, payments, and stock-linked lines.') }}</p>
                </x-context-help>
            </div>
            <div class="flex flex-wrap gap-2">
                @if ($sale->status === 'approved')
                    @can('pos_sales.print')
                        <flux:button href="{{ route('sales.receipt.thermal', $sale) }}" target="_blank" variant="subtle" icon="printer">{{ __('Thermal receipt') }}</flux:button>
                        <flux:button href="{{ route('sales.print', $sale) }}" target="_blank" variant="subtle" icon="document-text">{{ __('A4 invoice') }}</flux:button>
                    @endcan
                    @can('gift_receipts.issue')
                        <flux:button href="{{ route('gift.receipts.index', ['sale_id' => $sale->id]) }}" variant="subtle" icon="gift">{{ __('Issue Gift Receipt') }}</flux:button>
                    @endcan
                @endif
                @if($giftCardSale)@can('pos_sales.print')<flux:button href="{{ route('pos.receipt.preview', $sale) }}" target="_blank" variant="subtle" icon="printer">{{ __('Print receipt') }}</flux:button>@endcan @endif
                <flux:button href="{{ route('sales.index') }}" variant="subtle">{{ __('Back') }}</flux:button>
            </div>
        </div>

        @if (session('success'))<flux:callout variant="success" icon="check-circle">{{ session('success') }}</flux:callout>@endif
        @if ($errors->any())<flux:callout variant="danger" icon="exclamation-triangle">{{ $errors->first() }}</flux:callout>@endif

        @if ($sale->status === 'reversed')
            <flux:callout variant="warning" icon="arrow-uturn-left">
                {{ $tr('تم إلغاء وعكس هذه الفاتورة؛ تم إرجاع كمياتها إلى المخزن وإلغاء أثرها من حساب العميل.', 'This sale has been reversed; its inventory movements and customer balance impact were reversed.') }}
            </flux:callout>
        @endif

        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                <div class="text-xs text-zinc-500">{{ __('Customer') }}</div>
                <div class="mt-1 font-semibold">
                    @if ($sale->customer && auth()->user()->can('customers.view'))
                        <a href="{{ route('customers.show', $sale->customer) }}" class="text-cyan-700 hover:underline dark:text-cyan-400" wire:navigate>{{ $customerDisplay }}</a>
                    @else
                        {{ $customerDisplay }}
                    @endif
                </div>
            </div>
            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900"><div class="text-xs text-zinc-500">{{ __('Store') }}</div><div class="mt-1 font-semibold">{{ $isArabic ? $sale->store->name_ar : $sale->store->name_en }}</div></div>
            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900"><div class="text-xs text-zinc-500">{{ __('Cashier') }}</div><div class="mt-1 font-semibold">{{ $sale->cashier->name }}</div></div>
            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900"><div class="text-xs text-zinc-500">{{ __('Status') }}</div><div class="mt-1"><x-status.badge :status="$sale->status" /></div></div>
            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900"><div class="text-xs text-zinc-500">{{ __('Approved') }}</div><div class="mt-1 font-semibold">{{ $sale->approved_at?->format('Y-m-d H:i') ?? '—' }}</div></div>
        </div>

        <x-tables.data-panel :title="__('Sale lines')" :description="__('Products, quantities, prices, and discounts recorded on this sale.')">
            <table class="data-table min-w-[980px] text-sm" aria-label="{{ __('Sale lines') }}">
                <thead><tr><th scope="col">{{ __('Product') }}</th><th scope="col" class="text-end">{{ __('Quantity') }}</th><th scope="col" class="text-end">{{ __('Original price') }}</th><th scope="col" class="text-end">{{ __('Selling price') }}</th><th scope="col" class="text-end">{{ __('Gross') }}</th><th scope="col" class="text-end">{{ __('Discount') }}</th><th scope="col" class="text-end">{{ __('Line total') }}</th><th scope="col">{{ __('Pricing context') }}</th></tr></thead>
                <tbody>
                    @if($giftCardSale)<tr><td><strong>{{ __('Gift Card') }}</strong><div class="font-mono text-xs" dir="ltr">{{ $giftCardSale->giftCard?->identifier }}</div></td><td class="text-end">1</td><td class="text-end"><x-money :amount="$giftCardSale->giftCard?->issued_value" :currency="$sale->currency_code" /></td><td class="text-end"><x-money :amount="$giftCardSale->giftCard?->issued_value" :currency="$sale->currency_code" /></td><td class="text-end"><x-money :amount="$sale->subtotal" :currency="$sale->currency_code" /></td><td class="text-end">—</td><td class="text-end"><x-money :amount="$sale->total" :currency="$sale->currency_code" /></td><td>{{ __('Face value') }}</td></tr>@endif
                    @foreach ($sale->lines as $line)
                        <tr>
                            <td><div class="font-medium">{{ str_starts_with(app()->getLocale(), 'ar') ? $line->name_ar : $line->name_en }}</div><div class="text-xs text-text-muted">{{ $line->item_code }}</div><x-variant-snapshot :snapshot="$line->variant_snapshot" class="mt-1 block" /></td>
                            <td class="text-end tabular-nums"><x-product-quantity :value="$line->quantity" /></td>
                            <td class="text-end"><x-money :amount="\App\Modules\Retail\Support\DecimalMoney::round((string) ($line->reference_price ?? $line->unit_price))" :currency="$sale->currency_code" /></td>
                            <td class="text-end"><x-money :amount="\App\Modules\Retail\Support\DecimalMoney::round((string) $line->unit_price)" :currency="$sale->currency_code" /></td>
                            <td class="text-end"><x-money :amount="$line->gross_amount" :currency="$sale->currency_code" /></td>
                            <td class="text-end"><x-money :amount="$line->discount_amount" :currency="$sale->currency_code" :muted="true" />@if ($line->discount_type)<div class="text-xs text-text-muted">{{ __(str_replace('_', ' ', ucfirst($line->discount_type))) }}</div>@endif</td>
                            <td class="text-end font-semibold"><x-money :amount="$line->net_amount" :currency="$sale->currency_code" /></td>
                            <td>@if ($line->is_open_price)<x-status.badge status="override" :label="__('Open price')" /><div class="mt-1 max-w-48 text-xs text-text-muted">{{ $line->open_price_reason }}</div>@else<span class="text-text-muted">{{ __('Approved price') }}</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-tables.data-panel>

        <div class="grid gap-4 lg:grid-cols-2">
            <section class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                <flux:heading size="lg">{{ __('Financial reconciliation') }}</flux:heading>
                <dl class="mt-4 space-y-2 text-sm">
                    <div class="flex justify-between gap-4"><dt class="text-zinc-500">{{ __('Gross subtotal') }}</dt><dd><x-money :amount="$sale->subtotal" :currency="$sale->currency_code" /></dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-zinc-500">{{ __('Discount total') }}</dt><dd><x-money :amount="$sale->discount_total" :currency="$sale->currency_code" /></dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-zinc-500">{{ __('Post-discount net') }}</dt><dd><x-money :amount="bcsub((string) $sale->subtotal, (string) $sale->discount_total, 2)" :currency="$sale->currency_code" /></dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-zinc-500">{{ __('Tax') }}@if ($sale->tax_applicable) · {{ $sale->tax_rate_snapshot }}%@endif</dt><dd><x-money :amount="$sale->tax_total" :currency="$sale->currency_code" /></dd></div>
                    @if ($sale->charges->isNotEmpty() || bccomp((string) ($sale->charges_total ?? '0'), '0', 2) !== 0)
                        @foreach ($sale->charges as $charge)
                            <div class="flex justify-between gap-4">
                                <dt class="text-zinc-500">{{ \App\Modules\Retail\Support\SaleChargeTypes::label($charge->charge_type) }}@if(filled($charge->notes)) · {{ $charge->notes }}@endif</dt>
                                <dd><x-money :amount="$charge->amount" :currency="$sale->currency_code" /></dd>
                            </div>
                        @endforeach
                        @if ($sale->charges->count() > 1 || ($sale->charges->isEmpty() && bccomp((string) ($sale->charges_total ?? '0'), '0', 2) !== 0))
                            <div class="flex justify-between gap-4 font-medium">
                                <dt class="text-zinc-600 dark:text-zinc-300">{{ $tr('إجمالي البنود الإضافية', 'Extra charges total') }}</dt>
                                <dd><x-money :amount="$sale->charges_total" :currency="$sale->currency_code" /></dd>
                            </div>
                        @endif
                    @endif
                    <div class="flex justify-between gap-4 border-t border-zinc-200 pt-2 font-semibold dark:border-zinc-700"><dt>{{ __('Final total') }}</dt><dd><x-money :amount="$sale->total" :currency="$sale->currency_code" /></dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-zinc-500">{{ __('Cash rounding') }}</dt><dd><x-money :amount="$sale->cash_rounding_amount" :currency="$sale->currency_code" /></dd></div>
                    <div class="flex justify-between gap-4 font-semibold"><dt>{{ __('Payable / payment total') }}</dt><dd><x-money :amount="$sale->payable_total" :currency="$sale->currency_code" /> / <x-money :amount="$sale->paid_total" :currency="$sale->currency_code" /></dd></div>
                    <div class="flex justify-between gap-4"><dt class="text-zinc-500">{{ __('Change') }}</dt><dd><x-money :amount="$sale->change_total" :currency="$sale->currency_code" /></dd></div>
                </dl>
            </section>

            <section class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                <flux:heading size="lg">{{ __('Payments') }}</flux:heading>
                <div class="mt-4 space-y-3">
                    @forelse ($sale->payments as $payment)
                        <div class="rounded-lg border border-zinc-200 p-3 text-sm dark:border-zinc-700">
                            <div class="flex justify-between gap-3"><span class="font-semibold">{{ str_starts_with(app()->getLocale(), 'ar') ? $payment->paymentMethod->name_ar : $payment->paymentMethod->name_en }}@if($payment->cashAccount)<span class="ms-1 text-xs font-normal text-zinc-500">· {{ str_starts_with(app()->getLocale(), 'ar') ? $payment->cashAccount->name_ar : ($payment->cashAccount->name_en ?: $payment->cashAccount->name_ar) }}</span>@endif</span><span class="font-semibold"><x-money :amount="$payment->amount" :currency="$sale->currency_code" /></span></div>
                            @if ($payment->evidence_reference)<div class="mt-1 text-xs text-zinc-500">{{ __('Transaction reference') }}: <span class="font-mono" dir="ltr">{{ $payment->evidence_reference }}</span></div>@endif
                            @if ($payment->tendered_amount !== null)<div class="mt-1 text-xs text-zinc-500">{{ __('Tendered') }} <x-money :amount="$payment->tendered_amount" /> · {{ __('Change') }} <x-money :amount="$payment->change_amount" /></div>@endif
                            @if ($payment->evidenceAttachment && auth()->user()->can('pos_sales.payment_evidence_view'))<a class="mt-2 inline-block text-xs text-blue-600 hover:underline" href="{{ route('payments.evidence.show', $payment->evidenceAttachment) }}" target="_blank">{{ __('View protected payment evidence') }}</a>@endif
                        </div>
                    @empty
                        <div class="rounded-lg border border-dashed border-zinc-300 p-6 text-center text-zinc-500 dark:border-zinc-700">{{ __('No payments have been posted.') }}</div>
                    @endforelse
                </div>
            </section>
        </div>
        @if ($sale->status === 'approved' && ($canManageSaleCorrection ?? false))
            <section class="space-y-4 rounded-xl border border-amber-300/70 bg-amber-50/40 p-4 dark:border-amber-800/60 dark:bg-amber-950/20">
                <div>
                    <flux:heading size="lg">{{ $tr('تصحيح أو إلغاء الفاتورة', 'Sale correction & cancellation') }}</flux:heading>
                    <flux:text class="mt-1 text-xs">
                        {{ $tr('كل تعديل يُحفظ مع السبب في سجل المراجعة دون تغيير الأصناف أو أرقام الفاتورة المعتمدة.', 'Every correction requires a reason and is recorded in the audit log.') }}
                    </flux:text>
                </div>

                <div class="grid gap-4 lg:grid-cols-2">
                    {{-- Reassign customer --}}
                    <div class="space-y-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
                        <flux:heading size="md">{{ $tr('تغيير العميل على الفاتورة', 'Reassign customer') }}</flux:heading>
                        @if (! ($saleCorrectionContext['can_reassign'] ?? false))
                            <flux:callout variant="warning" icon="exclamation-triangle">{{ $saleCorrectionContext['reassign_blocker'] ?? $saleCorrectionContext['linked_blocker'] }}</flux:callout>
                        @else
                            <form method="POST" action="{{ route('sales.reassign-customer', $sale) }}" class="space-y-3">
                                @csrf
                                <input type="hidden" name="lock_version" value="{{ $sale->lock_version }}">
                                <div>
                                    <label for="reassign-customer-id" class="mb-1 block text-xs font-semibold text-zinc-700 dark:text-zinc-300">{{ $tr('العميل الصحيح', 'Correct customer') }}</label>
                                    <select id="reassign-customer-id" name="customer_id" class="block h-10 w-full rounded-lg border border-zinc-300 bg-white px-3 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                        @if (! ($saleCorrectionContext['has_outstanding'] ?? false))
                                            <option value="" @selected($sale->customer_id === null)>{{ $tr('عميل نقدي (بدون اسم)', 'Walk-in customer (no account)') }}</option>
                                        @endif
                                        @foreach ($eligibleCustomers as $candidateCustomer)
                                            @php($candName = $isArabic ? ($candidateCustomer->name_ar ?: $candidateCustomer->name_en) : ($candidateCustomer->name_en ?: $candidateCustomer->name_ar))
                                            <option value="{{ $candidateCustomer->id }}" @selected((int) old('customer_id', $sale->customer_id) === (int) $candidateCustomer->id)>
                                                {{ $candName }}{{ $candidateCustomer->phone_display ? ' · '.$candidateCustomer->phone_display : '' }}
                                            </option>
                                        @endforeach
                                    </select>
                                    @if ($saleCorrectionContext['has_outstanding'] ?? false)
                                        <p class="mt-1 text-xs text-zinc-500">{{ $tr('تظهر هنا حسابات العملاء المفعّل لهم الآجل فقط لأن على الفاتورة رصيداً متبقياً.', 'Only credit-enabled customers are listed because this invoice has an unpaid balance.') }}</p>
                                    @endif
                                </div>
                                <flux:input name="reason" :label="$tr('سبب تغيير العميل (إلزامي)', 'Reason (required)')" :value="old('reason')" minlength="3" maxlength="500" required />
                                <flux:button type="submit" variant="primary" icon="user">{{ $tr('حفظ العميل الجديد', 'Save customer') }}</flux:button>
                            </form>
                        @endif
                    </div>

                    {{-- Reverse & reopen in POS (full edit: items, quantities, units, prices, discounts, customer) --}}
                    <div class="space-y-3 rounded-xl border border-cyan-200 bg-white p-4 dark:border-cyan-900/60 dark:bg-zinc-900">
                        <flux:heading size="md">{{ $tr('تعديل كامل الفاتورة في الـ POS (أصناف / كميات / أسعار / عميل)', 'Edit full invoice in POS (items / qty / prices / customer)') }}</flux:heading>
                        @if (! ($saleCorrectionContext['can_reopen_pos'] ?? false))
                            <flux:callout variant="warning" icon="exclamation-triangle">
                                {{ $saleCorrectionContext['linked_blocker'] ?: ($saleCorrectionContext['closed_shift_blocker'] ?: $saleCorrectionContext['reopen_pos_blocker']) }}
                            </flux:callout>
                        @else
                            <p class="text-xs text-zinc-600 dark:text-zinc-300">
                                {{ $tr('يعكس الفاتورة القديمة بالكامل (يرجّع المخزون وكاش الوردية وأي سداد مديونية من الباقي) وينقل كل أصنافها وعميلها فورًا إلى سلة جديدة في الـ POS لتعديل أي صنف أو كمية أو سعر وإعادة الاعتماد بكل التحققات المحاسبية والمخزنية.', 'Reverses this sale (restoring stock, drawer cash, and any change-to-debt payment) and opens all its items and customer in a new POS cart for validated editing.') }}
                            </p>
                            <form method="POST" action="{{ route('sales.reopen-pos', $sale) }}" class="space-y-3" onsubmit="return confirm('{{ $tr('سيتم عكس هذه الفاتورة وفتح أصنافها في شاشة الـ POS للتعديل. هل تريد المتابعة؟', 'This will reverse the current sale and open its items in POS for editing. Continue?') }}');">
                                @csrf
                                <input type="hidden" name="lock_version" value="{{ $sale->lock_version }}">
                                <flux:input name="reason" :label="$tr('سبب تعديل الفاتورة (إلزامي)', 'Edit reason (required)')" :value="old('reason')" minlength="3" maxlength="500" required />
                                <flux:button type="submit" variant="primary" icon="pencil-square">{{ $tr('عكس وإعادة فتح للتعديل في POS', 'Reverse & reopen in POS') }}</flux:button>
                            </form>
                        @endif
                    </div>

                    {{-- Reverse / cancel sale --}}
                    <div class="space-y-3 rounded-xl border border-rose-200 bg-white p-4 dark:border-rose-900/60 dark:bg-zinc-900 lg:col-span-2">
                        <flux:heading size="md">{{ $tr('إلغاء / عكس الفاتورة بالكامل (بدون إعادة فتح)', 'Reverse / cancel entire sale') }}</flux:heading>
                        @if (! ($saleCorrectionContext['can_reverse'] ?? false))
                            <flux:callout variant="warning" icon="exclamation-triangle">
                                {{ $saleCorrectionContext['linked_blocker'] ?: $saleCorrectionContext['closed_shift_blocker'] }}
                            </flux:callout>
                            @if (! empty($saleCorrectionContext['closed_shift_blocker']) && (auth()->user()->can('returns.view') || auth()->user()->can('returns_exchanges_gift_instruments.view')))
                                <flux:button href="{{ route('returns.index', ['source_sale_id' => $sale->id]) }}" variant="subtle" icon="arrow-uturn-left" wire:navigate>{{ $tr('الانتقال إلى شاشة المرتجع لهذه الفاتورة', 'Open return for this sale') }}</flux:button>
                            @endif
                        @else
                            <p class="text-xs text-zinc-600 dark:text-zinc-300">
                                {{ $tr('سيؤدي الإلغاء إلى إرجاع كميات الأصناف إلى المخزن، وتصفير مديونية الفاتورة على العميل، وإرجاع أي مديونية سُدّدت من باقي الفاتورة، ووسم الفاتورة كـ«ملغاة / معكوسة».', 'Reversing returns all sold quantities to stock, removes invoice debt from the customer account, restores any prior debt paid from cash change, and marks this sale as reversed.') }}
                            </p>
                            <form method="POST" action="{{ route('sales.reverse', $sale) }}" class="space-y-3" onsubmit="return confirm('{{ $tr('هل أنت متأكد من إلغاء وعكس هذه الفاتورة بالكامل وإرجاع مخزونها؟', 'Are you sure you want to reverse this sale and restore stock?') }}');">
                                @csrf
                                <input type="hidden" name="lock_version" value="{{ $sale->lock_version }}">
                                <flux:input name="reason" :label="$tr('سبب الإلغاء (إلزامي)', 'Cancellation reason (required)')" :value="old('reason')" minlength="3" maxlength="500" required />
                                <flux:button type="submit" variant="danger" icon="x-circle">{{ $tr('إلغاء وعكس الفاتورة', 'Reverse / cancel sale') }}</flux:button>
                            </form>
                        @endif
                    </div>
                </div>
            </section>
        @endif
    </div>
</x-layouts::app>
