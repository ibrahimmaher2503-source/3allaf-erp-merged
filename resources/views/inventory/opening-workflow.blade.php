<?php

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Actions\SaveAndPostOpeningInventoryAction;
use App\Modules\Inventory\Models\OpeningInventoryDocument;
use App\Modules\Inventory\Queries\SearchAssignableProducts;
use App\Modules\Platform\Models\Store;
use App\Modules\Platform\Support\AuthorizedCompanyContext;
use App\Modules\Platform\Support\DefaultOperatingContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public ?int $documentId = null;
    public string $companyId = '';
    public string $storeId = '';
    public string $documentDate = '';
    public string $search = '';
    public array $quantities = [];
    public array $costs = [];
    public string $pasteRows = '';
    public string $notes = '';

    public function mount(?int $documentId = null): void
    {
        Gate::authorize($documentId === null ? 'inventory_stock_card.create' : 'inventory_stock_card.edit');
        $this->documentId = $documentId;
        $this->documentDate = now()->toDateString();
        if ($documentId === null) {
            $warehouse = app(DefaultOperatingContext::class)->configuredWarehouse($this->actor());
            $this->companyId = (string) ($warehouse?->company_id ?? '');
            $this->storeId = (string) ($warehouse?->id ?? '');

            return;
        }

        $companyIds = app(AuthorizedCompanyContext::class)->companies($this->actor())->pluck('id');
        $document = OpeningInventoryDocument::query()->whereIn('company_id', $companyIds)->with('lines')->findOrFail($documentId);
        $this->companyId = (string) $document->company_id;
        abort_unless($document->status === 'draft', 403);
        $this->notes = (string) $document->notes;
        $this->documentDate = $document->document_date?->toDateString() ?? $document->created_at->toDateString();
        $first = $document->lines->first();
        if ($first) {
            $store = Store::query()->visibleTo($this->actor())->findOrFail($first->store_id);
            $this->storeId = (string) $store->id;
        }
        foreach ($document->lines as $line) {
            $this->quantities[(string) $line->product_id] = str_contains((string) $line->quantity, '.')
                ? rtrim(rtrim((string) $line->quantity, '0'), '.')
                : (string) $line->quantity;
            $this->costs[(string) $line->product_id] = (string) $line->unit_cost;
        }
    }

    public function addProduct(int $productId): void
    {
        if ($productId < 1) return;
        if (array_key_exists((string) $productId, $this->quantities)) {
            $this->addError('search', __('This product is already in the opening inventory grid.'));
            $this->dispatch('opening-focus-quantity', productId: $productId);
            return;
        }
        $product = app(SearchAssignableProducts::class)->query(['status' => 'active'])->findOrFail($productId);
        $this->quantities[(string) $product->id] = '1';
        $this->costs[(string) $product->id] = bcadd((string) ($product->average_cost ?? 0), '0', 4);
        $this->search = '';
        $this->resetErrorBag('search');
        $this->dispatch('opening-focus-quantity', productId: $product->id);
    }

    public function parsePastedRows(): void
    {
        $lines = preg_split('/\R/u', trim($this->pasteRows)) ?: [];
        if (count($lines) > 500) { $this->addError('pasteRows', __('Paste at most 500 rows.')); return; }
        $wanted = []; $errors = []; $duplicateCodes = [];
        foreach ($lines as $offset => $line) {
            $parts = preg_split('/[\t,;]+/', trim($line)) ?: [];
            $code = trim((string) ($parts[0] ?? ''));
            if ($code === '') continue;
            $quantity = trim((string) ($parts[1] ?? '1'));
            $cost = trim((string) ($parts[2] ?? ''));
            $lineNumber = $offset + 1;
            if (array_key_exists($code, $wanted)) {
                $duplicateCodes[$code] = true;
                $errors[] = __('Line :line repeats code :code; duplicate pasted rows were not added.', ['line' => $lineNumber, 'code' => $code]);
                continue;
            }
            if (! preg_match('/^\d+(?:\.\d{1,6})?$/', $quantity) || bccomp($quantity, '0', 6) <= 0) {
                $errors[] = __('Line :line has an invalid quantity; use a positive number (up to 6 decimals).', ['line' => $lineNumber]);
                continue;
            }
            if ($cost !== '' && ! preg_match('/^\d+(?:\.\d{1,4})?$/', $cost)) {
                $errors[] = __('Line :line has an invalid unit cost; use zero or a positive number with up to four decimals.', ['line' => $lineNumber]);
                continue;
            }
            $wanted[$code] = ['quantity' => $quantity, 'cost' => $cost, 'line' => $lineNumber];
        }
        foreach (array_keys($duplicateCodes) as $code) unset($wanted[$code]);
        if ($wanted === []) {
            $this->addError('pasteRows', implode(' ', $errors ?: [__('No valid pasted rows were found.')]));
            return;
        }
        $products = Product::query()->sellable()->where('product_type', '!=', 'service')->with(['barcodes', 'productSuppliers'])
            ->where(fn ($query) => $query->whereIn('item_code', array_keys($wanted))->orWhereIn('model_number', array_keys($wanted))
                ->orWhereHas('barcodes', fn ($codes) => $codes->whereIn('barcode', array_keys($wanted))->where('status', 'active'))
                ->orWhereHas('productSuppliers', fn ($links) => $links->whereIn('supplier_item_code', array_keys($wanted))))->get();
        $matchesByCode = [];
        foreach ($products as $product) {
            $keys = collect([$product->item_code, $product->model_number, ...$product->barcodes->pluck('barcode'), ...$product->productSuppliers->pluck('supplier_item_code')])->filter();
            foreach ($keys as $candidate) {
                $code = (string) $candidate;
                if (array_key_exists($code, $wanted)) $matchesByCode[$code][$product->id] = $product;
            }
        }
        $matched = [];
        foreach ($wanted as $code => $row) {
            $matches = array_values($matchesByCode[$code] ?? []);
            if (count($matches) === 0) {
                $errors[] = __('Line :line uses unknown product code :code.', ['line' => $row['line'], 'code' => $code]);
                continue;
            }
            if (count($matches) > 1) {
                $errors[] = __('Line :line uses ambiguous product code :code; use a unique internal code or barcode.', ['line' => $row['line'], 'code' => $code]);
                continue;
            }
            $product = $matches[0];
            if (isset($matched[$product->id]) || array_key_exists((string) $product->id, $this->quantities)) {
                $errors[] = __('Line :line resolves to a product already present in the opening inventory grid.', ['line' => $row['line']]);
                continue;
            }
            $matched[$product->id] = true;
            $this->quantities[(string) $product->id] = $row['quantity'];
            $this->costs[(string) $product->id] = $row['cost'] !== '' ? $row['cost'] : bcadd((string) ($product->average_cost ?? 0), '0', 4);
        }
        if ($errors !== []) $this->addError('pasteRows', implode(' ', $errors));
        else { $this->resetErrorBag('pasteRows'); $this->pasteRows = ''; }
    }

    public function removeLine(int $productId): void
    {
        unset($this->quantities[(string) $productId], $this->costs[(string) $productId]);
        $this->resetValidation('quantities.'.$productId);
    }

    public function saveAndPost(): void
    {
        $actor = $this->actor();
        if ($this->documentId === null) {
            $store = app(DefaultOperatingContext::class)->requireConfiguredWarehouse($actor, 'storeId');
            if ((string) $store->id !== $this->storeId) {
                $this->storeId = (string) $store->id;
                $this->companyId = (string) $store->company_id;
                throw \Illuminate\Validation\ValidationException::withMessages(['storeId' => __('The default warehouse changed. Review the form and submit it again.')]);
            }
        } else {
            $company = app(AuthorizedCompanyContext::class)->resolve($actor, $this->companyId);
            $document = OpeningInventoryDocument::query()->where('company_id', $company->id)->findOrFail($this->documentId);
            $locationIds = $document->lines()->distinct()->pluck('store_id');
            abort_unless($locationIds->count() === 1, 422);
            $store = Store::query()->visibleTo($actor)->findOrFail($locationIds->first());
        }

        $this->resetValidation();
        $this->validate([
            'documentDate' => ['required', 'date_format:Y-m-d'], 'quantities' => ['required', 'array', 'min:1', 'max:500'],
            'quantities.*' => ['required', 'regex:/^\d+(?:\.\d{1,6})?$/', 'gt:0'], 'costs.*' => ['required', 'regex:/^\d+(?:\.\d{1,4})?$/'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $rows = collect($this->quantities)->map(fn ($quantity, $productId) => ['product_id' => (int) $productId, 'store_id' => $store->id, 'quantity' => $quantity, 'unit_cost' => $this->costs[(string) $productId] ?? null])->values()->all();
        $document = app(SaveAndPostOpeningInventoryAction::class)->execute($rows, $this->documentId, $this->notes ?: null, (int) $store->company_id, $this->documentDate);
        session()->flash('success', __('Opening inventory saved and posted.'));
        $this->redirectRoute('inventory.opening.show', ['document' => $document->id], navigate: true);
    }

    public function render()
    {
        $actor = $this->actor();
        $warehouse = $this->storeId === '' ? null : Store::query()->visibleTo($actor)->find((int) $this->storeId);
        $term = Str::limit(trim($this->search), 100, '');
        $searchResults = $term === '' ? collect() : app(SearchAssignableProducts::class)->query(['q' => $term, 'status' => 'active'])->limit(8)->get();
        $lineProducts = $this->quantities === [] ? collect() : Product::query()->with(['barcodes', 'preferredProductSupplier'])->whereIn('id', array_map('intval', array_keys($this->quantities)))->orderBy('item_code')->get();
        return view('inventory.opening-workflow', compact('warehouse', 'searchResults', 'lineProducts'));
    }

    private function actor(): User { $actor = Auth::user(); abort_unless($actor instanceof User, 403); return $actor; }
}; ?>

<div class="space-y-4" x-data x-on:opening-focus-quantity.window="requestAnimationFrame(() => document.getElementById('opening-quantity-'+$event.detail.productId)?.focus())">
    <flux:card class="space-y-4">
        <div class="flex flex-wrap items-start justify-between gap-3"><div class="flex items-center gap-2"><flux:heading>{{ __('Opening inventory header') }}</flux:heading><x-context-help :title="__('Opening inventory header')" :label="__('Open contextual help')"><p>{{ __('The document number is allocated on first save for the warehouse.') }}</p></x-context-help></div></div>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <div>
                <x-fixed-warehouse :store="$warehouse" />
                <flux:error name="storeId" />
            </div>
            <flux:input wire:model="documentDate" type="date" :label="__('Document date')" required />
            <flux:input value="{{ $documentId ? __('Allocated') : __('Automatic on save') }}" :label="__('Document number')" disabled />
            <flux:input wire:model="notes" :label="__('Notes (optional)')" class="lg:col-span-2" />
        </div>
    </flux:card>

    <flux:card class="space-y-3">
        <div class="flex items-center gap-2"><flux:heading>{{ __('Opening inventory lines') }}</flux:heading><x-context-help :title="__('Opening inventory lines')" :label="__('Open contextual help')"><p>{{ __('Scan or search by name, internal code, supplier code, barcode, or model. Use arrows and Enter to select.') }}</p></x-context-help></div>
        <div class="relative" x-data="{active:0}" x-on:keydown.arrow-down.prevent="active=Math.min(active+1,$root.querySelectorAll('[data-opening-result]').length-1)" x-on:keydown.arrow-up.prevent="active=Math.max(active-1,0)" x-on:keydown.escape.prevent="$wire.set('search','')" x-on:keydown.enter.prevent="$root.querySelectorAll('[data-opening-result]')[active]?.click()">
            <flux:input id="opening-product-search" wire:model.live.debounce.250ms="search" autocomplete="off" icon="magnifying-glass" :label="__('Product search / scanner')" :placeholder="__('Name, internal/supplier code, barcode, or model')" />
            @if($searchResults->isNotEmpty())<div class="absolute z-30 mt-1 max-h-72 w-full overflow-auto rounded-xl border border-border bg-surface shadow-xl" role="listbox">@foreach($searchResults as $result)<button type="button" data-opening-result wire:click="addProduct({{ $result->id }})" wire:loading.attr="disabled" wire:target="addProduct" x-bind:class="active==={{ $loop->index }} ? 'bg-primary-soft' : ''" class="flex w-full items-center justify-between gap-3 border-b border-border px-4 py-3 text-start last:border-0"><span><strong>{{ str_starts_with(app()->getLocale(),'ar')?$result->name_ar:($result->name_en?:$result->name_ar) }}</strong><small class="block text-text-muted" dir="ltr">{{ $result->item_code }} @if($result->model_number)· {{ $result->model_number }}@endif</small></span><span class="text-xs font-mono" dir="ltr">{{ $result->barcodes->first()?->barcode ?: $result->productSuppliers->first()?->supplier_item_code }}</span></button>@endforeach</div>@endif
            @error('search')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
        </div>

        @if($lineProducts->isNotEmpty())
            <div class="overflow-x-auto"><table class="app-data-table min-w-[54rem]"><thead><tr><th>{{ __('Product') }}</th><th>{{ __('Internal / supplier code') }}</th><th>{{ __('Quantity') }}</th><th>{{ __('Unit cost') }}</th><th>{{ __('Line total') }}</th><th><span class="sr-only">{{ __('Actions') }}</span></th></tr></thead><tbody>
                @foreach($lineProducts as $product)@php($qty=(float)($quantities[$product->id]??0))@php($cost=(float)($costs[$product->id]??0))<tr wire:key="opening-line-{{ $product->id }}"><td data-primary>{{ str_starts_with(app()->getLocale(),'ar')?$product->name_ar:($product->name_en?:$product->name_ar) }}<small class="block text-text-muted" dir="ltr">{{ $product->model_number }}</small></td><td dir="ltr"><span class="font-mono">{{ $product->item_code }}</span><small class="block text-text-muted">{{ $product->preferredProductSupplier?->supplier_item_code }}</small></td><td><flux:input id="opening-quantity-{{ $product->id }}" wire:model.live.debounce.250ms="quantities.{{ $product->id }}" type="number" min="0.0001" step="any" inputmode="decimal" x-on:keydown.enter.prevent="$el.closest('tr').querySelector('[data-opening-cost] input')?.focus()" /><flux:error :name="'quantities.'.$product->id" /></td><td data-opening-cost><flux:input wire:model.live.debounce.250ms="costs.{{ $product->id }}" type="number" min="0" step="0.0001" x-on:keydown.enter.prevent="document.getElementById('opening-product-search')?.focus()" /></td><td class="font-mono" dir="ltr">{{ number_format($qty*$cost,2) }}</td><td><flux:button type="button" size="xs" variant="danger" wire:click="removeLine({{ $product->id }})" :aria-label="__('Remove')">{{ __('Remove') }}</flux:button></td></tr>@endforeach
            </tbody></table></div>
            @php($totalQty=collect($quantities)->sum(fn($v)=>(float)$v)) @php($totalValue=$lineProducts->sum(fn($p)=>(float)($quantities[$p->id]??0)*(float)($costs[$p->id]??0)))
            <div class="grid gap-2 sm:grid-cols-3"><div class="rounded-xl bg-surface-muted p-3"><small>{{ __('Product count') }}</small><strong class="block tabular-nums">{{ $lineProducts->count() }}</strong></div><div class="rounded-xl bg-surface-muted p-3"><small>{{ __('Total quantity') }}</small><strong class="block tabular-nums">{{ \App\Support\ProductQuantity::format(number_format($totalQty, 6, '.', '')) }}</strong></div><div class="rounded-xl bg-surface-muted p-3"><small>{{ __('Opening inventory value') }}</small><strong class="block tabular-nums" dir="ltr">{{ number_format($totalValue,2) }}</strong></div></div>
        @endif

        <details class="rounded-xl border border-border p-3"><summary class="cursor-pointer font-semibold">{{ __('Paste codes and quantities') }}</summary><div class="mt-3 grid gap-3 sm:grid-cols-[1fr_auto]"><flux:textarea wire:model="pasteRows" rows="3" :label="__('One row: code, quantity, optional unit cost')" placeholder="SKU-1001, 5, 12.50"/><flux:button type="button" class="self-end" wire:click="parsePastedRows">{{ __('Add pasted rows') }}</flux:button></div>@error('pasteRows')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror</details>
        <flux:error name="lines" />
        <div class="flex flex-wrap items-center justify-between gap-3"><div>@can('products_categories_brands.create')<flux:button size="xs" variant="subtle" :href="route('catalog.products.import')" wire:navigate>{{ __('Map / import products') }}</flux:button>@endcan</div><flux:button type="button" variant="primary" wire:click="saveAndPost" wire:loading.attr="disabled" wire:target="saveAndPost"><span wire:loading.remove wire:target="saveAndPost">{{ __('Save and approve') }}</span><span wire:loading wire:target="saveAndPost">{{ __('Saving…') }}</span></flux:button></div>
    </flux:card>
</div>
