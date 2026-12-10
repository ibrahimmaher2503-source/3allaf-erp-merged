<x-layouts::app :title="__('Shift receipts')">
    <x-app.page :title="__('Shift receipts').' #'.$shift->id" :description="($shift->branch?->code ?? '—').' / '.($shift->store?->code ?? '—').' / '.($shift->cashDrawer?->code ?? '—')" max-width="7xl">
        @php $isReceiptsArabic = str_starts_with(app()->getLocale(), 'ar'); @endphp
        <div class="mb-4 flex flex-wrap gap-2">
            <flux:button :href="route('pos.shift')" variant="subtle" icon="arrow-left">{{ __('Sessions') }}</flux:button>
            @can('pos_sales.create')
                @if($shift->status->acceptsActivity())<flux:button :href="route('pos')" icon="shopping-cart">{{ __('Open POS') }}</flux:button>@endif
            @endcan
            @if($shift->status->acceptsActivity() && auth()->user()->can('shifts_cash_movements.create') && ((int) $shift->cashier_id === (int) auth()->id() || auth()->user()->can('shifts_cash_movements.approve') || auth()->user()->is_super_admin))
                <flux:button :href="route('pos.shift.cash-movement.form', $shift)" variant="subtle" icon="banknotes">{{ $isReceiptsArabic ? 'حركة درج الكاشير والمصروفات' : __('Cashier drawer movements') }}</flux:button>
            @endif
        </div>
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
            <table class="data-table responsive-resource-table w-full text-sm">
                <thead><tr><th>{{ __('Receipt') }}</th><th>{{ str_starts_with(app()->getLocale(), 'ar') ? 'النوع' : 'Type' }}</th><th>{{ __('Completed') }}</th><th>{{ __('Customer') }}</th><th>{{ __('Cashier') }}</th><th class="text-end">{{ __('Total') }}</th><th>{{ __('Actions') }}</th></tr></thead>
                <tbody>
                    @forelse($receipts as $transaction)
                        <tr>
                            <td data-primary class="font-mono font-semibold">{{ $transaction->reference }} @if($transaction->original_reference)<span class="block text-xs font-normal">{{ str_starts_with(app()->getLocale(), 'ar') ? 'الإيصال الأصلي' : 'Original receipt' }}: {{ $transaction->original_reference }}</span>@endif</td>
                            <td>{{ $transaction->kind === 'return' ? ($transaction->status === 'exchange' ? (str_starts_with(app()->getLocale(), 'ar') ? 'استبدال' : 'Exchange') : (str_starts_with(app()->getLocale(), 'ar') ? 'مرتجع' : 'Return')) : ($transaction->status === 'approved' ? (str_starts_with(app()->getLocale(), 'ar') ? 'بيع' : 'Sale') : __($transaction->status)) }}</td>
                            <td data-label="{{ __('Completed') }}">{{ \Illuminate\Support\Carbon::parse($transaction->occurred_at)->locale(app()->getLocale())->translatedFormat(str_starts_with(app()->getLocale(), 'ar') ? 'j M Y، H:i' : 'M j, Y g:i A') }}</td>
                            <td data-label="{{ __('Customer') }}">{{ (str_starts_with(app()->getLocale(), 'ar') ? ($transaction->customer_ar ?: $transaction->customer_en) : ($transaction->customer_en ?: $transaction->customer_ar)) ?: '—' }}</td>
                            <td data-label="{{ __('Cashier') }}">{{ $transaction->cashier_name ?: '—' }}</td>
                            <td data-label="{{ __('Total') }}" class="text-end font-mono">{{ number_format((float) $transaction->amount, 2) }}</td>
                            <td data-label="{{ __('Actions') }}" class="whitespace-nowrap">
                                @if($transaction->kind === 'return')
                                    @if(auth()->user()->can('returns.view') || auth()->user()->can('returns_exchanges_gift_instruments.view'))<a class="text-cyan-700 underline" href="{{ route('returns.show', $transaction->id) }}">{{ __('View') }}</a>@endif
                                @else
                                    <a class="text-cyan-700 underline" href="{{ route('sales.show', $transaction->id) }}">{{ __('View') }}</a>
                                    @can('pos_sales.print') <a class="ms-3 text-cyan-700 underline" href="{{ route('sales.print', $transaction->id) }}" target="_blank" rel="noopener">{{ __('Print / PDF') }}</a> @endcan
                                    @if(auth()->user()->can('returns.view') || auth()->user()->can('returns_exchanges_gift_instruments.view')) <a class="ms-3 text-cyan-700 underline" href="{{ route('returns.index', ['source_sale_id' => $transaction->id]) }}">{{ __('Return / Exchange') }}</a> @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-6 text-center text-zinc-500">{{ __('No completed receipts in this shift.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $receipts->links() }}</div>

        <section class="mt-8 space-y-3" aria-labelledby="shift-drawer-movements-heading">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <flux:heading id="shift-drawer-movements-heading" size="lg">{{ $isReceiptsArabic ? 'حركات درج النقدية (تحصيل العملاء / سداد الموردين / المصروفات)' : __('Cash drawer movements (customer receipts / supplier payments / expenses)') }}</flux:heading>
                    <flux:text class="text-xs">{{ $isReceiptsArabic ? 'العمليات النقدية غير الفواتير التي تمت من درج هذه الوردية.' : __('Non-sale cash operations recorded on this shift drawer.') }}</flux:text>
                </div>
                <flux:badge color="zinc">{{ $shift->cashMovements->count() }}</flux:badge>
            </div>
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
                <table class="data-table responsive-resource-table w-full text-sm">
                    <thead>
                        <tr>
                            <th class="text-start">{{ __('Time') }}</th>
                            <th class="text-start">{{ $isReceiptsArabic ? 'النوع' : __('Type') }}</th>
                            <th class="text-start">{{ __('Reason') }}</th>
                            <th class="text-start">{{ __('Reference') }}</th>
                            <th class="text-start">{{ __('Recorded by') }}</th>
                            <th class="text-end">{{ __('Amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($shift->cashMovements as $movement)
                            @php $isPositive = bccomp((string) $movement->amount, '0', 2) >= 0; @endphp
                            <tr>
                                <td data-label="{{ __('Time') }}" class="whitespace-nowrap text-xs text-zinc-500" dir="ltr">{{ $movement->created_at?->format('Y-m-d H:i') ?? '—' }}</td>
                                <td data-primary class="font-medium">{{ \App\Modules\Retail\Models\CashMovement::localizedTypeLabel((string) $movement->movement_type, $isReceiptsArabic) }}</td>
                                <td data-label="{{ __('Reason') }}">{{ $movement->reason }}</td>
                                <td data-label="{{ __('Reference') }}" class="font-mono text-xs text-zinc-500" dir="ltr">{{ $movement->reference ?: '—' }}</td>
                                <td data-label="{{ __('Recorded by') }}">{{ $movement->creator?->name ?? $movement->creator?->username ?? '—' }}</td>
                                <td data-label="{{ __('Amount') }}" class="whitespace-nowrap text-end font-mono font-semibold {{ $isPositive ? 'text-emerald-700 dark:text-emerald-400' : 'text-rose-700 dark:text-rose-400' }}" dir="ltr">{{ $isPositive ? '+' : '' }}{{ number_format((float) $movement->amount, 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-6 text-center text-zinc-500">{{ $isReceiptsArabic ? 'لا توجد حركات درج مسجلة في هذه الوردية.' : __('No cash drawer movements recorded in this shift.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </x-app.page>
</x-layouts::app>
