<?php

declare(strict_types=1);

namespace App\Modules\Customer\Models;

use App\Models\User;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Platform\Models\Store;
use App\Modules\Retail\Models\PosShift;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use LogicException;

final class CustomerReceipt extends Model
{
    private bool $allowGovernedReversal = false;

    protected $fillable = ['public_id', 'customer_id', 'store_id', 'payment_method_id', 'cash_account_id', 'shift_id', 'receipt_date', 'currency_code', 'amount', 'reference', 'evidence_reference', 'notes', 'status', 'created_by', 'approved_by', 'approved_at', 'idempotency_key', 'payload_hash'];

    protected $casts = ['receipt_date' => 'date', 'amount' => 'decimal:4', 'approved_at' => 'immutable_datetime'];

    protected static function booted(): void
    {
        self::creating(fn (self $receipt): string => $receipt->public_id ??= (string) Str::uuid());
        self::updating(function (self $receipt): void {
            if ($receipt->allowGovernedReversal
                && $receipt->getOriginal('status') === 'approved'
                && $receipt->status === 'reversed'
                && array_diff(array_keys($receipt->getDirty()), ['status', 'updated_at']) === []) {
                return;
            }

            throw new LogicException('Customer receipts are immutable; correct them by reference.');
        });
        self::deleting(fn (): never => throw new LogicException('Customer receipts are immutable; correct them by reference.'));
    }

    /**
     * Owner-authorized governed status transition for reversing a POS
     * change-to-debt receipt when its source sale is reversed.
     */
    public function markReversed(): void
    {
        if ($this->status === 'reversed') {
            return;
        }
        if ($this->status !== 'approved') {
            throw new LogicException('Only approved customer receipts can be reversed.');
        }

        $this->allowGovernedReversal = true;
        try {
            $this->status = 'reversed';
            $this->save();
        } finally {
            $this->allowGovernedReversal = false;
        }
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function cashAccount(): BelongsTo
    {
        return $this->belongsTo(CashAccount::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(PosShift::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(CustomerReceiptAllocation::class);
    }

    /** @return numeric-string */
    public function unallocatedAmount(): string
    {
        $allocated = $this->relationLoaded('allocations')
            ? $this->allocations->reduce(fn (string $total, CustomerReceiptAllocation $allocation): string => bcadd($total, (string) $allocation->amount, 4), '0.0000')
            : bcadd((string) $this->allocations()->sum('amount'), '0', 4);

        return bcsub((string) $this->amount, $allocated, 4);
    }
}
