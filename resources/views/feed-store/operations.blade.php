<x-layouts::app :title="__('Feed store operations')">
<x-app.page :title="__('Feed store operations')" :description="__('Record credit settlements, expenses, treasury accounts, and inventory batches.')" :breadcrumbs="__('Operations')" max-width="7xl" class="space-y-6">
    @if(session('success'))
        <flux:callout variant="success" icon="check-circle">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span>{{ session('success') }}</span>
                @if(session('drawer_movement_shift_id') && Route::has('pos.shift.cash-movement.form'))
                    <a href="{{ route('pos.shift.cash-movement.form', session('drawer_movement_shift_id')) }}" class="font-semibold underline">
                        {{ str_starts_with(app()->getLocale(), 'ar') ? 'عرض حركة درج الكاشير (وردية #'.session('drawer_movement_shift_id').')' : 'View cashier drawer movements (Shift #'.session('drawer_movement_shift_id').')' }}
                    </a>
                @endif
            </div>
        </flux:callout>
    @endif
    @if($errors->any())<flux:callout variant="danger" icon="exclamation-triangle">{{ $errors->first() }}</flux:callout>@endif

    @php
        $isArabic = str_starts_with(app()->getLocale(), 'ar');
        $localizedName = fn ($record) => $record ? ($isArabic ? ($record->name_ar ?: $record->name_en) : ($record->name_en ?: $record->name_ar)) : '—';
        $cashMethodIds = $methods->filter->isCash()->pluck('id')->map(fn ($id) => (string) $id)->values();
        $bankMethodIds = $methods->filter(fn ($m) => \App\Modules\Platform\Support\PaymentMethodSemantics::requiredCashAccountType($m->type) === 'bank')->pluck('id')->map(fn ($id) => (string) $id)->values();
        $walletMethodIds = $methods->filter(fn ($m) => \App\Modules\Platform\Support\PaymentMethodSemantics::requiredCashAccountType($m->type) === 'wallet')->pluck('id')->map(fn ($id) => (string) $id)->values();
        $cashAccountsList = $accounts->where('type', 'cash')->values();
        $bankAccountsList = $accounts->where('type', 'bank')->values();
        $walletAccountsList = $accounts->where('type', 'wallet')->values();
        $cashAccountIds = $cashAccountsList->pluck('id')->map(fn ($id) => (string) $id)->values();
        $bankAccountIds = $bankAccountsList->pluck('id')->map(fn ($id) => (string) $id)->values();
        $walletAccountIds = $walletAccountsList->pluck('id')->map(fn ($id) => (string) $id)->values();
        $defaultBankAccountId = $bankAccountsList->count() === 1 ? (string) $bankAccountsList->first()->id : '';
        $defaultWalletAccountId = $walletAccountsList->count() === 1 ? (string) $walletAccountsList->first()->id : '';
        $defaultCashMethodId = (string) ($methods->first(fn ($m) => $m->isCash())?->id ?? '');
    @endphp

    <nav aria-label="{{ __('Operations') }}" class="sticky top-2 z-20 -mx-1 overflow-x-auto rounded-xl border border-border bg-surface/95 p-1 shadow-sm backdrop-blur">
        <div class="flex min-w-max gap-1">
            @can('customers.edit')<a href="#customer-receipt" class="rounded-lg px-3 py-2 text-sm font-medium text-emerald-700 transition hover:bg-emerald-50 dark:text-emerald-300 dark:hover:bg-emerald-950/40">{{ __('Customer receipt') }}</a>@endcan
            @can('purchase_invoices.approve')<a href="#supplier-payment" class="rounded-lg px-3 py-2 text-sm font-medium text-sky-700 transition hover:bg-sky-50 dark:text-sky-300 dark:hover:bg-sky-950/40">{{ __('Supplier payment') }}</a>@endcan
            @if($canCustomerDebts)<a href="#customer-debt" class="rounded-lg px-3 py-2 text-sm font-medium text-rose-700 transition hover:bg-rose-50 dark:text-rose-300 dark:hover:bg-rose-950/40">{{ __('Customer debt') }}</a>@endif
            @can('purchase_invoices.approve')<a href="#supplier-debt" class="rounded-lg px-3 py-2 text-sm font-medium text-orange-700 transition hover:bg-orange-50 dark:text-orange-300 dark:hover:bg-orange-950/40">{{ __('Supplier debt') }}</a>@endcan
            @can('shifts_cash_movements.approve')
                <a href="#expense" class="rounded-lg px-3 py-2 text-sm font-medium text-amber-700 transition hover:bg-amber-50 dark:text-amber-300 dark:hover:bg-amber-950/40">{{ __('Expense') }}</a>
                <a href="#cash-account" class="rounded-lg px-3 py-2 text-sm font-medium text-violet-700 transition hover:bg-violet-50 dark:text-violet-300 dark:hover:bg-violet-950/40">{{ __('General treasury account') }}</a>
            @endcan
            @can('inventory_stock_card.edit')<a href="#inventory-batch" class="rounded-lg px-3 py-2 text-sm font-medium text-cyan-700 transition hover:bg-cyan-50 dark:text-cyan-300 dark:hover:bg-cyan-950/40">{{ __('Inventory batch') }}</a>@endcan
        </div>
    </nav>

    <div class="grid gap-5 lg:grid-cols-2">
        @can('customers.edit')
        <flux:card id="customer-receipt" class="scroll-mt-24 overflow-hidden border-emerald-200/70 bg-surface p-0 shadow-sm dark:border-emerald-900/60">
            <div class="border-b border-emerald-200/70 bg-emerald-50/70 p-5 dark:border-emerald-900/60 dark:bg-emerald-950/20">
                <div class="flex items-start gap-3">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-emerald-600 text-white shadow-sm"><flux:icon name="banknotes" class="size-5" /></span>
                    <div><flux:heading size="lg">{{ __('Customer receipt') }}</flux:heading><flux:text>{{ $isArabic ? 'سجّل تحصيل العميل مباشرةً في حسابه الجاري، ليُخصم فورًا من صافي رصيده.' : 'Record a customer receipt directly on the customer running account.' }}</flux:text></div>
                </div>
            </div>
                <form method="GET" action="{{ route('feed-store.operations') }}#customer-receipt" class="m-5 rounded-xl border border-border bg-surface-muted/30 p-4">
                    <label for="receipt-customer-search" class="block text-sm font-semibold">{{ str_starts_with(app()->getLocale(), 'ar') ? 'ابحث عن العميل بالاسم أو رقم الهاتف' : 'Find a customer by name or phone' }}</label>
                    <div class="mt-2 flex flex-wrap gap-2"><input id="receipt-customer-search" name="customer_search" value="{{ $customerSearch }}" maxlength="100" type="search" dir="auto" class="min-h-11 min-w-0 flex-1 rounded-xl border border-border bg-surface px-3" placeholder="{{ str_starts_with(app()->getLocale(), 'ar') ? 'مثال: أحمد أو 01012345678' : 'Name or phone number' }}"><flux:button type="submit" variant="subtle" icon="magnifying-glass">{{ __('Search') }}</flux:button></div>
                    <p class="mt-2 text-xs text-text-muted">{{ str_starts_with(app()->getLocale(), 'ar') ? 'ابحث أولًا ثم اختر العميل وأدخل المبلغ. تُعرض أول 20 نتيجة مطابقة؛ اكتب اسمًا أو رقمًا أدق لتضييق النتائج.' : 'Search first, select the customer, then enter the amount. The first 20 matches are shown; refine your search if needed.' }}</p>
                    @if($customerSearch !== '' && $customers->isEmpty())<p class="mt-2 text-sm" role="status">{{ str_starts_with(app()->getLocale(), 'ar') ? 'لا يوجد عميل مطابق داخل نطاقك. جرّب جزءًا من الاسم أو رقم الهاتف.' : 'No matching authorized customer. Try part of the name or phone.' }}</p>@endif
                    @error('customer_search')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                </form>
            @php
                $custFormMethod = old('form_context') === 'customer' ? (string) old('payment_method_id', $defaultCashMethodId) : (string) request('payment_method_id', $defaultCashMethodId);
                $custFormCashAcc = old('form_context') === 'customer' ? (string) old('cash_account_id', '') : (string) request('cash_account_id', '');
            @endphp
            <form method="POST" action="{{ route('feed-store.customer-receipts.store') }}" class="grid gap-4 p-5 sm:grid-cols-2" x-data="{ methodId: @js($custFormMethod), cashAccountId: @js($custFormCashAcc), cashMethods: @js($cashMethodIds), bankMethods: @js($bankMethodIds), walletMethods: @js($walletMethodIds), cashAccountIds: @js($cashAccountIds), bankAccountIds: @js($bankAccountIds), walletAccountIds: @js($walletAccountIds), defaultBank: @js($defaultBankAccountId), defaultWallet: @js($defaultWalletAccountId), isCash() { return this.cashMethods.includes(String(this.methodId)); }, isBank() { return this.bankMethods.includes(String(this.methodId)); }, isWallet() { return this.walletMethods.includes(String(this.methodId)); } }" x-effect="if (isBank()) { if (!bankAccountIds.includes(String(cashAccountId))) cashAccountId = defaultBank; } else if (isWallet()) { if (!walletAccountIds.includes(String(cashAccountId))) cashAccountId = defaultWallet; } else if (isCash()) { if (cashAccountId && !cashAccountIds.includes(String(cashAccountId))) cashAccountId = ''; } else { cashAccountId = ''; }">@csrf
                <input type="hidden" name="form_context" value="customer">
                <input type="hidden" name="idempotency_key" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                <flux:select name="customer_id" :label="__('Customer')" required><option value="">{{ __('Select customer') }}</option>@foreach($customers as $customer)<option value="{{ $customer->id }}" @selected((string) old('customer_id', request('customer_id')) === (string) $customer->id)>{{ $localizedName($customer) }} · {{ $customer->phone_display }} · {{ __(['cash' => 'Cash customer', 'credit' => 'Credit customer', 'both' => 'Cash and credit customer'][$customer->customer_type] ?? 'Not specified') }}</option>@endforeach</flux:select>
                @if($stores->count() === 1)<input type="hidden" name="collection_store_id" value="{{ $stores->first()->id }}">@else<flux:select name="collection_store_id" :label="__('Collection store')" required><option value="">{{ __('Select store') }}</option>@foreach($stores as $store)<option value="{{ $store->id }}" @selected((string) old('collection_store_id', request('collection_store_id', $defaultStore?->id ?: $selectedCustomer?->created_store_id)) === (string) $store->id)>{{ $localizedName($store) }}{{ $defaultStore?->is($store) ? ' · '.__('Primary') : '' }}</option>@endforeach</flux:select>@endif
                <input type="hidden" name="currency_code" value="{{ old('currency_code', request('currency_code', $selectedStore?->company?->currency_code ?: 'EGP')) }}">
                @if($selectedCustomer && $selectedCustomerBalance !== null)
                    <div class="sm:col-span-2 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-emerald-200 bg-emerald-50/70 p-3 text-sm dark:border-emerald-900/60 dark:bg-emerald-950/25">
                        <div>
                            <span class="block text-xs text-text-muted">{{ __('Customer net balance') }} ({{ $localizedName($selectedCustomer) }})</span>
                            <strong dir="ltr" class="tabular-nums text-base {{ bccomp($selectedCustomerBalance, '0', 4) > 0 ? 'text-rose-700 dark:text-rose-300' : (bccomp($selectedCustomerBalance, '0', 4) < 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-text-primary') }}">{{ number_format((float) $selectedCustomerBalance, 2) }} {{ $customerCurrency }}</strong>
                            <span class="ms-2 text-xs text-text-muted">{{ bccomp($selectedCustomerBalance, '0', 4) > 0 ? __('Positive means the customer owes us.') : (bccomp($selectedCustomerBalance, '0', 4) < 0 ? __('Customer credit balance') : __('Account settled')) }}</span>
                        </div>
                        @if(Route::has('reports.debts') && auth()->user()?->can('dashboard_reports.view'))
                            <flux:button size="xs" variant="subtle" icon="document-text" :href="route('reports.debts', ['tab' => 'customers', 'detail' => $selectedCustomer->id, 'filter' => 'all', 'period' => 'all'])">{{ __('Customer account statement') }}</flux:button>
                        @endif
                    </div>
                @endif
                <flux:input name="amount" type="number" min="0.01" step="0.01" :value="old('amount', request('amount', ''))" :label="__('Amount')" required />
                <flux:input name="date" type="date" :value="old('date', request('date', now()->toDateString()))" :label="__('Date')" required />
                <flux:select name="payment_method_id" x-model="methodId" :label="__('Payment method')" required><option value="">{{ __('Select payment method') }}</option>@foreach($methods as $method)<option value="{{ $method->id }}" @selected($custFormMethod === (string) $method->id)>{{ $localizedName($method) }}</option>@endforeach</flux:select>
                <div class="grid gap-2" x-show="!methodId || isCash()" x-cloak>
                    @if($activeCustomerShift !== null)
                        <div class="rounded-xl border border-emerald-200 bg-emerald-50/80 px-3 py-2.5 text-xs text-emerald-900 dark:border-emerald-800/70 dark:bg-emerald-950/30 dark:text-emerald-200">
                            <p class="font-semibold">{{ $isArabic ? 'درج النقدية اليومي (POS)' : 'Daily POS cash drawer' }}</p>
                            <p class="mt-0.5">{{ $isArabic ? 'سيتم التحصيل تلقائيًا في درج الوردية المفتوحة:' : 'Automatically collected into open POS shift drawer:' }} <strong>{{ $localizedName($activeCustomerShift->cashDrawer) }}</strong> ({{ $isArabic ? 'وردية' : 'Shift' }} #{{ $activeCustomerShift->id }})</p>
                        </div>
                        <details class="rounded-lg border border-dashed border-border px-3 py-1.5 text-xs">
                            <summary class="cursor-pointer font-medium text-text-muted">{{ $isArabic ? 'خيار استثنائي: التحصيل في الخزينة الرئيسية بدل الدرج' : 'Exceptional: collect into a treasury cash safe instead' }}</summary>
                            <div class="pt-2"><flux:select name="cash_account_id" x-model="cashAccountId" x-bind:disabled="!isCash()" :label="__('Cash account')"><option value="">{{ $isArabic ? 'تلقائي (درج النقدية اليومي)' : 'Automatic (daily POS drawer)' }}</option>@foreach($cashAccountsList as $account)<option value="{{ $account->id }}" @selected($custFormCashAcc === (string) $account->id)>{{ $localizedName($account) }}</option>@endforeach</flux:select></div>
                        </details>
                    @else
                        <div class="rounded-xl border border-rose-200 bg-rose-50/80 px-3 py-2.5 text-xs text-rose-900 dark:border-rose-800/70 dark:bg-rose-950/30 dark:text-rose-200">
                            <p class="font-semibold">{{ $isArabic ? 'لا توجد وردية مفتوحة لدرج النقدية اليومي' : 'No open daily cash drawer shift' }}</p>
                            <p class="mt-0.5">{{ $isArabic ? 'افتح وردية الـ POS أولًا ليتم تحصيل المبلغ النقدي في الدرج اليومي.' : 'Open a POS shift first to collect cash into the daily drawer.' }}</p>
                            @if(Route::has('pos.shift'))
                                <a href="{{ route('pos.shift') }}" class="mt-1 inline-block font-semibold underline">{{ $isArabic ? 'الانتقال لفتح وردية الدرج الآن' : 'Open POS shift' }}</a>
                            @endif
                        </div>
                        <details class="rounded-lg border border-dashed border-border px-3 py-1.5 text-xs">
                            <summary class="cursor-pointer font-medium text-text-muted">{{ $isArabic ? 'خيار استثنائي: التحصيل في الخزينة الرئيسية بدون وردية' : 'Exceptional: collect into a treasury cash safe instead' }}</summary>
                            <div class="pt-2"><flux:select name="cash_account_id" x-model="cashAccountId" x-bind:disabled="!isCash()" :label="__('Cash account')"><option value="">{{ $isArabic ? 'اختر الخزينة الرئيسية...' : 'Select treasury safe...' }}</option>@foreach($cashAccountsList as $account)<option value="{{ $account->id }}" @selected($custFormCashAcc === (string) $account->id)>{{ $localizedName($account) }}</option>@endforeach</flux:select></div>
                        </details>
                    @endif
                </div>
                <div class="grid gap-2" x-show="isBank()" x-cloak>
                    @if($bankAccountsList->isNotEmpty())
                        <flux:select name="cash_account_id" x-model="cashAccountId" x-bind:disabled="!isBank()" x-bind:required="isBank()" :label="$isArabic ? 'الحساب البنكي المستلم للتحويل' : __('Receiving bank account')"><option value="">{{ $isArabic ? 'اختر الحساب البنكي...' : __('Select bank account') }}</option>@foreach($bankAccountsList as $account)<option value="{{ $account->id }}" @selected($custFormCashAcc === (string) $account->id)>{{ $localizedName($account) }}</option>@endforeach</flux:select>
                    @else
                        <div class="rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2.5 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/30 dark:text-amber-200">
                            <p class="font-semibold">{{ $isArabic ? 'لا يوجد حساب بنكي نشط' : 'No active bank account found' }}</p>
                            @if(Route::has('treasury.accounts'))<a href="{{ route('treasury.accounts') }}" class="mt-1 inline-block font-semibold underline">{{ $isArabic ? 'إضافة حساب بنكي من الخزينة والبنوك' : 'Add one in Treasury & Banks' }}</a>@endif
                        </div>
                    @endif
                </div>
                <div class="grid gap-2" x-show="isWallet()" x-cloak>
                    @if($walletAccountsList->isNotEmpty())
                        <flux:select name="cash_account_id" x-model="cashAccountId" x-bind:disabled="!isWallet()" x-bind:required="isWallet()" :label="$isArabic ? 'المحفظة الإلكترونية المستلمة للتحويل' : __('Receiving electronic wallet')"><option value="">{{ $isArabic ? 'اختر المحفظة الإلكترونية...' : __('Select electronic wallet') }}</option>@foreach($walletAccountsList as $account)<option value="{{ $account->id }}" @selected($custFormCashAcc === (string) $account->id)>{{ $localizedName($account) }}</option>@endforeach</flux:select>
                    @else
                        <div class="rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2.5 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/30 dark:text-amber-200">
                            <p class="font-semibold">{{ $isArabic ? 'لا توجد محفظة إلكترونية نشطة' : 'No active electronic wallet found' }}</p>
                            @if(Route::has('treasury.accounts'))<a href="{{ route('treasury.accounts') }}" class="mt-1 inline-block font-semibold underline">{{ $isArabic ? 'إضافة محفظة من الخزينة والبنوك' : 'Add one in Treasury & Banks' }}</a>@endif
                        </div>
                    @endif
                </div>
                <details class="sm:col-span-2 rounded-lg border border-border bg-surface-muted/30 px-3 py-2">
                    <summary class="cursor-pointer text-sm font-medium">{{ __('Additional details') }}</summary>
                    <div class="grid gap-4 pb-2 pt-4 sm:grid-cols-2">
                        <flux:input name="reference" :value="old('reference', request('reference'))" :label="__('Reference')" />
                        <flux:input name="evidence_reference" :value="old('evidence_reference', request('evidence_reference'))" :label="__('Payment evidence reference')" />
                        <flux:input name="notes" :value="old('notes', request('notes'))" :label="__('Notes')" />
                    </div>
                </details>
                <div class="sm:col-span-2 flex flex-wrap justify-end gap-2">
                    <flux:button type="submit" variant="subtle" formmethod="GET" formaction="{{ route('feed-store.operations') }}#customer-receipt" formnovalidate icon="calculator">{{ __('Show balance') }}</flux:button>
                    <flux:button type="submit" variant="primary">{{ __('Record receipt') }}</flux:button>
                </div>
            </form>
        </flux:card>
        @endcan

        @can('purchase_invoices.approve')
        <flux:card id="supplier-payment" class="scroll-mt-24 overflow-hidden border-sky-200/70 bg-surface p-0 shadow-sm dark:border-sky-900/60">
            <div class="border-b border-sky-200/70 bg-sky-50/70 p-5 dark:border-sky-900/60 dark:bg-sky-950/20">
                <div class="flex items-start gap-3">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-sky-600 text-white shadow-sm"><flux:icon name="truck" class="size-5" /></span>
                    <div><flux:heading size="lg">{{ __('Supplier payment') }}</flux:heading><flux:text>{{ $isArabic ? 'سجّل سداد المورد مباشرةً على حسابه الجاري (يغطي فواتير الشراء والمديونيات السابقة وأي دفعة مقدمة).' : 'Record a supplier payment directly on the supplier running account.' }}</flux:text></div>
                </div>
            </div>
            @php
                $supFormMethod = old('form_context') === 'supplier' ? (string) old('payment_method_id', $defaultCashMethodId) : (string) request('payment_method_id', $defaultCashMethodId);
                $supFormCashAcc = old('form_context') === 'supplier' ? (string) old('cash_account_id', '') : (string) request('cash_account_id', '');
            @endphp
            <form method="POST" action="{{ route('feed-store.supplier-payments.store') }}" class="grid gap-4 p-5 sm:grid-cols-2" x-data="{ methodId: @js($supFormMethod), cashAccountId: @js($supFormCashAcc), cashMethods: @js($cashMethodIds), bankMethods: @js($bankMethodIds), walletMethods: @js($walletMethodIds), cashAccountIds: @js($cashAccountIds), bankAccountIds: @js($bankAccountIds), walletAccountIds: @js($walletAccountIds), defaultBank: @js($defaultBankAccountId), defaultWallet: @js($defaultWalletAccountId), isCash() { return this.cashMethods.includes(String(this.methodId)); }, isBank() { return this.bankMethods.includes(String(this.methodId)); }, isWallet() { return this.walletMethods.includes(String(this.methodId)); } }" x-effect="if (isBank()) { if (!bankAccountIds.includes(String(cashAccountId))) cashAccountId = defaultBank; } else if (isWallet()) { if (!walletAccountIds.includes(String(cashAccountId))) cashAccountId = defaultWallet; } else if (isCash()) { if (cashAccountId && !cashAccountIds.includes(String(cashAccountId))) cashAccountId = ''; } else { cashAccountId = ''; }">@csrf
                <input type="hidden" name="form_context" value="supplier">
                <input type="hidden" name="idempotency_key" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                <flux:select name="supplier_id" :label="__('Supplier')" required><option value="">{{ __('Select supplier') }}</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected((string) old('supplier_id', request('supplier_id')) === (string) $supplier->id)>{{ $localizedName($supplier) }}</option>@endforeach</flux:select>
                @if($paymentCompanies->count() === 1)
                    <input type="hidden" name="company_id" value="{{ $paymentCompanies->first()->id }}">
                @else
                    <label class="grid gap-1 text-sm font-medium">
                        <span>{{ __('Company / owner') }}</span>
                        <select name="company_id" required class="h-10 rounded-lg border border-zinc-200 bg-white px-3 dark:border-white/10 dark:bg-zinc-800">
                            <option value="">{{ __('Select company') }}</option>
                            @foreach($paymentCompanies as $company)<option value="{{ $company->id }}" @selected((string) old('company_id', request('company_id', $selectedCompany?->id)) === (string) $company->id)>{{ $localizedName($company) }}</option>@endforeach
                        </select>
                    </label>
                @endif
                <input type="hidden" name="currency_code" value="{{ old('currency_code', request('currency_code', $selectedCompany?->currency_code ?: 'EGP')) }}">
                @if($selectedSupplier && $selectedSupplierBalance !== null)
                    <div class="sm:col-span-2 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-sky-200 bg-sky-50/70 p-3 text-sm dark:border-sky-900/60 dark:bg-sky-950/25">
                        <div>
                            <span class="block text-xs text-text-muted">{{ __('Current payable') }} ({{ $localizedName($selectedSupplier) }})</span>
                            <strong dir="ltr" class="tabular-nums text-base {{ bccomp($selectedSupplierBalance, '0', 4) > 0 ? 'text-orange-700 dark:text-orange-300' : (bccomp($selectedSupplierBalance, '0', 4) < 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-text-primary') }}">{{ number_format((float) $selectedSupplierBalance, 2) }} {{ $supplierCurrency }}</strong>
                            <span class="ms-2 text-xs text-text-muted">{{ bccomp($selectedSupplierBalance, '0', 4) > 0 ? __('Positive means we owe the supplier.') : (bccomp($selectedSupplierBalance, '0', 4) < 0 ? __('Advance credit with the supplier') : __('Account settled')) }}</span>
                        </div>
                        @if(Route::has('reports.debts') && auth()->user()?->can('dashboard_reports.view'))
                            <flux:button size="xs" variant="subtle" icon="document-text" :href="route('reports.debts', ['tab' => 'suppliers', 'detail' => $selectedSupplier->id, 'filter' => 'all', 'period' => 'all'])">{{ __('Supplier account statement') }}</flux:button>
                        @endif
                    </div>
                @endif
                <flux:input name="amount" type="number" min="0.01" step="0.01" :value="old('amount', request('amount', ''))" :label="__('Amount')" required />
                <flux:input name="date" type="date" :value="old('date', request('date', now()->toDateString()))" :label="__('Date')" required />
                <flux:select name="payment_method_id" x-model="methodId" :label="__('Payment method')" required><option value="">{{ __('Select payment method') }}</option>@foreach($methods as $method)<option value="{{ $method->id }}" @selected($supFormMethod === (string) $method->id)>{{ $localizedName($method) }}</option>@endforeach</flux:select>
                <div class="grid gap-2" x-show="!methodId || isCash()" x-cloak>
                    @if($activeSupplierShift !== null)
                        <div class="rounded-xl border border-sky-200 bg-sky-50/80 px-3 py-2.5 text-xs text-sky-900 dark:border-sky-800/70 dark:bg-sky-950/30 dark:text-sky-200">
                            <p class="font-semibold">{{ $isArabic ? 'درج النقدية اليومي (POS)' : 'Daily POS cash drawer' }}</p>
                            <p class="mt-0.5">{{ $isArabic ? 'سيتم الصرف تلقائيًا من درج الوردية المفتوحة:' : 'Automatically paid from open POS shift drawer:' }} <strong>{{ $localizedName($activeSupplierShift->cashDrawer) }}</strong> ({{ $isArabic ? 'وردية' : 'Shift' }} #{{ $activeSupplierShift->id }})</p>
                        </div>
                        <details class="rounded-lg border border-dashed border-border px-3 py-1.5 text-xs">
                            <summary class="cursor-pointer font-medium text-text-muted">{{ $isArabic ? 'خيار استثنائي: السداد من الخزينة الرئيسية بدل الدرج' : 'Exceptional: pay from a treasury cash safe instead' }}</summary>
                            <div class="pt-2"><flux:select name="cash_account_id" x-model="cashAccountId" x-bind:disabled="!isCash()" :label="__('Cash account')"><option value="">{{ $isArabic ? 'تلقائي (درج النقدية اليومي)' : 'Automatic (daily POS drawer)' }}</option>@foreach($cashAccountsList as $account)<option value="{{ $account->id }}" @selected($supFormCashAcc === (string) $account->id)>{{ $localizedName($account) }}</option>@endforeach</flux:select></div>
                        </details>
                    @else
                        <div class="rounded-xl border border-rose-200 bg-rose-50/80 px-3 py-2.5 text-xs text-rose-900 dark:border-rose-800/70 dark:bg-rose-950/30 dark:text-rose-200">
                            <p class="font-semibold">{{ $isArabic ? 'لا توجد وردية مفتوحة لدرج النقدية اليومي' : 'No open daily cash drawer shift' }}</p>
                            <p class="mt-0.5">{{ $isArabic ? 'افتح وردية الـ POS أولًا ليتم سداد المبلغ النقدي من الدرج اليومي.' : 'Open a POS shift first to pay suppliers from the daily drawer.' }}</p>
                            @if(Route::has('pos.shift'))
                                <a href="{{ route('pos.shift') }}" class="mt-1 inline-block font-semibold underline">{{ $isArabic ? 'الانتقال لفتح وردية الدرج الآن' : 'Open POS shift' }}</a>
                            @endif
                        </div>
                        <details class="rounded-lg border border-dashed border-border px-3 py-1.5 text-xs">
                            <summary class="cursor-pointer font-medium text-text-muted">{{ $isArabic ? 'خيار استثنائي: السداد من الخزينة الرئيسية بدون وردية' : 'Exceptional: pay from a treasury cash safe instead' }}</summary>
                            <div class="pt-2"><flux:select name="cash_account_id" x-model="cashAccountId" x-bind:disabled="!isCash()" :label="__('Cash account')"><option value="">{{ $isArabic ? 'اختر الخزينة الرئيسية...' : 'Select treasury safe...' }}</option>@foreach($cashAccountsList as $account)<option value="{{ $account->id }}" @selected($supFormCashAcc === (string) $account->id)>{{ $localizedName($account) }}</option>@endforeach</flux:select></div>
                        </details>
                    @endif
                </div>
                <div class="grid gap-2" x-show="isBank()" x-cloak>
                    @if($bankAccountsList->isNotEmpty())
                        <flux:select name="cash_account_id" x-model="cashAccountId" x-bind:disabled="!isBank()" x-bind:required="isBank()" :label="$isArabic ? 'الحساب البنكي المحوَّل منه' : __('Source bank account')"><option value="">{{ $isArabic ? 'اختر الحساب البنكي...' : __('Select bank account') }}</option>@foreach($bankAccountsList as $account)<option value="{{ $account->id }}" @selected($supFormCashAcc === (string) $account->id)>{{ $localizedName($account) }}</option>@endforeach</flux:select>
                    @else
                        <div class="rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2.5 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/30 dark:text-amber-200">
                            <p class="font-semibold">{{ $isArabic ? 'لا يوجد حساب بنكي نشط' : 'No active bank account found' }}</p>
                            @if(Route::has('treasury.accounts'))<a href="{{ route('treasury.accounts') }}" class="mt-1 inline-block font-semibold underline">{{ $isArabic ? 'إضافة حساب بنكي من الخزينة والبنوك' : 'Add one in Treasury & Banks' }}</a>@endif
                        </div>
                    @endif
                </div>
                <div class="grid gap-2" x-show="isWallet()" x-cloak>
                    @if($walletAccountsList->isNotEmpty())
                        <flux:select name="cash_account_id" x-model="cashAccountId" x-bind:disabled="!isWallet()" x-bind:required="isWallet()" :label="$isArabic ? 'المحفظة الإلكترونية المحوَّل منها' : __('Source electronic wallet')"><option value="">{{ $isArabic ? 'اختر المحفظة الإلكترونية...' : __('Select electronic wallet') }}</option>@foreach($walletAccountsList as $account)<option value="{{ $account->id }}" @selected($supFormCashAcc === (string) $account->id)>{{ $localizedName($account) }}</option>@endforeach</flux:select>
                    @else
                        <div class="rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2.5 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/30 dark:text-amber-200">
                            <p class="font-semibold">{{ $isArabic ? 'لا توجد محفظة إلكترونية نشطة' : 'No active electronic wallet found' }}</p>
                            @if(Route::has('treasury.accounts'))<a href="{{ route('treasury.accounts') }}" class="mt-1 inline-block font-semibold underline">{{ $isArabic ? 'إضافة محفظة من الخزينة والبنوك' : 'Add one in Treasury & Banks' }}</a>@endif
                        </div>
                    @endif
                </div>
                <details class="sm:col-span-2 rounded-lg border border-border bg-surface-muted/30 px-3 py-2">
                    <summary class="cursor-pointer text-sm font-medium">{{ __('Additional details') }}</summary>
                    <div class="grid gap-4 pb-2 pt-4 sm:grid-cols-2">
                        <flux:input name="reference" :value="old('reference', request('reference'))" :label="__('Reference')" />
                        <flux:input name="evidence_reference" :value="old('evidence_reference', request('evidence_reference'))" :label="__('Payment evidence reference')" />
                        <flux:input name="notes" :value="old('notes', request('notes'))" :label="__('Notes')" />
                    </div>
                </details>
                <div class="sm:col-span-2 flex flex-wrap justify-end gap-2">
                    <flux:button type="submit" variant="subtle" formmethod="GET" formaction="{{ route('feed-store.operations') }}#supplier-payment" formnovalidate icon="calculator">{{ __('Show balance') }}</flux:button>
                    <flux:button type="submit" variant="primary">{{ __('Record payment') }}</flux:button>
                </div>
            </form>
        </flux:card>
        @endcan

        @if($canCustomerDebts)
        <flux:card id="customer-debt" class="scroll-mt-24 overflow-hidden border-rose-200/70 bg-surface p-0 shadow-sm dark:border-rose-900/60">
            <div class="border-b border-rose-200/70 bg-rose-50/70 p-5 dark:border-rose-900/60 dark:bg-rose-950/20">
                <div class="flex items-start gap-3">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-rose-600 text-white shadow-sm"><flux:icon name="user-minus" class="size-5" /></span>
                    <div><flux:heading size="lg">{{ __('Customer debt') }}</flux:heading><flux:text>{{ __('Record an old or manual debt on a customer, or reduce it, with a mandatory reason. Collect it later from Customer receipt.') }}</flux:text></div>
                </div>
            </div>
            <form method="POST" action="{{ route('feed-store.customer-debts.store') }}" class="grid gap-4 p-5 sm:grid-cols-2">@csrf
                <input type="hidden" name="idempotency_key" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                <div class="grid gap-1 sm:col-span-2">
                    <flux:select name="customer_id" :label="__('Customer')" required><option value="">{{ __('Select customer') }}</option>@foreach($customers as $customer)<option value="{{ $customer->id }}" @selected((string) old('customer_id', request('customer_id')) === (string) $customer->id)>{{ $localizedName($customer) }} · {{ $customer->phone_display }}</option>@endforeach</flux:select>
                    <p class="text-xs text-text-muted">{{ __('Use the customer search in Customer receipt to load customers.') }}</p>
                </div>
                @if($selectedCustomer && $selectedCustomerBalance !== null)
                    <div class="sm:col-span-2 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-rose-50 p-3 text-sm dark:bg-rose-950/30">
                        <span>{{ __('Current balance of :name', ['name' => $localizedName($selectedCustomer)]) }}</span>
                        <strong dir="ltr" class="tabular-nums {{ bccomp($selectedCustomerBalance, '0', 4) > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300' }}">{{ number_format((float) $selectedCustomerBalance, 2) }} {{ $customerCurrency }}</strong>
                        <span class="w-full text-xs text-text-muted">{{ __('Positive means the customer owes us.') }}</span>
                    </div>
                @endif
                <flux:select name="direction" :label="__('Type')" required>
                    <option value="increase" @selected(old('direction', 'increase') === 'increase')>{{ __('Add debt on the customer') }}</option>
                    <option value="decrease" @selected(old('direction') === 'decrease')>{{ __('Reduce the customer debt') }}</option>
                </flux:select>
                <flux:input name="amount" type="number" min="0.0001" step="0.0001" :value="old('amount')" :label="__('Amount')" required />
                <flux:input name="date" type="date" :value="old('date', now()->toDateString())" max="{{ now()->toDateString() }}" :label="__('Date')" required />
                <flux:input name="reference" :value="old('reference')" :label="__('Reference')" />
                <div class="sm:col-span-2"><flux:textarea name="reason" rows="2" :label="__('Reason')" :placeholder="__('Example: opening balance before using the system')" required>{{ old('reason') }}</flux:textarea></div>
                <div class="sm:col-span-2 flex flex-wrap justify-end gap-2">
                    <flux:button type="submit" variant="subtle" formmethod="GET" formaction="{{ route('feed-store.operations') }}#customer-debt" formnovalidate icon="calculator">{{ __('Show balance') }}</flux:button>
                    <flux:button type="submit" variant="primary">{{ __('Record debt') }}</flux:button>
                </div>
            </form>
            <div class="border-t border-border px-5 py-3 text-sm">
                <p class="mb-2 font-medium">{{ __('Latest customer debts') }}</p>
                @forelse($customerDebts as $debt)
                    <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 border-b border-zinc-100 py-2 last:border-0 dark:border-zinc-800"><span>{{ $localizedName($debt->customer) }} · {{ $debt->adjustment_date?->format('Y-m-d') }} · {{ $debt->reason }}</span><strong dir="ltr" class="shrink-0 tabular-nums {{ bccomp((string) $debt->amount, '0', 4) > 0 ? 'text-rose-600' : 'text-emerald-600' }}">{{ bccomp((string) $debt->amount, '0', 4) > 0 ? '+' : '' }}{{ number_format((float) $debt->amount, 2) }}</strong></div>
                @empty
                    <p class="py-2 text-text-muted">{{ __('No customer debts recorded yet.') }}</p>
                @endforelse
            </div>
        </flux:card>
        @endif

        @can('purchase_invoices.approve')
        <flux:card id="supplier-debt" class="scroll-mt-24 overflow-hidden border-orange-200/70 bg-surface p-0 shadow-sm dark:border-orange-900/60">
            <div class="border-b border-orange-200/70 bg-orange-50/70 p-5 dark:border-orange-900/60 dark:bg-orange-950/20">
                <div class="flex items-start gap-3">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-orange-600 text-white shadow-sm"><flux:icon name="building-storefront" class="size-5" /></span>
                    <div><flux:heading size="lg">{{ __('Supplier debt') }}</flux:heading><flux:text>{{ __('Record an old or manual amount we owe a supplier, or reduce it, with a mandatory reason.') }}</flux:text></div>
                </div>
            </div>
            <form method="POST" action="{{ route('feed-store.supplier-debts.store') }}" class="grid gap-4 p-5 sm:grid-cols-2">@csrf
                <input type="hidden" name="idempotency_key" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="currency_code" value="{{ $supplierCurrency }}">
                <div class="sm:col-span-2"><flux:select name="supplier_id" :label="__('Supplier')" required><option value="">{{ __('Select supplier') }}</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected((string) old('supplier_id', request('supplier_id')) === (string) $supplier->id)>{{ $localizedName($supplier) }}</option>@endforeach</flux:select></div>
                @if($selectedSupplier && $selectedSupplierBalance !== null)
                    <div class="sm:col-span-2 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-orange-50 p-3 text-sm dark:bg-orange-950/30">
                        <span>{{ __('Current balance of :name', ['name' => $localizedName($selectedSupplier)]) }}</span>
                        <strong dir="ltr" class="tabular-nums {{ bccomp($selectedSupplierBalance, '0', 4) > 0 ? 'text-orange-700 dark:text-orange-300' : 'text-emerald-700 dark:text-emerald-300' }}">{{ number_format((float) $selectedSupplierBalance, 2) }} {{ $supplierCurrency }}</strong>
                        <span class="w-full text-xs text-text-muted">{{ __('Positive means we owe the supplier.') }}</span>
                    </div>
                @endif
                <flux:select name="direction" :label="__('Type')" required>
                    <option value="debit" @selected(old('direction', 'debit') === 'debit')>{{ __('Add debt we owe the supplier') }}</option>
                    <option value="credit" @selected(old('direction') === 'credit')>{{ __('Reduce what we owe the supplier') }}</option>
                </flux:select>
                <flux:input name="amount" type="number" min="0.0001" step="0.0001" :value="old('amount')" :label="__('Amount')" required />
                <flux:input name="date" type="date" :value="old('date', now()->toDateString())" max="{{ now()->toDateString() }}" :label="__('Date')" required />
                <flux:input name="reference" :value="old('reference')" :label="__('Reference')" />
                <div class="sm:col-span-2"><flux:textarea name="reason" rows="2" :label="__('Reason')" :placeholder="__('Example: opening balance before using the system')" required>{{ old('reason') }}</flux:textarea></div>
                <div class="sm:col-span-2 flex flex-wrap justify-end gap-2">
                    <flux:button type="submit" variant="subtle" formmethod="GET" formaction="{{ route('feed-store.operations') }}#supplier-debt" formnovalidate icon="calculator">{{ __('Show balance') }}</flux:button>
                    <flux:button type="submit" variant="primary">{{ __('Record debt') }}</flux:button>
                </div>
            </form>
            <div class="border-t border-border px-5 py-3 text-sm">
                <p class="mb-2 font-medium">{{ __('Latest supplier debts') }}</p>
                @forelse($supplierDebts as $debt)
                    <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 border-b border-zinc-100 py-2 last:border-0 dark:border-zinc-800"><span>{{ $localizedName($debt->supplier) }} · {{ $debt->adjustment_date?->format('Y-m-d') }} · {{ $debt->reason }}</span><strong dir="ltr" class="shrink-0 tabular-nums {{ $debt->direction === 'debit' ? 'text-orange-600' : 'text-emerald-600' }}">{{ $debt->direction === 'debit' ? '+' : '-' }}{{ number_format((float) $debt->amount, 2) }} {{ $debt->currency_code }}</strong></div>
                @empty
                    <p class="py-2 text-text-muted">{{ __('No supplier debts recorded yet.') }}</p>
                @endforelse
            </div>
        </flux:card>
        @endcan

        @can('shifts_cash_movements.approve')
        <flux:card id="expense" class="scroll-mt-24 overflow-hidden border-amber-200/70 bg-surface p-0 shadow-sm dark:border-amber-900/60">
            <div class="border-b border-amber-200/70 bg-amber-50/70 p-5 dark:border-amber-900/60 dark:bg-amber-950/20">
                <div class="flex items-start gap-3">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-amber-500 text-white shadow-sm"><flux:icon name="receipt-percent" class="size-5" /></span>
                    <div><flux:heading size="lg">{{ __('Expense') }}</flux:heading><flux:text>{{ $isArabic ? 'تُخصم المصروفات النقدية تلقائيًا من درج النقدية اليومي المفتوح (الـ POS) وتظهر مباشرةً في تقرير المصروفات.' : 'Cash expenses deduct automatically from the open daily POS drawer and appear directly in the Expenses Report.' }}</flux:text></div>
                </div>
            </div>
            @php
                $expFormMethod = old('form_context') === 'expense' ? (string) old('payment_method_id', $defaultCashMethodId) : $defaultCashMethodId;
                $expFormCashAcc = old('form_context') === 'expense' ? (string) old('cash_account_id', '') : '';
            @endphp
            <form method="POST" action="{{ route('feed-store.expenses.store') }}" class="grid gap-4 p-5 sm:grid-cols-2" x-data="{ methodId: @js($expFormMethod), cashAccountId: @js($expFormCashAcc), cashMethods: @js($cashMethodIds), bankMethods: @js($bankMethodIds), walletMethods: @js($walletMethodIds), cashAccountIds: @js($cashAccountIds), bankAccountIds: @js($bankAccountIds), walletAccountIds: @js($walletAccountIds), defaultBank: @js($defaultBankAccountId), defaultWallet: @js($defaultWalletAccountId), isCash() { return this.cashMethods.includes(String(this.methodId)); }, isBank() { return this.bankMethods.includes(String(this.methodId)); }, isWallet() { return this.walletMethods.includes(String(this.methodId)); } }" x-effect="if (isBank()) { if (!bankAccountIds.includes(String(cashAccountId))) cashAccountId = defaultBank; } else if (isWallet()) { if (!walletAccountIds.includes(String(cashAccountId))) cashAccountId = defaultWallet; } else if (isCash()) { if (cashAccountId && !cashAccountIds.includes(String(cashAccountId))) cashAccountId = ''; } else { cashAccountId = ''; }">@csrf
                <input type="hidden" name="form_context" value="expense">
                <input type="hidden" name="idempotency_key" value="{{ (string) Illuminate\Support\Str::uuid() }}">
                @if($companies->count() === 1)
                    <input type="hidden" name="company_id" value="{{ $companies->first()->id }}">
                @else
                    <flux:select name="company_id" :label="__('Company / owner')" required>@foreach($companies as $company)<option value="{{ $company->id }}">{{ $localizedName($company) }}</option>@endforeach</flux:select>
                @endif
                <flux:select name="expense_category_id" :label="__('Expense category')" required><option value="">{{ __('Select category') }}</option>@foreach($categories as $category)<option value="{{ $category->id }}" @selected((string) old('expense_category_id') === (string) $category->id)>{{ $localizedName($category) }}</option>@endforeach</flux:select>
                <flux:input name="amount" type="number" min="0.01" step="0.01" :value="old('amount')" :label="__('Amount')" required />
                <flux:input name="date" type="date" :value="old('date', now()->toDateString())" :label="__('Date')" required />
                <flux:select name="payment_method_id" x-model="methodId" :label="__('Payment method')"><option value="">{{ __('Not specified') }}</option>@foreach($methods as $method)<option value="{{ $method->id }}" @selected($expFormMethod === (string) $method->id)>{{ $localizedName($method) }}</option>@endforeach</flux:select>
                <div class="grid gap-2" x-show="isCash()" x-cloak>
                    @if($activeExpenseShift !== null)
                        <div class="rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2.5 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/30 dark:text-amber-200">
                            <p class="font-semibold">{{ $isArabic ? 'درج النقدية اليومي (POS)' : 'Daily POS cash drawer' }}</p>
                            <p class="mt-0.5">{{ $isArabic ? 'سيتم الصرف تلقائيًا من درج الوردية المفتوحة:' : 'Automatically paid from open POS shift drawer:' }} <strong>{{ $localizedName($activeExpenseShift->cashDrawer) }}</strong> ({{ $isArabic ? 'وردية' : 'Shift' }} #{{ $activeExpenseShift->id }})</p>
                        </div>
                        <details class="rounded-lg border border-dashed border-border px-3 py-1.5 text-xs">
                            <summary class="cursor-pointer font-medium text-text-muted">{{ $isArabic ? 'خيار استثنائي: الصرف من الخزينة الرئيسية بدل الدرج' : 'Exceptional: pay from a treasury cash safe instead' }}</summary>
                            <div class="pt-2"><flux:select name="cash_account_id" x-model="cashAccountId" x-bind:disabled="!isCash()" :label="__('Cash account')"><option value="">{{ $isArabic ? 'تلقائي (درج النقدية اليومي)' : 'Automatic (daily POS drawer)' }}</option>@foreach($cashAccountsList as $account)<option value="{{ $account->id }}" @selected($expFormCashAcc === (string) $account->id)>{{ $localizedName($account) }}</option>@endforeach</flux:select></div>
                        </details>
                    @else
                        <div class="rounded-xl border border-rose-200 bg-rose-50/80 px-3 py-2.5 text-xs text-rose-900 dark:border-rose-800/70 dark:bg-rose-950/30 dark:text-rose-200">
                            <p class="font-semibold">{{ $isArabic ? 'لا توجد وردية مفتوحة لدرج النقدية اليومي' : 'No open daily cash drawer shift' }}</p>
                            <p class="mt-0.5">{{ $isArabic ? 'افتح وردية الـ POS أولًا ليتم خصم المصروف من الدرج اليومي.' : 'Open a POS shift first to pay cash expenses from the daily drawer.' }}</p>
                            @if(Route::has('pos.shift'))
                                <a href="{{ route('pos.shift') }}" class="mt-1 inline-block font-semibold underline">{{ $isArabic ? 'الانتقال لفتح وردية الدرج الآن' : 'Open POS shift' }}</a>
                            @endif
                        </div>
                        <details class="rounded-lg border border-dashed border-border px-3 py-1.5 text-xs">
                            <summary class="cursor-pointer font-medium text-text-muted">{{ $isArabic ? 'خيار استثنائي: الصرف من الخزينة الرئيسية بدون وردية' : 'Exceptional: pay from a treasury cash safe instead' }}</summary>
                            <div class="pt-2"><flux:select name="cash_account_id" x-model="cashAccountId" x-bind:disabled="!isCash()" :label="__('Cash account')"><option value="">{{ $isArabic ? 'اختر الخزينة الرئيسية...' : 'Select treasury safe...' }}</option>@foreach($cashAccountsList as $account)<option value="{{ $account->id }}" @selected($expFormCashAcc === (string) $account->id)>{{ $localizedName($account) }}</option>@endforeach</flux:select></div>
                        </details>
                    @endif
                </div>
                <div class="grid gap-2" x-show="isBank()" x-cloak>
                    @if($bankAccountsList->isNotEmpty())
                        <flux:select name="cash_account_id" x-model="cashAccountId" x-bind:disabled="!isBank()" x-bind:required="isBank()" :label="$isArabic ? 'الحساب البنكي المحوَّل منه' : __('Source bank account')"><option value="">{{ $isArabic ? 'اختر الحساب البنكي...' : __('Select bank account') }}</option>@foreach($bankAccountsList as $account)<option value="{{ $account->id }}" @selected($expFormCashAcc === (string) $account->id)>{{ $localizedName($account) }}</option>@endforeach</flux:select>
                    @else
                        <div class="rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2.5 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/30 dark:text-amber-200">
                            <p class="font-semibold">{{ $isArabic ? 'لا يوجد حساب بنكي نشط' : 'No active bank account found' }}</p>
                            @if(Route::has('treasury.accounts'))<a href="{{ route('treasury.accounts') }}" class="mt-1 inline-block font-semibold underline">{{ $isArabic ? 'إضافة حساب بنكي من الخزينة والبنوك' : 'Add one in Treasury & Banks' }}</a>@endif
                        </div>
                    @endif
                </div>
                <div class="grid gap-2" x-show="isWallet()" x-cloak>
                    @if($walletAccountsList->isNotEmpty())
                        <flux:select name="cash_account_id" x-model="cashAccountId" x-bind:disabled="!isWallet()" x-bind:required="isWallet()" :label="$isArabic ? 'المحفظة الإلكترونية المحوَّل منها' : __('Source electronic wallet')"><option value="">{{ $isArabic ? 'اختر المحفظة الإلكترونية...' : __('Select electronic wallet') }}</option>@foreach($walletAccountsList as $account)<option value="{{ $account->id }}" @selected($expFormCashAcc === (string) $account->id)>{{ $localizedName($account) }}</option>@endforeach</flux:select>
                    @else
                        <div class="rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2.5 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/30 dark:text-amber-200">
                            <p class="font-semibold">{{ $isArabic ? 'لا توجد محفظة إلكترونية نشطة' : 'No active electronic wallet found' }}</p>
                            @if(Route::has('treasury.accounts'))<a href="{{ route('treasury.accounts') }}" class="mt-1 inline-block font-semibold underline">{{ $isArabic ? 'إضافة محفظة من الخزينة والبنوك' : 'Add one in Treasury & Banks' }}</a>@endif
                        </div>
                    @endif
                </div>
                <flux:input name="description" class="sm:col-span-2" :label="__('Description')" required />
                <details class="sm:col-span-2 rounded-lg border border-border bg-surface-muted/30 px-3 py-2">
                    <summary class="cursor-pointer text-sm font-medium">{{ __('Additional details') }}</summary>
                    <div class="pb-2 pt-4"><flux:input name="reference" :label="__('Reference')" /></div>
                </details>
                <div class="sm:col-span-2 text-end"><flux:button type="submit" variant="primary">{{ __('Record expense') }}</flux:button></div>
            </form>
        </flux:card>

        <flux:card id="cash-account" class="scroll-mt-24 overflow-hidden border-violet-200/70 bg-surface p-0 shadow-sm dark:border-violet-900/60">
            <div class="border-b border-violet-200/70 bg-violet-50/70 p-5 dark:border-violet-900/60 dark:bg-violet-950/20">
                <div class="flex items-start gap-3">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-violet-600 text-white shadow-sm"><flux:icon name="wallet" class="size-5" /></span>
                    <div class="flex-1"><flux:heading size="lg">{{ __('General treasury account') }}</flux:heading><flux:text>{{ __('Create a separate store treasury, bank, or wallet account.') }}</flux:text></div>
                    @can('shifts_cash_movements.view')
                        <flux:button size="sm" variant="subtle" icon="building-library" :href="route('treasury.accounts')" wire:navigate>{{ __('Manage treasury & banks') }}</flux:button>
                    @endcan
                </div>
            </div>
            <form method="POST" action="{{ route('feed-store.cash-accounts.store') }}" class="grid gap-4 p-5 sm:grid-cols-2">@csrf
                @if($companies->count() === 1)
                    <input type="hidden" name="company_id" value="{{ $companies->first()->id }}">
                @else
                    <flux:select name="company_id" :label="__('Company / owner')" required>@foreach($companies as $company)<option value="{{ $company->id }}">{{ $localizedName($company) }}</option>@endforeach</flux:select>
                @endif
                <flux:input name="code" :label="__('Code')" required />
                <flux:input name="name_ar" :label="__('Arabic name')" required />
                <flux:input name="name_en" :label="__('English name')" />
                <flux:select name="type" :label="__('Type')" required><option value="cash">{{ __('Cash') }}</option><option value="bank">{{ __('Bank') }}</option><option value="wallet">{{ __('Electronic wallet') }}</option></flux:select>
                <input type="hidden" name="currency_code" value="{{ $companies->first()?->currency_code ?: 'EGP' }}">
                <div class="sm:col-span-2 text-end"><flux:button type="submit" variant="primary">{{ __('Create account') }}</flux:button></div>
            </form>
        </flux:card>
        @endcan

        @can('inventory_stock_card.edit')
        <flux:card id="inventory-batch" class="scroll-mt-24 overflow-hidden border-cyan-200/70 bg-surface p-0 shadow-sm dark:border-cyan-900/60 lg:col-span-2">
            <div class="border-b border-cyan-200/70 bg-cyan-50/70 p-5 dark:border-cyan-900/60 dark:bg-cyan-950/20">
                <div class="flex items-start gap-3">
                    <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-cyan-600 text-white shadow-sm"><flux:icon name="archive-box" class="size-5" /></span>
                    <div><flux:heading size="lg">{{ __('Inventory batch') }}</flux:heading><flux:text>{{ __('Batches carry identity and dates only; their stock is derived from stock movements.') }}</flux:text></div>
                </div>
            </div>
            <form method="POST" action="{{ route('feed-store.batches.store') }}" class="grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-5">@csrf
                <flux:select name="product_id" :label="__('Tracked product')" required><option value="">{{ __('Select product') }}</option>@foreach($products as $product)<option value="{{ $product->id }}">{{ $product->item_code }} · {{ $localizedName($product) }}</option>@endforeach</flux:select>
                <flux:input name="batch_number" :label="__('Batch number')" required />
                <flux:input name="production_date" type="date" :label="__('Production date')" />
                <flux:input name="expiry_date" type="date" :label="__('Expiry date')" />
                <div class="flex items-end"><flux:button type="submit" variant="primary" class="w-full">{{ __('Create batch') }}</flux:button></div>
            </form>
        </flux:card>
        @endcan
    </div>

    <div class="grid gap-5 xl:grid-cols-2">
        @if(auth()->user()->can('customers.edit') || auth()->user()->can('purchase_invoices.approve'))
            <flux:card class="overflow-hidden border border-border bg-surface p-0 shadow-sm">
                <div class="flex items-center gap-3 border-b border-border bg-surface-muted/40 p-4">
                    <span class="flex size-9 items-center justify-center rounded-lg bg-emerald-100 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300"><flux:icon name="arrow-down-left" class="size-4" /></span>
                    <flux:heading>{{ __('Recent settlements') }}</flux:heading>
                </div>
                <div class="max-h-96 overflow-y-auto divide-y divide-zinc-200 px-4 text-sm dark:divide-zinc-800">
                    @can('customers.edit')
                        @forelse($receipts as $receipt)
                            @php $rcpChannel = $receipt->shift_id ? ($localizedName($receipt->shift?->cashDrawer).' · '.($isArabic ? 'وردية' : 'Shift').' #'.$receipt->shift_id) : ($receipt->cash_account_id ? $localizedName($receipt->cashAccount) : ''); @endphp
                            <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 py-3"><span>{{ $localizedName($receipt->customer) }}@if($rcpChannel) · <small class="text-text-muted">{{ $rcpChannel }}</small>@endif @if($receipt->reference) · {{ $receipt->reference }}@endif</span><strong dir="ltr" class="shrink-0 tabular-nums">{{ $receipt->amount }} {{ $receipt->currency_code }}</strong></div>
                        @empty
                            <p class="py-5 text-center text-zinc-500">{{ __('No customer receipts yet.') }}</p>
                        @endforelse
                    @endcan
                    @can('purchase_invoices.approve')
                        @forelse($payments as $payment)
                            @php $payChannel = $payment->shift_id ? ($localizedName($payment->shift?->cashDrawer).' · '.($isArabic ? 'وردية' : 'Shift').' #'.$payment->shift_id) : ($payment->cash_account_id ? $localizedName($payment->cashAccount) : ''); @endphp
                            <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 py-3"><span>{{ $localizedName($payment->supplier) }}@if($payChannel) · <small class="text-text-muted">{{ $payChannel }}</small>@endif @if($payment->reference) · {{ $payment->reference }}@endif</span><strong dir="ltr" class="shrink-0 tabular-nums text-rose-600">-{{ $payment->amount }} {{ $payment->currency_code }}</strong></div>
                        @empty
                            <p class="py-5 text-center text-zinc-500">{{ __('No supplier payments yet.') }}</p>
                        @endforelse
                    @endcan
                </div>
            </flux:card>
        @endif

        @if(auth()->user()->can('shifts_cash_movements.approve') || auth()->user()->can('inventory_stock_card.edit'))
            <flux:card class="overflow-hidden border border-border bg-surface p-0 shadow-sm">
                <div class="flex items-center gap-3 border-b border-border bg-surface-muted/40 p-4">
                    <span class="flex size-9 items-center justify-center rounded-lg bg-violet-100 text-violet-700 dark:bg-violet-950/50 dark:text-violet-300"><flux:icon name="arrows-right-left" class="size-4" /></span>
                    <flux:heading>{{ __('Recent treasury and inventory activity') }}</flux:heading>
                </div>
                <div class="max-h-96 overflow-y-auto divide-y divide-zinc-200 px-4 text-sm dark:divide-zinc-800">
                    @can('shifts_cash_movements.approve')
                        @forelse($transactions as $transaction)
                            <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 py-3"><span>{{ $localizedName($transaction->cashAccount) }} · {{ $transaction->description }}</span><strong dir="ltr" class="shrink-0 tabular-nums">{{ $transaction->amount }} EGP</strong></div>
                        @empty
                            <p class="py-5 text-center text-zinc-500">{{ __('No treasury transactions yet.') }}</p>
                        @endforelse
                        @foreach($expenses as $expense)
                            @php $expChannel = $expense->shift_id ? ($localizedName($expense->shift?->cashDrawer).' · '.($isArabic ? 'وردية' : 'Shift').' #'.$expense->shift_id) : ($expense->cash_account_id ? $localizedName($expense->cashAccount) : ''); @endphp
                            <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 py-3"><span>{{ $localizedName($expense->category) }}@if($expChannel) · <small class="text-text-muted">{{ $expChannel }}</small>@endif · {{ $expense->description }}</span><strong dir="ltr" class="shrink-0 tabular-nums text-rose-600">-{{ $expense->amount }} EGP</strong></div>
                        @endforeach
                    @endcan
                    @can('inventory_stock_card.edit')
                        @forelse($batches as $batch)
                            <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 py-3"><span>{{ $localizedName($batch->product) }}</span><strong dir="ltr">{{ $batch->batch_number }}</strong></div>
                        @empty
                            <p class="py-5 text-center text-zinc-500">{{ __('No inventory batches yet.') }}</p>
                        @endforelse
                    @endcan
                </div>
            </flux:card>
        @endif
    </div>
</x-app.page>
</x-layouts::app>
