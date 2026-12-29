<?php

declare(strict_types=1);

namespace App\Modules\Retail\Actions;

use App\Models\User;
use App\Modules\Customer\Models\Customer;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Retail\Models\PosOpenOrder;
use App\Modules\Retail\Models\Sale;
use App\Modules\Retail\Support\PosContextResolver;
use App\Modules\Retail\Support\PosOpenOrderManager;
use App\Modules\Retail\Support\SaleCorrectionGuard;
use App\Support\ProductQuantity;
use App\Support\UserSafeError;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

final class ReverseAndReopenSaleInPosAction
{
    public function __construct(
        private readonly ReverseSaleAction $reverseSale,
        private readonly PosContextResolver $contexts,
        private readonly PosOpenOrderManager $openOrders,
        private readonly PosCartAction $cart,
    ) {}

    /**
     * Atomically reverse an approved sale (restoring stock, shift cash, and any
     * change-kept-as-debt payment) and copy its customer & lines into a fresh POS
     * open order using full POS cart validation so the cashier can edit any
     * product, quantity, unit, price, discount, or customer and re-issue.
     *
     * @return array{sale: Sale, order: PosOpenOrder, added_lines: int, warnings: list<string>}
     */
    public function execute(Request $request, User $actor, int $saleId, string $reason, ?int $expectedVersion = null): array
    {
        SaleCorrectionGuard::authorize($actor);
        abort_unless($actor->can('pos_sales.create'), 403);

        $isArabic = str_starts_with(app()->getLocale(), 'ar');
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException(
                $isArabic
                    ? 'يرجى إدخال سبب تعديل واضح لا يقل عن 3 أحرف.'
                    : __('A reason of at least 3 characters is required.'),
            );
        }

        $context = $this->contexts->resolve($actor);
        if (! $context->isReady() || $context->store === null || $context->shift === null) {
            throw new InvalidArgumentException(
                $isArabic
                    ? 'افتح وردية POS نشطة أولاً قبل إعادة فتح الفاتورة للتعديل في نقطة البيع.'
                    : ($context->disabledReason ?? __('Open an active POS shift before reopening a sale for editing.')),
            );
        }

        $sale = Sale::query()
            ->visibleTo($actor)
            ->with(['lines', 'charges', 'customer', 'shift'])
            ->findOrFail($saleId);

        if ($expectedVersion !== null && (int) $sale->lock_version !== $expectedVersion) {
            throw new InvalidArgumentException(__('This sale was modified in another session. Refresh and try again.'));
        }
        if ($sale->status !== 'approved') {
            throw new InvalidArgumentException(__('Only approved sales can be reversed and reopened.'));
        }
        if ($sale->lines->isEmpty()) {
            throw new InvalidArgumentException(
                $isArabic
                    ? 'لا توجد أصناف داخل هذه الفاتورة لإعادة فتحها في نقطة البيع.'
                    : __('This sale has no lines to reopen in POS.'),
            );
        }
        if ((int) $sale->store_id !== (int) $context->store->id) {
            throw new InvalidArgumentException(
                $isArabic
                    ? 'يجب أن تكون الوردية المفتوحة على نفس متجر البيع الخاص بالفاتورة الأصلية.'
                    : __('Your open POS shift must belong to the same selling store as the original sale.'),
            );
        }
        if (($blocker = SaleCorrectionGuard::linkedActivityBlocker($sale)) !== null) {
            throw new InvalidArgumentException($blocker);
        }
        if (($closedBlocker = SaleCorrectionGuard::closedShiftPaidBlocker($sale, $sale->shift)) !== null) {
            throw new InvalidArgumentException($closedBlocker);
        }

        // 1. Reverse the original sale first (restores warehouse stock, reverses any change-to-debt receipt & cash-in).
        $reversedSale = $this->reverseSale->execute($actor, $saleId, $reason, $expectedVersion);

        // 2. Create a clean POS open order in the active shift and activate it in session.
        $order = $this->openOrders->create($actor, $context);
        $this->openOrders->switch($request, $actor, $context, $order->uuid);

        $warnings = [];

        // 3. Re-attach the customer if still active and visible.
        if ($reversedSale->customer_id !== null) {
            $customer = Customer::query()
                ->visibleTo($actor)
                ->where('status', 'active')
                ->find($reversedSale->customer_id);
            if ($customer !== null) {
                $this->openOrders->setCustomer($request, $actor, $context, $customer);
            } else {
                $warnings[] = $isArabic
                    ? 'تعذّر إعادة ربط العميل الأصلي لأنه غير نشط حاليًا؛ يمكنك اختيار العميل المناسب من شاشة الـ POS.'
                    : __('The original customer is inactive and was not attached.');
            }
        }

        // 4. Re-add every line through PosCartAction so full product/unit/price/stock validation runs.
        $addedLines = 0;
        foreach ($reversedSale->lines->sortBy('line_number') as $line) {
            $qty = filled($line->entered_quantity) && bccomp((string) $line->entered_quantity, '0', 6) > 0
                ? ProductQuantity::format((string) $line->entered_quantity)
                : ProductQuantity::format((string) $line->quantity);
            $unitId = $line->product_unit_id !== null ? (int) $line->product_unit_id : null;
            $label = $isArabic ? ($line->name_ar ?: $line->name_en ?: $line->item_code) : ($line->name_en ?: $line->name_ar ?: $line->item_code);

            try {
                $this->cart->add(
                    $request,
                    $actor,
                    (int) $line->product_id,
                    $qty,
                    $unitId,
                    expectedOrderUuid: $order->uuid,
                );
                $addedLines++;
            } catch (Throwable $exception) {
                $warnings[] = $isArabic
                    ? sprintf('لم يتم نسخ الصنف «%s»: %s', $label, UserSafeError::message($exception))
                    : sprintf('Skipped "%s": %s', $label, UserSafeError::message($exception));

                continue;
            }

            if ($line->is_open_price && $actor->can('pos_sales.open_price')) {
                $customPrice = filled($line->entered_unit_price) ? (string) $line->entered_unit_price : (string) $line->unit_price;
                try {
                    $this->cart->setLinePrice($request, $actor, (int) $line->product_id, $customPrice, $line->open_price_reason ?: $reason);
                } catch (Throwable $exception) {
                    $warnings[] = $isArabic
                        ? sprintf('تم نسخ «%s» بالسعر القياسي (تعذّر استعادة السعر المعدّل: %s)', $label, UserSafeError::message($exception))
                        : sprintf('Loaded "%s" with standard price (%s)', $label, UserSafeError::message($exception));
                }
            }

            if (bccomp((string) ($line->discount_amount ?? '0'), '0', 2) > 0 && $actor->can('pos_sales.apply_discount')) {
                try {
                    $this->cart->setLineDiscount($request, $actor, (int) $line->product_id, (string) $line->discount_amount, reason: $line->discount_reason ?: $reason);
                } catch (Throwable $exception) {
                    $warnings[] = $isArabic
                        ? sprintf('تم نسخ «%s» بدون الخصم السابق (%s)', $label, UserSafeError::message($exception))
                        : sprintf('Loaded "%s" without prior discount (%s)', $label, UserSafeError::message($exception));
                }
            }
        }

        // 5. Preserve tax flag if permitted.
        if ($reversedSale->tax_applicable && $actor->can('pos_sales.apply_tax')) {
            try {
                $this->openOrders->setTax($request, $actor, $context, true);
            } catch (Throwable) {
                // Keep default tax state if tax configuration changed since original sale.
            }
        }

        // 6. Preserve extra invoice charges (porterage / transport / manual adjustment / other).
        $reversedSale->loadMissing('charges');
        if ($reversedSale->charges->isNotEmpty()) {
            try {
                $this->openOrders->setCharges(
                    $request,
                    $actor,
                    $context,
                    $reversedSale->charges->map(static fn ($charge): array => [
                        'charge_type' => (string) $charge->charge_type,
                        'amount' => (string) $charge->amount,
                        'notes' => $charge->notes,
                    ])->values()->all(),
                );
            } catch (Throwable $exception) {
                $warnings[] = $isArabic
                    ? sprintf('تعذّر نسخ البنود الإضافية السابقة: %s', UserSafeError::message($exception))
                    : sprintf('Could not copy prior extra charges: %s', UserSafeError::message($exception));
            }
        }

        app(RecordAuditEvent::class)->execute(
            category: 'retail',
            event: 'reopen_sale_in_pos',
            source: $reversedSale,
            after: [
                'open_order_uuid' => $order->uuid,
                'open_order_sequence' => $order->sequence_number,
                'added_lines' => $addedLines,
                'warnings_count' => count($warnings),
            ],
            branchId: (int) $reversedSale->branch_id,
            storeId: (int) $reversedSale->store_id,
            reasonText: $reason,
            metadata: [
                'actor_id' => $actor->id,
                'original_document_number' => $reversedSale->document_number,
            ],
        );

        return [
            'sale' => $reversedSale,
            'order' => $order,
            'added_lines' => $addedLines,
            'warnings' => $warnings,
        ];
    }
}
