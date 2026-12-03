<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Actions;

use App\Modules\Inventory\Exceptions\OpeningInventoryHasMovements;
use App\Modules\Inventory\Models\OpeningInventoryDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class SaveAndPostOpeningInventoryAction
{
    public function __construct(
        private SaveOpeningInventoryDraftAction $save,
        private ApproveOpeningInventoryAction $approve,
    ) {}

    /** @param list<array{product_id:mixed,store_id:mixed,quantity:mixed,unit_cost?:mixed}> $lines */
    public function execute(array $lines, ?int $id = null, ?string $notes = null, ?int $companyId = null, ?string $documentDate = null): OpeningInventoryDocument
    {
        Gate::authorize('inventory_stock_card.create');
        request()->attributes->set('query_budget_log_only', true);

        try {
            return DB::transaction(function () use ($lines, $id, $notes, $companyId, $documentDate): OpeningInventoryDocument {
                $document = $this->save->execute($lines, $id, $notes, $companyId, $documentDate);

                return $this->approve->execute($document->id, (int) $document->company_id);
            });
        } catch (OpeningInventoryHasMovements $exception) {
            throw ValidationException::withMessages([
                'quantities.'.$exception->productId => $exception->getMessage(),
                'lines' => $exception->getMessage(),
            ]);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['lines' => $exception->getMessage()]);
        }
    }
}
