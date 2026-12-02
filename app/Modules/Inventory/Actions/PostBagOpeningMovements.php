<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Modules\Inventory\Models\BagOpeningRule;
use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\InventoryAdjustmentLine;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Platform\Models\Store;
use InvalidArgumentException;

final class PostBagOpeningMovements
{
    public function __construct(private readonly PostInventoryMovement $poster) {}

    public function execute(InventoryAdjustment $document, ?InventoryAdjustment $original = null): void
    {
        $lines = $document->lines;
        $outgoing = $lines->first(fn (InventoryAdjustmentLine $line): bool => bccomp($line->quantity_delta, '0', 6) < 0);
        $incoming = $lines->first(fn (InventoryAdjustmentLine $line): bool => bccomp($line->quantity_delta, '0', 6) > 0);
        if ($lines->count() !== 2 || $outgoing === null || $incoming === null || $document->allow_negative) {
            throw new InvalidArgumentException(__('The bag opening document has invalid stock lines.'));
        }

        $store = Store::query()->lockForUpdate()->findOrFail($document->store_id);
        if ($store->status !== 'active') {
            throw new InvalidArgumentException(__('The bag opening store is inactive.'));
        }

        $needed = bcsub('0', $outgoing->quantity_delta, 6);
        if ($original === null) {
            $rule = BagOpeningRule::query()->where('company_id', $store->company_id)->lockForUpdate()->findOrFail($document->bag_opening_rule_id);
            if ($rule->bag_product_id !== $outgoing->product_id || $rule->loose_product_id !== $incoming->product_id
                || bccomp($needed, (string) (int) $needed, 6) !== 0
                || bccomp($rule->kilogramsFor($store, (int) $needed), $incoming->quantity_delta, 6) !== 0) {
                throw new InvalidArgumentException(__('The bag opening rule changed. Review a new preview before continuing.'));
            }
        }

        $balances = StockBalance::query()->where('store_id', $store->id)
            ->whereIn('product_id', [$outgoing->product_id, $incoming->product_id])
            ->orderBy('product_id')->lockForUpdate()->get()->keyBy('product_id');
        $source = $balances->get($outgoing->product_id);
        if ($source === null || bccomp(bcsub($source->on_hand, $source->reserved, 6), $needed, 6) < 0) {
            throw new InvalidArgumentException(__('The selected store has insufficient available stock for this bag opening movement.'));
        }

        $originalMovements = $original === null ? collect() : StockMovement::query()
            ->where('source_type', InventoryAdjustment::class)->where('source_id', $original->id)
            ->whereIn('source_line_id', $original->lines->modelKeys())->get()->keyBy('product_id');
        $originalDeposit = $originalMovements->get($outgoing->product_id);
        $originalWithdrawal = $originalMovements->get($incoming->product_id);
        if ($original !== null && ($originalDeposit?->total_cost === null || $originalWithdrawal === null)) {
            throw new InvalidArgumentException(__('The original bag opening movements could not be found.'));
        }

        $outgoingValue = $originalDeposit?->total_cost ?? (bccomp($source->on_hand, $needed, 6) === 0 ? $source->total_value : null);
        $out = $this->post($document, $outgoing, $originalDeposit?->id, $outgoingValue);
        $in = $this->post($document, $incoming, $originalWithdrawal?->id, $out->consumed_cost);

        foreach ([[$outgoing, $out], [$incoming, $in]] as [$line, $movement]) {
            $before = (string) ($balances->get($line->product_id)?->on_hand ?? '0');
            $line->mutateApprovedParentLine([
                'unit_cost' => $movement->unit_cost,
                'before_on_hand' => $before,
                'after_on_hand' => bcadd($before, $line->quantity_delta, 6),
            ]);
        }
    }

    private function post(InventoryAdjustment $document, InventoryAdjustmentLine $line, ?int $reversalOfId, ?string $transferValue): StockMovement
    {
        return $this->poster->execute(
            $line->product_id,
            $document->store_id,
            $line->quantity_delta,
            $reversalOfId === null ? 'inventory_exchange' : 'inventory_reversal',
            null,
            'inventory-adjustment:'.$document->id.':'.$line->id,
            InventoryAdjustment::class,
            $document->id,
            $line->id,
            reversalOfId: $reversalOfId,
            transferValue: $transferValue,
        );
    }
}
