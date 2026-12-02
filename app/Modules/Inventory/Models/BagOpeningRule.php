<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Models;

use App\Modules\Catalog\Models\Product;
use App\Modules\Platform\Models\Store;
use App\Support\ProductQuantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

final class BagOpeningRule extends Model
{
    protected $table = 'inventory_bag_opening_rules';

    protected $fillable = ['company_id', 'bag_product_id', 'loose_product_id', 'kilograms_per_bag'];

    protected $casts = ['kilograms_per_bag' => 'decimal:6'];

    public function bagProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'bag_product_id');
    }

    public function looseProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'loose_product_id');
    }

    public static function eligibleProducts(Store $store, bool $atStore = true): Builder
    {
        return Product::query()
            ->sellable()
            ->availableToCompany((int) $store->company_id, storeId: $atStore ? $store->id : null)
            ->where('product_type', 'standard')
            ->where('track_batches', false)
            ->where('track_expiry', false);
    }

    public function kilogramsFor(Store $store, int $bagCount, bool $atStore = true): string
    {
        if ($this->company_id !== $store->company_id || $this->bag_product_id === $this->loose_product_id) {
            throw new InvalidArgumentException(__('Select different bag and kilogram products from this company.'));
        }

        $products = self::eligibleProducts($store, $atStore)->with('baseProductUnit.unit')->whereKey([$this->bag_product_id, $this->loose_product_id])->get()->keyBy('id');
        $bag = $products->get($this->bag_product_id);
        $loose = $products->get($this->loose_product_id);
        $bagUnit = $bag?->baseProductUnit?->unit;
        $looseUnit = $loose?->baseProductUnit?->unit;

        if (! in_array($bagUnit?->code, ['BAG', 'PIECE'], true) || $bagUnit->status !== 'active'
            || $looseUnit?->code !== 'KG' || $looseUnit->status !== 'active') {
            throw new InvalidArgumentException(__('Use an active bag or piece product and a different product stocked in kilograms. Batch-tracked products are excluded.'));
        }

        $kilograms = bcmul((string) $this->kilograms_per_bag, (string) $bagCount, 6);
        $precision = $loose->fractional_quantity ? min(6, (int) $looseUnit->decimal_places) : 0;

        return (string) ProductQuantity::normalize($kilograms, 'kilograms_per_bag', decimalPlaces: $precision);
    }
}
