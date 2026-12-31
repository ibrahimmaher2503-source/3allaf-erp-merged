<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Customer\Actions\CreateCustomerAction;
use App\Modules\Customer\Actions\PostCustomerAccountAdjustmentAction;
use App\Modules\Customer\Models\Customer;
use App\Modules\Customer\Support\PhoneNormalizer;
use App\Modules\Retail\Support\PosContextResolver;
use App\Modules\Retail\Support\PosOpenOrderManager;
use App\Support\UserSafeError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::post('pos/customer/select', function (Request $request, PosContextResolver $contexts, PosOpenOrderManager $orders) {
    /** @var User $user */
    $user = $request->user();
    abort_unless($user->can('pos_sales.create') && $user->can('customers.view'), 403);
    $validated = $request->validate(['customer_id' => ['required', 'integer']]);
    try {
        $context = $contexts->resolve($user);
        if (! $context->isReady() || $context->store === null) {
            throw new InvalidArgumentException($context->disabledReason ?? __('The active order is unavailable.'));
        }
        $customer = Customer::query()->visibleFrom($user, (int) $context->store->branch_id, (int) $context->store->id)
            ->whereKey($validated['customer_id'])->where('status', 'active')->first();
        if ($customer === null) {
            throw new InvalidArgumentException(__('The selected customer is not available in this POS context.'));
        }
        $orders->setCustomer($request, $user, $context, $customer);

        return back()->with('success', __('تم ربط العميل وإعادة احتساب أسعار البنود غير المعتمدة وفق سياسة تسعيره.'));
    } catch (Throwable $exception) {
        return back()->withErrors(['customer' => UserSafeError::message($exception)]);
    }
})->middleware(['can:pos_sales.create', 'can:customers.view'])->name('pos.customer.select');

Route::post('pos/customer/clear', function (Request $request, PosContextResolver $contexts, PosOpenOrderManager $orders) {
    /** @var User $user */
    $user = $request->user();
    try {
        $orders->setCustomer($request, $user, $contexts->resolve($user), null);

        return back()->with('success', __('تم إلغاء العميل وإعادة الأسعار إلى قائمة القطاعي الافتراضية.'));
    } catch (Throwable $exception) {
        return back()->withErrors(['customer' => UserSafeError::message($exception)]);
    }
})->middleware('can:pos_sales.create')->name('pos.customer.clear');

Route::post('pos/customer/create', function (Request $request, CreateCustomerAction $customers, PosContextResolver $contexts, PosOpenOrderManager $orders) {
    /** @var User $user */
    $user = $request->user();
    abort_unless($user->can('pos_sales.create') && $user->can('customers.create'), 403);
    $validated = $request->validate([
        'idempotency_key' => ['required', 'uuid'],
        'phone' => ['required_without:secondary_phone', 'nullable', 'string', 'max:64', PhoneNormalizer::validationRule()],
        'first_name_ar' => ['required', 'string', 'max:190'],
        'last_name_ar' => ['required', 'string', 'max:190'],
        'first_name_en' => ['nullable', 'string', 'max:190'],
        'last_name_en' => ['nullable', 'string', 'max:190'],
        'email' => ['nullable', 'email', 'max:190'],
        'invoice_delivery_method' => ['nullable', 'in:print,email'],
        'secondary_phone' => ['nullable', 'string', 'max:64', PhoneNormalizer::validationRule()],
        'address_ar' => ['nullable', 'string', 'max:4000'],
        'address_en' => ['nullable', 'string', 'max:4000'],
        'customer_group_id' => ['nullable', 'integer'],
        'governorate_id' => ['nullable', 'integer'],
        'city_id' => ['nullable', 'integer'],
        'opening_debt' => ['nullable', 'decimal:0,4', 'gt:0'],
        'opening_debt_note' => ['nullable', 'string', 'max:500'],
    ]);
    if (blank($validated['phone'] ?? null) && filled($validated['secondary_phone'] ?? null)) {
        $validated['phone'] = $validated['secondary_phone'];
        $validated['secondary_phone'] = null;
    }
    $openingDebt = filled($validated['opening_debt'] ?? null) ? (string) $validated['opening_debt'] : null;
    abort_if($openingDebt !== null && ! $user->can('customers.sensitive'), 403);
    unset($validated['opening_debt'], $validated['opening_debt_note']);
    try {
        $context = $contexts->resolve($user);
        if (! $context->isReady() || $context->store === null) {
            throw new InvalidArgumentException($context->disabledReason ?? __('The active order is unavailable.'));
        }
        $customer = DB::transaction(function () use ($customers, $user, $context, $validated, $openingDebt, $request): Customer {
            $customer = $customers->execute($user, $context->store, $validated, cityOptional: true, allowWithoutConsent: true);
            if ($openingDebt !== null) {
                $note = trim((string) $request->input('opening_debt_note', ''));
                app(PostCustomerAccountAdjustmentAction::class)->execute($user, $customer, $openingDebt, __('Previous debt entered when adding the customer from POS').($note !== '' ? ': '.$note : ''), 'pos-opening-debt:'.$validated['idempotency_key'], now()->toDateString());
            }

            return $customer;
        }, 5);
        $orders->setCustomer($request, $user, $context, $customer);

        return back()->with('success', __('Customer created and attached only to the active order.'))->with('pos_customer_code', $customer->customer_code);
    } catch (Throwable $exception) {
        $message = UserSafeError::message($exception);
        if (str_starts_with(app()->getLocale(), 'ar') && preg_match('/[A-Za-z]{3,}/u', $message) === 1) {
            $message = __('Customer creation could not be completed. Check the entered details and try again.');
        }

        return back()->withInput()->withErrors(['customer' => $message]);
    }
})->middleware(['can:pos_sales.create', 'can:customers.create'])->name('pos.customer.create');
