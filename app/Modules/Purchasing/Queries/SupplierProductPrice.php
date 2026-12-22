<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Queries;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSupplier;
use App\Modules\Purchasing\Models\PurchaseInvoiceLine;
use Illuminate\Support\Carbon;

final class SupplierProductPrice
{
    /** @return array{unit_cost: string|null, price_source: string, price_date: string|null, price_currency: string|null} */
    public function resolve(Product $product, int $supplierId, int $companyId, ?string $currencyCode = null): array
    {
        $normalizedCurrency = filled($currencyCode) ? strtoupper(trim((string) $currencyCode)) : null;

        $lastPurchase = PurchaseInvoiceLine::query()
            ->select([
                'purchase_invoice_lines.unit_cost',
                'purchase_invoices.currency_code',
                'purchase_invoices.invoice_date',
                'purchase_invoices.approved_at',
            ])
            ->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_invoice_lines.purchase_invoice_id')
            ->join('stores', 'stores.id', '=', 'purchase_invoices.store_id')
            ->where('purchase_invoice_lines.product_id', $product->id)
            ->where('stores.company_id', $companyId)
            ->where('purchase_invoices.supplier_id', $supplierId)
            ->where('purchase_invoices.status', 'approved')
            ->where('purchase_invoice_lines.quantity', '>', 0)
            ->orderByDesc('purchase_invoices.approved_at')
            ->orderByDesc('purchase_invoices.id')
            ->orderByDesc('purchase_invoice_lines.id')
            ->first();

        if ($lastPurchase !== null) {
            $priceDate = $lastPurchase->approved_at ?? $lastPurchase->invoice_date;

            return [
                'unit_cost' => (string) $lastPurchase->unit_cost,
                'price_source' => 'last_supplier_price',
                'price_date' => $priceDate === null ? null : Carbon::parse($priceDate)->toDateString(),
                'price_currency' => $lastPurchase->currency_code ?: $normalizedCurrency,
            ];
        }

        $link = ProductSupplier::query()
            ->where('product_id', $product->id)
            ->where('supplier_id', $supplierId)
            ->whereNotNull('last_purchase_price')
            ->first();

        if ($link !== null) {
            return [
                'unit_cost' => (string) $link->last_purchase_price,
                'price_source' => 'last_supplier_price',
                'price_date' => $link->last_purchase_date?->toDateString(),
                'price_currency' => $normalizedCurrency,
            ];
        }

        return [
            'unit_cost' => $product->average_cost === null ? null : (string) $product->average_cost,
            'price_source' => $product->average_cost === null ? 'no_supplier_history' : 'fallback_cost',
            'price_date' => null,
            'price_currency' => $normalizedCurrency,
        ];
    }
}
