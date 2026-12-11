<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Inventory\Actions\ApproveOpeningInventoryAction;
use App\Modules\Inventory\Actions\ImportOpeningInventoryWorkbookAction;
use App\Modules\Inventory\Actions\ReverseOpeningInventoryAction;
use App\Modules\Inventory\Actions\SaveAndPostOpeningInventoryAction;
use App\Modules\Inventory\Models\OpeningInventoryDocument;
use App\Modules\Inventory\Models\OpeningInventoryZeroDecision;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\Store;
use App\Modules\Platform\Support\AuthorizedCompanyContext;
use App\Modules\Platform\Support\DefaultOperatingContext;
use App\Support\DataExchange\ImportTemplateFactory;
use App\Support\DataExchange\MasterDataDocument;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Reader\Exception\NoSheetsFoundException;

$router = app('router');
$router->middleware(['auth', 'verified'])->group(function () use ($router): void {
    $render = function (?OpeningInventoryDocument $document = null) {
        Gate::authorize($document === null ? 'inventory_stock_card.create' : 'inventory_stock_card.view');
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $context = app(AuthorizedCompanyContext::class);
        $warehouse = app(DefaultOperatingContext::class)->configuredWarehouse($user);
        $company = $context->resolve($user, request()->input('company_id', $document?->company_id ?? $warehouse?->company_id));
        if ($document !== null) {
            abort_unless((int) $document->company_id === (int) $company->id, 404);
        }
        $documents = OpeningInventoryDocument::query()->where('company_id', $company->id)->latest('id')->limit(25)->get();
        $documentLines = $document?->lines()->with(['product', 'store'])->orderBy('id')->paginate(100, pageName: 'document_lines');
        $documentTotal = $document === null ? null : $document->lines()->sum('total_value');
        $documentManualEditable = $document === null || (Gate::allows('inventory_stock_card.edit')
            && Gate::allows('inventory_stock_card.create')
            && $document->status === 'draft'
            && $document->lines()->count() <= 500
            && $document->lines()->distinct()->count('store_id') <= 1);
        return view('inventory.opening', compact('document', 'documents', 'company', 'documentLines', 'documentTotal', 'documentManualEditable'));
    };
    $router->get('inventory/opening', fn () => $render())->middleware('can:inventory_stock_card.create')->name('inventory.opening.index');
    $router->get('inventory/opening/{document}', fn (OpeningInventoryDocument $document) => $render($document))->whereNumber('document')->middleware('can:inventory_stock_card.view')->name('inventory.opening.show');
    $router->get('inventory/opening-template.xlsx', function (ImportTemplateFactory $templates) {
        $actor = Auth::user(); abort_unless($actor instanceof User, 403);
        return $templates->openingInventory($actor, request()->input('company_id'));
    })->middleware('can:inventory_stock_card.create')->name('inventory.opening.template');
    $router->post('inventory/opening/import', function (ImportOpeningInventoryWorkbookAction $action) {
        $data = request()->validate(['workbook' => ['required', 'file', 'mimes:xlsx', 'max:51200'], 'document_date' => ['nullable', 'date_format:Y-m-d'], 'notes' => ['nullable', 'string', 'max:2000']]);
        try {
            $result = $action->execute($data['workbook']->getRealPath(), $data['notes'] ?? null, $data['document_date'] ?? null);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['workbook' => $exception->getMessage()]);
        } catch (IOException|NoSheetsFoundException) {
            throw ValidationException::withMessages(['workbook' => __('Upload the approved XLSX Opening Inventory template.')]);
        }
        session(['opening_inventory_rejections' => $result['rejections']]);
        $target = $result['document'] ? route('inventory.opening.show', $result['document']) : route('inventory.opening.index');
        $message = __('Opening inventory import: :total rows, :accepted posted, :rejected rejected.', [
            'total' => $result['total'],
            'accepted' => $result['accepted'],
            'rejected' => $result['rejected'],
        ]);

        return redirect($target)->with($result['document'] ? 'success' : 'opening_inventory_import_notice', $message);
    })->middleware('can:inventory_stock_card.create')->name('inventory.opening.import');
    $router->get('inventory/opening-import-rejections.xlsx', function (MasterDataDocument $documents) {
        $rows = session('opening_inventory_rejections', []); abort_if($rows === [], 404);
        return $documents->xlsx('opening-inventory-rejections.xlsx', [__('Original row'), ...ImportOpeningInventoryWorkbookAction::HEADERS, __('Rejection reason')], $rows);
    })->middleware('can:inventory_stock_card.create')->name('inventory.opening.rejections');
    $router->post('inventory/opening', function (SaveAndPostOpeningInventoryAction $action) {
        $warehouse = app(DefaultOperatingContext::class)->requireConfiguredWarehouse(request()->user());
        request()->merge(['lines' => collect(request()->input('lines', []))->filter(fn (array $line): bool => collect($line)->contains(fn ($value): bool => filled($value)))->values()->all()]);
        $data = request()->validate(['document_date' => ['nullable', 'date_format:Y-m-d'], 'notes' => ['nullable', 'string', 'max:2000'], 'lines' => ['required', 'array', 'min:1', 'max:100000'], 'lines.*.product_id' => ['required', 'integer'], 'lines.*.quantity' => ['required', 'decimal:0,6', 'gt:0'], 'lines.*.unit_cost' => ['nullable', 'numeric', 'min:0']]);
        $lines = array_map(fn (array $line) => [...$line, 'store_id' => $warehouse->id], $data['lines']);
        $document = $action->execute($lines, notes: $data['notes'] ?? null, companyId: (int) $warehouse->company_id, documentDate: $data['document_date'] ?? null);
        return redirect()->route('inventory.opening.show', $document)->with('success', __('Opening inventory saved and posted.'));
    })->middleware('can:inventory_stock_card.create')->name('inventory.opening.store');
    $router->post('inventory/opening/{document}/approve', function (OpeningInventoryDocument $document, ApproveOpeningInventoryAction $action) {
        try {
            $action->execute($document->id, (int) $document->company_id);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['lines' => $exception->getMessage()]);
        }

        return redirect()->route('inventory.opening.show', $document)->with('success', __('Opening inventory saved and posted.'));
    })->whereNumber('document')->middleware('can:inventory_stock_card.create')->name('inventory.opening.approve');
    $router->post('inventory/opening/{document}/reverse', function (OpeningInventoryDocument $document, ReverseOpeningInventoryAction $action) { $data = request()->validate(['reason' => ['required', 'string', 'max:1000']]); $action->execute($document->id, $data['reason']); return redirect()->route('inventory.opening.index')->with('success', __('Opening inventory reversal posted with audit history.')); })->whereNumber('document')->middleware('can:inventory_stock_card.reverse')->name('inventory.opening.reverse');
    $router->post('inventory/opening/start-without-stock', function () {
        Gate::authorize('inventory_stock_card.approve');
        $actor = Auth::user(); abort_unless($actor instanceof User, 403);
        $company = app(AuthorizedCompanyContext::class)->resolve($actor, request()->input('company_id'));
        $validated = request()->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $decision = DB::transaction(function () use ($actor, $company, $validated): OpeningInventoryZeroDecision {
            $storeIds = Store::query()->where('company_id', $company->id)->lockForUpdate()->pluck('id');
            if (! Store::query()->visibleTo($actor)->where('company_id', $company->id)->where('status', 'active')->whereIn('type', ['warehouse', 'selling'])->exists()) {
                throw ValidationException::withMessages(['company_id' => __('Create an authorized active inventory location before completing zero-opening initialization.')]);
            }
            $approvedOpeningExists = OpeningInventoryDocument::query()->where('company_id', $company->id)->where('status', 'approved')->whereNull('reversal_of_id')->select('id')->lockForUpdate()->first() !== null;
            $movementExists = StockMovement::query()->whereIn('store_id', $storeIds)->select('id')->lockForUpdate()->first() !== null;
            $balances = StockBalance::query()->whereIn('store_id', $storeIds)->lockForUpdate()->get(['id', 'on_hand', 'total_value']);
            $nonZeroBalanceExists = $balances->contains(fn (StockBalance $balance): bool => bccomp((string) $balance->on_hand, '0', 6) !== 0 || bccomp((string) $balance->total_value, '0', 4) !== 0);
            if ($approvedOpeningExists || $movementExists || $nonZeroBalanceExists) {
                throw ValidationException::withMessages(['company_id' => __('Zero-opening initialization is allowed only before any approved opening document, stock movement, or nonzero stock balance exists for this company.')]);
            }
            $decision = OpeningInventoryZeroDecision::query()->where('company_id', $company->id)->lockForUpdate()->first();
            $before = $decision?->only(['company_id', 'decided_by', 'reason', 'decided_at']);
            $decision ??= new OpeningInventoryZeroDecision(['company_id' => $company->id]);
            $decision->fill(['decided_by' => Auth::id(), 'reason' => $validated['reason'] ?? null, 'decided_at' => now()])->save();
            app(RecordAuditEvent::class)->execute('inventory', 'start_without_opening_inventory', $decision, before: $before, after: $decision->only(['company_id', 'decided_by', 'reason', 'decided_at']), metadata: ['checked_store_ids' => $storeIds->all(), 'balance_rows_checked' => $balances->count(), 'stock_movements_created' => 0]);
            return $decision;
        });
        return back()->with('success', __('The audited decision to start without opening inventory was recorded.'));
    })->middleware('can:inventory_stock_card.approve')->name('inventory.opening.zero');
});
