<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Actions;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Pricing\Models\PriceList;
use App\Modules\Pricing\Models\ProductQuantityPriceRule;
use App\Support\RequestMemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SaveProductQuantityPriceRulesAction
{
    /**
     * Replace a product's company-scoped quantity/weight pricing tiers atomically.
     *
     * @param  array<int, array{min_quantity: mixed, price_list_id: mixed}>  $rows
     */
    public function execute(User $actor, int $companyId, Product $product, array $rows): void
    {
        abort_unless(
            $actor->is_super_admin
            || $actor->can('products_categories_brands.edit')
            || $actor->can('products_categories_brands.create')
            || $actor->can('pricing.edit'),
            403,
        );

        $isArabic = str_starts_with(app()->getLocale(), 'ar');
        $normalized = [];
        $seenQuantities = [];

        foreach ($rows as $index => $row) {
            $rawQty = trim((string) ($row['min_quantity'] ?? ''));
            $rawListId = trim((string) ($row['price_list_id'] ?? ''));

            if ($rawQty === '' && $rawListId === '') {
                continue;
            }

            if (! preg_match('/^\d+(?:\.\d{1,6})?$/', $rawQty) || bccomp($rawQty, '0', 6) <= 0) {
                throw ValidationException::withMessages([
                    "quantityPriceRules.{$index}.min_quantity" => $isArabic
                        ? 'يرجى إدخال حد أدنى للوزن/الكمية أكبر من صفر.'
                        : __('Minimum quantity must be a positive number.'),
                ]);
            }

            $qtyCanonical = bcadd($rawQty, '0', 6);
            if (isset($seenQuantities[$qtyCanonical])) {
                throw ValidationException::withMessages([
                    "quantityPriceRules.{$index}.min_quantity" => $isArabic
                        ? 'لا يمكن تكرار نفس الحد الأدنى للكمية/الوزن أكثر من مرة لنفس الصنف.'
                        : __('Duplicate minimum quantity threshold for this product.'),
                ]);
            }
            $seenQuantities[$qtyCanonical] = true;

            $listId = (int) $rawListId;
            $priceList = $listId > 0
                ? PriceList::query()->where('company_id', $companyId)->where('status', 'active')->find($listId)
                : null;
            if ($priceList === null) {
                throw ValidationException::withMessages([
                    "quantityPriceRules.{$index}.price_list_id" => $isArabic
                        ? 'يرجى اختيار قائمة أسعار نشطة صالحة لهذه الشركة.'
                        : __('Select an active price list belonging to this company.'),
                ]);
            }

            $normalized[] = [
                'min_quantity' => $qtyCanonical,
                'price_list_id' => $priceList->id,
            ];
        }

        usort($normalized, static fn (array $a, array $b): int => bccomp($a['min_quantity'], $b['min_quantity'], 6));

        DB::transaction(function () use ($actor, $companyId, $product, $normalized): void {
            $before = ProductQuantityPriceRule::query()
                ->where('company_id', $companyId)
                ->where('product_id', $product->id)
                ->orderBy('min_quantity')
                ->get(['min_quantity', 'price_list_id'])
                ->map(static fn (ProductQuantityPriceRule $rule): array => [
                    'min_quantity' => bcadd((string) $rule->min_quantity, '0', 6),
                    'price_list_id' => (int) $rule->price_list_id,
                ])
                ->values()
                ->all();

            if ($before === $normalized) {
                return;
            }

            ProductQuantityPriceRule::query()
                ->where('company_id', $companyId)
                ->where('product_id', $product->id)
                ->delete();

            foreach ($normalized as $entry) {
                ProductQuantityPriceRule::query()->create([
                    'company_id' => $companyId,
                    'product_id' => $product->id,
                    'min_quantity' => $entry['min_quantity'],
                    'price_list_id' => $entry['price_list_id'],
                    'status' => 'active',
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);
            }

            if ($before !== [] || $normalized !== []) {
                app(RecordAuditEvent::class)->execute(
                    category: 'pricing',
                    event: 'product_quantity_price_rules_saved',
                    source: $product,
                    before: ['rules' => $before],
                    after: ['rules' => $normalized],
                    metadata: [
                        'actor_id' => $actor->id,
                        'company_id' => $companyId,
                        'rule_count' => count($normalized),
                    ],
                );
            }
        });

        RequestMemo::forget('pricing.');
    }
}
