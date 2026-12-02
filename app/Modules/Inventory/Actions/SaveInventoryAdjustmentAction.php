<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\BagOpeningRule;
use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Platform\Actions\AllocateDocumentNumber;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class SaveInventoryAdjustmentAction
{
    private const REASONS = ['opening_stock', 'opening_inventory', 'count_variance', 'reversal', 'opened_bag', 'weight_loss', 'damage', 'moisture', 'scale_variance', 'entry_error'];

    /** @param array<string, mixed> $data @param array<int, array<string, mixed>> $lines */
    public function execute(array $data, array $lines, ?int $id = null, ?int $expectedVersion = null, ?BagOpeningRule $bagOpeningRule = null): InventoryAdjustment
    {
        Gate::authorize(match (true) {
            $bagOpeningRule !== null => 'inventory_stock_card.open_bag',
            $id === null => 'inventory_stock_card.create',
            default => 'inventory_stock_card.edit',
        });
        if ($lines === []) {
            throw new InvalidArgumentException(__('An inventory document must contain at least one line.'));
        }

        return DB::transaction(function () use ($data, $lines, $id, $expectedVersion, $bagOpeningRule): InventoryAdjustment {
            $adjustment = $id === null ? null : InventoryAdjustment::query()->with('lines')->lockForUpdate()->findOrFail($id);
            if ($adjustment !== null) {
                if ($adjustment->status !== 'draft') {
                    throw new InvalidArgumentException(__('Only draft inventory documents can be edited.'));
                }
                if ($expectedVersion !== null && $adjustment->lock_version !== $expectedVersion) {
                    throw new InvalidArgumentException(__('This inventory document changed in another session. Please reload before saving.'));
                }
            }

            $storeId = (int) ($data['store_id'] ?? 0);
            $store = Store::query()->whereKey($storeId)->where('status', 'active')->firstOrFail();
            app(AssertInventoryStoreScope::class)->execute($store->id);
            $type = trim((string) ($data['adjustment_type'] ?? ''));
            if (! in_array($type, ['entry', 'exit', 'exchange', 'adjustment'], true)) {
                throw new InvalidArgumentException(__('Select a supported inventory document type.'));
            }
            if ($adjustment !== null && in_array($adjustment->adjustment_type, ['entry', 'exit'], true) && $type !== $adjustment->adjustment_type) {
                throw new InvalidArgumentException(__('The inventory document type cannot be changed after creation.'));
            }
            $reason = trim((string) ($data['reason_code'] ?? ''));
            if (! in_array($reason, self::REASONS, true)) {
                throw new InvalidArgumentException(__('An inventory document reason is required.'));
            }
            if (($adjustment?->reason_code === 'opened_bag' || $reason === 'opened_bag') && $bagOpeningRule === null) {
                throw new InvalidArgumentException(__('Use the dedicated bag opening page for this operation.'));
            }
            if ($bagOpeningRule !== null && ($id !== null || $type !== 'exchange' || $reason !== 'opened_bag')) {
                throw new InvalidArgumentException(__('The bag opening document has invalid stock lines.'));
            }

            $allowNegative = filter_var($data['allow_negative'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($allowNegative) {
                Gate::authorize('inventory_stock_card.override');
                if (trim((string) ($data['reason_notes'] ?? '')) === '') {
                    throw new InvalidArgumentException(__('A negative-stock override reason is required.'));
                }
            }

            $normalizedLines = [];
            foreach (array_values($lines) as $line) {
                $product = Product::query()->sellable()->with('baseProductUnit.unit')->whereKey((int) ($line['product_id'] ?? 0))->firstOrFail();
                if (! $product->isSellable()) {
                    throw new InvalidArgumentException(__('Inactive products cannot be used in inventory documents.'));
                }
                $quantity = $this->decimal($line['quantity_delta'] ?? null);
                if (bccomp($quantity, '0', 6) === 0) {
                    throw new InvalidArgumentException(__('Inventory quantity cannot be zero.'));
                }
                $precision = $product->fractional_quantity ? min(6, max(1, (int) ($product->baseProductUnit?->unit?->decimal_places ?? 6))) : 0;
                if ($precision === 0 && bccomp(bcmod($quantity, '1', 6), '0', 6) !== 0) {
                    throw new InvalidArgumentException(__('This product does not allow fractional quantities.'));
                }
                if ($type === 'entry') {
                    $quantity = ltrim($quantity, '-');
                } elseif ($type === 'exit' && bccomp($quantity, '0', 6) > 0) {
                    $quantity = '-'.$quantity;
                }
                $normalizedLines[] = [
                    'product_id' => $product->id,
                    'quantity_delta' => $quantity,
                    'unit_cost' => $line['unit_cost'] === null || trim((string) $line['unit_cost']) === '' ? null : $this->cost($line['unit_cost']),
                ];
            }

            $attributes = [
                'store_id' => $store->id,
                'adjustment_type' => $type,
                'status' => 'draft',
                'reason_code' => $reason,
                'reason_notes' => trim((string) ($data['reason_notes'] ?? '')) ?: null,
                'allow_negative' => $allowNegative,
                'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            ];
            if ($adjustment === null) {
                $adjustment = InventoryAdjustment::query()->create([
                    ...$attributes,
                    ...($bagOpeningRule === null ? [] : ['bag_opening_rule_id' => $bagOpeningRule->id]),
                    'adjustment_number' => app(AllocateDocumentNumber::class)->executeForBranch(match ($type) {
                        'entry' => 'inventory_addition',
                        'exit' => 'inventory_deduction',
                        default => 'inventory_adjustment',
                    }, (int) $store->branch_id),
                    'created_by' => Auth::id(),
                    'idempotency_key' => (string) ($data['idempotency_key'] ?? 'inventory-adjustment:'.Str::uuid()),
                    'lock_version' => 1,
                ]);
                $before = null;
                $event = 'create_inventory_adjustment';
            } else {
                $before = $adjustment->only(['store_id', 'adjustment_type', 'reason_code', 'allow_negative', 'lock_version']);
                $adjustment->update([...$attributes, 'lock_version' => $adjustment->lock_version + 1]);
                $adjustment->lines()->delete();
                $event = 'update_inventory_adjustment';
            }
            foreach ($normalizedLines as $line) {
                $adjustment->lines()->create($line);
            }
            app(RecordAuditEvent::class)->execute('inventory', $event, $adjustment, $before, $adjustment->fresh(['lines'])->only(['adjustment_number', 'store_id', 'adjustment_type', 'reason_code', 'allow_negative', 'status', 'lock_version']), branchId: $store->branch_id, storeId: $store->id, reasonCode: $reason, reasonText: $adjustment->reason_notes, metadata: ['line_count' => count($normalizedLines)]);

            return $adjustment->fresh(['store', 'lines.product']);
        });
    }

    /** @return numeric-string */
    private function decimal(mixed $value): string
    {
        $value = trim((string) $value);
        if (! preg_match('/^-?\d+(?:\.\d{1,6})?$/', $value)) {
            throw new InvalidArgumentException(__('Quantity must be a valid decimal with up to 6 places.'));
        }

        return bcadd($value, '0', 6);
    }

    private function cost(mixed $value): string
    {
        $value = trim((string) $value);
        if (! preg_match('/^\d+(?:\.\d{1,4})?$/', $value)) {
            throw new InvalidArgumentException(__('Unit cost must be a valid decimal with up to 4 places.'));
        }

        return bcadd($value, '0', 4);
    }
}
