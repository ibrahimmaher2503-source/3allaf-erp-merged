<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Modules\Inventory\Actions\AssertInventoryStoreScope;
use App\Modules\Inventory\Actions\SaveInventoryAdjustmentAction;
use App\Modules\Inventory\Actions\SubmitInventoryAdjustmentAction;
use App\Modules\Inventory\Models\BagOpeningRule;
use App\Modules\Inventory\Models\InventoryAdjustment;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Store;
use App\Modules\Platform\Support\DefaultOperatingContext;
use App\Support\ProductQuantity;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class InventoryBagOpeningController extends Controller
{
    public function index(Request $request): View
    {
        $settings = $request->boolean('settings');
        if ($settings) {
            Gate::authorize('products_categories_brands.edit');
        } else {
            Gate::authorize('inventory_stock_card.open_bag');
        }

        $store = app(DefaultOperatingContext::class)->configuredWarehouse($request->user());
        $bagId = $request->integer('bag_product_id');
        $bagCount = $request->integer('bag_count', 1);
        $bag = $store && $bagId ? BagOpeningRule::eligibleProducts($store, atStore: ! $settings)->find($bagId) : null;
        $rule = $bag ? BagOpeningRule::query()->with('looseProduct')->where('company_id', $store->company_id)->where('bag_product_id', $bag->id)->first() : null;
        $preview = null;
        $previewError = null;

        if (! $settings && $store && $request->filled('bag_product_id')) {
            try {
                Validator::make($request->query(), [
                    'bag_product_id' => 'required|integer|min:1',
                    'bag_count' => 'required|integer|min:1|max:999999',
                ])->validate();

                if ($rule === null) {
                    throw new InvalidArgumentException(__('No bag opening rule is configured for this product in the selected store.'));
                }

                $kilograms = $rule->kilogramsFor($store, $bagCount);
                $this->assertBagsAvailable($store, $rule, $bagCount);
                $balances = StockBalance::query()
                    ->where('store_id', $store->id)
                    ->whereIn('product_id', [$rule->bag_product_id, $rule->loose_product_id])
                    ->pluck('on_hand', 'product_id');
                $bagBefore = (string) ($balances->get($rule->bag_product_id) ?? '0');
                $looseBefore = (string) ($balances->get($rule->loose_product_id) ?? '0');
                $preview = [
                    'kilograms' => ProductQuantity::format($kilograms),
                    'bag_before' => ProductQuantity::format($bagBefore),
                    'bag_after' => ProductQuantity::format(bcsub($bagBefore, (string) $bagCount, 6)),
                    'loose_before' => ProductQuantity::format($looseBefore),
                    'loose_after' => ProductQuantity::format(bcadd($looseBefore, $kilograms, 6)),
                    'token' => Crypt::encryptString(json_encode([
                        'user_id' => $request->user()->id,
                        'store_id' => $store->id,
                        'rule_id' => $rule->id,
                        'loose_product_id' => $rule->loose_product_id,
                        'kilograms_per_bag' => $rule->kilograms_per_bag,
                        'bag_count' => $bagCount,
                        'key' => 'bag-opening:'.Str::uuid(),
                    ], JSON_THROW_ON_ERROR)),
                ];
            } catch (ValidationException|InvalidArgumentException $exception) {
                $previewError = $exception->getMessage();
            }
        }

        $configuredRules = $store
            ? BagOpeningRule::query()
                ->with(['bagProduct', 'looseProduct'])
                ->where('company_id', $store->company_id)
                ->orderByDesc('id')
                ->limit(50)
                ->get()
            : collect();
        $ruleBagBalances = ($store && $configuredRules->isNotEmpty())
            ? StockBalance::query()
                ->where('store_id', $store->id)
                ->whereIn('product_id', $configuredRules->pluck('bag_product_id')->all())
                ->pluck('on_hand', 'product_id')
            : collect();

        return view('inventory.bag-opening', compact(
            'settings',
            'store',
            'bag',
            'bagCount',
            'rule',
            'preview',
            'previewError',
            'configuredRules',
            'ruleBagBalances',
        ));
    }

    public function saveRule(Request $request, AssertInventoryStoreScope $scope, RecordAuditEvent $audit): RedirectResponse
    {
        Gate::authorize('products_categories_brands.edit');

        $input = $request->validate([
            'store_id' => 'required|integer|min:1',
            'bag_product_id' => 'required|integer|min:1',
            'loose_product_id' => 'required|integer|min:1|different:bag_product_id',
            'kilograms_per_bag' => 'required|numeric|decimal:0,6|gt:0|max:999999',
        ]);

        $warehouse = app(DefaultOperatingContext::class)->requireConfiguredWarehouse($request->user());
        if ($warehouse->id !== (int) $input['store_id']) {
            return back()->withErrors(['opening' => __('The default warehouse changed. Review the form and submit it again.')]);
        }
        $store = $this->activeStore($warehouse->id, $scope);

        try {
            DB::transaction(function () use ($input, $store, $audit): void {
                Company::query()->lockForUpdate()->findOrFail($store->company_id);
                $rule = BagOpeningRule::query()->lockForUpdate()->firstOrNew([
                    'company_id' => $store->company_id,
                    'bag_product_id' => (int) $input['bag_product_id'],
                ]);
                $before = $rule->only(['loose_product_id', 'kilograms_per_bag']);
                $rule->fill([
                    'loose_product_id' => (int) $input['loose_product_id'],
                    'kilograms_per_bag' => (string) $input['kilograms_per_bag'],
                ]);
                $rule->kilogramsFor($store, 1, atStore: false);
                if ($rule->exists && $rule->isDirty(['loose_product_id', 'kilograms_per_bag'])
                    && InventoryAdjustment::query()->where('bag_opening_rule_id', $rule->id)->where('status', 'submitted')->exists()) {
                    throw new InvalidArgumentException(__('Resolve pending bag opening approvals before changing this rule.'));
                }
                $rule->save();

                if ($rule->wasRecentlyCreated || $rule->wasChanged()) {
                    $audit->execute('inventory', 'save_bag_opening_rule', $rule, $before, $rule->only(['bag_product_id', 'loose_product_id', 'kilograms_per_bag']), branchId: $store->branch_id, storeId: $store->id);
                }
            }, attempts: 3);
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->withErrors(['opening' => $exception->getMessage()]);
        }

        return to_route('inventory.bag-opening', ['settings' => 1, 'store_id' => $store->id, 'bag_product_id' => $input['bag_product_id']])
            ->with('success', __('Bag opening rule saved.'));
    }

    public function submit(Request $request, AssertInventoryStoreScope $scope, SaveInventoryAdjustmentAction $save, SubmitInventoryAdjustmentAction $submit): RedirectResponse
    {
        Gate::authorize('inventory_stock_card.open_bag');

        $input = $request->validate(['preview_token' => 'required|string|max:4096']);

        try {
            $payload = json_decode(Crypt::decryptString($input['preview_token']), true, flags: JSON_THROW_ON_ERROR);
            abort_unless(is_array($payload) && ($payload['user_id'] ?? null) === $request->user()->id && isset($payload['key'], $payload['store_id'], $payload['rule_id'], $payload['loose_product_id'], $payload['kilograms_per_bag'], $payload['bag_count']), 403);
            $store = $this->activeStore($payload['store_id'], $scope);

            $document = DB::transaction(function () use ($request, $payload, $store, $save, $submit): InventoryAdjustment {
                Store::query()->where('status', 'active')->lockForUpdate()->findOrFail($store->id);

                $existing = InventoryAdjustment::query()->where('idempotency_key', $payload['key'])->lockForUpdate()->first();
                if ($existing !== null) {
                    return $existing;
                }

                $warehouse = app(DefaultOperatingContext::class)->requireConfiguredWarehouse($request->user(), 'opening');
                if ($warehouse->id !== $store->id) {
                    throw new InvalidArgumentException(__('The default warehouse changed. Review a new preview before continuing.'));
                }
                $rule = BagOpeningRule::query()->where('company_id', $store->company_id)->lockForUpdate()->findOrFail($payload['rule_id']);
                if ($rule->loose_product_id !== $payload['loose_product_id'] || $rule->kilograms_per_bag !== $payload['kilograms_per_bag']) {
                    throw new InvalidArgumentException(__('The bag opening rule changed. Review a new preview before continuing.'));
                }

                $kilograms = $rule->kilogramsFor($store, $payload['bag_count']);
                $this->assertBagsAvailable($store, $rule, $payload['bag_count']);
                $document = $save->execute([
                    'store_id' => $store->id,
                    'adjustment_type' => 'exchange',
                    'reason_code' => 'opened_bag',
                    'idempotency_key' => $payload['key'],
                ], [
                    ['product_id' => $rule->bag_product_id, 'quantity_delta' => '-'.$payload['bag_count'], 'unit_cost' => null],
                    ['product_id' => $rule->loose_product_id, 'quantity_delta' => $kilograms, 'unit_cost' => null],
                ], bagOpeningRule: $rule);

                return $submit->execute($document->id);
            }, attempts: 3);
        } catch (DecryptException|\JsonException) {
            return back()->withErrors(['opening' => __('This preview is invalid. Review a new preview before continuing.')]);
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['opening' => $exception->getMessage()]);
        }

        return to_route('inventory.bag-opening.show', $document)
            ->with('success', $document->status === 'approved' ? __('Bag opening posted.') : __('Bag opening submitted for approval.'));
    }

    public function show(InventoryAdjustment $adjustment, AssertInventoryStoreScope $scope): View
    {
        abort_unless($adjustment->bag_opening_rule_id !== null || $adjustment->reason_code === 'opened_bag', 404);
        $scope->execute($adjustment->store_id);

        return view('inventory.bag-opening-document', ['document' => $adjustment->load(['store', 'lines.product', 'reversalOf'])]);
    }

    private function assertBagsAvailable(Store $store, BagOpeningRule $rule, int $bagCount): void
    {
        $balance = StockBalance::query()->where('store_id', $store->id)->where('product_id', $rule->bag_product_id)->first();
        if ($balance === null || bccomp(bcsub($balance->on_hand, $balance->reserved, 6), (string) $bagCount, 6) < 0) {
            throw new InvalidArgumentException(__('The selected store has insufficient available stock for this bag opening movement.'));
        }
    }

    private function activeStore(int $id, AssertInventoryStoreScope $scope): Store
    {
        $scope->execute($id);

        return Store::query()->where('status', 'active')->whereNotNull('company_id')
            ->findOrFail($id);
    }
}
