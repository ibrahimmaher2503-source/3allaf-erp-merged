@php $isAr = str_starts_with(app()->getLocale(), 'ar'); @endphp
<x-layouts::pos :title="$isAr ? 'حركة درج الكاشير' : __('Cashier drawer movements')" :store="$shift->store" :shift="$shift">
    <div class="mx-auto w-full max-w-4xl p-4 sm:p-6">
        <header class="flex flex-wrap items-center justify-between gap-3 border-b border-border pb-4">
            <flux:heading size="xl">{{ $isAr ? 'حركة درج الكاشير' : __('Cashier drawer movements') }}</flux:heading>
            <nav class="flex flex-wrap gap-2" aria-label="{{ __('Sales navigation') }}">
                @can('pos_sales.create')<flux:button :href="route('pos')" variant="subtle" icon="shopping-cart">{{ __('Open POS') }}</flux:button>@endcan
                <flux:button :href="route('pos.shift')" variant="subtle">{{ __('Back to shift') }}</flux:button>
            </nav>
        </header>
        @php
            $mvTypeLabel = fn (string $type): string => \App\Modules\Retail\Models\CashMovement::localizedTypeLabel($type, $isAr);
            $orderedMovements = $shift->cashMovements->sortByDesc('id');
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
                <flux:heading size="lg">{{ $isAr ? 'حركة إيداع / سحب يدوية على الدرج' : __('Manual drawer cash movement') }}</flux:heading>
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

        <section class="mt-6 space-y-3" aria-labelledby="drawer-movements-log-heading">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <flux:heading id="drawer-movements-log-heading" size="lg">{{ $isAr ? 'سجل حركات درج الكاشير في هذه الوردية' : __('Recorded cashier drawer movements') }}</flux:heading>
                    <p class="text-xs text-text-muted">{{ $isAr ? 'تظهر هنا جميع تحصيلات العملاء النقدية وسدادات الموردين والمصروفات اليومية وحركات الإيداع والسحب.' : __('Shows all cash customer receipts, supplier payments, daily expenses, and manual drawer movements.') }}</p>
                </div>
                <flux:badge color="zinc">{{ $orderedMovements->count() }}</flux:badge>
            </div>
            <x-tables.table-shell :label="$isAr ? 'سجل حركات درج الكاشير' : __('Cashier drawer movements')">
                <table class="data-table w-full text-sm">
                    <thead>
                        <tr>
                            <th class="text-start">{{ __('Time') }}</th>
                            <th class="text-start">{{ __('Type') }}</th>
                            <th class="text-start">{{ __('Reason') }}</th>
                            <th class="text-start">{{ __('Actor') }}</th>
                            <th class="text-start">{{ __('Reference') }}</th>
                            <th class="text-end">{{ __('Amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($orderedMovements as $movement)
                            @php $isPositive = bccomp((string) $movement->amount, '0', 2) >= 0; @endphp
                            <tr>
                                <td class="whitespace-nowrap text-xs text-zinc-500" dir="ltr">{{ $movement->created_at?->format('H:i') ?? '—' }}</td>
                                <td class="font-medium">{{ $mvTypeLabel((string) $movement->movement_type) }}</td>
                                <td>{{ $movement->reason }}</td>
                                <td>{{ $movement->creator?->name ?? '—' }}</td>
                                <td class="font-mono text-xs text-zinc-500" dir="ltr">{{ $movement->reference ?? '—' }}</td>
                                <td class="whitespace-nowrap text-end font-mono font-semibold {{ $isPositive ? 'text-emerald-700 dark:text-emerald-400' : 'text-rose-700 dark:text-rose-400' }}" dir="ltr">{{ $isPositive ? '+' : '' }}{{ number_format((float) $movement->amount, 2) }} {{ $shift->currency_code }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="p-6 text-center text-zinc-500">{{ $isAr ? 'لا توجد حركات مسجلة في درج هذه الوردية بعد (تحصيل عملاء / سداد موردين / مصروفات).' : __('No drawer movements recorded in this shift yet.') }}</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </x-tables.table-shell>
        </section>

    </div>
</x-layouts::pos>
