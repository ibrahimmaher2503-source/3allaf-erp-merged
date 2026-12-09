<?php

declare(strict_types=1);

namespace App\Modules\Retail\Actions;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductUnit;
use App\Modules\Catalog\Services\ConvertProductQuantity;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\Store;
use App\Modules\Pricing\Services\EffectivePriceResolver;
use App\Modules\Pricing\Services\OpenPricePolicy;
use App\Modules\Retail\Data\PosContext;
use App\Modules\Retail\Models\PosOpenOrder;
use App\Modules\Retail\Services\DiscountPolicy;
use App\Modules\Retail\Support\DecimalMoney;
use App\Modules\Retail\Support\PosCartSnapshot;
use App\Modules\Retail\Support\PosContextResolver;
use App\Modules\Retail\Support\PosOpenOrderManager;
use App\Support\ProductQuantity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Throwable;

final class PosCartAction
{
    public function __construct(
        private readonly EffectivePriceResolver $prices,
        private readonly PosContextResolver $contextResolver,
        private readonly PosOpenOrderManager $openOrders,
        private readonly PosCartSnapshot $snapshot,
        private readonly ConvertProductQuantity $converter,
    ) {}

    public function add(Request $request, User $user, int $productId, string $quantity, ?int $productUnitId = null, ?string $expectedOrderUuid = null, ?string $expectedItemCode = null): void
    {
        $this->mutate($request, $user, function (PosContext $context) use ($request, $productId, $quantity, $productUnitId, $expectedItemCode): void {
            $store = $this->store($context);
            $stockStore = $this->stockStore($context);
            $product = Product::query()->sellable()->with(['parent', 'productUnits.unit'])->find($productId);
            if (! $product?->isSellable()) {
                throw new InvalidArgumentException(__('Select an active simple product or a fully resolved variation SKU. Product families cannot be added.'));
            }
            if ($expectedItemCode !== null && $product->item_code !== $expectedItemCode) {
                throw new InvalidArgumentException(__('Refresh the POS and select the product again.'));
            }
            $unit = $this->resolveUnit($product, $productUnitId);
            if ($productUnitId !== null && $unit?->id !== $productUnitId) {
                throw new InvalidArgumentException(__('The selected unit is unavailable.'));
            }
            $customerId = $request->session()->get('pos.customer_id');
            if ($this->prices->resolve($product->id, $store->id, productUnitId: $unit?->id, customerId: $customerId ? (int) $customerId : null) === null) {
                throw new InvalidArgumentException(__('The selected SKU unit has no positive selling price for this customer and store.'));
            }
            $entered = $this->enteredQuantity($product, $unit, $quantity);
            $baseQuantity = $unit ? $this->converter->execute($product, $unit, $entered) : $entered;
            $cart = collect($request->session()->get('pos.cart', []));
            $key = $cart->search(fn (array $line): bool => (int) ($line['product_id'] ?? 0) === $product->id);
            if ($key !== false && (int) ($cart[$key]['product_unit_id'] ?? 0) !== (int) ($unit?->id ?? 0)) {
                throw new InvalidArgumentException(__('Change the unit on the existing cart line before adding more.'));
            }
            $existing = $key === false ? '0' : (string) ($cart[$key]['quantity'] ?? '0');
            $requestedTotal = bcadd($existing, $entered, 6);
            $requestedBase = $unit ? $this->converter->execute($product, $unit, $requestedTotal) : $requestedTotal;
            $balance = StockBalance::query()->where('store_id', $stockStore->id)->where('product_id', $product->id)->first();
            $available = $balance ? bcsub((string) $balance->on_hand, (string) $balance->reserved, 6) : '0';
            if (bccomp($available, $requestedBase, 6) < 0) {
                throw new InvalidArgumentException(__('Only :quantity units of this product are available.', ['quantity' => ProductQuantity::format($available)]));
            }

            if ($key === false) {
                $cart->push(['product_id' => $product->id, 'product_unit_id' => $unit?->id, 'quantity' => $entered]);
            } else {
                $line = $cart[$key];
                $line['quantity'] = $requestedTotal;
                $cart[$key] = $line;
            }
            $request->session()->put('pos.cart', $cart->values()->all());
            $request->session()->forget('pos.gift_card_sale');
        }, $expectedOrderUuid);
    }

    public function quantity(Request $request, User $user, int $productId, string $quantity): void
    {
        $this->mutate($request, $user, function (PosContext $context) use ($request, $user, $productId, $quantity): void {
            $store = $this->store($context);
            $stockStore = $this->stockStore($context);
            $product = Product::query()->sellable()->with('productUnits.unit')->find($productId);
            if (! $product) {
                throw new InvalidArgumentException(__('The cart SKU is no longer sellable. The cart was preserved.'));
            }
            $cart = collect($request->session()->get('pos.cart', []));
            $index = $cart->search(fn (array $line): bool => (int) ($line['product_id'] ?? 0) === $productId);
            if ($index === false) {
                throw new InvalidArgumentException(__('The requested cart line was not found.'));
            }
            $line = $cart[$index];
            $lineUnitId = filled($line['product_unit_id'] ?? null) ? (int) $line['product_unit_id'] : null;
            $unit = $this->resolveUnit($product, $lineUnitId);
            if ($lineUnitId !== null && $unit?->id !== $lineUnitId) {
                throw new InvalidArgumentException(__('The selected unit is unavailable.'));
            }
            $entered = $this->enteredQuantity($product, $unit, $quantity);
            $baseQuantity = $unit ? $this->converter->execute($product, $unit, $entered) : $entered;
            $balance = StockBalance::query()->where('store_id', $stockStore->id)->where('product_id', $productId)->first();
            $available = $balance ? bcsub((string) $balance->on_hand, (string) $balance->reserved, 6) : '0';
            if (bccomp($available, $baseQuantity, 6) < 0) {
                throw new InvalidArgumentException(__('Only :quantity units of this product are available.', ['quantity' => ProductQuantity::format($available)]));
            }

            $before = (string) ($line['quantity'] ?? '0');
            $line['quantity'] = $entered;
            $cart[$index] = $line;
            $request->session()->put('pos.cart', $cart->values()->all());
            app(RecordAuditEvent::class)->execute(category: 'retail', event: 'pos_cart_quantity_updated', explicitSourceId: 'cart:'.$productId, before: ['quantity' => $before], after: ['quantity' => $entered], branchId: $store->branch_id, storeId: $store->id, metadata: ['product_id' => $productId, 'actor_id' => $user->id]);
        });
    }

    public function unit(Request $request, User $user, int $productId, int $productUnitId): void
    {
        $this->mutate($request, $user, function (PosContext $context) use ($request, $productId, $productUnitId): void {
            $stockStore = $this->stockStore($context);
            $product = Product::query()->sellable()->with('productUnits.unit')->findOrFail($productId);
            $unit = $this->resolveUnit($product, $productUnitId);
            if ($unit === null || (int) $unit->id !== $productUnitId) {
                throw new InvalidArgumentException(__('The selected unit is unavailable.'));
            }
            $cart = collect($request->session()->get('pos.cart', []));
            $index = $cart->search(fn (array $line): bool => (int) ($line['product_id'] ?? 0) === $productId);
            if ($index === false) {
                throw new InvalidArgumentException(__('The requested cart line was not found.'));
            }
            // The line restarts at one unit of the new unit, so that single unit must already be in stock.
            $balance = StockBalance::query()->where('store_id', $stockStore->id)->where('product_id', $productId)->first();
            $available = $balance ? bcsub((string) $balance->on_hand, (string) $balance->reserved, 6) : '0';
            if (bccomp($available, $this->converter->execute($product, $unit, '1'), 6) < 0) {
                throw new InvalidArgumentException(__('Only :quantity units of this product are available.', ['quantity' => ProductQuantity::format($available)]));
            }
            $line = $cart[$index];
            $line['product_unit_id'] = $unit->id;
            $line['quantity'] = '1';
            foreach (['open_price_amount', 'open_price_reason', 'open_price_approval_id', 'discount_amount', 'discount_type', 'discount_reason', 'discount_approval_id'] as $key) {
                unset($line[$key]);
            }
            $cart[$index] = $line;
            $request->session()->put('pos.cart', $cart->values()->all());
        });
    }

    public function remove(Request $request, User $user, int $productId): void
    {
        $this->mutate($request, $user, function () use ($request, $productId): void {
            $cart = collect($request->session()->get('pos.cart', []))->reject(fn (array $line): bool => (int) ($line['product_id'] ?? 0) === $productId);
            $request->session()->put('pos.cart', $cart->values()->all());
        });
    }

    public function clear(Request $request, User $user): void
    {
        $this->mutate($request, $user, function () use ($request): void {
            $request->session()->forget('pos.cart');
        });
    }

    public function setLinePrice(Request $request, User $user, int $productId, string $amount, ?string $reason = null, ?int $expectedRevision = null): void
    {
        Gate::forUser($user)->authorize('pos_sales.open_price');
        $this->mutate($request, $user, function (PosContext $context) use ($request, $user, $productId, $amount, $reason, $expectedRevision): void {
            $store = $this->store($context);
            $cart = collect($request->session()->get('pos.cart', []));
            $index = $cart->search(fn (array $line): bool => (int) ($line['product_id'] ?? 0) === $productId);
            if ($index === false) {
                throw new InvalidArgumentException(__('The requested cart line was not found.'));
            }
            $line = $cart[$index];
            if ($expectedRevision !== null && (int) ($line['pricing_revision'] ?? 0) !== $expectedRevision) {
                throw new InvalidArgumentException(__('The price changed in another request. Review it and try again.'));
            }

            $customerId = $request->session()->get('pos.customer_id');
            $lineProduct = Product::query()->with('productUnits')->find((int) $line['product_id']);
            $lineUnit = filled($line['product_unit_id'] ?? null) ? $lineProduct?->productUnits->firstWhere('id', (int) $line['product_unit_id']) : $lineProduct?->productUnits->firstWhere('is_base_unit', true);
            $baseQty = bcmul((string) ($line['quantity'] ?? '0'), (string) ($lineUnit?->conversion_factor ?? '1'), 6);
            $price = $this->prices->resolve(
                (int) $line['product_id'],
                $store->id,
                productUnitId: filled($line['product_unit_id'] ?? null) ? (int) $line['product_unit_id'] : null,
                customerId: $customerId ? (int) $customerId : null,
                baseQuantity: $baseQty,
            );
            if ($price === null) {
                throw new InvalidArgumentException(__('The product has no effective price.'));
            }

            $trimmedAmount = trim($amount);
            $trimmedReason = filled($reason) ? trim((string) $reason) : null;
            $reference = DecimalMoney::normalize((string) ($price->reference_amount ?? $price->amount), 4);
            app(OpenPricePolicy::class)->validateOrThrow(
                referenceAmount: $reference,
                requestedAmount: $trimmedAmount,
                minimum: $price->minimum_selling_price ?? $price->open_price_minimum,
                maximum: $price->open_price_maximum === null ? null : (string) $price->open_price_maximum,
                hasPermission: true,
                reason: $trimmedReason,
                allowBelowMinimum: $user->can('pos_sales.override_below_minimum'),
            );

            $normalizedAmount = DecimalMoney::normalize($trimmedAmount, 4);
            $newGross = DecimalMoney::round(bcmul((string) $line['quantity'], $normalizedAmount, 8));
            $existingDiscount = (string) ($line['discount_amount'] ?? '0.00');
            if (bccomp($existingDiscount, $newGross, 2) > 0) {
                throw new InvalidArgumentException(__('A line discount cannot exceed the line value.'));
            }

            $before = ['amount' => $line['open_price_amount'] ?? null, 'revision' => (int) ($line['pricing_revision'] ?? 0)];
            $line['open_price_amount'] = $normalizedAmount;
            $line['open_price_reason'] = $trimmedReason;
            unset($line['open_price_approval_id'], $line['open_price_approval_state']);
            $line['pricing_revision'] = $before['revision'] + 1;
            $cart[$index] = $line;
            $request->session()->put('pos.cart', $cart->values()->all());

            app(RecordAuditEvent::class)->execute(
                category: 'pricing',
                event: 'pos_cart_open_price_set',
                before: $before,
                after: [
                    'reference' => $reference,
                    'amount' => $line['open_price_amount'],
                    'minimum' => $price->minimum_selling_price ?? $price->open_price_minimum,
                    'maximum' => $price->open_price_maximum,
                    'revision' => $line['pricing_revision'],
                ],
                branchId: (int) $store->branch_id,
                storeId: (int) $store->id,
                reasonText: $trimmedReason,
                metadata: ['product_id' => $productId, 'actor_id' => $user->id],
            );
        });
    }

    public function resetLinePrice(Request $request, User $user, int $productId): void
    {
        Gate::forUser($user)->authorize('pos_sales.open_price');
        $this->mutate($request, $user, function (PosContext $context) use ($request, $user, $productId): void {
            $store = $this->store($context);
            $cart = collect($request->session()->get('pos.cart', []));
            $index = $cart->search(fn (array $line): bool => (int) ($line['product_id'] ?? 0) === $productId);
            if ($index === false) {
                throw new InvalidArgumentException(__('The requested cart line was not found.'));
            }
            $line = $cart[$index];
            $before = ['amount' => $line['open_price_amount'] ?? null, 'revision' => (int) ($line['pricing_revision'] ?? 0)];
            if ($before['amount'] === null) {
                return;
            }
            unset(
                $line['open_price_amount'],
                $line['open_price_reason'],
                $line['open_price_approval_id'],
                $line['open_price_approval_state'],
            );
            $line['pricing_revision'] = $before['revision'] + 1;
            $cart[$index] = $line;
            $request->session()->put('pos.cart', $cart->values()->all());

            app(RecordAuditEvent::class)->execute(
                category: 'pricing',
                event: 'pos_cart_open_price_reset',
                before: $before,
                after: ['amount' => null, 'revision' => $line['pricing_revision']],
                branchId: (int) $store->branch_id,
                storeId: (int) $store->id,
                metadata: ['product_id' => $productId, 'actor_id' => $user->id],
            );
        });
    }

    public function setLineDiscount(Request $request, User $user, int $productId, string $discountAmount, string $discountType = DiscountPolicy::TYPE_LINE, ?string $reason = null, ?int $expectedRevision = null): void
    {
        Gate::forUser($user)->authorize('pos_sales.apply_discount');
        $this->mutate($request, $user, function (PosContext $context) use ($request, $user, $productId, $discountAmount, $discountType, $reason, $expectedRevision): void {
            $store = $this->store($context);
            $cart = collect($request->session()->get('pos.cart', []));
            $index = $cart->search(fn (array $line): bool => (int) ($line['product_id'] ?? 0) === $productId);
            if ($index === false) {
                throw new InvalidArgumentException(__('The requested cart line was not found.'));
            }
            $line = $cart[$index];
            if ($expectedRevision !== null && (int) ($line['discount_revision'] ?? 0) !== $expectedRevision) {
                throw new InvalidArgumentException(__('The discount changed in another request. Review the current value and try again.'));
            }

            $existingType = filled($line['discount_type'] ?? null) ? (string) $line['discount_type'] : null;
            $before = [
                'type' => $existingType,
                'amount' => (string) ($line['discount_amount'] ?? '0.00'),
                'revision' => (int) ($line['discount_revision'] ?? 0),
            ];

            $trimmedAmount = trim($discountAmount);
            if ($trimmedAmount === '' || (is_numeric($trimmedAmount) && bccomp(DecimalMoney::round($trimmedAmount), '0', 2) === 0)) {
                unset(
                    $line['discount_type'],
                    $line['discount_amount'],
                    $line['discount_reason'],
                    $line['discount_replaces'],
                    $line['discount_previous_type'],
                    $line['discount_previous_amount'],
                    $line['discount_approval_id'],
                    $line['discount_approval_state'],
                );
                $line['discount_revision'] = $before['revision'] + 1;
                $cart[$index] = $line;
                $request->session()->put('pos.cart', $cart->values()->all());

                if ($existingType !== null || bccomp($before['amount'], '0', 2) > 0) {
                    app(RecordAuditEvent::class)->execute(
                        category: 'retail',
                        event: 'pos_cart_discount_removed',
                        before: $before,
                        after: ['type' => null, 'amount' => '0.00', 'revision' => $line['discount_revision']],
                        branchId: (int) $store->branch_id,
                        storeId: (int) $store->id,
                        metadata: ['product_id' => $productId, 'actor_id' => $user->id],
                    );
                }

                return;
            }

            $customerId = $request->session()->get('pos.customer_id');
            $lineProduct = Product::query()->with('productUnits')->find((int) $line['product_id']);
            $lineUnit = filled($line['product_unit_id'] ?? null) ? $lineProduct?->productUnits->firstWhere('id', (int) $line['product_unit_id']) : $lineProduct?->productUnits->firstWhere('is_base_unit', true);
            $baseQty = bcmul((string) ($line['quantity'] ?? '0'), (string) ($lineUnit?->conversion_factor ?? '1'), 6);
            $price = $this->prices->resolve(
                (int) $line['product_id'],
                $store->id,
                productUnitId: filled($line['product_unit_id'] ?? null) ? (int) $line['product_unit_id'] : null,
                customerId: $customerId ? (int) $customerId : null,
                baseQuantity: $baseQty,
            );
            if ($price === null) {
                throw new InvalidArgumentException(__('The product has no effective price.'));
            }

            $unitPrice = (string) ($line['open_price_amount'] ?? $price->amount);
            $gross = DecimalMoney::round(bcmul((string) $line['quantity'], $unitPrice, 8));
            $roundedAmount = DecimalMoney::round($trimmedAmount);
            $trimmedReason = filled($reason) ? trim((string) $reason) : null;
            $resolved = app(DiscountPolicy::class)->buildLineDiscount(
                actor: $user,
                discountAmount: $roundedAmount,
                baseAmount: $gross,
                newType: $discountType,
                existingType: $existingType,
                reason: $trimmedReason,
                approved: true,
            );

            $line['discount_type'] = $resolved['discount_type'];
            $line['discount_amount'] = DecimalMoney::round($resolved['discount_amount']);
            $line['discount_reason'] = $trimmedReason;
            $line['discount_replaces'] = $resolved['replaces'] ?? $existingType;
            $line['discount_previous_type'] = $existingType;
            $line['discount_previous_amount'] = $before['amount'];
            $line['discount_revision'] = $before['revision'] + 1;
            unset($line['discount_approval_id'], $line['discount_approval_state']);
            $cart[$index] = $line;
            $request->session()->put('pos.cart', $cart->values()->all());

            app(RecordAuditEvent::class)->execute(
                category: 'retail',
                event: $existingType === null ? 'pos_cart_discount_applied' : 'pos_cart_discount_replaced',
                before: $before,
                after: ['type' => $line['discount_type'], 'amount' => $line['discount_amount'], 'revision' => $line['discount_revision']],
                branchId: (int) $store->branch_id,
                storeId: (int) $store->id,
                reasonText: $trimmedReason,
                metadata: ['product_id' => $productId, 'actor_id' => $user->id],
            );
        });
    }

    public function removeLineDiscount(Request $request, User $user, int $productId): void
    {
        $this->setLineDiscount($request, $user, $productId, '0.00');
    }

    private function persist(Request $request, User $user, PosContext $context): void
    {
        $order = $this->openOrders->persistSession($request, $user, $context);
        $data = $this->snapshot->build($context);
        $this->openOrders->updateTotals($order, $data['preview'] ?? null);
    }

    private function mutate(Request $request, User $user, Closure $change, ?string $expectedOrderUuid = null): void
    {
        $context = $this->contextResolver->resolve($user);
        $order = $this->openOrders->active($request, $user, $context, create: $expectedOrderUuid === null);
        if ($expectedOrderUuid !== null && $order?->uuid !== $expectedOrderUuid) {
            throw new InvalidArgumentException(__('This open order is no longer available in the current cashier context.'));
        }
        if ($order === null) {
            throw new InvalidArgumentException($context->disabledReason ?? __('The active order is unavailable.'));
        }

        $session = $request->session();
        $originalCart = $session->get('pos.cart', []);
        $originalGiftCard = $session->get('pos.gift_card_sale');

        try {
            DB::transaction(function () use ($request, $user, $context, $order, $change, &$originalCart): void {
                // Hold the order lock from the first read through persistence to prevent lost updates.
                $locked = PosOpenOrder::query()->open()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $this->openOrders->hydrateSession($request, $locked, lockLines: true);
                $originalCart = $request->session()->get('pos.cart', []);

                $change($context);
                $this->persist($request, $user, $context);
            });
        } catch (Throwable $exception) {
            $session->put('pos.cart', $originalCart);
            if ($originalGiftCard !== null) {
                $session->put('pos.gift_card_sale', $originalGiftCard);
            }

            throw $exception;
        }
    }

    private function store(PosContext $context): Store
    {
        return $context->store
            ?? throw new InvalidArgumentException($context->disabledReason ?? __('POS is disabled until you open an assigned cashier shift.'));
    }

    private function stockStore(PosContext $context): Store
    {
        $this->store($context);

        return $context->stockStore
            ?? throw new InvalidArgumentException(__('The default warehouse is unavailable for this selling outlet.'));
    }

    private function resolveUnit(Product $product, ?int $productUnitId): ?ProductUnit
    {
        // Only sale units can be sold at the POS; purchase-only units (e.g. a ton) have no selling price.
        $unit = $productUnitId ? $product->productUnits->where('is_sale_unit', true)->firstWhere('id', $productUnitId) : null;

        return $unit ?? $product->defaultSaleUnit();
    }

    private function enteredQuantity(Product $product, ?ProductUnit $unit, string $quantity): string
    {
        $places = $product->fractional_quantity ? (int) ($unit?->unit?->decimal_places ?? 6) : 0;
        if (! preg_match('/^\d+(?:\.\d{1,6})?$/', $quantity) || strlen(rtrim(explode('.', $quantity, 2)[1] ?? '', '0')) > $places || bccomp($quantity, '0', 6) <= 0 || bccomp($quantity, '999999', 6) > 0) {
            throw new InvalidArgumentException(__('Quantity must be greater than zero and within the allowed limit.'));
        }

        return bcadd($quantity, '0', 6);
    }
}
