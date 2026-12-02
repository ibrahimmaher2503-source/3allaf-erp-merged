@php
    $title = $document->reversal_of_id ? __('Bag opening reversal') : __('Bag opening document');
    $status = match (true) {
        $document->reversed_at !== null => __('Reversed'),
        $document->status === 'approved' => __('Approved'),
        $document->status === 'submitted' => __('Pending approval'),
        default => __($document->status),
    };
@endphp

<x-layouts.app :title="$title">
    <main class="mx-auto max-w-4xl space-y-5 px-4 py-6 sm:px-6">
        <header class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <flux:heading size="xl">{{ $title }} · <bdi>{{ $document->adjustment_number }}</bdi></flux:heading>
                <flux:text>{{ \App\Support\HumanName::name($document->store) }} · {{ $status }}</flux:text>
                @if($document->reversalOf)
                    <a class="text-sm underline" href="{{ route('inventory.bag-opening.show', $document->reversalOf) }}">{{ $document->reversalOf->adjustment_number }}</a>
                @endif
            </div>
            <div class="flex flex-wrap gap-2">
                <flux:button :href="route('inventory.adjustments')" variant="subtle" size="sm">{{ __('Adjustments') }}</flux:button>
                @if(auth()->user()->can('inventory_stock_card.open_bag'))
                    <flux:button :href="route('inventory.bag-opening', ['store_id' => $document->store_id])" size="sm">{{ __('Open another bag') }}</flux:button>
                @endif
            </div>
        </header>

        @if(session('success'))
            <p role="status" class="rounded-xl bg-emerald-50 p-3 text-emerald-800">{{ session('success') }}</p>
        @endif
        @if(session('error') || $errors->any())
            <p role="alert" class="rounded-xl bg-rose-50 p-3 text-rose-800">{{ session('error') ?: $errors->first() }}</p>
        @endif

        @if($document->bag_opening_rule_id === null)
            <p class="rounded-xl bg-amber-50 p-3 text-amber-900">{{ __('This older document was entered manually. Review both stock lines before acting.') }}</p>
        @endif

        <dl class="grid gap-3 sm:grid-cols-2">
            @foreach($document->lines->sortBy('quantity_delta', SORT_NUMERIC) as $line)
                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <dt class="text-sm">{{ str_starts_with($line->quantity_delta, '-') ? __('Deduct') : __('Add') }}</dt>
                    <dd><bdi class="font-semibold">{{ \App\Support\ProductQuantity::format($line->quantity_delta) }}</bdi> · {{ \App\Support\HumanName::name($line->product) }} · <bdi>{{ $line->product->item_code }}</bdi></dd>
                </div>
            @endforeach
        </dl>

        @if($document->status === 'submitted')
            @can('inventory_stock_card.approve')
                @if($document->created_by === auth()->id() && ! auth()->user()->canBypassApproval())
                    <flux:text>{{ __('Ask another authorized user to approve this bag opening.') }}</flux:text>
                @else
                    <form method="POST" action="{{ route('inventory.adjustments.approve', $document) }}">
                        @csrf
                        <flux:button type="submit" variant="primary">{{ __('Approve and post') }}</flux:button>
                    </form>
                @endif
            @endcan
        @elseif($document->status === 'approved' && $document->reversed_at === null && $document->reversal_of_id === null)
            @can('inventory_stock_card.reverse')
                <form method="POST" action="{{ route('inventory.adjustments.reverse', $document) }}" class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    @csrf
                    <flux:input name="reason" :label="__('Reversal reason')" maxlength="1000" required />
                    <flux:button variant="danger" type="submit">{{ __('Reverse bag opening') }}</flux:button>
                </form>
            @endcan
        @endif
    </main>
</x-layouts.app>
