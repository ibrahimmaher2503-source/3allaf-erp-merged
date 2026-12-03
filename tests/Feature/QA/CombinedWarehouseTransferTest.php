<?php

declare(strict_types=1);

namespace Tests\Feature\QA;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Actions\CreateStockTransferDraftAction;
use App\Modules\Inventory\Actions\DispatchStockTransferAction;
use App\Modules\Inventory\Actions\PostInventoryMovement;
use App\Modules\Inventory\Actions\ReceiveStockTransferAction;
use App\Modules\Inventory\Actions\SaveStockTransferReceivingDraftAction;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockTransfer;
use App\Modules\Platform\Models\Branch;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Store;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;
use Tests\TestCase;

final class CombinedWarehouseTransferTest extends TestCase
{
    use DatabaseTransactions;

    private User $actor;

    private Product $product;

    private Store $source;

    private Store $destination;

    private Store $otherDestination;

    protected function setUp(): void
    {
        parent::setUp();

        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $this->source = Store::factory()->warehouse()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->destination = Store::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->otherDestination = Store::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);
        $this->actor = User::factory()->create(['status' => 'active', 'is_super_admin' => true]);
        Auth::login($this->actor);
        $this->withoutVite();

        foreach (['transfers.create', 'transfers.dispatch', 'transfers.receive', 'transfers.view'] as $ability) {
            Gate::define($ability, static fn (): bool => true);
        }

        $this->product = Product::factory()->fractional()->create();
        app(PostInventoryMovement::class)->execute($this->product->id, $this->source->id, '10', 'test_opening', '10', 'combined-transfer-opening-'.str()->uuid());
        $this->balance($this->destination);
        $this->balance($this->otherDestination);
    }

    public function test_legacy_single_destination_receipt_still_posts_after_new_creation_is_blocked(): void
    {
        $transfer = StockTransfer::query()->create([
            'transfer_number' => 'LEGACY-'.str()->upper(str()->random(8)),
            'source_store_id' => $this->source->id,
            'destination_store_id' => $this->destination->id,
            'status' => 'approved',
            'reason_code' => 'replenishment',
            'approved_by' => $this->actor->id,
            'approved_at' => now(),
            'idempotency_key' => (string) str()->uuid(),
        ]);
        $transfer->lines()->create(['product_id' => $this->product->id, 'quantity_requested' => '3', 'unit_cost' => '10']);

        app(DispatchStockTransferAction::class)->execute($transfer->id);
        $line = $transfer->fresh('lines')->lines->firstOrFail();

        $received = app(ReceiveStockTransferAction::class)->execute($transfer->id, [$line->id => '3'], null, null, 'legacy-receipt-'.$transfer->id);

        self::assertSame('received', $received->status);
        self::assertSame('3.000000', (string) $received->lines->firstOrFail()->quantity_received);
        self::assertSame('3.000000', (string) $this->balance($this->destination)->on_hand);
        self::assertSame('0.000000', (string) $this->balance($this->destination)->in_transit);
    }

    public function test_new_transfer_http_entry_points_are_fail_closed(): void
    {
        $before = StockTransfer::query()->count();

        $this->get(route('inventory.transfers.create'))
            ->assertRedirect(route('inventory.transfers'))
            ->assertSessionHas('error', __('New stock transfers are disabled.'));

        $this->post(route('inventory.transfers.store'), [
            'source_store_id' => $this->source->id,
            'destination_store_id' => $this->destination->id,
            'lines' => [['product_id' => $this->product->id, 'quantity_requested' => '1']],
        ])->assertForbidden();

        self::assertSame($before, StockTransfer::query()->count());
    }

    public function test_new_allocation_receiving_finalizes_each_destination_without_cross_posting(): void
    {
        $transfer = app(CreateStockTransferDraftAction::class)->execute(
            $this->source->id,
            $this->destination->id,
            [[
                'product_id' => $this->product->id,
                'quantity_requested' => '5',
                'allocations' => [$this->destination->id => '3', $this->otherDestination->id => '2'],
            ]],
            idempotencyKey: 'combined-allocation-finalize-'.$this->actor->id,
        );
        $transfer->update(['status' => 'approved', 'approved_by' => $this->actor->id, 'approved_at' => now()]);
        app(DispatchStockTransferAction::class)->execute($transfer->id);
        $line = $transfer->fresh('lines.allocations')->lines->firstOrFail();
        $firstAllocation = $line->allocations->firstWhere('destination_store_id', $this->destination->id);
        $secondAllocation = $line->allocations->firstWhere('destination_store_id', $this->otherDestination->id);

        app(SaveStockTransferReceivingDraftAction::class)->execute(
            $transfer->id,
            $this->destination->id,
            [$line->id.'.'.$firstAllocation->id => '3'],
            null,
            null,
        );
        app(ReceiveStockTransferAction::class)->finalizeDraft($transfer->id, $this->destination->id);

        self::assertSame('3.000000', (string) $this->balance($this->destination)->on_hand);
        self::assertSame('0.000000', (string) $this->balance($this->destination)->in_transit);
        self::assertSame('0.000000', (string) $this->balance($this->otherDestination)->on_hand);
        self::assertSame('2.000000', (string) $this->balance($this->otherDestination)->in_transit);
        self::assertSame('in_transit', $transfer->fresh()->status);

        app(SaveStockTransferReceivingDraftAction::class)->execute(
            $transfer->id,
            $this->otherDestination->id,
            [$line->id.'.'.$secondAllocation->id => '2'],
            null,
            null,
        );
        $received = app(ReceiveStockTransferAction::class)->finalizeDraft($transfer->id, $this->otherDestination->id);

        self::assertSame('2.000000', (string) $this->balance($this->otherDestination)->on_hand);
        self::assertSame('0.000000', (string) $this->balance($this->otherDestination)->in_transit);
        self::assertSame('received', $received->status);
    }

    public function test_direct_legacy_receipt_payload_cannot_bypass_allocation_destinations(): void
    {
        $transfer = app(CreateStockTransferDraftAction::class)->execute(
            $this->source->id,
            $this->destination->id,
            [[
                'product_id' => $this->product->id,
                'quantity_requested' => '5',
                'allocations' => [$this->destination->id => '3', $this->otherDestination->id => '2'],
            ]],
            idempotencyKey: 'combined-allocation-'.$this->actor->id,
        );
        $transfer->update(['status' => 'approved', 'approved_by' => $this->actor->id, 'approved_at' => now()]);
        app(DispatchStockTransferAction::class)->execute($transfer->id);
        $line = $transfer->fresh('lines')->lines->firstOrFail();

        $this->expectException(InvalidArgumentException::class);
        app(ReceiveStockTransferAction::class)->execute($transfer->id, [$line->id => '3'], null, null, 'wrong-allocation-'.$transfer->id);
    }

    private function balance(Store $store): StockBalance
    {
        return StockBalance::query()->firstOrCreate(
            ['product_id' => $this->product->id, 'store_id' => $store->id],
            ['on_hand' => 0, 'reserved' => 0, 'in_transit' => 0, 'average_cost' => 0, 'total_value' => 0, 'version' => 0],
        )->fresh();
    }
}
