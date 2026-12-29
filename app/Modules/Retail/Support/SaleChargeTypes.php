<?php

declare(strict_types=1);

namespace App\Modules\Retail\Support;

use InvalidArgumentException;

/** Extra invoice items (porterage, transport, manual cash correction) added on top of the goods total. */
final class SaleChargeTypes
{
    public const TYPES = ['porterage', 'transport', 'manual_adjustment', 'other'];

    /** @return array<string, string> */
    public static function labels(?bool $arabic = null): array
    {
        $arabic ??= str_starts_with(app()->getLocale(), 'ar');

        return $arabic
            ? ['porterage' => 'مشال', 'transport' => 'نقل', 'manual_adjustment' => 'إضافة نقدية / تصحيح يدوي', 'other' => 'أخرى']
            : ['porterage' => 'Porterage', 'transport' => 'Transport', 'manual_adjustment' => 'Manual cash correction', 'other' => 'Other'];
    }

    public static function label(string $type): string
    {
        return self::labels(str_starts_with(app()->getLocale(), 'ar'))[$type] ?? $type;
    }

    /**
     * @param  array<int, array<string, mixed>>  $inputs
     * @return array{rows: list<array{charge_type: string, amount: string, notes: ?string}>, total: string}
     */
    public static function normalize(array $inputs): array
    {
        $ar = str_starts_with(app()->getLocale(), 'ar');
        $rows = [];
        $total = '0.00';
        foreach ($inputs as $input) {
            $type = trim((string) ($input['charge_type'] ?? ''));
            $amount = trim((string) ($input['amount'] ?? ''));
            if (! in_array($type, self::TYPES, true)) {
                throw new InvalidArgumentException($ar ? 'نوع البند الإضافي غير مدعوم.' : __('The invoice charge type is not supported.'));
            }
            $manual = $type === 'manual_adjustment';
            $pattern = $manual ? '/^-?\d+(?:\.\d{1,2})?$/' : '/^\d+(?:\.\d{1,2})?$/';
            if (! preg_match($pattern, $amount) || bccomp($amount, '0', 2) === 0 || (! $manual && bccomp($amount, '0', 2) <= 0)) {
                throw new InvalidArgumentException($ar ? 'مبلغ البند الإضافي يجب أن يكون رقمًا صحيحًا بحد أقصى منزلتين عشريتين (الخصم بالسالب مسموح فقط لبند التصحيح اليدوي).' : __('The invoice charge amount is invalid.'));
            }
            $notes = trim((string) ($input['notes'] ?? ''));
            $rows[] = ['charge_type' => $type, 'amount' => bcadd($amount, '0', 2), 'notes' => $notes === '' ? null : mb_substr($notes, 0, 255)];
            $total = bcadd($total, $amount, 2);
        }

        return ['rows' => $rows, 'total' => $total];
    }
}
