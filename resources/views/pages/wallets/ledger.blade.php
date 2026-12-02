@php
    $isArabic = str_starts_with(app()->getLocale(), 'ar');
    $isCustomerWallet = $customer !== null;
    if ($wallet === 'product' && $isCustomerWallet) {
        $title = $isArabic ? 'محفظة العميل للمبيعات' : 'Customer sales wallet';
        $description = $isArabic ? 'سجل مستقل لحركات المحفظة المرتبطة بالمبيعات. لمعرفة مشتريات العميل والمديونية أو تحصيل مبلغ، افتح كشف الحساب والتحصيل.' : 'A separate wallet ledger linked to sales. For customer purchases, debt or payment collection, open Account & collection.';
    }
    $walletLabel = $wallet === 'party' ? __('Party Wallet') : __('Product Wallet');
    $settlementRoute = $customer !== null ? ($wallet === 'party' ? route('customers.party-wallet.settle', $customer) : route('customers.product-wallet.settle', $customer)) : null;
    $adjustmentRoute = $customer !== null ? ($wallet === 'party' ? route('customers.party-wallet.adjustments.store', $customer) : route('customers.product-wallet.adjustments.store', $customer)) : null;
@endphp

<x-layouts::app :title="$title">
    <div class="mx-auto w-full max-w-7xl min-w-0 space-y-6 p-4 sm:p-6">
        <div class="flex min-w-0 flex-wrap items-start justify-between gap-4" data-guide="{{ $guidePrefix }}-header">
            <div class="min-w-0">
                <p class="text-xs font-semibold tracking-wide text-cyan-700">{{ $isCustomerWallet ? __('Customer wallet') : __('Wallet ledger') }}</p>
                <div class="mt-2 flex items-center gap-2">
                    <h1 class="break-words text-2xl font-semibold tracking-tight text-slate-950">{{ $title }}</h1>
                    <x-context-help :title="$title" :label="__('Open contextual help')">
                        <p>{{ $description }}</p>
                    </x-context-help>
                </div>
                @if ($customer !== null)
                    <p class="mt-2 text-sm text-slate-500">{{ __('Customer') }}: <span class="font-semibold text-slate-900">{{ str_starts_with(app()->getLocale(), 'ar') ? $customer->name_ar : $customer->name_en }}</span> · <span dir="ltr" class="font-mono">{{ $customer->phone_display }}</span></p>
                @endif
            </div>
            <div class="flex max-w-full flex-wrap gap-2">
                @if ($wallet !== 'product' && $otherPermission && auth()->user()?->can($otherPermission))
                    <a href="{{ $isCustomerWallet && $customer !== null ? route($otherCustomerRoute, $customer) : route($otherRoute) }}" class="inline-flex items-center rounded-xl border border-cyan-200 bg-cyan-50 px-4 py-2 text-sm font-semibold text-cyan-800 shadow-sm hover:border-cyan-300">{{ $otherLabel }}</a>
                @endif
                @if ($customer !== null)
                    @if($wallet === 'product')<flux:button variant="primary" href="{{ route('customers.show', $customer) }}#customer-ar-heading" icon="banknotes">{{ $isArabic ? 'كشف الحساب والتحصيل' : 'Account & collection' }}</flux:button>@endif
                    <a href="{{ route('customers.show', $customer) }}" class="inline-flex items-center rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:border-cyan-300">{{ __('Customer profile') }}</a>
                @endif
                @can('company_settings.view')
                    @if(!$policyError)
                    <a href="{{ route('admin.settings.customer-loyalty') }}" class="inline-flex items-center rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:border-cyan-300">{{ __('Wallet policy settings') }}</a>
                    @endif
                @endcan
            </div>
        </div>

        @if ($policyError && $wallet === 'product')
            <section class="rounded-2xl border border-amber-200 bg-amber-50 p-5 shadow-sm" role="status" data-guide="product-wallet-not-configured">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div class="max-w-3xl">
                        <p class="text-xs font-semibold uppercase tracking-[0.16em] text-amber-700">{{ str_starts_with(app()->getLocale(), 'ar') ? 'محفظة المنتجات' : 'Product Wallet' }}</p>
                        <h2 class="mt-2 text-lg font-semibold text-amber-950">{{ $isArabic ? 'تسجيل حركات المحفظة غير متاح حاليًا' : 'Wallet posting is currently unavailable' }}</h2>
                        <p class="mt-2 text-sm leading-6 text-amber-900">{{ $isArabic ? 'يلزم استكمال سياسة المحفظة وعملتها وصلاحيات استخدامها من إعدادات الشركة. يمكنك مراجعة السجل الحالي، لكن لا يمكن تسجيل تسوية أو تعديل رصيد قبل الإعداد.' : 'Company wallet policy, currency and usage rules must be configured. Existing history remains readable; settlement and adjustment posting are unavailable until setup is complete.' }}</p>
                        <details class="mt-3 text-xs text-amber-800"><summary class="cursor-pointer">{{ $isArabic ? 'عرض تفاصيل مشكلة الإعداد' : 'Show setup issue details' }}</summary><p class="mt-2">{{ $policyError }}</p></details>
                    </div>
                    @can('company_settings.view')
                        <a href="{{ route('admin.settings.customer-loyalty') }}" class="inline-flex shrink-0 items-center rounded-xl border border-amber-300 bg-white px-4 py-2 text-sm font-semibold text-amber-900 shadow-sm hover:border-amber-400">{{ str_starts_with(app()->getLocale(), 'ar') ? 'إعداد سياسة المحفظة' : 'Configure wallet policy' }}</a>
                    @else
                        <span class="inline-flex shrink-0 items-center rounded-xl border border-amber-300 bg-white px-4 py-2 text-sm font-semibold text-amber-900">{{ str_starts_with(app()->getLocale(), 'ar') ? 'يلزم مستخدم مخوّل للإعداد' : 'An authorized settings user is required' }}</span>
                    @endcan
                </div>
            </section>
        @elseif ($policyError)
            <section class="rounded-2xl border border-rose-200 bg-rose-50 p-5 shadow-sm" role="alert" data-guide="{{ $guidePrefix }}-policy-error">
                <h2 class="text-lg font-semibold text-rose-950">{{ __('Wallet policy is not configured') }}</h2>
                <p class="mt-2 text-sm leading-6 text-rose-900">{{ $policyError }}</p>
                <p class="mt-2 text-xs text-rose-800">{{ __('Update wallet policy settings before posting a balance change.') }}</p>
            </section>
        @endif

        <section class="grid min-w-0 gap-4 sm:grid-cols-2 lg:grid-cols-3" data-guide="{{ $guidePrefix }}-summary">
            <div class="rounded-2xl border border-cyan-200 bg-cyan-50/70 p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-[0.14em] text-cyan-700">{{ __('Derived balance') }}</p>
                <p class="mt-2 break-all text-3xl font-black tabular-nums text-slate-950" dir="ltr"><x-money :amount="$balance" :currency="$currencyCode" /></p>
                <p class="mt-1 text-xs text-slate-600">{{ __('Calculated from recorded wallet entries') }}</p>
            </div>
            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">{{ __('Visible entries') }}</p>
                <p class="mt-2 text-2xl font-semibold text-slate-900">{{ $entries->total() }}</p>
            </div>
            <div class="rounded-2xl border border-amber-200 bg-amber-50 p-5 shadow-sm">
                <p class="text-xs font-semibold uppercase tracking-[0.14em] text-amber-700">{{ __('State') }}</p>
                <p class="mt-2 text-lg font-semibold text-amber-900">{{ $policyError ? ($isArabic ? 'الإعداد غير مكتمل' : 'Setup incomplete') : ($isArabic ? 'السياسة مهيأة' : 'Policy configured') }}</p>
            </div>
        </section>

        @if ($customer !== null && ! $policyError && $canSettle)
            <section class="rounded-2xl border border-emerald-200 bg-emerald-50/50 p-5 shadow-sm" data-guide="{{ $guidePrefix }}-settlement">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="flex items-center gap-2">
                        <h2 class="text-lg font-semibold text-emerald-950">{{ __('Post source-linked settlement') }}</h2>
                        <x-context-help :title="__('Post source-linked settlement')" :label="__('Open contextual help')">
                            <p>{{ $wallet === 'product' ? __('Product Wallet accepts an approved retail sale source.') : __('Party Wallet accepts an approved party invoice or payment source.') }}</p>
                        </x-context-help>
                    </div>
                    <span class="rounded-full bg-white px-3 py-1 text-xs font-bold text-emerald-800">{{ __('Transaction protected') }}</span>
                </div>
                <form method="POST" action="{{ $settlementRoute }}" class="mt-5 grid min-w-0 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <flux:select name="direction" :label="__('Direction')" required>
                        <flux:select.option value="credit">{{ __('Credit') }}</flux:select.option>
                        <flux:select.option value="debit">{{ __('Debit') }}</flux:select.option>
                    </flux:select>
                    <flux:input name="amount" :label="__('Amount')" required inputmode="decimal" dir="ltr" placeholder="0.0000" />
                    <flux:input name="source_type" :label="__('Source type')" value="{{ $wallet === 'product' ? 'sale' : 'party_invoice' }}" required dir="ltr" />
                    <flux:input name="source_id" :label="__('Source ID')" required dir="ltr" />
                    <flux:input name="source_line_id" :label="__('Source line ID')" dir="ltr" />
                    <flux:input name="reference" :label="__('Reference')" />
                    <flux:input name="reason" :label="__('Reason')" />
                    <div class="flex items-end"><flux:button class="w-full" type="submit" variant="primary">{{ __('Post settlement') }}</flux:button></div>
                </form>
            </section>
        @endif

        @if ($customer !== null && ! $policyError && $canAdjust)
            @php($superAdminDirectAction = true) {{-- Owner decision 2026-12-02: approvals removed; adjustments apply immediately. --}}
            <section class="rounded-2xl border border-violet-200 bg-violet-50/50 p-5 shadow-sm" data-guide="{{ $guidePrefix }}-adjustment">
                <div class="flex items-center gap-2">
                    <h2 class="text-lg font-semibold text-violet-950">{{ $superAdminDirectAction ? __('Apply sensitive adjustment') : __('Request sensitive adjustment') }}</h2>
                    <x-context-help :title="$superAdminDirectAction ? __('Apply sensitive adjustment') : __('Request sensitive adjustment')" :label="__('Open contextual help')">
                        <p>{{ $superAdminDirectAction ? __('Adjustments are applied immediately and recorded in the approval history.') : __('A correction requires a separate approval before it changes the balance.') }}</p>
                    </x-context-help>
                </div>
                <form method="POST" action="{{ $adjustmentRoute }}" class="mt-5 grid min-w-0 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <flux:select name="operation" :label="__('Operation')" required>
                        <flux:select.option value="adjustment">{{ __('Adjustment') }}</flux:select.option>
                        <flux:select.option value="correction">{{ __('Correction') }}</flux:select.option>
                    </flux:select>
                    <flux:input name="amount" :label="__('Signed amount')" required inputmode="decimal" dir="ltr" placeholder="-0.0000" />
                    <flux:input name="source_type" :label="__('Source type')" value="{{ $wallet === 'product' ? 'manual_adjustment' : 'party_payment' }}" required dir="ltr" />
                    <flux:input name="source_id" :label="__('Source ID')" required dir="ltr" />
                    <flux:input name="target_ledger_id" :label="__('Correction target ID')" type="number" min="1" dir="ltr" />
                    <flux:input name="source_reference" :label="__('Source reference')" />
                    <flux:input name="reason" :label="__('Reason')" required />
                    <div class="flex items-end"><flux:button class="w-full" type="submit" variant="primary">{{ $superAdminDirectAction ? __('Apply immediately') : __('Submit for approval') }}</flux:button></div>
                </form>
            </section>
        @endif

        @if ($pendingAdjustments->isNotEmpty())
            <section class="rounded-2xl border border-violet-200 bg-white p-5 shadow-sm" data-guide="{{ $guidePrefix }}-approvals">
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <div class="flex items-center gap-2"><h2 class="text-lg font-semibold text-slate-950">{{ __('Pending adjustments') }}</h2><x-context-help :title="__('Pending adjustments')" :label="__('Open contextual help')"><p>{{ __('Approval remains separate from the requester and never edits a ledger row.') }}</p></x-context-help></div>
                </div>
                <x-tables.table-shell class="mt-5" label="{{ __('Pending wallet adjustments') }}">
                    <table class="data-table min-w-[46rem] text-sm">
                        <caption class="sr-only">{{ __('Pending wallet adjustments') }}</caption>
                        <thead><tr><th scope="col">{{ __('Operation') }}</th><th scope="col" class="text-end">{{ __('Amount') }}</th><th scope="col">{{ __('Reason') }}</th><th scope="col" class="text-end">{{ __('Decision') }}</th></tr></thead>
                        <tbody>
                            @foreach ($pendingAdjustments as $pending)
                                <tr><td>{{ __(str_replace('_', ' ', ucfirst((string) ($pending->requested_action ?? 'adjustment')))) }}</td><td class="text-end"><x-money :amount="$pending->limit_context['amount'] ?? null" /></td><td class="max-w-xs">{{ $pending->reason_text }}</td><td class="text-end"><div class="flex flex-wrap justify-end gap-2"><form method="POST" action="{{ $approveRoute($pending->id) }}">@csrf<x-actions.button semantic="approve" :label="__('Approve')" type="submit" variant="primary" size="sm">{{ __('Approve') }}</x-actions.button></form><form method="POST" action="{{ $rejectRoute($pending->id) }}">@csrf<flux:input name="decision_note" :label="__('Rejection reason')" class="sr-only" value="{{ __('Rejected from wallet screen.') }}" /><x-actions.button semantic="reject" :label="__('Reject')" type="submit" variant="subtle" size="sm">{{ __('Reject') }}</x-actions.button></form></div></td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-tables.table-shell>
            </section>
        @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm" data-guide="{{ $guidePrefix }}-ledger">
            <div class="flex min-w-0 flex-wrap items-end justify-between gap-3">
                <div class="flex items-center gap-2"><h2 class="text-lg font-semibold text-slate-950">{{ __('Wallet history') }}</h2><x-context-help :title="__('Wallet history')" :label="__('Open contextual help')"><p>{{ __('Review wallet entries, sources, amounts, and balances.') }}</p></x-context-help></div>
                @if ($exportRoute && $entries->isNotEmpty())<a href="{{ $exportRoute }}" class="inline-flex items-center rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-semibold text-slate-700 hover:border-cyan-300">{{ __('Export visible statement') }}</a>@endif
            </div>
            @if ($entries->isEmpty())
                <div class="mt-5" data-guide="{{ $guidePrefix }}-empty">
                    <x-state.empty :title="__('No wallet entries yet')" :description="__('Wallet entries will appear after an approved source is recorded.')">
                        <x-slot:action>
                            @if ($wallet === 'product' && !$policyError)
                                @can('company_settings.view')
                                    <flux:button href="{{ route('admin.settings.customer-loyalty') }}" variant="subtle">{{ __('Review wallet policy') }}</flux:button>
                                @endcan
                            @endif
                        </x-slot:action>
                    </x-state.empty>
                </div>
            @else
                <x-tables.table-shell class="mt-5" label="{{ $walletLabel }} {{ __('ledger history') }}">
                    <table class="data-table min-w-[66rem] text-sm">
                        <caption class="sr-only">{{ $walletLabel }} {{ __('history') }}</caption>
                        <thead><tr><th scope="col">{{ __('Customer') }}</th><th scope="col">{{ __('Entry') }}</th><th scope="col">{{ __('Source') }}</th><th scope="col" class="text-end">{{ __('Amount') }}</th><th scope="col" class="text-end">{{ __('Before') }}</th><th scope="col" class="text-end">{{ __('After') }}</th><th scope="col">{{ __('Created') }}</th></tr></thead>
                        <tbody>
                            @foreach ($entries as $entry)
                                <tr><td>{{ $entry->customer ? (str_starts_with(app()->getLocale(), 'ar') ? $entry->customer->name_ar : $entry->customer->name_en) : $entry->customer_id }}</td><td><span class="font-semibold">{{ __(str_replace('_', ' ', ucfirst((string) $entry->entry_type))) }}</span><div class="mt-1 font-mono text-xs text-text-muted">{{ $entry->public_id }}</div></td><td><span class="break-all text-xs">{{ __(str_replace('_', ' ', ucfirst((string) $entry->source_type))) }}</span><div class="font-mono text-xs text-text-muted">{{ $entry->source_id }}</div></td><td class="text-end"><x-money :amount="$entry->amount" :currency="$entry->currency_code" /></td><td class="text-end"><x-money :amount="$entry->balance_before" :currency="$entry->currency_code" /></td><td class="text-end"><x-money :amount="$entry->balance_after" :currency="$entry->currency_code" /></td><td class="text-xs text-text-muted">{{ $entry->created_at?->toDateTimeString() }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-tables.table-shell>
                <div class="mt-4">{{ $entries->links() }}</div>
            @endif
        </section>

    </div>
</x-layouts::app>
