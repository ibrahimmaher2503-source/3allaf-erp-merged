<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Platform\Models\Store;
use App\Modules\Platform\Support\WorkContext;
use App\Modules\Retail\Actions\GiftCardAction;
use App\Modules\Retail\Actions\GiftReceiptAction;
use App\Modules\Retail\Actions\RetailReturnAction;
use App\Modules\Retail\Models\GiftCard;
use App\Modules\Retail\Models\GiftReceipt;
use App\Modules\Retail\Models\RetailReturn;
use App\Modules\Retail\Models\Sale;
use App\Modules\Retail\Support\PosReturnReceiptProfile;
use App\Modules\Retail\Support\RetailRefundCalculator;
use App\Support\UserSafeError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

Route::middleware('auth')->group(function (): void {
    Route::get('returns', function (Request $request) {
        /** @var User $user */ $user = $request->user();
        abort_unless($user->is_super_admin || $user->can('returns.view') || $user->can('returns_exchanges_gift_instruments.view'), 403);
        $returns = RetailReturn::query()->visibleTo($user)->with(['sourceSale', 'sourceGiftReceipt', 'lines'])->latest('id')->paginate(20)->withQueryString();
        $request->validate(['source_search' => ['nullable', 'string', 'max:100'], 'source_date' => ['nullable', 'date_format:Y-m-d']]);
        $term = trim((string) $request->string('source_search'));
        $sourceQuery = Sale::query()->visibleTo($user)->approved();
        $sales = (clone $sourceQuery)->searchSource($term)->with(['customer', 'branch', 'store'])
            ->when($request->filled('source_date'), fn ($query) => $query->whereDate('approved_at', $request->string('source_date')))
            ->latest('id')->paginate(20, ['*'], 'sales_page')->withQueryString();
        $receiptQuery = GiftReceipt::query()->visibleTo($user)->where('status', 'active')->whereHas('sale', fn ($query) => $query->visibleTo($user)->approved());
        $receipts = (clone $receiptQuery)->with(['sale.customer', 'branch', 'store'])
            ->when($term !== '', fn ($query) => $query->where(fn ($query) => $query->where('reference', 'like', '%'.$term.'%')->orWhereHas('sale', fn ($query) => $query->searchSource($term))))
            ->when($request->filled('source_date'), fn ($query) => $query->whereHas('sale', fn ($query) => $query->whereDate('approved_at', $request->string('source_date'))))
            ->latest('id')->paginate(20, ['*'], 'receipts_page')->withQueryString();
        $sourceSaleId = (int) old('source_sale_id', $request->integer('source_sale_id'));
        $sourceGiftReceiptId = (int) old('source_gift_receipt_id', $request->integer('source_gift_receipt_id'));
        $selectedReceipt = $sourceGiftReceiptId > 0 ? (clone $receiptQuery)->with(['lines', 'sale.lines', 'sale.customer', 'sale.branch', 'sale.store'])->find($sourceGiftReceiptId) : null;
        $selectedSale = $sourceSaleId > 0 ? (clone $sourceQuery)->with(['lines', 'customer', 'branch', 'store'])->find($sourceSaleId) : $selectedReceipt?->sale;
        $sourceLines = $selectedReceipt ? $selectedSale?->lines->whereIn('id', $selectedReceipt->lines->pluck('sale_line_id'))->values() : ($selectedSale?->lines ?? collect());
        $lineQuantities = $sourceLines->mapWithKeys(function ($line): array {
            $remaining = app(RetailRefundCalculator::class)->remainingQuantity($line);

            return [$line->id => ['sold' => (string) $line->quantity, 'returned' => bcsub((string) $line->quantity, $remaining, 6), 'remaining' => $remaining]];
        });

        return view('pages.returns.index', compact('returns', 'sales', 'receipts', 'sourceSaleId', 'sourceGiftReceiptId', 'selectedSale', 'selectedReceipt', 'sourceLines', 'lineQuantities'));
    })->name('returns.index');

    Route::post('returns', function (Request $request, RetailReturnAction $action) {
        /** @var User $user */ $user = $request->user();
        $data = $request->validate([
            'source_sale_id' => ['nullable', 'integer'], 'source_gift_receipt_id' => ['nullable', 'integer'], 'source_gift_receipt_reference' => ['nullable', 'string', 'max:80'],
            'sale_line_id' => ['required', 'integer'], 'quantity' => ['required', 'decimal:0,6', 'gt:0'],
            'condition' => ['required', 'in:uninspected,sellable,non_sellable,damaged,manager_review'], 'disposition' => ['required', 'in:restock'],
            'settlement_type' => ['required', 'in:cash_refund,original_tender,gift_card,exchange'], 'original_payment_id' => ['nullable', 'integer'],
            'reason' => ['required', 'string', 'max:2000'], 'inspection_notes' => ['nullable', 'string', 'max:4000'], 'exchange_lines' => ['exclude_unless:settlement_type,exchange', 'nullable', 'array'],
        ]);
        $data['exchange_lines'] = array_values(array_filter($data['exchange_lines'] ?? [], static fn (mixed $line): bool => is_array($line) && (filled($line['product_id'] ?? null) || filled($line['quantity'] ?? null))));
        $data['lines'] = [['sale_line_id' => $data['sale_line_id'], 'quantity' => (string) $data['quantity'], 'condition' => $data['condition'], 'disposition' => $data['disposition'], 'inspection_notes' => $data['inspection_notes'] ?? null]];
        try {
            $return = $action->create($user, $data, (string) ($request->input('idempotency_key') ?: Str::uuid()));

            return to_route('returns.show', $return)->with('success', __('Return draft created. Review and submit it for approval.'));
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $field => $messages) {
                $field = match ($field) {
                    'source' => filled($data['source_gift_receipt_id'] ?? null) || filled($data['source_gift_receipt_reference'] ?? null) ? 'source_gift_receipt_id' : 'source_sale_id',
                    'lines.0' => 'sale_line_id',
                    default => str_starts_with($field, 'lines.0.') ? substr($field, 8) : $field,
                };
                $errors[$field] = $messages;
            }

            return back()->withInput()->withErrors($errors);
        } catch (Throwable $exception) {
            return back()->withInput()->withErrors(['return' => UserSafeError::message($exception)]);
        }
    })->name('returns.store');

    Route::get('returns/{return}', function (Request $request, int $return) {
        /** @var User $user */ $user = $request->user();
        abort_unless($user->is_super_admin || $user->can('returns.view') || $user->can('returns_exchanges_gift_instruments.view'), 403);
        $document = RetailReturn::query()->visibleTo($user)->whereKey($return)->firstOrFail();
        $paymentMethods = PaymentMethod::query()->where('status', 'active')->orderBy('code')->get();
        $loaded = $document->load(['branch', 'store', 'customer', 'sourceSale.payments.paymentMethod', 'sourceGiftReceipt', 'lines.product', 'lines.saleLine', 'lines.returnStore', 'exchange.lines.product', 'settlements.giftCard', 'settlements.paymentMethod', 'settlements.originalPayment']);
        $refundAllocations = [];
        $refundAllocationError = null;
        if (in_array($loaded->status, ['draft', 'inspection', 'submitted', 'approved'], true) && $loaded->settlement_type === 'original_tender') {
            try {
                $refundAllocations = app(RetailRefundCalculator::class)->defaultAllocations($loaded->sourceSale, (string) $loaded->settlement_value);
            } catch (Throwable $exception) {
                $refundAllocationError = UserSafeError::message($exception);
            }
        }

        return view('pages.returns.show', ['return' => $loaded, 'paymentMethods' => $paymentMethods, 'refundAllocations' => $refundAllocations, 'refundAllocationError' => $refundAllocationError]);
    })->whereNumber('return')->name('returns.show');

    Route::post('returns/{return}/submit', function (Request $request, int $return, RetailReturnAction $action) {
        try {
            // Owner decision 2026-12-02: approvals removed; submitting also approves, ready to complete.
            \Illuminate\Support\Facades\DB::transaction(fn () => $action->approve($request->user(), $action->submit($request->user(), RetailReturn::query()->findOrFail($return)), direct: true));

            return back()->with('success', __('Return approved. It can now be completed.'));
        } catch (Throwable $e) {
            return back()->withErrors(['return' => UserSafeError::message($e)]);
        }
    })->whereNumber('return')->name('returns.submit');
    Route::post('returns/{return}/approve', function (Request $request, int $return, RetailReturnAction $action) {
        try {
            $action->approve($request->user(), RetailReturn::query()->findOrFail($return), direct: true);

            return back()->with('success', __('Return approved. It can now be completed.'));
        } catch (Throwable $e) {
            return back()->withErrors(['return' => UserSafeError::message($e)]);
        }
    })->whereNumber('return')->name('returns.approve');
    Route::post('returns/{return}/reject', function (Request $request, int $return, RetailReturnAction $action) {
        try {
            $validated = $request->validate(['rejection_reason' => ['required', 'string', 'max:2000']]);
            $action->reject($request->user(), RetailReturn::query()->findOrFail($return), $validated['rejection_reason']);

            return back()->with('success', __('Refund rejected with an audit reason.'));
        } catch (Throwable $e) {
            return back()->withErrors(['return' => UserSafeError::message($e)]);
        }
    })->whereNumber('return')->name('returns.reject');
    Route::post('returns/{return}/complete', function (Request $request, int $return, RetailReturnAction $action) {
        try {
            $validated = $request->validate(['idempotency_key' => ['nullable', 'string', 'max:190'], 'payment_method_id' => ['nullable', 'integer'], 'original_payment_id' => ['nullable', 'integer'], 'allocations' => ['nullable', 'array', 'max:12'], 'allocations.*.original_payment_id' => ['nullable', 'integer'], 'allocations.*.method_id' => ['nullable', 'integer'], 'allocations.*.amount' => ['required_with:allocations', 'numeric', 'gt:0'], 'allocations.*.safe_reference' => ['nullable', 'string', 'max:190']]);
            $document = RetailReturn::query()->findOrFail($return);
            $action->complete($request->user(), $document, (string) ($validated['idempotency_key'] ?? 'return-complete:'.$document->id), isset($validated['payment_method_id']) ? (int) $validated['payment_method_id'] : null, isset($validated['original_payment_id']) ? (int) $validated['original_payment_id'] : null, $validated['allocations'] ?? [], direct: true);

            return back()->with('success', __('Return completed and settlement recorded.'));
        } catch (Throwable $e) {
            return back()->withErrors(['return' => UserSafeError::message($e)]);
        }
    })->whereNumber('return')->name('returns.complete');
    Route::get('returns/{return}/print', function (Request $request, int $return, PosReturnReceiptProfile $profiles) { /** @var User $user */ $user = $request->user();
        $document = RetailReturn::query()->visibleTo($user)->whereKey($return)->firstOrFail();
        $receiptProfile = $profiles->resolve($user, $document);

        return view('pages.returns.print', ['return' => $document->load(['store.company', 'branch', 'customer', 'sourceSale', 'sourceGiftReceipt', 'lines.product', 'lines.saleLine', 'lines.returnStore', 'settlements.giftCard', 'settlements.paymentMethod']), 'receiptProfile' => $receiptProfile, 'receiptPreview' => true, 'returnToPos' => false]);
    })->whereNumber('return')->middleware('can:returns.print')->name('returns.print');

    Route::get('gift-receipts', function (Request $request) {
        /** @var User $user */ $user = $request->user();
        abort_unless($user->is_super_admin || $user->can('gift_receipts.view') || $user->can('returns_exchanges_gift_instruments.view'), 403);
        $request->validate(['sale_search' => ['nullable', 'string', 'max:100'], 'sale_date' => ['nullable', 'date_format:Y-m-d']]);
        $receipts = GiftReceipt::query()->visibleTo($user)->with(['sale', 'lines'])->withCount('printEvents')->latest('id')->paginate(20)->withQueryString();
        $query = Sale::query()->visibleTo($user)->approved();
        $sales = (clone $query)->searchSource(trim((string) $request->string('sale_search')))->with(['customer', 'branch', 'store'])
            ->when($request->filled('sale_date'), fn ($query) => $query->whereDate('approved_at', $request->string('sale_date')))
            ->latest('id')->paginate(20, ['*'], 'sales_page')->withQueryString();
        $selectedSaleId = $request->integer('sale_id');
        $selectedSale = $selectedSaleId > 0 ? (clone $query)->with('lines')->find($selectedSaleId) : null;

        return view('pages.gift-instruments.index', compact('receipts', 'sales', 'selectedSaleId', 'selectedSale'));
    })->name('gift.receipts.index');
    Route::post('gift-receipts', function (Request $request, GiftReceiptAction $action) {
        $data = $request->validate(['sale_id' => ['required', 'integer'], 'sale_line_ids' => ['nullable', 'array'], 'sale_line_ids.*' => ['integer']]);
        try {
            $receipt = $action->issue($request->user(), Sale::query()->findOrFail($data['sale_id']), (string) ($request->input('idempotency_key') ?: Str::uuid()), array_map('intval', $data['sale_line_ids'] ?? []));

            return to_route('gift.receipts.index')->with('success', __('Gift Receipt issued without prices.'))->with('issued_receipt_id', $receipt->id);
        } catch (Throwable $e) {
            return back()->withInput()->withErrors(['receipt' => UserSafeError::message($e)]);
        }
    })->name('gift.receipts.store');
    Route::get('gift-receipts/{giftReceipt}/print', function (Request $request, int $giftReceipt, GiftReceiptAction $action) {
        $receipt = GiftReceipt::query()->findOrFail($giftReceipt);
        $requestedReprint = $request->boolean('reprint');
        $event = $action->print($request->user(), $receipt, (string) ($request->query('print_key') ?: 'gift-receipt-print:'.$receipt->id.':'.($requestedReprint ? Str::uuid() : 'first')), (string) ($request->query('format') ?: 'thermal'), $request->query('reason'), $requestedReprint);

        return view('pages.gift-instruments.print', ['receipt' => $receipt->fresh(['sale', 'lines.saleLine']), 'event' => $event]);
    })->whereNumber('giftReceipt')->name('gift.receipts.print');
    Route::get('gift-receipts/validate/{reference}', function (Request $request, string $reference, GiftReceiptAction $action) {
        return response()->json($action->validate($request->user(), $reference)->only(['reference', 'status', 'sale_id']));
    })->name('gift.receipts.validate');

    Route::get('gift-cards', function (Request $request) { /** @var User $user */ $user = $request->user();
        abort_unless($user->is_super_admin || $user->can('gift_cards.view') || $user->can('returns_exchanges_gift_instruments.view'), 403);
        $cards = GiftCard::query()->visibleTo($user)->with(['holder', 'store'])->latest('id')->paginate(20)->withQueryString();
        $stores = Store::query()->visibleTo($user)->with('branch')->where('status', 'active')->where('type', 'selling')->whereHas('branch', fn ($branch) => $branch->where('status', 'active'))
            ->when(app(WorkContext::class)->branchId($user), fn ($query, $branchId) => $query->where('branch_id', $branchId))
            ->orderBy('branch_id')->orderBy('name_ar')->get();

        return view('pages.gift-instruments.cards', compact('cards', 'stores'));
    })->name('gift.cards.index');
    Route::post('gift-cards', function (Request $request, GiftCardAction $action) {
        $data = $request->validate(['amount' => ['required', 'numeric', 'gt:0'], 'store_id' => ['required', 'integer'], 'valid_until' => ['nullable', 'date']]);
        $store = Store::query()->visibleTo($request->user())->whereKey($data['store_id'])->where('status', 'active')->where('type', 'selling')->whereHas('branch', fn ($branch) => $branch->where('status', 'active'))
            ->when(app(WorkContext::class)->branchId($request->user()), fn ($query, $branchId) => $query->where('branch_id', $branchId))->firstOrFail();
        try {
            $card = $action->issue($request->user(), (string) $data['amount'], (int) $store->branch_id, (int) $store->id, 'manual', 'manual-'.$request->user()->id, (string) ($request->input('idempotency_key') ?: Str::uuid()), __('Manual issue'), null, 'EGP', isset($data['valid_until']) ? new DateTimeImmutable((string) $data['valid_until']) : null);

            return back()->with('success', str_starts_with(app()->getLocale(), 'ar') ? 'تم إنشاء بطاقة الهدايا '.$card->identifier.' وهي بانتظار البيع من POS.' : 'Gift Card '.$card->identifier.' created and awaiting POS sale.');
        } catch (Throwable $e) {
            return back()->withInput()->withErrors(['card' => UserSafeError::message($e)]);
        }
    })->name('gift.cards.store');
    Route::post('gift-cards/{card}/void', function (Request $request, int $card, GiftCardAction $action) {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        try {
            $action->void($request->user(), GiftCard::query()->findOrFail($card), $data['reason'], (string) ($request->input('idempotency_key') ?: Str::uuid()));

            return back()->with('success', __('Gift Card voided.'));
        } catch (Throwable $e) {
            return back()->withErrors(['card' => UserSafeError::message($e)]);
        }
    })->whereNumber('card')->name('gift.cards.void');
    Route::get('gift-cards/{card}', function (Request $request, int $card) {
        /** @var User $user */ $user = $request->user();
        abort_unless($user->is_super_admin || $user->can('gift_cards.view') || $user->can('returns_exchanges_gift_instruments.view'), 403);
        $document = GiftCard::query()->visibleTo($user)->with(['holder', 'store', 'issuer'])->whereKey($card)->firstOrFail();
        $ledger = $document->ledger()->with('creator')->latest('id')->paginate(20)->withQueryString();

        return view('pages.gift-instruments.show', compact('document', 'ledger'));
    })->whereNumber('card')->name('gift.cards.show');
    Route::get('gift-cards/{card}/print', function (Request $request, int $card, GiftCardAction $action) {
        $document = GiftCard::query()->findOrFail($card);
        $event = $action->print($request->user(), $document, (string) ($request->query('print_key') ?: 'gift-card-print:'.$document->id.':'.($request->query('reprint') ? Str::uuid() : 'first')), (string) ($request->query('format') ?: 'thermal'), $request->query('reason'));

        return view('pages.gift-instruments.card-print', ['card' => $document->fresh(), 'event' => $event]);
    })->whereNumber('card')->name('gift.cards.print');
});
