<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Models;

use App\Models\User;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Retail\Models\PosShift;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

final class SupplierPayment extends Model
{
    public const INVOICE_PAY_NOW_PREFIX = 'PURCHASE-INVOICE-PAY-NOW:';

    protected $fillable = [
        'supplier_id', 'company_id', 'payment_method_id', 'cash_account_id', 'shift_id', 'payment_date', 'currency_code',
        'amount', 'reference', 'evidence_reference', 'notes', 'status', 'idempotency_key',
        'payload_hash', 'created_by', 'approved_by', 'approved_at',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'cash_account_id' => 'integer',
        'shift_id' => 'integer',
        'payment_date' => 'date',
        'amount' => 'decimal:4',
        'approved_at' => 'datetime',
    ];

    /**
     * Find the latest active (approved) supplier payment recorded directly with a purchase invoice.
     */
    public static function findActiveForPurchaseInvoice(int $invoiceId, bool $lockForUpdate = false): ?self
    {
        $prefix = self::INVOICE_PAY_NOW_PREFIX.$invoiceId;
        $query = self::query()
            ->where('status', 'approved')
            ->where(function ($q) use ($prefix): void {
                $q->where('idempotency_key', $prefix)
                    ->orWhere('idempotency_key', 'like', $prefix.':%');
            })
            ->orderByDesc('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * Governed status transition for reversing an approved supplier payment linked to a purchase invoice.
     */
    public function markReversed(): void
    {
        if ($this->status === 'reversed') {
            return;
        }
        if ($this->status !== 'approved') {
            throw new LogicException('Only approved supplier payments can be reversed.');
        }

        $this->status = 'reversed';
        $this->save();
    }

    public function supplier(): BelongsTo { return $this->belongsTo(Supplier::class); }

    public function company(): BelongsTo { return $this->belongsTo(Company::class); }

    public function paymentMethod(): BelongsTo { return $this->belongsTo(PaymentMethod::class); }

    public function cashAccount(): BelongsTo { return $this->belongsTo(CashAccount::class); }

    public function shift(): BelongsTo { return $this->belongsTo(PosShift::class); }

    public function allocations(): HasMany { return $this->hasMany(SupplierPaymentAllocation::class); }

    public function creator(): BelongsTo { return $this->belongsTo(User::class, 'created_by'); }

    public function approver(): BelongsTo { return $this->belongsTo(User::class, 'approved_by'); }
}
