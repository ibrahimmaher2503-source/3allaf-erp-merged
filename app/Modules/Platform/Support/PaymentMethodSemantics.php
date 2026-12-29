<?php

declare(strict_types=1);

namespace App\Modules\Platform\Support;

/**
 * Canonical payment classification shared by capture and reconciliation.
 *
 * Method codes are labels and may be changed by configuration. Financial
 * behavior is determined only by the immutable method-type snapshot.
 */
final class PaymentMethodSemantics
{
    public const TYPE_CASH = 'cash';

    public const TYPE_TRANSFER = 'transfer';

    public const TYPE_MANUAL_ELECTRONIC = 'manual_electronic';

    public static function isCashType(?string $methodType): bool
    {
        return strtolower(trim((string) $methodType)) === self::TYPE_CASH;
    }

    /**
     * Maps non-cash electronic payment method types to the treasury account type
     * they must post into (`bank` for bank transfers, `wallet` for e-wallets).
     */
    public static function requiredCashAccountType(?string $methodType): ?string
    {
        return match (strtolower(trim((string) $methodType))) {
            self::TYPE_TRANSFER => 'bank',
            self::TYPE_MANUAL_ELECTRONIC => 'wallet',
            default => null,
        };
    }
}
