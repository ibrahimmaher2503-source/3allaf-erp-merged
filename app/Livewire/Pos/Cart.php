<?php

declare(strict_types=1);

namespace App\Livewire\Pos;

use App\Models\User;
use App\Modules\Retail\Actions\PosCartAction;
use App\Modules\Retail\Services\PosCalculationService;
use App\Modules\Retail\Support\InvoiceDiscount;
use App\Modules\Retail\Support\PosCartSnapshot;
use App\Modules\Retail\Support\PosContextResolver;
use App\Modules\Retail\Support\PosOpenOrderManager;
use App\Modules\Retail\Support\SaleChargeTypes;
use App\Support\ProductQuantity;
use App\Support\UserSafeError;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Component;

final class Cart extends Component
{
    public string $invoiceDiscountType = 'fixed';

    public string $invoiceDiscountValue = '';

    public string $newChargeType = 'porterage';

    public string $newChargeAmount = '';

    public string $newChargeNotes = '';

    public int $cartRevision = 0;

    public function saveInvoiceDiscount(PosContextResolver $contexts, PosOpenOrderManager $orders, PosCartSnapshot $snapshot, PosCalculationService $calculator): void
    {
        Gate::authorize('pos_sales.apply_discount');
        try {
            /** @var User $user */
            $user = auth()->user();
            $this->invoiceDiscountValue = trim($this->invoiceDiscountValue);
            $context = $contexts->resolve($user);
            $lines = $snapshot->build($context)['lines'];
            $base = $calculator->calculate(array_map(static fn (array $line): array => ['quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'discount_amount' => $line['discount_amount']], $lines));
            InvoiceDiscount::amount($this->invoiceDiscountType, $this->invoiceDiscountValue, $base['taxable_base']);
            $orders->setInvoiceDiscount(request(), $user, $context, $this->invoiceDiscountType, $this->invoiceDiscountValue);
            $updated = $snapshot->build($context);
            $orders->updateTotals($updated['activeOrder'] ?? null, $updated['preview'] ?? null);
            $this->dispatch('pos-cart-updated');
        } catch (\Throwable $exception) {
            $this->addError('invoiceDiscountValue', UserSafeError::message($exception));
        }
    }

    public function removeInvoiceDiscount(PosContextResolver $contexts, PosOpenOrderManager $orders, PosCartSnapshot $snapshot): void
    {
        Gate::authorize('pos_sales.apply_discount');
        /** @var User $user */
        $user = auth()->user();
        $context = $contexts->resolve($user);
        $orders->setInvoiceDiscount(request(), $user, $context, null, '0.00');
        $this->invoiceDiscountValue = '';
        $updated = $snapshot->build($context);
        $orders->updateTotals($updated['activeOrder'] ?? null, $updated['preview'] ?? null);
        $this->dispatch('pos-cart-updated');
    }

    public function addCharge(PosContextResolver $contexts, PosOpenOrderManager $orders, PosCartSnapshot $snapshot, PosCalculationService $calculator): void
    {
        Gate::authorize('pos_sales.create');
        $this->resetErrorBag('newChargeAmount');

        try {
            /** @var User $user */
            $user = auth()->user();
            $context = $contexts->resolve($user);
            $current = $snapshot->build($context);
            $order = $current['activeOrder'] ?? null;
            $lines = $current['lines'] ?? [];
            $isArabic = str_starts_with(app()->getLocale(), 'ar');

            if ($order === null || $lines === []) {
                throw new \InvalidArgumentException(
                    $isArabic
                        ? 'أضف صنفًا واحدًا على الأقل في السلة قبل إضافة بنود إضافية.'
                        : __('Add at least one item to the cart before adding extra charges.'),
                );
            }

            $existing = $order->charges()->orderBy('line_position')->get()->map(static fn ($charge): array => [
                'charge_type' => (string) $charge->charge_type,
                'amount' => (string) $charge->amount,
                'notes' => $charge->notes,
            ])->all();

            $existing[] = [
                'charge_type' => $this->newChargeType,
                'amount' => trim($this->newChargeAmount),
                'notes' => trim($this->newChargeNotes),
            ];

            $normalized = SaleChargeTypes::normalize($existing);
            $calculationLines = array_map(static fn (array $line): array => [
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit_price'],
                'discount_amount' => $line['discount_amount'],
            ], $lines);
            $beforeDiscount = $calculator->calculate($calculationLines);
            $invoiceDiscount = InvoiceDiscount::amount(
                $order->invoice_discount_type,
                (string) ($order->invoice_discount_value ?? '0.00'),
                (string) $beforeDiscount['taxable_base'],
            );
            $taxApplicable = (bool) ($current['taxApplicable'] ?? false);
            $taxSetting = $current['taxSetting'] ?? null;
            $calculator->calculate(
                $calculationLines,
                $invoiceDiscount,
                $taxApplicable ? ['applicable' => true, 'rate' => $taxSetting?->rate, 'inclusive' => (bool) ($taxSetting?->is_tax_inclusive ?? false)] : ['applicable' => false],
                $normalized['total'],
            );

            $orders->setCharges(request(), $user, $context, $normalized['rows']);
            $this->newChargeAmount = '';
            $this->newChargeNotes = '';
            $updated = $snapshot->build($context);
            $orders->updateTotals($updated['activeOrder'] ?? null, $updated['preview'] ?? null);
            $this->dispatch('pos-cart-updated');
        } catch (\Throwable $exception) {
            $this->addError('newChargeAmount', UserSafeError::message($exception));
        }
    }

    public function removeCharge(int $chargeId, PosContextResolver $contexts, PosOpenOrderManager $orders, PosCartSnapshot $snapshot, PosCalculationService $calculator): void
    {
        Gate::authorize('pos_sales.create');
        $this->resetErrorBag('newChargeAmount');

        try {
            /** @var User $user */
            $user = auth()->user();
            $context = $contexts->resolve($user);
            $current = $snapshot->build($context);
            $order = $current['activeOrder'] ?? null;
            if ($order === null) {
                return;
            }

            $remaining = $order->charges()
                ->orderBy('line_position')
                ->get()
                ->reject(static fn ($charge): bool => (int) $charge->id === $chargeId)
                ->map(static fn ($charge): array => [
                    'charge_type' => (string) $charge->charge_type,
                    'amount' => (string) $charge->amount,
                    'notes' => $charge->notes,
                ])
                ->values()
                ->all();

            $normalized = SaleChargeTypes::normalize($remaining);
            $lines = $current['lines'] ?? [];
            if ($lines !== []) {
                $calculationLines = array_map(static fn (array $line): array => [
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'discount_amount' => $line['discount_amount'],
                ], $lines);
                $beforeDiscount = $calculator->calculate($calculationLines);
                $invoiceDiscount = InvoiceDiscount::amount(
                    $order->invoice_discount_type,
                    (string) ($order->invoice_discount_value ?? '0.00'),
                    (string) $beforeDiscount['taxable_base'],
                );
                $taxApplicable = (bool) ($current['taxApplicable'] ?? false);
                $taxSetting = $current['taxSetting'] ?? null;
                $calculator->calculate(
                    $calculationLines,
                    $invoiceDiscount,
                    $taxApplicable ? ['applicable' => true, 'rate' => $taxSetting?->rate, 'inclusive' => (bool) ($taxSetting?->is_tax_inclusive ?? false)] : ['applicable' => false],
                    $normalized['total'],
                );
            }

            $orders->setCharges(request(), $user, $context, $normalized['rows']);
            $updated = $snapshot->build($context);
            $orders->updateTotals($updated['activeOrder'] ?? null, $updated['preview'] ?? null);
            $this->dispatch('pos-cart-updated');
        } catch (\Throwable $exception) {
            $this->addError('newChargeAmount', UserSafeError::message($exception));
        }
    }

    public function mount(PosContextResolver $contexts, PosOpenOrderManager $orders): void
    {
        Gate::authorize('pos_sales.view');
        /** @var User $user */
        $user = auth()->user();
        $order = $orders->active(request(), $user, $contexts->resolve($user), create: false);
        if ($order !== null && filled($order->invoice_discount_type)) {
            $this->invoiceDiscountType = (string) $order->invoice_discount_type;
            $this->invoiceDiscountValue = (string) ($order->invoice_discount_value ?? '');
        }
    }

    public function applyLinePrice(int $productId, string $amount, string $reason = ''): void
    {
        Gate::authorize('pos_sales.open_price');
        $this->resetErrorBag('cart');
        try {
            /** @var User $user */
            $user = auth()->user();
            app(PosCartAction::class)->setLinePrice(request(), $user, $productId, $amount, $reason === '' ? null : $reason);
            $this->dispatch('pos-cart-updated');
        } catch (\Throwable $exception) {
            $this->addError('cart', UserSafeError::message($exception));
        }
    }

    public function resetLinePrice(int $productId): void
    {
        Gate::authorize('pos_sales.open_price');
        $this->resetErrorBag('cart');
        try {
            /** @var User $user */
            $user = auth()->user();
            app(PosCartAction::class)->resetLinePrice(request(), $user, $productId);
            $this->dispatch('pos-cart-updated');
        } catch (\Throwable $exception) {
            $this->addError('cart', UserSafeError::message($exception));
        }
    }

    public function applyLineDiscount(int $productId, string $amount, string $reason = ''): void
    {
        Gate::authorize('pos_sales.apply_discount');
        $this->resetErrorBag('cart');
        try {
            /** @var User $user */
            $user = auth()->user();
            app(PosCartAction::class)->setLineDiscount(request(), $user, $productId, $amount, reason: $reason === '' ? null : $reason);
            $this->dispatch('pos-cart-updated');
        } catch (\Throwable $exception) {
            $this->addError('cart', UserSafeError::message($exception));
        }
    }

    public function removeLineDiscount(int $productId): void
    {
        Gate::authorize('pos_sales.apply_discount');
        $this->resetErrorBag('cart');
        try {
            /** @var User $user */
            $user = auth()->user();
            app(PosCartAction::class)->removeLineDiscount(request(), $user, $productId);
            $this->dispatch('pos-cart-updated');
        } catch (\Throwable $exception) {
            $this->addError('cart', UserSafeError::message($exception));
        }
    }

    #[On('pos-cart-updated')]
    #[On('pos-product-added')]
    public function refreshCart(): void
    {
        $this->cartRevision++;
    }

    public function quantity(int $productId, string $quantity, PosCartAction $cart): string
    {
        Gate::authorize('pos_sales.create');
        $this->resetErrorBag('cart');
        try {
            /** @var User $user */
            $user = auth()->user();
            $cart->quantity(request(), $user, $productId, $quantity);
            $this->dispatch('pos-cart-updated');
        } catch (\Throwable $exception) {
            $this->addError('cart', UserSafeError::message($exception));
        }

        $line = collect(request()->session()->get('pos.cart', []))->first(fn (array $item): bool => (int) ($item['product_id'] ?? 0) === $productId);

        return ProductQuantity::format((string) ($line['quantity'] ?? '1'));
    }

    public function unit(int $productId, int $productUnitId, PosCartAction $cart): void
    {
        Gate::authorize('pos_sales.create');
        try {
            /** @var User $user */
            $user = auth()->user();
            $cart->unit(request(), $user, $productId, $productUnitId);
            $this->dispatch('pos-cart-updated');
        } catch (\Throwable $exception) {
            $this->addError('cart', UserSafeError::message($exception));
        }
    }

    public function remove(int $productId, PosCartAction $cart): void
    {
        Gate::authorize('pos_sales.create');
        try {
            /** @var User $user */
            $user = auth()->user();
            $cart->remove(request(), $user, $productId);
            $this->dispatch('pos-cart-updated');
        } catch (\Throwable $exception) {
            $this->addError('cart', UserSafeError::message($exception));
        }
    }

    public function clear(PosCartAction $cart): void
    {
        Gate::authorize('pos_sales.create');
        try {
            /** @var User $user */
            $user = auth()->user();
            $cart->clear(request(), $user);
            $this->dispatch('pos-cart-updated');
        } catch (\Throwable $exception) {
            $this->addError('cart', UserSafeError::message($exception));
        }
    }

    public function removeGiftCard(): void
    {
        Gate::authorize('pos_sales.create');
        request()->session()->forget('pos.gift_card_sale');
        /** @var User $user */
        $user = auth()->user();
        $context = app(PosContextResolver::class)->resolve($user);
        $order = app(PosOpenOrderManager::class)->active(request(), $user, $context, false);
        app(PosOpenOrderManager::class)->updateTotals($order, ['subtotal' => '0.00', 'discount_total' => '0.00', 'tax_total' => '0.00', 'total' => '0.00']);
        $this->dispatch('pos-cart-updated');
    }

    public function render(PosCartSnapshot $snapshot, PosContextResolver $contextResolver): View
    {
        /** @var User $user */
        $user = auth()->user();
        $context = $contextResolver->resolve($user);
        $store = $context->store;
        $data = $snapshot->build($context);
        $activeOrder = $data['activeOrder'] ?? null;

        // The cart view never shows the open-order list, so it is not loaded on every re-render.
        return view('livewire.pos.cart', [...$data, 'store' => $store, 'context' => $context, 'activeOrder' => $activeOrder]);
    }
}
