<x-layouts::pos :title="__('Cash movement')" :store="$shift->store" :shift="$shift">
    <div class="mx-auto w-full max-w-3xl p-4 sm:p-6">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-border pb-4">
            <flux:heading size="xl">{{ __('Cash movement') }}</flux:heading>
            <nav class="flex flex-wrap gap-2" aria-label="{{ __('Sales navigation') }}">
                @can('pos_sales.create')<flux:button :href="route('pos')" variant="subtle" icon="shopping-cart">{{ __('Open POS') }}</flux:button>@endcan
                <flux:button :href="route('pos.shift')" variant="subtle">{{ __('Back to shift') }}</flux:button>
            </nav>
        </header>
        @php
            $isAr = str_starts_with(app()->getLocale(), 'ar');
            $mvTypeLabel = fn (string $type): string => match ($type) {
                \App\Modules\Retail\Models\CashMovement::TYPE_CASH_IN => $isAr ? 'إيداع في الدرج (+)' : 'Cash in (+)',
                \App\Modules\Retail\Models\CashMovement::TYPE_CASH_OUT => $isAr ? 'سحب من الدرج (−)' : 'Cash out (−)',
                \App\Modules\Retail\Models\CashMovement::TYPE_PETTY_DISBURSEMENT => $isAr ? 'مصروف نثريات (−)' : 'Petty expense (−)',
                \App\Modules\Retail\Models\CashMovement::TYPE_SAFE_DEPOSIT => $isAr ? 'ترحيل للخزينة (−)' : 'Safe deposit (−)',
                \App\Modules\Retail\Models\CashMovement::TYPE_FLOAT_ADJUSTMENT => $isAr ? 'تسوية عهدة' : 'Float adjustment',
                \App\Modules\Retail\Models\CashMovement::TYPE_CUSTOMER_RECEIPT => $isAr ? 'تحصيل عميل نقدي (+)' : 'Customer receipt (+)',
                \App\Modules\Retail\Models\CashMovement::TYPE_SUPPLIER_PAYMENT => $isAr ? 'سداد مورد نقدي (−)' : 'Supplier payment (−)',
                \App\Modules\Retail\Models\CashMovement::TYPE_EXPENSE => $isAr ? 'مصروف يومي (−)' : 'Cash expense (−)',
                default => __(ucwords(str_replace('_', ' ', $type))),
            };
        @endphp
        @if (session('success'))<flux:callout class="mt-4" variant="success" icon="check-circle">{{ session('success') }}</flux:callout>@endif
        @error('expense')<flux:callout class="mt-4" variant="danger" icon="exclamation-triangle">{{ $message }}</flux:callout>@enderror
        <flux:text class="mt-4">{{ __('Active shift') }} #{{ $shift->id }} · {{ __('Drawer') }}: {{ $isAr ? ($shift->cashDrawer?->name_ar ?: $shift->cashDrawer?->code) : ($shift->cashDrawer?->name_en ?: $shift->cashDrawer?->code) }}</flux:text>

        <div class="mt-4 grid gap-4 lg:grid-cols-2">
            @can('shifts_cash_movements.approve')
                <div class="rounded-xl border border-amber-200 bg-amber-50/40 p-5 shadow-xs dark:border-amber-900/60 dark:bg-amber-950/20">
                    <flux:heading size="lg">{{ $isAr ? 'تسجيل مصروف يومي من الدرج' : 'Record daily drawer expense' }}</flux:heading>
                    <p class="mt-1 text-xs text-text-muted">{{ $isAr ? 'يُخصم مباشرة من درج النقدية اليومي لهذه الوردية ويظهر فورًا في تقرير المصروفات.' : 'Deducts directly from this shift daily drawer and appears in the Expenses Report.' }}</p>
                    <form method="POST" action="{{ route('pos.shift.expense', $shift) }}" class="mt-4 grid gap-3">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ $expenseToken }}">
                        <flux:select name="expense_category_id" :label="$isAr ? 'بند المصروف' : __('Expense category')" required>
                            <option value="">{{ $isAr ? 'اختر بند المصروف...' : __('Select category') }}</option>
                            @foreach ($expenseCategories as $category)
                                <option value="{{ $category->id }}" @selected((string) old('expense_category_id') === (string) $category->id)>{{ $isAr ? $category->name_ar : ($category->name_en ?: $category->name_ar) }}</option>
                            @endforeach
                        </flux:select>
                        <flux:input type="number" step="0.01" min="0.01" name="amount" :value="old('amount')" :label="__('Amount')" required />
                        <flux:input name="description" :value="old('description')" :label="$isAr ? 'البيان (سبب الصرف)' : __('Description')" required />
                        <flux:input name="reference" :value="old('reference')" :label="__('Reference (optional)')" />
                        <flux:button type="submit" variant="primary" icon="receipt-percent">{{ $isAr ? 'صرف من درج النقدية اليومي' : 'Record expense from drawer' }}</flux:button>
                    </form>
                </div>
            @endcan

            <div class="rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
                <flux:heading size="lg">{{ __('Cash movement') }}</flux:heading>
                <form method="POST" action="{{ route('pos.shift.cash-movement', $shift) }}" class="mt-4 grid gap-3">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $movementToken }}">
                    <flux:select name="movement_type" :label="__('Type')" required>
                        @foreach ($movementTypes as $type)
                            <flux:select.option value="{{ $type }}">{{ $mvTypeLabel($type) }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input type="number" step="0.01" min="0.01" name="amount" :label="__('Amount')" required />
                    <flux:input name="reason" :label="__('Reason')" required />
                    <flux:input name="reference" :label="__('Reference (optional)')" />
                    @error('amount')<flux:callout variant="danger" icon="exclamation-triangle">{{ $message }}</flux:callout>@enderror
                    <flux:button type="submit" variant="subtle" icon="banknotes">{{ __('Record movement') }}</flux:button>
                </form>
            </div>
        </div>

        @if ($shift->cashMovements->isNotEmpty())
            <x-tables.table-shell :label="__('Cash movement')" class="mt-5">
                <table class="data-table w-full text-sm">
                    <thead><tr><th>{{ __('Type') }}</th><th>{{ __('Reason') }}</th><th>{{ __('Actor') }}</th><th>{{ __('Reference') }}</th>@can('shifts_cash_movements.approve')<th class="text-end">{{ __('Amount') }}</th>@endcan</tr></thead>
                    <tbody>
                        @foreach ($shift->cashMovements as $movement)
                            <tr>
                                <td>{{ $mvTypeLabel((string) $movement->movement_type) }}</td>
                                <td>{{ $movement->reason }}</td>
                                <td>{{ $movement->creator?->name ?? '—' }}</td>
                                <td>{{ $movement->reference ?? '—' }}</td>
                                @can('shifts_cash_movements.approve')<td class="text-end"><x-money :amount="$movement->amount" :currency="$shift->currency_code" class="font-semibold" /></td>@endcan
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-tables.table-shell>
        @endif

    </div>
</x-layouts::pos>
