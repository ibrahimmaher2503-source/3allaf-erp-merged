<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Catalog\Models\AgeLabel;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Character;
use App\Modules\Catalog\Models\Colour;
use App\Modules\Catalog\Models\Gender;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductUnit;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Customer\Models\Customer;
use App\Modules\Customer\Models\CustomerGroup;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\Branch;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Platform\Models\Store;
use App\Modules\Platform\Support\DefaultOperatingContext;
use App\Modules\Platform\Support\WorkContext;
use App\Modules\Reporting\Actions\CreateExportJobAction;
use App\Modules\Reporting\Actions\EvaluateAlertsAction;
use App\Modules\Reporting\Models\Alert;
use App\Modules\Reporting\Models\ExportJob;
use App\Modules\Reporting\Queries\InventoryReport;
use App\Modules\Reporting\Queries\PhaseOneReports;
use App\Modules\Reporting\Queries\ReportSnapshot;
use App\Modules\Reporting\Queries\SalesReport;
use App\Modules\Retail\Models\Sale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

Route::middleware(['auth', 'verified'])->group(function (): void {
    $salesReportOptions = function (User $user): array {
        return [
            'stores' => Store::query()->visibleTo($user)->where('status', 'active')->where('type', 'selling')->orderBy('name_en')->get(['id', 'name_ar', 'name_en']),
            'users' => User::query()->where('status', 'active')->orderBy('name')->limit(200)->get(['id', 'name']),
            'customers' => Customer::query()->visibleTo($user)->where('status', 'active')->orderBy('name_en')->limit(200)->get(['id', 'name_ar', 'name_en']),
            'customerGroups' => CustomerGroup::query()->active()->orderBy('name_en')->limit(200)->get(['id', 'name_ar', 'name_en']),
            'products' => Product::query()->where('status', 'active')->orderBy('item_code')->limit(200)->get(['id', 'item_code', 'name_ar', 'name_en']),
            'categories' => Category::query()->where('status', 'active')->orderBy('name_en')->limit(200)->get(['id', 'name_ar', 'name_en']),
            'productUnits' => ProductUnit::query()->with(['product:id,item_code,name_ar,name_en', 'unit:id,code,name_ar,name_en'])->where('is_sale_unit', true)->orderBy('product_id')->limit(300)->get(),
            'paymentMethods' => $user->can('pos_sales.payment_view') ? PaymentMethod::query()->where('status', 'active')->orderBy('code')->get(['id', 'code', 'name_ar', 'name_en']) : collect(),
        ];
    };

    $reportTitles = [
        'sales' => 'Sales reports',
        'customers' => 'Customer & loyalty reports',
        'cash' => 'Cash & shift reports',
        'purchasing' => 'Purchasing reports',
        'inventory' => 'Inventory reports',
        'parties' => 'Party reports',
        'assets' => 'Rental asset reports',
    ];

    $renderReport = function (Request $request, ReportSnapshot $snapshot, ?string $focusedModule = null) use ($reportTitles) {
        /** @var User $user */
        $user = $request->user();
        $request->validate(['search' => ['nullable', 'string', 'max:100'], 'sort' => ['nullable', 'string', 'in:document,store,cashier,gross,discount,tax,total'], 'direction' => ['nullable', 'string', 'in:asc,desc'], 'page' => ['nullable', 'integer', 'min:1', 'max:1000000']]);
        $filters = $request->only([
            'date_from', 'date_to', 'branch_id', 'store_id', 'user_id', 'module',
            'supplier_id', 'customer_id', 'product_id', 'category_id', 'payment_method_id',
            'document_status', 'party_status',
            'product_type', 'product_status', 'brand_id', 'age_label_id', 'character_id', 'colour_id', 'gender_id',
            'search', 'sort', 'direction', 'page',
        ]);
        if (! $request->has('branch_id') && ! $request->filled('store_id')) {
            $contextBranchId = app(WorkContext::class)->branchId($user);
            if ($contextBranchId !== null && $user->canAccessBranch($contextBranchId)) {
                $filters['branch_id'] = $contextBranchId;
            }
        }
        if ($focusedModule !== null) {
            $filters['module'] = $focusedModule;
        }
        $warehouse = null;
        if (($filters['module'] ?? null) === 'inventory') {
            $warehouse = app(DefaultOperatingContext::class)->configuredWarehouse($user);
            abort_unless($warehouse, 403, __('The default warehouse is unavailable for this operation.'));
            unset($filters['branch_id']);
            $filters['store_id'] = $warehouse->id;
        }
        $report = $snapshot->execute($user, $filters);
        $branches = Branch::query()->visibleTo($user)->where('status', 'active')->orderBy('name_en')->get();
        $stores = Store::query()->visibleTo($user)->where('status', 'active')->orderBy('name_en')->get();
        $users = User::query()->where('status', 'active')->when($user->canBypassApproval(), function (Builder $query) use ($user): void {
            $query->where(function (Builder $scope) use ($user): void {
                $scope->whereHas('branchScopes', fn (Builder $branch): Builder => $branch->where('status', 'active')->whereIn('branch_id', Branch::query()->whereIn('company_id', $user->operationalCompanyIds())->select('id')))
                    ->orWhereHas('storeScopes', fn (Builder $store): Builder => $store->where('status', 'active')->whereIn('store_id', Store::query()->whereIn('company_id', $user->operationalCompanyIds())->select('id')))
                    ->orWhere('users.id', $user->id);
            });
        })->when(! $user->hasGlobalApplicationAccess() && ! $user->canBypassApproval(), function (Builder $query) use ($user): void {
            $query->where(function (Builder $scope) use ($user): void {
                $scope->whereHas('branchScopes', fn (Builder $branch): Builder => $branch->where('status', 'active')->whereIn('branch_id', $user->branchScopes()->where('status', 'active')->select('branch_id')))
                    ->orWhereHas('storeScopes', fn (Builder $store): Builder => $store->where('status', 'active')->whereIn('store_id', $user->storeScopes()->where('status', 'active')->select('store_id')));
            });
        })->orderBy('name')->limit(200)->get(['id', 'name', 'username']);
        $products = ($user->can('pos_sales.view') || $user->can('inventory_stock_card.view'))
            ? Product::query()->sellable()->with(['parent:id,name_ar,name_en', 'variantValues.group', 'variantValues.value'])->orderBy('item_code')->limit(200)->get(['id', 'item_code', 'name_ar', 'name_en', 'parent_product_id'])
            : collect();
        $categories = ($user->can('products_categories_brands.view') || $user->can('pos_sales.view') || $user->can('inventory_stock_card.view'))
            ? Category::query()->where('status', 'active')->orderBy('code')->limit(200)->get(['id', 'code', 'name_ar', 'name_en'])
            : collect();
        $paymentMethods = $user->can('pos_sales.payment_view')
            ? PaymentMethod::query()->where('status', 'active')->orderBy('code')->get(['id', 'code', 'name_ar', 'name_en'])
            : collect();
        $customerColumns = ['id', 'name_ar', 'name_en'];
        if ($user->can('customers.sensitive')) {
            $customerColumns[] = 'phone_display';
        }
        $customers = $user->can('customers.view')
            ? Customer::query()->visibleTo($user)->where('status', 'active')->orderBy('name_en')->limit(200)->get($customerColumns)
            : collect();
        $suppliers = $user->can('suppliers.view') || $user->can('purchase_orders.view')
            ? Supplier::query()->where('status', 'active')->orderBy('name_en')->limit(200)->get(['id', 'code', 'name_ar', 'name_en'])
            : collect();
        $brands = Brand::query()->where('status', 'active')->orderBy('name_en')->limit(200)->get(['id', 'name_ar', 'name_en']);
        $ages = AgeLabel::query()->where('status', 'active')->orderBy('name_en')->limit(200)->get(['id', 'name_ar', 'name_en']);
        $characters = Character::query()->where('status', 'active')->orderBy('name_en')->limit(200)->get(['id', 'name_ar', 'name_en']);
        $colours = Colour::query()->where('status', 'active')->orderBy('name_en')->limit(200)->get(['id', 'name_ar', 'name_en']);
        $genders = Gender::query()->where('status', 'active')->orderBy('name_en')->limit(200)->get(['id', 'name_ar', 'name_en']);

        $reportKey = $focusedModule ?? 'dashboard';
        $reportTitle = $focusedModule === null ? __('Reports and Export Center') : __($reportTitles[$focusedModule]);

        return view('pages.reports.index', compact('warehouse', 'report', 'reportKey', 'reportTitle', 'branches', 'stores', 'users', 'products', 'categories', 'paymentMethods', 'customers', 'suppliers', 'brands', 'ages', 'characters', 'colours', 'genders'));
    };

    Route::get('reports', fn (Request $request, ReportSnapshot $snapshot) => $renderReport($request, $snapshot))
        ->middleware('can:dashboard_reports.view')->name('reports.index');

    Route::get('reports/sales-summary', function (Request $request, SalesReport $reports) use ($salesReportOptions) {
        /** @var User $user */
        $user = $request->user();
        $filters = $request->only(['date_from', 'date_to', 'store_id', 'user_id', 'customer_id', 'customer_group_id', 'payment_method_id', 'product_id', 'category_id', 'product_unit_id', 'invoice_page']);
        $report = $reports->summary($user, $filters);

        return view('pages.reports.sales-summary', ['report' => $report, ...$salesReportOptions($user)]);
    })->middleware(['can:dashboard_reports.view', 'can:pos_sales.view', 'can:pos_sales.payment_view'])->name('reports.sales-summary');

    Route::get('reports/sales-by-product', function (Request $request, SalesReport $reports) use ($salesReportOptions) {
        /** @var User $user */
        $user = $request->user();
        $filters = $request->only(['date_from', 'date_to', 'store_id', 'user_id', 'customer_group_id', 'product_id', 'category_id', 'product_unit_id', 'detail_product_id', 'detail_product_unit_id', 'product_page', 'detail_page']);
        $report = $reports->byProduct($user, $filters);

        return view('pages.reports.sales-by-product', ['report' => $report, ...$salesReportOptions($user)]);
    })->middleware(['can:dashboard_reports.view', 'can:pos_sales.view', 'can:pos_sales.payment_view'])->name('reports.sales-by-product');

    Route::get('reports/stock-movement', function (Request $request, InventoryReport $reports) {
        /** @var User $user */
        $user = $request->user();
        $filters = $request->only(['company_id', 'store_id', 'product_id', 'date_from', 'date_to', 'movement_type', 'reference', 'movement_page']);
        $warehouse = app(DefaultOperatingContext::class)->configuredWarehouse($user);
        abort_unless($warehouse, 403, __('The default warehouse is unavailable for this operation.'));
        $filters['company_id'] = $warehouse->company_id;
        $filters['store_id'] = $warehouse->id;
        $options = [
            'warehouse' => $warehouse,
            'products' => Product::query()->where('status', 'active')->with('baseProductUnit.unit')->orderBy('item_code')->limit(500)->get(['id', 'item_code', 'name_ar', 'name_en', 'unit_of_measure']),
        ];

        return view('pages.reports.stock-movement', ['report' => filled($filters['product_id'] ?? null) ? $reports->movementCard($user, $filters) : null, 'filters' => $filters, ...$options]);
    })->middleware(['can:dashboard_reports.view', 'can:inventory_stock_card.view'])->name('reports.stock-movement');

    Route::get('reports/inventory-valuation', function (Request $request, InventoryReport $reports) {
        /** @var User $user */
        $user = $request->user();
        $filters = $request->only(['company_id', 'store_id', 'product_id', 'category_id', 'as_of_date', 'valuation_page']);
        $warehouse = app(DefaultOperatingContext::class)->configuredWarehouse($user);
        abort_unless($warehouse, 403, __('The default warehouse is unavailable for this operation.'));
        $filters['company_id'] = $warehouse->company_id;
        $filters['store_id'] = $warehouse->id;
        $options = [
            'warehouse' => $warehouse,
            'products' => Product::query()->where('status', 'active')->orderBy('item_code')->limit(500)->get(['id', 'item_code', 'name_ar', 'name_en']),
            'categories' => Category::query()->where('status', 'active')->orderBy('code')->get(['id', 'code', 'name_ar', 'name_en']),
        ];

        return view('pages.reports.inventory-valuation', ['report' => $reports->valuation($user, $filters), ...$options]);
    })->middleware(['can:dashboard_reports.view', 'can:inventory_stock_card.view', 'can:inventory_stock_card.cost_view'])->name('reports.inventory-valuation');

    Route::livewire('reports/debts', 'platform::reports.debts')
        ->middleware('can:dashboard_reports.view')
        ->name('reports.debts');

    Route::livewire('reports/expenses', 'platform::reports.expenses')
        ->middleware(['can:dashboard_reports.view', 'can:shifts_cash_movements.view'])
        ->name('reports.expenses');

    Route::livewire('reports/cash-flows', 'platform::reports.cash-flows')
        ->middleware(['can:dashboard_reports.view', 'can:shifts_cash_movements.view'])
        ->name('reports.cash-flows');

    foreach (['product-sales' => 'sales', 'current-inventory' => 'inventory', 'daily-branch-sales' => 'daily'] as $path => $type) {
        Route::get('reports/'.$path, function (Request $request, PhaseOneReports $reports) use ($type) {
            /** @var User $user */
            $user = $request->user();
            Gate::forUser($user)->authorize($type === 'inventory' ? 'inventory_stock_card.view' : 'pos_sales.view');
            if ($type === 'inventory' || $type === 'sales') {
                Gate::forUser($user)->authorize('inventory_stock_card.cost_view');
            }
            if ($type === 'daily') {
                Gate::forUser($user)->authorize('pos_sales.payment_view');
            }
            if ($type !== 'inventory') {
                $request->mergeIfMissing(['date_from' => now()->startOfMonth()->toDateString(), 'date_to' => now()->toDateString()]);
            }
            $filters = $request->validate([
                'date_from' => [$type === 'inventory' ? 'nullable' : 'required', 'date'],
                'date_to' => [$type === 'inventory' ? 'nullable' : 'required', 'date', 'after_or_equal:date_from'],
                'store_id' => ['nullable', 'integer'],
                'store_ids' => ['nullable', 'array', 'max:200'], 'store_ids.*' => ['integer'],
                'supplier_ids' => ['nullable', 'array', 'max:200'], 'supplier_ids.*' => ['integer'],
                'category_ids' => ['nullable', 'array', 'max:200'], 'category_ids.*' => ['integer'],
                'branch_id' => ['nullable', 'integer'],
            ]);
            if ($type !== 'inventory') {
                if (Carbon::parse($filters['date_from'])->diffInDays(Carbon::parse($filters['date_to'])) > 366) {
                    throw ValidationException::withMessages(['date_to' => __('Report date range is limited to one year.')]);
                }
            }
            $warehouse = null;
            if ($type === 'inventory') {
                $warehouse = app(DefaultOperatingContext::class)->configuredWarehouse($user);
                abort_unless($warehouse, 403, __('The default warehouse is unavailable for this operation.'));
                $filters['store_id'] = $warehouse->id;
                unset($filters['store_ids'], $filters['branch_id']);
            }
            $stores = Store::query()->visibleTo($user)->where('status', 'active')->with('branch')->orderBy('code')->limit(200)->get();
            $branches = Branch::query()->visibleTo($user)->where('status', 'active')->whereIn('id', $stores->pluck('branch_id')->filter()->all())->orderBy('code')->get();
            if ($type === 'daily') {
                $filters['branch_id'] ??= $branches->first()?->id;
                abort_if($filters['branch_id'] === null, 403);
            }
            $suppliers = Supplier::query()->where('status', 'active')->orderBy('code')->limit(200)->get();
            $categories = Category::query()->where('status', 'active')->orderBy('code')->limit(200)->get();
            $report = match ($type) {
                'sales' => $reports->productSales($user, $filters),
                'inventory' => $reports->inventory($user, $filters),
                default => $reports->daily($user, $filters),
            };

            return view('pages.reports.phase-one', compact('type', 'filters', 'report', 'stores', 'branches', 'suppliers', 'categories', 'warehouse'));
        })->middleware('can:dashboard_reports.view')->name('reports.phase-one.'.$type);
    }

    foreach ([
        'sales' => 'sales',
        'customers' => 'customers',
        'cash-shifts' => 'cash',
        'purchasing' => 'purchasing',
        'inventory' => 'inventory',
        'parties' => 'parties',
        'rental-assets' => 'assets',
    ] as $path => $module) {
        Route::get('reports/'.$path, fn (Request $request, ReportSnapshot $snapshot) => $renderReport($request, $snapshot, $module))
            ->middleware('can:dashboard_reports.view')->name('reports.'.$module);
    }

    Route::post('reports/export', function (Request $request, CreateExportJobAction $action) {
        /** @var User $user */
        $user = $request->user();
        $filters = $request->validate([
            'date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date'], 'company_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'], 'store_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'], 'module' => ['nullable', 'string', 'in:sales,inventory,purchasing,cash,customers,parties,quotations,assets'],
            'supplier_id' => ['nullable', 'integer'], 'customer_id' => ['nullable', 'integer'], 'product_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'], 'payment_method_id' => ['nullable', 'integer'],
            'document_status' => ['nullable', 'string', 'in:draft,submitted,approved,partially_received,received,awaiting_distribution,rejected,suspended,cancelled,closed'],
            'party_status' => ['nullable', 'string', 'in:draft,confirmed,closed,cancelled'],
            'product_type' => ['nullable', 'string', 'in:standard,service,digital,bundle,rental,party_consumable'], 'product_status' => ['nullable', 'string', 'in:active,inactive,archived'],
            'brand_id' => ['nullable', 'integer'], 'age_label_id' => ['nullable', 'integer'], 'character_id' => ['nullable', 'integer'], 'colour_id' => ['nullable', 'integer'], 'gender_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'], 'sort' => ['nullable', 'string', 'in:document,store,cashier,gross,discount,tax,total'], 'direction' => ['nullable', 'string', 'in:asc,desc'],
            'product_unit_id' => ['nullable', 'integer'],
            'customer_group_id' => ['nullable', 'integer'],
            'as_of_date' => ['nullable', 'date'], 'movement_type' => ['nullable', 'string', 'max:40'], 'reference' => ['nullable', 'string', 'max:100'],
            'dataset' => ['nullable', 'string', 'in:products_barcodes,customers_groups,suppliers_groups,purchase_orders,purchase_invoices_receiving,opening_inventory,inventory_movements,sales_summary,sales_by_product,stock_movement,inventory_valuation'],
            'format' => ['required', 'string', 'in:csv,xlsx,pdf'],
        ]);
        $job = $action->execute($user, $filters, $filters['format']);

        return back()->with('success', __('Export requested. It will appear in the export job center.'))->with('export_job_id', $job->id);
    })->name('reports.export');

    Route::get('alerts', function (Request $request, EvaluateAlertsAction $evaluator) {
        /** @var User $user */
        $user = $request->user();
        $evaluator->execute($user);
        $alerts = Alert::query()->visibleTo($user)->with(['branch', 'store'])->where('status', 'open')->where('alert_type', '!=', 'asset_issue')->latest('id')->paginate(20)->through(function (Alert $alert) use ($user): Alert {
            $alert->source_url = null;
            if (in_array($alert->source_type, [StockBalance::class, Product::class], true) && $user->can('inventory_stock_card.view')) {
                $productId = (int) ($alert->metadata['product_id'] ?? $alert->source_id);
                if ($productId > 0) {
                    $alert->source_url = route('inventory.stock-card', $productId);
                }
            } elseif ($alert->source_type === Sale::class && $user->can('pos_sales.view')) {
                $alert->source_url = route('sales.show', (int) $alert->source_id);
            }

            return $alert;
        });

        $alertProductIds = $alerts->getCollection()->filter(fn (Alert $alert): bool => in_array($alert->source_type, [StockBalance::class, Product::class], true))
            ->map(fn (Alert $alert): int => (int) ($alert->metadata['product_id'] ?? $alert->source_id))->filter()->unique();
        $alertProducts = Product::query()->whereIn('id', $alertProductIds)->get(['id', 'item_code', 'name_ar', 'name_en'])->keyBy('id');

        return view('pages.alerts.index', compact('alerts', 'alertProducts'));
    })->middleware('can:dashboard_reports.view')->name('alerts.index');

    Route::post('alerts/{alert}/acknowledge', function (Request $request, Alert $alert) {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->can('dashboard_reports.edit'), 403);
        $updated = DB::transaction(function () use ($user, $alert): bool {
            $locked = Alert::query()->visibleTo($user)->where('alert_type', '!=', 'asset_issue')->whereKey($alert->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'open') {
                return false;
            }
            $locked->update(['status' => 'acknowledged', 'acknowledged_by' => $user->id, 'acknowledged_at' => now()]);
            app(RecordAuditEvent::class)->execute('reporting', 'alert_acknowledged', $locked, after: ['status' => 'acknowledged'], branchId: $locked->branch_id, storeId: $locked->store_id);

            return true;
        });

        return back()->with('success', $updated ? __('Alert acknowledged.') : __('The alert was already acknowledged.'));
    })->middleware('can:dashboard_reports.edit')->name('alerts.acknowledge');

    Route::get('exports', function (Request $request) {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->can('dashboard_reports.export_xlsx') || $user->can('dashboard_reports.export_pdf'), 403);
        $jobs = ExportJob::query()->where('requested_by', $user->id)->whereNotIn('report_key', ['parties', 'assets'])->latest('id')->paginate(20)->withQueryString();

        return view('pages.exports.index', compact('jobs'));
    })->name('exports.index');

    Route::get('exports/{job}/download', function (Request $request, ExportJob $job) {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->can('dashboard_reports.export_'.($job->format === 'csv' ? 'xlsx' : $job->format)) && $job->requested_by === $user->id, 403);
        abort_if(in_array($job->report_key, ['parties', 'assets'], true), 404);
        abort_unless($job->status === 'ready' && $job->expires_at?->isFuture(), 410);
        abort_unless($job->storage_path !== null && Storage::disk($job->storage_disk ?: 'local')->exists($job->storage_path), 404);
        app(RecordAuditEvent::class)->execute('reporting', 'export_downloaded', $job, branchId: $job->branch_id, storeId: $job->store_id, metadata: ['row_count' => $job->row_count, 'filters' => $job->filters, 'expires_at' => $job->expires_at?->toIso8601String()]);
        $extension = $job->format;
        $mime = match ($job->format) {
            'pdf' => 'application/pdf','csv' => 'text/csv; charset=UTF-8',default => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        };

        return Storage::disk($job->storage_disk ?: 'local')->download($job->storage_path, '3allaf-'.$job->report_key.'-'.$job->id.'.'.$extension, ['Content-Type' => $mime]);
    })->name('exports.download');

    Route::get('exports/{job}/view', function (Request $request, ExportJob $job) {
        /** @var User $user */ $user = $request->user();
        abort_unless($user->can('dashboard_reports.export_'.($job->format === 'csv' ? 'xlsx' : $job->format)) && $job->requested_by === $user->id, 403);
        abort_if(in_array($job->report_key, ['parties', 'assets'], true), 404);
        abort_unless($job->status === 'ready' && $job->expires_at?->isFuture() && $job->storage_path && Storage::disk($job->storage_disk ?: 'local')->exists($job->storage_path), 410);

        return Storage::disk($job->storage_disk ?: 'local')->response($job->storage_path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    })->name('exports.view');
});
