<?php

declare(strict_types=1);

namespace App\Modules\Retail\Actions;

use App\Models\User;
use App\Modules\Customer\Models\Customer;
use App\Modules\Customer\Support\CustomerBalance;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Retail\Models\Sale;
use App\Modules\Retail\Support\SaleCorrectionGuard;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class ReassignSaleCustomerAction
{
    public function execute(User $actor, int $saleId, ?int $newCustomerId, string $reason, ?int $expectedVersion = null): Sale
    {
        SaleCorrectionGuard::authorize($actor);

        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException(
                str_starts_with(app()->getLocale(), 'ar')
                    ? 'يرجى إدخال سبب تغيير العميل (3 أحرف على الأقل).'
                    : __('A reason of at least 3 characters is required.'),
            );
        }

        return DB::transaction(function () use ($actor, $saleId, $newCustomerId, $reason, $expectedVersion): Sale {
            $sale = Sale::query()
                ->visibleTo($actor)
                ->with(['customer'])
                ->lockForUpdate()
                ->findOrFail($saleId);

            if ($expectedVersion !== null && (int) $sale->lock_version !== $expectedVersion) {
                throw new InvalidArgumentException(__('This sale was modified in another session. Refresh and try again.'));
            }

            if ($sale->status !== 'approved') {
                throw new InvalidArgumentException(__('Only approved sales can have their customer reassigned.'));
            }

            $oldCustomerId = $sale->customer_id !== null ? (int) $sale->customer_id : null;
            if (($oldCustomerId ?? 0) === ($newCustomerId ?? 0)) {
                throw new InvalidArgumentException(
                    str_starts_with(app()->getLocale(), 'ar')
                        ? 'العميل المختار مسجّل بالفعل على هذه الفاتورة.'
                        : __('The selected customer is already assigned to this sale.'),
                );
            }

            if (($blocker = SaleCorrectionGuard::linkedActivityBlocker($sale)) !== null) {
                throw new InvalidArgumentException($blocker);
            }

            if (($changeDebtBlocker = SaleCorrectionGuard::changeDebtReassignBlocker($sale)) !== null) {
                throw new InvalidArgumentException($changeDebtBlocker);
            }

            $newCustomer = $newCustomerId !== null
                ? Customer::query()->visibleTo($actor)->where('status', 'active')->find($newCustomerId)
                : null;
            if ($newCustomerId !== null && $newCustomer === null) {
                throw new InvalidArgumentException(
                    str_starts_with(app()->getLocale(), 'ar')
                        ? 'العميل المختار غير نشط أو غير متاح ضمن نطاق عملك.'
                        : __('The selected customer is inactive or unavailable in your scope.'),
                );
            }

            $outstanding = app(CustomerBalance::class)->outstandingForSale($sale);
            if (bccomp($outstanding, '0', 4) > 0) {
                if ($newCustomer === null) {
                    throw new InvalidArgumentException(
                        str_starts_with(app()->getLocale(), 'ar')
                            ? 'لا يمكن تحويل فاتورة عليها رصيد آجل متبقٍ إلى «عميل نقدي بدون اسم».'
                            : __('Cannot reassign an unpaid credit invoice to a walk-in customer.'),
                    );
                }

                if (! in_array($newCustomer->customer_type, ['credit', 'both'], true)) {
                    throw new InvalidArgumentException(
                        str_starts_with(app()->getLocale(), 'ar')
                            ? 'العميل الجديد يجب أن يكون مفعّلاً للبيع الآجل لأن على الفاتورة رصيداً متبقياً.'
                            : __('The new customer must be enabled for credit sales because this invoice has an unpaid balance.'),
                    );
                }
            }

            $oldCustomer = $sale->customer;
            $before = [
                'customer_id' => $oldCustomerId,
                'lock_version' => (int) $sale->lock_version,
            ];

            $sale->mutateApprovedDocument([
                'customer_id' => $newCustomer?->id,
                'lock_version' => ((int) $sale->lock_version) + 1,
            ]);

            app(RecordAuditEvent::class)->execute(
                category: 'retail',
                event: 'reassign_sale_customer',
                source: $sale,
                before: $before,
                after: $sale->only(['customer_id', 'lock_version']),
                branchId: (int) $sale->branch_id,
                storeId: (int) $sale->store_id,
                reasonText: $reason,
                metadata: [
                    'old_customer_id' => $oldCustomerId,
                    'old_customer_name' => $oldCustomer?->name_ar ?: $oldCustomer?->name_en,
                    'new_customer_id' => $newCustomer?->id,
                    'new_customer_name' => $newCustomer?->name_ar ?: $newCustomer?->name_en,
                ],
            );

            return $sale->fresh(['customer']);
        });
    }
}
