<?php

declare(strict_types=1);

namespace App\Modules\Purchasing\Actions;

use App\Models\User;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Retail\Models\PosShift;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Compatibility wrapper retained after removing invoice payment allocations (2026-12-22):
 * every supplier payment posts as a single direct account entry via RecordSupplierPaymentAction,
 * with no invoice allocation rows and no excess split adjustment.
 */
final class RecordSupplierPaymentWithExcessAction
{
    /**
     * @param  array<int, string>  $requested  Ignored (kept for backward compatibility).
     * @return array{payment: \App\Modules\Purchasing\Models\SupplierPayment, adjustment: null, allocations: list<never>, leftover: '0.0000'}
     */
    public function execute(User $actor, Supplier $supplier, Company $company, PaymentMethod $method, string $amount, array $requested, string $idempotencyKey, ?string $paymentDate = null, string $currencyCode = 'EGP', ?int $cashAccountId = null, ?string $reference = null, ?string $evidenceReference = null, ?string $notes = null, ?PosShift $posShift = null): array
    {
        Gate::forUser($actor)->authorize('purchase_invoices.approve');
        $amount = bcadd($amount, '0', 4);
        if (bccomp($amount, '0', 4) <= 0) {
            throw new InvalidArgumentException(__('Supplier payment amount must be greater than zero.'));
        }

        $payment = app(RecordSupplierPaymentAction::class)->execute(
            $actor,
            $supplier,
            $method,
            $amount,
            [],
            $idempotencyKey,
            $paymentDate,
            strtoupper(trim($currencyCode)),
            $cashAccountId,
            $reference,
            $evidenceReference,
            $notes,
            $posShift,
            company: $company,
        );

        return ['payment' => $payment, 'adjustment' => null, 'allocations' => [], 'leftover' => '0.0000'];
    }
}
