<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductUnit;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Store;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Services\PurchaseInvoiceCalculator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class SavePurchaseInvoiceAction
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function execute(array $data, array $lines, ?int $id = null, ?int $expectedVersion = null): PurchaseInvoice
    {
        Gate::authorize('purchase_invoices.draft');
        if (collect($lines)->pluck('product_id')->filter()->duplicates()->isNotEmpty()) {
            throw new InvalidArgumentException(__('A product may appear only once; scan it again to increase quantity.'));
        }
        if (! Gate::allows('purchase_invoices.change_cost')) {
            throw new InvalidArgumentException(__('You are not allowed to change purchase cost.'));
        }
        if (! Gate::allows('purchase_invoices.change_list0_price')) {
            throw new InvalidArgumentException(__('You are not allowed to change Base Consumer Price List 0.'));
        }
        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        return DB::transaction(function () use ($actor, $data, $lines, $id, $expectedVersion): PurchaseInvoice {
            $userId = $actor->id;
            $invoice = $id === null
                ? null
                : PurchaseInvoice::query()
                    ->whereIn('store_id', Store::query()->visibleTo($actor)->select('id'))
                    ->with('charges')
                    ->lockForUpdate()
                    ->findOrFail($id);

            $existingLines = $invoice?->lines()->lockForUpdate()->get()->keyBy('product_id') ?? collect();

            if ($invoice !== null) {
                if ($expectedVersion !== null && $invoice->lock_version !== $expectedVersion) {
                    throw new InvalidArgumentException(__('This invoice was modified in another session. Please reload before saving.'));
                }
                if ($invoice->status !== 'draft') {
                    throw new InvalidArgumentException(__('Only draft purchase invoices can be edited.'));
                }
            }

            $store = Store::query()
                ->visibleTo($actor)
                ->with('branch:id,company_id')
                ->lockForUpdate()
                ->findOrFail((int) ($data['store_id'] ?? 0));
            $operationalCompanyId = $store->company_id ?? $store->branch?->company_id;
            if ($operationalCompanyId === null) {
                throw new InvalidArgumentException(__('The selected receiving store has no company ownership.'));
            }
            if ($store->company_id !== null && $store->branch?->company_id !== null && (int) $store->company_id !== (int) $store->branch->company_id) {
                throw new InvalidArgumentException(__('The selected receiving store has inconsistent company ownership.'));
            }
            $baseCurrency = strtoupper(trim((string) Company::query()->whereKey($operationalCompanyId)->value('currency_code')));
            if ($baseCurrency === '') {
                throw new InvalidArgumentException(__('The receiving store company has no base currency configured.'));
            }

            $supplier = Supplier::query()->with('supplierGroup:id,company_id')->lockForUpdate()->findOrFail((int) ($data['supplier_id'] ?? 0));
            if ($supplier->status !== 'active') {
                throw new InvalidArgumentException(__('Cannot create an invoice for an inactive supplier.'));
            }
            if ($supplier->supplierGroup !== null && ($operationalCompanyId === null || (int) $supplier->supplierGroup->company_id !== (int) $operationalCompanyId)) {
                throw new InvalidArgumentException(__('The selected supplier does not belong to the receiving store company.'));
            }

            $purchaseOrderId = ! empty($data['purchase_order_id']) ? (int) $data['purchase_order_id'] : null;
            $purchaseOrder = $purchaseOrderId === null
                ? null
                : PurchaseOrder::query()
                    ->where('store_id', $store->id)
                    ->with(['store:id,company_id,branch_id', 'branch:id,company_id'])
                    ->lockForUpdate()
                    ->findOrFail($purchaseOrderId);
            if ($purchaseOrder !== null) {
                if (! in_array($purchaseOrder->status, ['approved', 'partially_received', 'received'], true)) {
                    throw new InvalidArgumentException(__('Only procurement-manager-approved purchase orders can be converted to invoices.'));
                }
                if ((int) $purchaseOrder->supplier_id !== (int) $supplier->id) {
                    throw new InvalidArgumentException(__('The selected purchase order does not belong to the invoice supplier.'));
                }
                if ((int) $purchaseOrder->branch_id !== (int) $store->branch_id) {
                    throw new InvalidArgumentException(__('The selected purchase order does not belong to the receiving store branch.'));
                }
                $orderCompanyId = $purchaseOrder->store?->company_id ?? $purchaseOrder->branch?->company_id;
                if ($operationalCompanyId !== null && $orderCompanyId !== null && (int) $orderCompanyId !== (int) $operationalCompanyId) {
                    throw new InvalidArgumentException(__('The selected purchase order does not belong to the receiving store company.'));
                }
                if ($purchaseOrder->branch?->company_id !== null && $operationalCompanyId !== null && (int) $purchaseOrder->branch->company_id !== (int) $operationalCompanyId) {
                    throw new InvalidArgumentException(__('The selected purchase order branch does not belong to the receiving store company.'));
                }
            }
            if (($data['supplier_reference'] ?? '') !== '') {
                $duplicate = PurchaseInvoice::query()
                    ->where('supplier_id', $supplier->id)
                    ->where('supplier_reference', trim((string) $data['supplier_reference']))
                    ->when($invoice, fn ($query) => $query->whereKeyNot($invoice->id))
                    ->whereNotIn('status', ['cancelled', 'rejected', 'reversed'])
                    ->exists();
                if ($duplicate) {
                    throw new InvalidArgumentException(__('This supplier invoice reference already exists for the selected supplier.'));
                }
            }

            $submittedOrderLineIds = collect($lines)
                ->map(fn (array $line): ?int => filled($line['purchase_order_line_id'] ?? null) ? (int) $line['purchase_order_line_id'] : null)
                ->filter(fn (?int $lineId): bool => $lineId !== null)
                ->unique()
                ->values();
            if ($submittedOrderLineIds->isNotEmpty() && $purchaseOrder === null) {
                throw new InvalidArgumentException(__('A purchase order is required when an invoice line references a purchase-order line.'));
            }
            $purchaseOrderLines = $submittedOrderLineIds->isEmpty()
                ? collect()
                : $purchaseOrder->lines()->whereKey($submittedOrderLineIds)->lockForUpdate()->get()->keyBy('id');
            if ($purchaseOrderLines->count() !== $submittedOrderLineIds->count()) {
                throw new InvalidArgumentException(__('Every referenced purchase-order line must belong to the selected purchase order.'));
            }

            $normalizedLines = [];
            foreach ($lines as $index => $line) {
                $product = Product::query()->sellable()->availableToCompany((int) $operationalCompanyId)->with('baseProductUnit.unit')->findOrFail((int) ($line['product_id'] ?? 0));
                if ($product->status !== 'active') {
                    throw new InvalidArgumentException(__('Product :name is inactive and cannot be invoiced.', ['name' => $product->name_en ?: $product->name_ar]));
                }
                $purchaseOrderLineId = filled($line['purchase_order_line_id'] ?? null) ? (int) $line['purchase_order_line_id'] : null;
                $purchaseOrderLine = $purchaseOrderLineId === null ? null : $purchaseOrderLines->get($purchaseOrderLineId);
                if ($purchaseOrderLine !== null && (int) $purchaseOrderLine->product_id !== (int) $product->id) {
                    throw new InvalidArgumentException(__('The referenced purchase-order line does not belong to the selected product.'));
                }
                $productUnit = filled($line['product_unit_id'] ?? null)
                    ? $product->productUnits()->with('unit')->find((int) $line['product_unit_id'])
                    : $product->baseProductUnit;
                if (filled($line['product_unit_id'] ?? null) && ! $productUnit instanceof ProductUnit) {
                    throw new InvalidArgumentException(__('The selected unit does not belong to the product.'));
                }
                // [merge rajeh] Invoice lines linked to a purchase order inherit the approved order's price, discount and tax terms.
                // Remaining-quantity validation stays after unit conversion (see calculated-lines loop below).
                if ($purchaseOrderLine !== null) {
                    $orderFactor = (string) ($purchaseOrderLine->conversion_factor_snapshot ?? '1');
                    $invoiceFactor = (string) ($productUnit?->conversion_factor ?? '1');
                    if ($productUnit !== null && (int) $purchaseOrderLine->product_unit_id === (int) $productUnit->id) {
                        $invoiceFactor = $orderFactor;
                    }
                    $orderPrice = (string) ($purchaseOrderLine->entered_unit_price ?? bcmul((string) $purchaseOrderLine->unit_cost, $orderFactor, 8));
                    $line['unit_cost'] = bcdiv(bcmul($orderPrice, $invoiceFactor, 10), $orderFactor, 4);
                    $line['discount_type'] = $purchaseOrderLine->discount_type;
                    $orderedBase = (string) $purchaseOrderLine->quantity_ordered;
                    $invoiceBase = bcmul((string) ($line['quantity'] ?? '0'), $invoiceFactor, 6);
                    $line['discount_value'] = $purchaseOrderLine->discount_type === 'amount' && bccomp($orderedBase, '0', 6) > 0
                        ? bcdiv(bcmul((string) $purchaseOrderLine->discount_amount, $invoiceBase, 10), $orderedBase, 4)
                        : (string) $purchaseOrderLine->discount_value;
                    $line['tax_rate'] = '0';
                    $line['tax_code'] = null;
                    $line['tax_inclusive'] = false;
                }
                if ($productUnit?->unit?->status !== null && $productUnit->unit->status !== 'active') {
                    throw new InvalidArgumentException(__('The selected product unit is inactive.'));
                }
                if ($purchaseOrderLine?->product_unit_id !== null && $productUnit !== null && (int) $purchaseOrderLine->product_unit_id === (int) $productUnit->id) {
                    // Use the approved order's factor, not a later change to the product card.
                    $productUnit->conversion_factor = $purchaseOrderLine->conversion_factor_snapshot;
                }
                $normalizedLines[] = [...$line, 'product' => $product, 'product_unit' => $productUnit, 'entered_quantity' => $line['quantity'] ?? null, 'entered_unit_price' => $line['unit_cost'] ?? null, 'product_id' => $product->id, 'purchase_order_line_id' => $purchaseOrderLine?->id, 'line_number' => $index + 1];
            }

            $totals = app(PurchaseInvoiceCalculator::class)->calculateDocument($normalizedLines);
            $chargeInputs = array_key_exists('charges', $data)
                ? $data['charges']
                : ($invoice?->charges->map->only(['charge_type', 'amount', 'accounting_treatment', 'notes'])->all() ?? []);
            if (! is_array($chargeInputs)) {
                throw new InvalidArgumentException(__('Purchase charges must be a list.'));
            }
            foreach ($totals['calculated'] as $index => $calculatedLine) {
                $purchaseOrderLineId = $normalizedLines[$index]['purchase_order_line_id'];
                if ($purchaseOrderLineId === null) {
                    continue;
                }
                $purchaseOrderLine = $purchaseOrderLines->get($purchaseOrderLineId);
                $remaining = bcsub((string) $purchaseOrderLine->quantity_ordered, (string) $purchaseOrderLine->quantity_received, 6);
                $paidQuantity = bcsub((string) $calculatedLine['quantity'], (string) $calculatedLine['bonus_quantity'], 6);
                if (bccomp($paidQuantity, $remaining, 6) > 0) {
                    throw new InvalidArgumentException(__('Invoice quantity cannot exceed the remaining purchase-order quantity.'));
                }
                $remainingBonus = bcsub((string) $purchaseOrderLine->bonus_quantity, (string) $purchaseOrderLine->bonus_quantity_received, 6);
                if (bccomp((string) $calculatedLine['bonus_quantity'], $remainingBonus, 6) > 0) {
                    throw new InvalidArgumentException(__('Bonus quantity cannot exceed the remaining bonus on the purchase order.'));
                }
            }
            $attributes = [
                'invoice_number' => $invoice?->invoice_number,
                'supplier_id' => $supplier->id,
                'purchase_order_id' => $purchaseOrder?->id,
                'store_id' => $store->id,
                'supplier_reference' => ! empty($data['supplier_reference']) ? trim((string) $data['supplier_reference']) : null,
                'invoice_date' => $data['invoice_date'] ?? now()->toDateString(),
                'currency_code' => $baseCurrency,
                'status' => 'draft',
                'subtotal' => $totals['subtotal'],
                'tax_amount' => $totals['taxAmount'],
                'discount_amount' => $totals['discountAmount'],
                'total_amount' => $totals['totalAmount'],
                'notes' => ! empty($data['notes']) ? trim((string) $data['notes']) : null,
                'updated_by' => $userId,
            ];

            if ($invoice === null) {
                $attributes['idempotency_key'] = filled($data['idempotency_key'] ?? null) ? (string) $data['idempotency_key'] : (string) Str::uuid();
                $attributes['created_by'] = $userId;
                $attributes['lock_version'] = 0;
                $invoice = PurchaseInvoice::query()->create($attributes);
                $event = 'create_purchase_invoice';
                $before = null;
            } else {
                $before = $invoice->only(['supplier_id', 'store_id', 'status', 'subtotal', 'tax_amount', 'discount_amount', 'total_amount', 'lock_version']);
                $invoice->update([...$attributes, 'lock_version' => $invoice->lock_version + 1]);
                $event = 'update_purchase_invoice';
            }

            foreach ($totals['calculated'] as $index => $line) {
                $product = Product::query()->findOrFail($normalizedLines[$index]['product_id']);
                $lineAttributes = [
                    ...$line,
                    'product_id' => $normalizedLines[$index]['product_id'],
                    'purchase_order_line_id' => $normalizedLines[$index]['purchase_order_line_id'],
                    'item_code_snapshot' => $product->item_code,
                    'name_ar_snapshot' => $product->name_ar,
                    'name_en_snapshot' => $product->name_en,
                    'base_consumer_price' => $normalizedLines[$index]['base_consumer_price'] ?? $product->sale_price,
                    'original_quantity' => $line['quantity'],
                    'original_bonus_quantity' => $line['bonus_quantity'],
                    'quantity_received' => 0,
                ];
                $existingLine = $existingLines->get($product->id);
                if ($existingLine === null) {
                    $invoice->lines()->create($lineAttributes);
                } else {
                    $existingLine->update($lineAttributes);
                }
            }
            $submittedProductIds = array_map('intval', array_column($normalizedLines, 'product_id'));
            $removedLineIds = $existingLines
                ->filter(fn ($existingLine): bool => ! in_array((int) $existingLine->product_id, $submittedProductIds, true))
                ->pluck('id');
            if ($removedLineIds->isNotEmpty()) {
                $invoice->lines()->whereKey($removedLineIds)->delete();
            }
            $invoice = app(SavePurchaseInvoiceChargesAction::class)->execute($invoice->id, $chargeInputs);

            app(RecordAuditEvent::class)->execute(
                category: 'procurement',
                event: $event,
                source: $invoice,
                before: $before,
                after: $invoice->fresh(['lines'])->only(['id', 'supplier_id', 'store_id', 'status', 'subtotal', 'tax_amount', 'discount_amount', 'total_amount', 'lock_version']),
                storeId: $invoice->store_id,
                metadata: ['line_count' => count($totals['calculated']), 'purchase_charge_total' => bcsub((string) $invoice->total_amount, (string) $totals['totalAmount'], 4)],
            );

            return $invoice->fresh(['supplier', 'store', 'lines.product', 'charges']);
        });
    }
}
