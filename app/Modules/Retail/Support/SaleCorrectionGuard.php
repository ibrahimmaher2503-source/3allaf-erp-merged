<?php

declare(strict_types=1);

namespace App\Modules\Retail\Support;

use App\Models\User;
use App\Modules\Customer\Models\CustomerAccountAdjustment;
use App\Modules\Customer\Models\CustomerReceipt;
use App\Modules\Customer\Models\CustomerReceiptAllocation;
use App\Modules\Customer\Models\LoyaltyLedger;
use App\Modules\Customer\Models\ProductWalletLedger;
use App\Modules\Retail\Enums\ShiftState;
use App\Modules\Retail\Models\GiftCardPosSale;
use App\Modules\Retail\Models\PosShift;
use App\Modules\Retail\Models\RetailReturn;
use App\Modules\Retail\Models\Sale;

/**
 * Shared authorization and accounting-integrity guards for reversing an
 * approved sale or reassigning its customer.
 */
final class SaleCorrectionGuard
{
    public static function canManage(User $actor): bool
    {
        return $actor->can('pos_sales.view')
            && ($actor->is_super_admin
                || $actor->can('pos_sales.discount_approve')
                || $actor->can('shifts_cash_movements.approve'));
    }

    public static function authorize(User $actor): void
    {
        abort_unless(self::canManage($actor), 403);
    }

    public static function linkedActivityBlocker(Sale $sale): ?string
    {
        $isArabic = str_starts_with(app()->getLocale(), 'ar');
        $tr = static fn (string $ar, string $en): string => $isArabic ? $ar : __($en);

        if (GiftCardPosSale::query()->where('sale_id', $sale->id)->exists()) {
            return $tr(
                'لا يمكن تعديل العميل أو عكس فاتورة بيع بطاقة هدايا من هنا.',
                'Gift card sales cannot be modified or reversed here.',
            );
        }

        if (RetailReturn::query()->where('source_sale_id', $sale->id)->whereNotIn('status', ['rejected', 'cancelled'])->exists()) {
            return $tr(
                'الفاتورة مرتبطة بمرتجع أو استبدال قائم؛ عالج المرتجع أولاً ولا يمكن عكسها أو تغيير العميل مباشرة.',
                'This sale has an active or completed return/exchange and cannot be reversed or reassigned.',
            );
        }

        if (CustomerReceiptAllocation::query()->where('sale_id', $sale->id)->whereHas('receipt', fn ($q) => $q->where('status', 'approved'))->exists()) {
            return $tr(
                'الفاتورة مخصّصة لسند قبض معتمد من العميل؛ اعكس سند القبض أولاً قبل عكس الفاتورة أو تغيير العميل.',
                'This sale has approved customer receipt allocations; reverse the receipt allocation first.',
            );
        }

        if (CustomerAccountAdjustment::query()->where('sale_id', $sale->id)->where('status', 'approved')->exists()) {
            return $tr(
                'الفاتورة مرتبطة بتسوية حساب عميل معتمدة ولا يمكن تعديلها أو عكسها مباشرة.',
                'This sale has approved customer account adjustments and cannot be reversed or reassigned.',
            );
        }

        if (ProductWalletLedger::query()->where('source_type', Sale::class)->where('source_id', (string) $sale->id)->exists()) {
            return $tr(
                'الفاتورة مرتبطة بحركات في محفظة المنتجات؛ عالج المحفظة أولاً.',
                'This sale is linked to product wallet ledger entries and cannot be reversed or reassigned directly.',
            );
        }

        if (LoyaltyLedger::query()->where('source_type', Sale::class)->where('source_id', (string) $sale->id)->exists()) {
            return $tr(
                'الفاتورة مرتبطة بنقاط ولاء مسجلة؛ لا يمكن عكسها أو تغيير العميل مباشرة.',
                'This sale is linked to loyalty ledger entries and cannot be reversed or reassigned directly.',
            );
        }

        return null;
    }

    public static function changeDebtReassignBlocker(Sale $sale): ?string
    {
        $hasActiveChangeDebt = CustomerReceipt::query()
            ->where('idempotency_key', 'POS-CHANGE-DEBT:'.$sale->id)
            ->where('status', 'approved')
            ->exists();

        if (! $hasActiveChangeDebt) {
            return null;
        }

        return str_starts_with(app()->getLocale(), 'ar')
            ? 'لا يمكن تغيير العميل مباشرة لأن باقي هذه الفاتورة تم ترحيله لسداد مديونية العميل القديم؛ استخدم «إلغاء وعكس الفاتورة» أو «تعديل الفاتورة في POS» لإرجاع المديونية أولاً.'
            : __('Cannot reassign customer because this sale kept cash change as payment of the old customer debt. Reverse or reopen the sale in POS instead.');
    }

    public static function closedShiftPaidBlocker(Sale $sale, ?PosShift $shift): ?string
    {
        $hasPayments = bccomp((string) $sale->paid_total, '0', 2) > 0 || $sale->payments()->exists();
        if (! $hasPayments) {
            return null;
        }

        if ($shift !== null && $shift->status === ShiftState::Open) {
            return null;
        }

        return str_starts_with(app()->getLocale(), 'ar')
            ? 'لا يمكن إلغاء/عكس فاتورة مدفوعة بعد إغلاق الوردية الخاصة بها حفاظاً على مطابقة الكاش والخزينة؛ يمكنك تنفيذ مرتجع من الوردية المفتوحة الحالية.'
            : __('A paid sale cannot be reversed directly after its shift is closed. Process a return in the current open shift instead.');
    }
}
