<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Models\User;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\Store;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Retail\Enums\ShiftState;
use App\Modules\Retail\Models\PosShift;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class AmendPurchaseInvoiceAction
{
    /**
     * Atomically reverse an approved purchase invoice and post its amended replacement
     * in a single database transaction so any failure leaves the original invoice untouched.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array{amount: string, method_id: int, cash_account_id: ?int}|null  $payNow
     */
    public function execute(
        int $originalInvoiceId,
        int $expectedVersion,
        string $reason,
        array $data,
        array $lines,
        ?array $payNow = null,
        bool $keepClosedShiftPayment = false,
    ): PurchaseInvoice {
        Gate::authorize('purchase_invoices.reverse');
        Gate::authorize('purchase_invoices.draft');
        if ($payNow !== null) {
            Gate::authorize('purchase_invoices.approve');
        }

        $actor = Auth::user();
        abort_unless($actor instanceof User, 403);

        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException(
                str_starts_with(app()->getLocale(), 'ar')
                    ? 'يرجى إدخال سبب تعديل واضح لا يقل عن 3 أحرف.'
                    : __('A reason of at least 3 characters is required.'),
            );
        }

        return DB::transaction(function () use ($actor, $originalInvoiceId, $expectedVersion, $reason, $data, $lines, $payNow, $keepClosedShiftPayment): PurchaseInvoice {
            $visibleStoreIds = Store::query()->visibleTo($actor)->select('id');
            $original = PurchaseInvoice::query()
                ->whereIn('store_id', $visibleStoreIds)
                ->lockForUpdate()
                ->findOrFail($originalInvoiceId);

            if ($original->status !== 'approved') {
                throw new InvalidArgumentException(__('Only approved invoices can be amended.'));
            }
            if ((int) $original->lock_version !== $expectedVersion) {
                throw new InvalidArgumentException(__('This invoice was modified in another session.'));
            }

            $effectiveKeepClosedShift = false;
            if ($keepClosedShiftPayment) {
                $linked = SupplierPayment::findActiveForPurchaseInvoice($original->id, lockForUpdate: true);
                if ($linked !== null && $linked->shift_id !== null) {
                    $shiftStatus = PosShift::query()->whereKey($linked->shift_id)->value('status');
                    $isClosed = $shiftStatus instanceof ShiftState
                        ? $shiftStatus !== ShiftState::Open
                        : (string) $shiftStatus !== ShiftState::Open->value;
                    $effectiveKeepClosedShift = $isClosed;
                }
            }

            app(ReversePurchaseInvoiceAction::class)->execute(
                $original->id,
                $reason,
                $expectedVersion,
                reverseLinkedPayment: ! $effectiveKeepClosedShift,
            );

            $origRef = $original->invoice_number ?: ('#'.$original->id);
            $amendNote = str_starts_with(app()->getLocale(), 'ar')
                ? "تعديل للفاتورة المعكوسة {$origRef} — {$reason}"
                : "Amended from reversed invoice {$origRef} — {$reason}";
            $existingNotes = trim((string) ($data['notes'] ?? ''));
            $mergedNotes = $existingNotes === ''
                ? $amendNote
                : (str_contains($existingNotes, $amendNote) ? $existingNotes : $existingNotes."\n".$amendNote);

            $newData = [
                ...$data,
                'store_id' => $original->store_id,
                'notes' => mb_substr($mergedNotes, 0, 5000),
            ];

            $newInvoice = app(SaveAndPostPurchaseInvoiceAction::class)->execute(
                data: $newData,
                lines: $lines,
                id: null,
                expectedVersion: null,
                formToken: 'AMEND-PI:'.$original->id.':'.Str::uuid(),
                payNow: $payNow,
            );

            app(RecordAuditEvent::class)->execute(
                category: 'procurement',
                event: 'amend_purchase_invoice',
                source: $newInvoice,
                after: [
                    'original_invoice_id' => $original->id,
                    'original_invoice_number' => $original->invoice_number,
                    'new_invoice_id' => $newInvoice->id,
                    'new_invoice_number' => $newInvoice->invoice_number,
                    'pay_now_amount' => $payNow['amount'] ?? null,
                    'kept_closed_shift_payment' => $effectiveKeepClosedShift,
                ],
                storeId: $newInvoice->store_id,
                reasonText: $reason,
            );

            return $newInvoice;
        }, 5);
    }
}
