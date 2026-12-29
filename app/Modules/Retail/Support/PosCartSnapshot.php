<?php

declare(strict_types=1);

namespace App\Modules\Retail\Support;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Platform\Models\TaxSetting;
use App\Modules\Pricing\Services\EffectivePriceResolver;
use App\Modules\Retail\Data\PosContext;
use App\Modules\Retail\Models\GiftCard;
use App\Modules\Retail\Models\PosOpenOrder;
use App\Modules\Retail\Models\PosOpenOrderLine;
use App\Modules\Retail\Services\PosCalculationService;
use App\Support\UserSafeError;
use InvalidArgumentException;

final class PosCartSnapshot
{
    public function __construct(private readonly EffectivePriceResolver $prices, private readonly PosCalculationService $calculator) {}

    /**
     * Cart, checkout and the POS page all build the same snapshot in one request. It is
     * remembered for the current request, keyed by every input it reads, so a cart change
     * later in the same request still produces a fresh snapshot.
     *
     * @return array<string, mixed>
     */
    public function build(PosContext $context): array
    {
        if (! $context->isReady() || $context->store === null || ! request()->hasSession()) {
            return $this->buildFresh($context, null);
        }
        $session = request()->session();
        $order = app(PosOpenOrderManager::class)->active(request(), auth()->user(), $context, false);
        $key = 'pos.snapshot.'.md5((string) json_encode([
            auth()->id(), $context->store->id, $context->stockStore?->id, $context->shift?->id,
            $session->get('pos.cart', []), $session->get('pos.customer_id'), $session->get('pos.tax_applicable', false),
            $session->get('pos.gift_card_sale'), $session->get(PosOpenOrderManager::SESSION_KEY),
            $order?->id, $order?->revision, $order?->customer_id, $order?->invoice_discount_type, (string) ($order?->invoice_discount_value ?? ''),
        ]));
        if (! request()->attributes->has($key)) {
            request()->attributes->set($key, $this->buildFresh($context, $order));
        }

        return request()->attributes->get($key);
    }

    /** @return array<string, mixed> */
    private function buildFresh(PosContext $context, ?PosOpenOrder $order): array
    {
        if (! $context->isReady() || $context->store === null) {
            return [
                'cart' => collect(request()->session()->get('pos.cart', [])),
                'products' => collect(),
                'lines' => [],
                'preview' => null,
                'error' => $context->disabledReason ?? __('POS is disabled until you open an assigned cashier shift.'),
                'taxApplicable' => false,
                'taxSetting' => null,
                'giftCardSale' => null,
                'orderCharges' => collect(),
                'chargesTotal' => '0.00',
            ];
        }

        /** @var User $user */
        $user = auth()->user();
        $store = $context->store;
        // The open order's saved lines are the cart (newest first); the session copy is the fallback.
        $cart = $order === null
            ? collect(request()->session()->get('pos.cart', []))
            : $order->lines()->reorder('line_position', 'desc')->get()->map(static function (PosOpenOrderLine $line): array {
                $payload = is_array($line->draft_payload) ? $line->draft_payload : [];
                $payload['product_id'] = (int) $line->product_id;
                $payload['quantity'] = (string) $line->quantity;

                return $payload;
            });
        $pendingGiftCard = request()->session()->get('pos.gift_card_sale');
        $giftCardSale = null;
        if ($cart->isEmpty() && is_array($pendingGiftCard)
            && (int) ($pendingGiftCard['user_id'] ?? 0) === (int) $user->id
            && (int) ($pendingGiftCard['store_id'] ?? 0) === (int) $store->id
            && (int) ($pendingGiftCard['shift_id'] ?? 0) === (int) $context->shift?->id
            && (string) ($pendingGiftCard['open_order_uuid'] ?? '') === (string) request()->session()->get(PosOpenOrderManager::SESSION_KEY)) {
            $giftCardSale = GiftCard::query()->visibleTo($user)->where('identifier', (string) ($pendingGiftCard['identifier'] ?? ''))
                ->where('status', 'unsold')->where('branch_id', $store->branch_id)->first();
        }
        $ids = $cart->pluck('product_id')->map(fn ($id): int => (int) $id)->unique()->values();
        $products = Product::query()->with(['parent.images.attachment', 'images.attachment', 'variantValues.group', 'variantValues.value', 'productUnits.unit', 'barcodes'])->whereIn('id', $ids)->get()->keyBy('id');
        $this->prices->warm($ids->all(), (int) $store->id);
        $customerId = $order === null ? request()->session()->get('pos.customer_id') : $order->customer_id;
        $balances = $context->stockStore === null
            ? collect()
            : StockBalance::query()->where('store_id', $context->stockStore->id)->whereIn('product_id', $ids)->get()->keyBy('product_id');
        $lines = [];
        $error = null;
        foreach ($cart as $cartLine) {
            $product = $products->get((int) ($cartLine['product_id'] ?? 0));
            $productUnit = filled($cartLine['product_unit_id'] ?? null) ? $product?->productUnits->firstWhere('id', (int) $cartLine['product_unit_id']) : $product?->productUnits->firstWhere('is_base_unit', true);
            $factor = (string) ($productUnit?->conversion_factor ?? '1');
            $baseQuantity = bcmul((string) ($cartLine['quantity'] ?? '0'), $factor, 6);
            $price = $product ? $this->prices->resolve($product->id, (int) $store->id, productUnitId: $productUnit?->id, customerId: $customerId ? (int) $customerId : null, baseQuantity: $baseQuantity) : null;
            if (! $product?->isSellable() || ! $price) {
                $error = __('One or more cart SKUs became inactive, unpriced, or invalid. The cart was preserved.');

                continue;
            }
            $unitPrice = isset($cartLine['open_price_amount']) ? (string) $cartLine['open_price_amount'] : (string) $price->amount;
            $balance = $balances->get($product->id);
            $available = $balance ? bcsub((string) $balance->on_hand, (string) $balance->reserved, 6) : '0';
            $available = bccomp($factor, '0', 6) > 0 ? bcdiv($available, $factor, 6) : '0.000000';
            $lines[] = ['product' => $product, 'product_unit' => $productUnit, 'quantity' => (string) $cartLine['quantity'], 'available_quantity' => $available, 'unit_price' => $unitPrice, 'discount_amount' => (string) ($cartLine['discount_amount'] ?? '0.00'), 'price' => $price, 'cart' => $cartLine];
        }
        $taxApplicable = (bool) request()->session()->get('pos.tax_applicable', false);
        $discountType = $order?->invoice_discount_type;
        $discountValue = (string) ($order?->invoice_discount_value ?? '0.00');
        $orderCharges = $order === null ? collect() : $order->charges()->orderBy('line_position')->get();
        $chargesTotal = $orderCharges->reduce(
            static fn (string $sum, $charge): string => bcadd($sum, (string) $charge->amount, 2),
            '0.00',
        );
        $effectiveTaxes = TaxSetting::query()->where('company_id', $store->company_id)->where('status', 'active')->where('is_default', true)->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', now()))->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', now()))->limit(2)->get();
        $taxSetting = $effectiveTaxes->count() === 1 && $effectiveTaxes->first()?->rate !== null ? $effectiveTaxes->first() : null;
        if ($taxApplicable && $taxSetting === null) {
            $error = __('Tax cannot be enabled until exactly one effective company default tax rule with a configured rate exists.');
        }
        try {
            if ($giftCardSale !== null) {
                $preview = $this->calculator->calculate([['quantity' => '1', 'unit_price' => (string) $giftCardSale->issued_value, 'discount_amount' => '0.00']]);

                return [...compact('cart', 'products', 'lines', 'preview', 'error', 'taxSetting', 'discountType', 'discountValue', 'giftCardSale'), 'taxApplicable' => false, 'activeOrder' => $order, 'orderCharges' => collect(), 'chargesTotal' => '0.00'];
            }
            $calculationLines = array_map(fn (array $line): array => ['quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'discount_amount' => $line['discount_amount']], $lines);
            $beforeDiscount = $lines === [] ? null : $this->calculator->calculate($calculationLines);
            $invoiceDiscount = InvoiceDiscount::amount($discountType, $discountValue, (string) ($beforeDiscount['taxable_base'] ?? '0.00'));
            $preview = $lines === [] ? null : $this->calculator->calculate($calculationLines, $invoiceDiscount, $taxApplicable ? ['applicable' => true, 'rate' => $taxSetting?->rate, 'inclusive' => (bool) ($taxSetting?->is_tax_inclusive ?? false)] : ['applicable' => false], $chargesTotal);
        } catch (InvalidArgumentException $exception) {
            $preview = null;
            $error = UserSafeError::message($exception);
        }

        return [...compact('cart', 'products', 'lines', 'preview', 'error', 'taxApplicable', 'taxSetting', 'discountType', 'discountValue', 'orderCharges', 'chargesTotal'), 'giftCardSale' => null, 'activeOrder' => $order];
    }
}
