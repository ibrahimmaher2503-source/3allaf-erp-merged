<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\Customer\Actions\CollectPosChangeAsDebtPaymentAction;
use App\Modules\Customer\Models\Customer;
use App\Modules\Customer\Models\CustomerGroup;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Actions\StoreAttachment;
use App\Modules\Platform\Data\AttachmentSourceReference;
use App\Modules\Platform\Models\City;
use App\Modules\Platform\Models\Governorate;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Platform\Support\PaymentMethodSemantics;
use App\Modules\Retail\Actions\CompletePosOpenOrderAction;
use App\Modules\Retail\Actions\PosCartAction;
use App\Modules\Retail\Models\GiftCard;
use App\Modules\Retail\Models\GiftCardPosSale;
use App\Modules\Retail\Models\Sale;
use App\Modules\Retail\Support\InvoiceDeliveryService;
use App\Modules\Retail\Support\PaymentReferenceGuard;
use App\Modules\Retail\Support\PosCartSnapshot;
use App\Modules\Retail\Support\PosContextResolver;
use App\Modules\Retail\Support\PosOpenOrderManager;
use App\Modules\Retail\Support\PosReceiptProfile;
use App\Support\UserSafeError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/*
| Hotfix16 routes are registered before the preserved Hotfix15 compatibility
| handlers. Existing named URLs remain stable; matching requests use these
| durable open-order handlers first.
*/

Route::get('pos', function (Request $request, PosContextResolver $contexts, PosOpenOrderManager $orders, PosCartSnapshot $snapshots) {
    /** @var User $user */
    $user = $request->user();
    abort_unless($user->can('pos_sales.view'), 403);
    $context = $contexts->resolve($user);
    $store = $context->store;
    $shift = $context->shift;
    $completedSaleId = $request->session()->get('pos.completed_sale_id');
    $activeOrder = $orders->active($request, $user, $context, ! is_numeric($completedSaleId));
    if ($activeOrder !== null) {
        $orders->hydrateSession($request, $activeOrder);
        $activeOrder->load(['customer', 'paymentDrafts.paymentMethod']);
    }

    $snapshot = $snapshots->build($context);
    $orders->updateTotals($activeOrder, $snapshot['preview'] ?? null);
    $openOrders = $orders->orders($user, $context);
    $selectedCustomer = $activeOrder?->customer;
    $customerSearchResults = collect();
    $customerQuery = trim((string) $request->query('customer_q', ''));
    $lookup = in_array($request->query('lookup'), ['products', 'customers', 'invoices'], true)
        ? $request->query('lookup')
        : ($customerQuery !== '' ? 'customers' : 'products');
    if ($store !== null && $user->can('customers.view')) {
        if ($lookup === 'customers' && $customerQuery !== '') {
            $escaped = addcslashes($customerQuery, '%_\\');
            $prefix = $escaped.'%';
            $digits = preg_replace('/[^0-9]+/', '', $customerQuery) ?: '';
            $customerId = preg_match('/^CUS-(\d{7,})$/i', $customerQuery, $matches) === 1 ? ltrim($matches[1], '0') : null;
            $customerSearchResults = Customer::query()
                ->visibleFrom($user, (int) $store->branch_id, (int) $store->id)
                ->where('status', 'active')
                ->where(function ($query) use ($prefix, $digits, $customerId): void {
                    $query->where('name_ar', 'like', $prefix)
                        ->orWhere('name_en', 'like', $prefix)
                        ->orWhere('public_id', 'like', $prefix)
                        ->orWhere('email', 'like', $prefix);
                    if ($customerId !== null && $customerId !== '') {
                        $query->orWhere('id', $customerId);
                    }
                    if ($digits !== '') {
                        $query->orWhere('phone_normalized', 'like', $digits.'%')
                            ->orWhere('secondary_phone_normalized', 'like', $digits.'%');
                    }
                })
                ->orderByRaw('CASE WHEN phone_normalized = ? OR public_id = ? THEN 0 ELSE 1 END', [$digits, $customerQuery])
                ->orderBy(app()->getLocale() === 'ar' ? 'name_ar' : 'name_en')
                ->limit(12)
                ->get(['id', 'public_id', 'name_ar', 'name_en', 'phone_display', 'email']);
        }
    }

    $invoiceQuery = trim((string) $request->query('invoice_q', ''));
    $invoiceResults = collect();
    if ($lookup === 'invoices' && $invoiceQuery !== '') {
        $invoiceResults = Sale::query()->visibleTo($user)->approved()
            ->where('document_number', 'like', addcslashes($invoiceQuery, '%_\\').'%')
            ->with(['customer', 'branch', 'store', 'lines.product', 'retailReturns'])
            ->withCount('retailReturns')
            ->latest('approved_at')->limit(8)->get();
    }
    $customerGroups = $store && $user->can('customers.create') ? CustomerGroup::query()->forCompany((int) $store->company_id)->active()->orderBy('sort_order')->get(['id', 'name_ar', 'name_en']) : collect();

    $completedSale = null;
    if (is_numeric($completedSaleId)) {
        $completedSale = Sale::query()->visibleTo($user)->whereKey((int) $completedSaleId)->whereIn('status', ['approved', 'gift_card_sold'])->first();
    }

    return view('pages.pos.index', [
        'context' => $context,
        'store' => $store,
        'shift' => $shift,
        'activeOrder' => $activeOrder?->fresh(['customer']),
        'openOrders' => $openOrders,
        'selectedCustomer' => $selectedCustomer,
        'customerSearchResults' => $customerSearchResults,
        'customerQuery' => $customerQuery,
        'lookup' => $lookup,
        'invoiceQuery' => $invoiceQuery,
        'invoiceResults' => $invoiceResults,
        'customerGroups' => $customerGroups,
        'previewError' => $snapshot['error'] ?? null,
        'completedSale' => $completedSale,
    ]);
})->middleware('can:pos_sales.view')->name('pos');

Route::get('pos/customers/search', function (Request $request, PosContextResolver $contexts) {
    /** @var User $user */
    $user = $request->user();
    abort_unless($user->can('pos_sales.view') && $user->can('customers.view'), 403);
    $context = $contexts->resolve($user);
    abort_unless($context->isReady() && $context->store !== null, 403);
    $term = trim((string) $request->query('q', ''));
    $baseQuery = Customer::query()
        ->visibleFrom($user, (int) $context->store->branch_id, (int) $context->store->id)
        ->where('status', 'active');

    if ($term === '') {
        $customers = (clone $baseQuery)
            ->orderByDesc('updated_at')
            ->orderBy('name_ar')
            ->limit(12)
            ->get(['id', 'name_ar', 'name_en', 'phone_display', 'customer_type']);

        return response()->json(['data' => $customers->map(fn (Customer $customer): array => [
            'id' => $customer->id,
            'name' => str_starts_with(app()->getLocale(), 'ar') ? ($customer->name_ar ?: $customer->name_en) : ($customer->name_en ?: $customer->name_ar),
            'phone' => $customer->phone_display,
            'code' => $customer->customer_code,
            'is_credit' => in_array($customer->customer_type, ['credit', 'both'], true),
        ])->values()]);
    }

    $term = mb_substr($term, 0, 100);
    $normalized = strtr($term, [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا',
        'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي',
    ]);
    $normalized = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $normalized) ?? $normalized;
    $normalized = trim(preg_replace('/\s+/u', ' ', $normalized) ?? $normalized);
    $tokens = $normalized === ''
        ? []
        : array_slice(array_values(array_filter(explode(' ', $normalized), static fn (string $t): bool => $t !== '')), 0, 5);
    $normalizedNameSql = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(customers.name_ar, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ى', 'ي'), 'ة', 'ه'), 'ؤ', 'و'), 'ئ', 'ي')";

    $escaped = addcslashes($term, '%_\\');
    $digits = preg_replace('/[^0-9]+/', '', $normalized) ?: '';
    $customerId = preg_match('/^CUS-(\d{1,})$/i', $normalized, $matches) === 1 ? ltrim($matches[1], '0') : null;
    $customers = $baseQuery->where(function ($query) use ($escaped, $digits, $customerId, $normalized, $tokens, $normalizedNameSql): void {
        $query->where('name_ar', 'like', '%'.$escaped.'%')
            ->orWhere('name_en', 'like', '%'.$escaped.'%')
            ->orWhere('public_id', 'like', $escaped.'%')
            ->orWhere('email', 'like', $escaped.'%');
        if ($normalized !== '') {
            $query->orWhereRaw($normalizedNameSql.' LIKE ?', ['%'.addcslashes($normalized, '%_\\').'%']);
        }
        if (count($tokens) > 1) {
            $query->orWhere(function ($allTokens) use ($normalizedNameSql, $tokens): void {
                foreach ($tokens as $token) {
                    $allTokens->whereRaw($normalizedNameSql.' LIKE ?', ['%'.addcslashes($token, '%_\\').'%']);
                }
            });
        }
        if ($customerId !== null && $customerId !== '') {
            $query->orWhere('id', $customerId);
        }
        if ($digits !== '') {
            $query->orWhere('phone_normalized', 'like', '%'.$digits.'%')
                ->orWhere('secondary_phone_normalized', 'like', '%'.$digits.'%')
                ->orWhere('phone_display', 'like', '%'.$digits.'%');
        }
    })->orderBy('name_ar')->limit(12)->get(['id', 'name_ar', 'name_en', 'phone_display', 'customer_type']);

    return response()->json(['data' => $customers->map(fn (Customer $customer): array => [
        'id' => $customer->id,
        'name' => str_starts_with(app()->getLocale(), 'ar') ? ($customer->name_ar ?: $customer->name_en) : ($customer->name_en ?: $customer->name_ar),
        'phone' => $customer->phone_display,
        'code' => $customer->customer_code,
        'is_credit' => in_array($customer->customer_type, ['credit', 'both'], true),
    ])->values()]);
})->middleware(['can:pos_sales.view', 'can:customers.view'])->name('pos.customers.search');

Route::post('pos/orders', function (Request $request, PosContextResolver $contexts, PosOpenOrderManager $orders) {
    $data = $request->validate(['creation_token' => ['required', 'uuid']]);
    /** @var User $user */
    $user = $request->user();
    try {
        $context = $contexts->resolve($user);
        $order = $orders->create($user, $context, $data['creation_token']);
        $orders->switch($request, $user, $context, $order->uuid);
        $request->session()->forget('pos.completed_sale_id');

        return to_route('pos')->with('success', __('A clean order was created and activated.'));
    } catch (Throwable $exception) {
        return back()->withErrors(['order' => UserSafeError::message($exception)]);
    }
})->middleware('can:pos_sales.create')->name('pos.orders.store');

Route::post('pos/orders/switch', function (Request $request, PosContextResolver $contexts, PosOpenOrderManager $orders) {
    /** @var User $user */
    $user = $request->user();
    $data = $request->validate(['open_order_uuid' => ['required', 'uuid']]);
    try {
        $orders->switch($request, $user, $contexts->resolve($user), $data['open_order_uuid']);
        $request->session()->forget('pos.completed_sale_id');

        return to_route('pos');
    } catch (Throwable $exception) {
        return back()->withErrors(['order' => UserSafeError::message($exception)]);
    }
})->middleware('can:pos_sales.create')->name('pos.orders.switch');

Route::post('pos/orders/cancel', function (Request $request, PosContextResolver $contexts, PosOpenOrderManager $orders) {
    /** @var User $user */
    $user = $request->user();
    $data = $request->validate(['open_order_uuid' => ['required', 'uuid'], 'reason' => ['nullable', 'string', 'max:500']]);
    try {
        $orders->cancel($request, $user, $contexts->resolve($user), $data['open_order_uuid'], $data['reason'] ?? null);

        return to_route('pos')->with('success', __('The open order was cancelled without posting a sale.'));
    } catch (Throwable $exception) {
        return back()->withErrors(['order' => UserSafeError::message($exception)]);
    }
})->middleware('can:pos_sales.create')->name('pos.orders.cancel');

Route::post('pos/cart/add', function (Request $request, PosCartAction $cart) {
    $data = $request->validate(['product_id' => ['required', 'integer'], 'quantity' => ['required', 'integer', 'min:1', 'max:999999']]);
    try {
        $cart->add($request, $request->user(), (int) $data['product_id'], (string) $data['quantity']);

        return back()->with('success', __('Product added to the active order.'));
    } catch (Throwable $exception) {
        return back()->withErrors(['cart' => UserSafeError::message($exception)]);
    }
})->middleware('can:pos_sales.create')->name('pos.cart.add');

Route::post('pos/cart/remove', function (Request $request, PosCartAction $cart) {
    $data = $request->validate(['product_id' => ['required', 'integer']]);
    try {
        $cart->remove($request, $request->user(), (int) $data['product_id']);

        return back();
    } catch (Throwable $exception) {
        return back()->withErrors(['cart' => UserSafeError::message($exception)]);
    }
})->middleware('can:pos_sales.create')->name('pos.cart.remove');

Route::post('pos/cart/quantity', function (Request $request, PosCartAction $cart) {
    $data = $request->validate(['product_id' => ['required', 'integer'], 'quantity' => ['required', 'integer', 'min:1', 'max:999999']]);
    try {
        $cart->quantity($request, $request->user(), (int) $data['product_id'], (string) $data['quantity']);

        return back();
    } catch (Throwable $exception) {
        return back()->withErrors(['cart' => UserSafeError::message($exception)]);
    }
})->middleware('can:pos_sales.create')->name('pos.cart.quantity');

Route::post('pos/cart/clear', function (Request $request, PosCartAction $cart) {
    try {
        $cart->clear($request, $request->user());

        return back();
    } catch (Throwable $exception) {
        return back()->withErrors(['cart' => UserSafeError::message($exception)]);
    }
})->middleware('can:pos_sales.create')->name('pos.cart.clear');

Route::post('pos/suspend', function (Request $request, CompletePosOpenOrderAction $sales, PosContextResolver $contexts, PosOpenOrderManager $orders) {
    /** @var User $user */
    $user = $request->user();
    try {
        $context = $contexts->resolve($user);
        $order = $orders->active($request, $user, $context, false);
        if ($order === null || $context->store === null) {
            throw new InvalidArgumentException(__('The active order is unavailable.'));
        }
        $orders->hydrateSession($request, $order);
        $sale = $sales->execute($user, $context, $order, [], true);
        $request->session()->forget([PosOpenOrderManager::SESSION_KEY, 'pos.cart', 'pos.checkout_token', 'pos.tax_applicable', 'pos.customer_id']);

        return to_route('pos')->with('success', __('Sale suspended. Resume code: :code', ['code' => $sale->suspendedSale?->resume_code]));
    } catch (Throwable $exception) {
        return back()->withErrors(['cart' => UserSafeError::message($exception)]);
    }
})->middleware('can:pos_sales.create')->name('pos.suspend');

Route::post('pos/checkout', function (Request $request, CompletePosOpenOrderAction $sales, PosContextResolver $contexts, PosOpenOrderManager $orders) {
    /** @var User $user */
    $user = $request->user();
    $validated = $request->validate([
        'checkout_token' => ['required', 'uuid'],
        'open_order_uuid' => ['required', 'uuid'],
        'payment_mode' => ['required', 'in:cash,card,split,other,credit'],
        'tax_applicable' => ['nullable', 'boolean'],
        'notes' => ['nullable', 'string', 'max:1000'],
        'payments' => ['sometimes', 'array', 'max:12'],
        'payments.*.method_id' => ['required', 'integer', 'distinct:strict'],
        'payments.*.cash_account_id' => ['nullable', 'integer'],
        'payments.*.amount' => ['nullable', 'regex:/^\d+(?:\.\d{1,2})?$/'],
        'payments.*.tendered' => ['nullable', 'regex:/^\d+(?:\.\d{1,2})?$/'],
        'payments.*.evidence_reference' => ['nullable', 'string', 'max:190'],
        'payments.*.evidence' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:'.((int) config('attachments.limits.payment_evidence') / 1024)],
        'payments.*.gift_card_identifier' => ['nullable', 'string', 'max:100'],
        'apply_change_to_debt' => ['nullable', 'boolean'],
    ]);

    try {
        $context = $contexts->resolve($user);
        if (! $context->isReady() || $context->store === null) {
            throw new InvalidArgumentException($context->disabledReason ?? __('The POS context is no longer active.'));
        }
        $order = $orders->findScoped($user, $context, $validated['open_order_uuid']);
        if ($order === null && ($completedOrder = $orders->completedCheckout($user, $context, $validated['open_order_uuid'], $validated['checkout_token'])) !== null) {
            $completedSale = Sale::query()->visibleTo($user)->whereIn('status', ['approved', 'gift_card_sold'])
                ->whereKey($completedOrder->completed_sale_id)
                ->whereIn('idempotency_key', ['CHECKOUT:'.$user->id.':'.$validated['checkout_token'], 'GIFT-CARD-POS:'.$validated['checkout_token']])
                ->first();
            if ($completedSale !== null) {
                $request->session()->forget([PosOpenOrderManager::SESSION_KEY, 'pos.cart', 'pos.checkout_token', 'pos.tax_applicable', 'pos.customer_id', 'pos.gift_card_sale']);
                $request->session()->flash('pos.completed_sale_id', $completedSale->id);

                return to_route('pos')->with('success', __('Sale completed successfully'));
            }
        }
        if ($order === null || ! hash_equals((string) $order->checkout_token, (string) $validated['checkout_token'])) {
            throw new InvalidArgumentException(__('This checkout draft is stale or belongs to another POS context. Reload the active order.'));
        }
        $orders->hydrateSession($request, $order);
        $customer = $order->customer_id ? Customer::query()->visibleFrom($user, $order->branch_id, $order->store_id)->whereKey($order->customer_id)->where('status', 'active')->first() : null;
        if ($order->customer_id !== null && $customer === null) {
            throw new InvalidArgumentException(__('The selected customer is no longer available for this outlet. Choose another customer or use walk-in.'));
        }
        $payments = array_values($validated['payments'] ?? []);
        if (($validated['payment_mode'] === 'credit') !== ($payments === [])
            || ($validated['payment_mode'] === 'credit' && ($customer === null || ! in_array($customer->customer_type, ['credit', 'both'], true)))) {
            throw new InvalidArgumentException(__('An active credit customer and no payment portions are required for a credit checkout.'));
        }

        $orders->savePaymentDraft(
            $request, $user, $context, $validated['payment_mode'], $validated['notes'] ?? null,
            array_map(static fn (array $payment): array => [
                'method_id' => $payment['method_id'],
                'cash_account_id' => $payment['cash_account_id'] ?? null,
                'amount' => $payment['amount'] ?? null,
                'tendered' => $payment['tendered'] ?? null,
                'evidence_reference' => $payment['evidence_reference'] ?? null,
                'gift_card_identifier' => $payment['gift_card_identifier'] ?? null,
            ], $payments),
        );
        $tenders = [];
        $cashCount = 0;
        foreach ($payments as $index => $payment) {
            $method = PaymentMethod::query()->whereKey((int) $payment['method_id'])->where('status', 'active')->first();
            if ($method === null) {
                throw new InvalidArgumentException(__('One selected payment method is no longer active.'));
            }
            if ($method->isCash()) {
                $cashCount++;
                if (! isset($payment['tendered']) || trim((string) $payment['tendered']) === '') {
                    throw new InvalidArgumentException(__('Enter the cash received or choose the exact amount.'));
                }
            } elseif (! isset($payment['amount']) || bccomp((string) $payment['amount'], '0', 2) <= 0) {
                throw new InvalidArgumentException(__('Every card or electronic portion must be greater than zero.'));
            }

            $reference = PaymentReferenceGuard::normalize($payment['evidence_reference'] ?? null);
            $attachmentId = null;
            if ($request->hasFile("payments.{$index}.evidence")) {
                abort_unless($user->can('pos_sales.payment_evidence_upload'), 403);
                $attachment = app(StoreAttachment::class)->execute(
                    $request->file("payments.{$index}.evidence"),
                    'payment_evidence',
                    new AttachmentSourceReference(branchId: (int) $order->branch_id, storeId: (int) $order->store_id, visibility: 'private'),
                );
                $attachmentId = $attachment->id;
            }

            $giftCard = null;
            if ((string) $method->type === 'gift_card') {
                abort_unless($user->can('gift_cards.redeem'), 403);
                $identifier = trim((string) ($payment['gift_card_identifier'] ?? ''));
                $giftCard = GiftCard::query()->visibleTo($user)->where('identifier', $identifier)
                    ->where('branch_id', $order->branch_id)->where('store_id', $order->store_id)
                    ->whereIn('status', ['active', 'partially_used'])->first();
                if ($giftCard === null) {
                    throw new InvalidArgumentException(__('The Gift Card is not active in this sale context.'));
                }
            }

            $cashAccountId = filled($payment['cash_account_id'] ?? null) ? (int) $payment['cash_account_id'] : null;
            $requiredAccountType = PaymentMethodSemantics::requiredCashAccountType((string) $method->type);
            if ($requiredAccountType !== null) {
                $companyCurrency = strtoupper(trim((string) ($context->store->company?->currency_code ?? $context->shift?->currency_code ?? 'EGP')));
                $validAccount = $cashAccountId !== null && $cashAccountId > 0
                    ? CashAccount::query()
                        ->whereKey($cashAccountId)
                        ->where('company_id', (int) $context->store->company_id)
                        ->where('type', $requiredAccountType)
                        ->where('status', 'active')
                        ->whereRaw('UPPER(currency_code) = ?', [$companyCurrency])
                        ->exists()
                    : false;
                if (! $validAccount) {
                    throw new InvalidArgumentException(
                        $requiredAccountType === 'bank'
                            ? (str_starts_with(app()->getLocale(), 'ar') ? 'اختر حسابًا بنكيًا نشطًا يطابق الشركة والعملة أولاً.' : __('Select an active bank account for this company and currency first.'))
                            : (str_starts_with(app()->getLocale(), 'ar') ? 'اختر محفظة إلكترونية نشطة تطابق الشركة والعملة أولاً.' : __('Select an active electronic wallet for this company and currency first.'))
                    );
                }
            } else {
                $cashAccountId = null;
            }

            $tenders[] = [
                'method' => $method,
                'cash_account_id' => $cashAccountId,
                'amount' => (string) ($payment['amount'] ?? '0.00'),
                'tendered' => isset($payment['tendered']) ? (string) $payment['tendered'] : null,
                'evidence_reference' => $reference,
                'evidence_attachment_id' => $attachmentId,
                'gift_card' => $giftCard,
            ];
        }
        if ($cashCount > 1 || ($validated['payment_mode'] === 'cash' && ($cashCount !== 1 || count($tenders) !== 1)) || ($validated['payment_mode'] === 'card' && $cashCount !== 0) || ($validated['payment_mode'] === 'split' && count($tenders) < 2)) {
            throw new InvalidArgumentException(__('The selected payment portions do not match the checkout mode.'));
        }

        $pendingCard = $request->session()->get('pos.gift_card_sale');
        if (is_array($pendingCard)) {
            if ((string) ($pendingCard['open_order_uuid'] ?? '') !== (string) $order->uuid
                || (int) ($pendingCard['user_id'] ?? 0) !== (int) $user->id
                || (int) ($pendingCard['store_id'] ?? 0) !== (int) $context->store->id
                || (int) ($pendingCard['shift_id'] ?? 0) !== (int) $context->shift?->id
                || $request->session()->get('pos.cart', []) !== []) {
                throw new InvalidArgumentException(__('Rescan the unsold Gift Card in the active empty order.'));
            }
            $card = GiftCard::query()->visibleTo($user)->where('identifier', (string) ($pendingCard['identifier'] ?? ''))->where('status', 'unsold')->first();
            if ($card === null) {
                throw new InvalidArgumentException(__('This Gift Card has already been sold or is unavailable.'));
            }
            $sale = $sales->executeGiftCard($user, $context, $order, $card, $tenders);
        } else {
            $sale = $sales->execute($user, $context, $order, $tenders, false, $validated['notes'] ?? null);
        }

        // Owner-approved: keep the cash change as payment of the customer's old debt (oldest first).
        // The sale is already posted; a failure here leaves the change as change and only warns.
        if (($validated['apply_change_to_debt'] ?? false) && $sale->customer_id !== null) {
            try {
                $kept = app(CollectPosChangeAsDebtPaymentAction::class)->execute($user, $sale);
                if ($kept !== null) {
                    $request->session()->flash('pos.change_kept_as_debt', (string) $kept->amount);
                }
            } catch (Throwable $collectException) {
                Log::error('POS change could not be kept as debt payment.', ['sale_id' => $sale->id, 'exception' => $collectException::class]);
                $request->session()->flash('pos.invoice_delivery_warning', __('The sale is complete, but the change could not be applied to the old debt. Give the change to the customer.'));
            }
        }

        try {
            $delivery = app(InvoiceDeliveryService::class)->deliver($sale);
            if ($delivery === 'email_failed') {
                $request->session()->flash('pos.invoice_delivery_warning', __('The sale is complete, but the invoice email could not be delivered. Print the receipt instead.'));
            }
        } catch (Throwable $deliveryException) {
            Log::error('POS invoice delivery failed after completed sale.', [
                'sale_id' => $sale->id, 'exception' => $deliveryException::class,
            ]);
            $request->session()->flash('pos.invoice_delivery_warning', __('The sale is complete, but the invoice email could not be delivered. Print the receipt instead.'));
        }

        $request->session()->forget([PosOpenOrderManager::SESSION_KEY, 'pos.cart', 'pos.checkout_token', 'pos.tax_applicable', 'pos.customer_id', 'pos.gift_card_sale']);
        $request->session()->flash('pos.completed_sale_id', $sale->id);

        return to_route('pos')->with('success', __('Sale completed successfully'));
    } catch (Throwable $exception) {
        return back()->withInput()->withErrors(['payments' => UserSafeError::message($exception)]);
    }
})->middleware('can:pos_sales.create')->name('pos.checkout');

Route::get('pos/sales/{sale}/receipt', function (Request $request, Sale $sale, PosReceiptProfile $profiles) {
    /** @var User $user */
    $user = $request->user();
    $profile = $profiles->resolve($user, $sale);
    $sale->load(['store.company', 'branch', 'cashier', 'customer', 'lines', 'charges', 'payments.paymentMethod', 'payments.cashAccount']);
    $giftCardSale = $sale->status === 'gift_card_sold'
        ? GiftCardPosSale::query()->with('giftCard')->where('sale_id', $sale->id)->first()
        : null;
    app(RecordAuditEvent::class)->execute(
        category: 'retail', event: 'sale_receipt_previewed', source: $sale,
        branchId: (int) $sale->branch_id, storeId: (int) $sale->store_id,
        metadata: ['format' => $profile['format'], 'paper_size' => $profile['paper_size'], 'printer_id' => $profile['printer']?->id, 'browser_fallback' => $profile['browser_fallback']],
    );

    return view($profile['format'] === 'thermal' ? 'pages.sales.thermal' : 'pages.sales.print', [
        'sale' => $sale,
        'giftCardSale' => $giftCardSale,
        'receiptProfile' => $profile,
        'receiptPreview' => true,
    ]);
})->middleware('can:pos_sales.print')->name('pos.receipt.preview');
