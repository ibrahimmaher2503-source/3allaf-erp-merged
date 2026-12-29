<?php

declare(strict_types=1);

namespace App\Livewire\Pos;

use App\Models\User;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\Customer\Support\CustomerBalance;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\PaymentMethod;
use App\Modules\Platform\Support\PaymentMethodSemantics;
use App\Modules\Retail\Exceptions\PosFinancialConfigurationException;
use App\Modules\Retail\Models\GiftCard;
use App\Modules\Retail\Services\PosCalculationService;
use App\Modules\Retail\Support\PosCartSnapshot;
use App\Modules\Retail\Support\PosContextResolver;
use App\Modules\Retail\Support\PosOpenOrderManager;
use App\Support\UserSafeError;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Component;

final class CheckoutPanel extends Component
{
    public string $mode = 'cash';

    /** @var array<int, array<string, mixed>> */
    public array $paymentLines = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    public array $savedModeLines = [];

    public string $notes = '';

    public int $cartRevision = 0;

    public bool $paymentDialogOpen = false;

    public string $giftCardScan = '';

    /** @var array<string, string> */
    public array $giftCardPreview = [];

    /** @var array<string, string> */
    public array $giftCardSalePreview = [];

    public function mount(PosOpenOrderManager $orders, PosContextResolver $contexts): void
    {
        Gate::authorize('pos_sales.view');
        /** @var User $user */
        $user = auth()->user();
        $context = $contexts->resolve($user);
        $order = $orders->active(request(), $user, $context, ! is_numeric(request()->session()->get('pos.completed_sale_id')));
        $pendingCard = request()->session()->get('pos.gift_card_sale');
        if (is_array($pendingCard) && $context->isReady() && $context->store !== null && $context->shift !== null
            && (int) ($pendingCard['user_id'] ?? 0) === (int) $user->id
            && (int) ($pendingCard['store_id'] ?? 0) === (int) $context->store->id
            && (int) ($pendingCard['shift_id'] ?? 0) === (int) $context->shift->id
            && (string) ($pendingCard['open_order_uuid'] ?? '') === (string) $order?->uuid) {
            $card = GiftCard::query()->visibleTo($user)->where('identifier', $pendingCard['identifier'] ?? '')->where('status', 'unsold')->first();
            if ($card !== null) {
                $this->giftCardSalePreview = ['identifier' => $card->identifier, 'face_value' => (string) $card->issued_value, 'status' => 'unsold'];
            } else {
                request()->session()->forget('pos.gift_card_sale');
            }
        } elseif (is_array($pendingCard)) {
            request()->session()->forget('pos.gift_card_sale');
        }
        if ($order === null) {
            return;
        }
        $this->mode = in_array($order->payment_mode, ['cash', 'card', 'split', 'other', 'credit'], true) ? $order->payment_mode : 'cash';
        $this->notes = (string) $order->notes;
        $this->paymentLines = $order->paymentDrafts()->orderBy('line_position')->get()->map(fn ($line): array => [
            'method_id' => $line->payment_method_id === null ? '' : (string) $line->payment_method_id,
            'cash_account_id' => $line->cash_account_id === null ? '' : (string) $line->cash_account_id,
            'amount' => (string) ($line->amount ?? ''),
            'tendered' => (string) ($line->tendered_amount ?? ''),
            'evidence_reference' => (string) ($line->safe_reference ?? ''),
            'gift_card_identifier' => (string) ($line->gift_card_identifier ?? ''),
        ])->values()->all();
        if ($this->paymentLines === []) {
            $this->prepareMode($this->mode);
        }
        $this->savedModeLines[$this->mode] = $this->paymentLines;
    }

    #[On('pos-cart-updated')]
    #[On('pos-product-added')]
    public function refreshCheckout(): void
    {
        $this->cartRevision++;

        if ($this->giftCardSalePreview !== [] && (request()->session()->get('pos.cart', []) !== [] || ! is_array(request()->session()->get('pos.gift_card_sale')))) {
            $this->giftCardSalePreview = [];
            request()->session()->forget('pos.gift_card_sale');
        }
    }

    #[On('pos-gift-card-scanned')]
    public function scanGiftCard(?string $identifier = null): void
    {
        Gate::authorize('pos_sales.create');
        $this->resetErrorBag('giftCardScan');
        $identifier = trim($identifier ?? $this->giftCardScan);
        $this->giftCardScan = $identifier;
        /** @var User $user */
        $user = auth()->user();
        $context = app(PosContextResolver::class)->resolve($user);
        $store = $context->store;
        if (! $context->isReady() || $store === null) {
            $this->addError('giftCardScan', __('Open an assigned cashier shift before redeeming a Gift Card.'));

            return;
        }
        $card = GiftCard::query()->visibleTo($user)->where('identifier', $identifier)
            ->where('branch_id', $store->branch_id)->first();
        if ($card?->status === 'unsold') {
            if (request()->session()->get('pos.cart', []) !== []) {
                $this->addError('giftCardScan', __('Complete or clear the product cart before selling a Gift Card.'));

                return;
            }
            $this->giftCardPreview = [];
            $this->giftCardSalePreview = ['identifier' => $card->identifier, 'face_value' => (string) $card->issued_value, 'status' => 'unsold'];
            $order = app(PosOpenOrderManager::class)->active(request(), $user, $context);
            if ($order === null || $order->lines()->exists()) {
                $this->addError('giftCardScan', __('Complete or clear the product cart before selling a Gift Card.'));

                return;
            }
            app(PosOpenOrderManager::class)->setTax(request(), $user, $context, false);
            app(PosOpenOrderManager::class)->setInvoiceDiscount(request(), $user, $context, null, '0.00');
            $this->mode = PaymentMethod::query()->where('type', 'cash')->where('status', 'active')->exists() ? 'cash' : 'card';
            $this->prepareMode($this->mode);
            request()->session()->put('pos.gift_card_sale', [
                'identifier' => $card->identifier, 'open_order_uuid' => $order->uuid,
                'user_id' => $user->id, 'store_id' => $store->id, 'shift_id' => $context->shift?->id,
            ]);
            $this->dispatch('pos-cart-updated');

            return;
        }
        if (Gate::denies('gift_cards.redeem')) {
            $this->addError('giftCardScan', __('Gift Card redemption permission is required.'));

            return;
        }
        $this->giftCardSalePreview = [];
        request()->session()->forget('pos.gift_card_sale');
        $this->dispatch('pos-cart-updated');
        if ($card !== null && (int) $card->store_id !== (int) $store->id) {
            $card = null;
        }
        if ($card === null || ! in_array($card->status, ['active', 'partially_used'], true)
            || bccomp((string) $card->balance, '0.00', 2) <= 0
            || ($card->valid_until !== null && $card->valid_until->isPast())) {
            $this->giftCardPreview = [];
            $this->addError('giftCardScan', __('This Gift Card is unavailable, expired, or has no balance.'));

            return;
        }
        $method = PaymentMethod::query()->where('type', 'gift_card')->where('status', 'active')->first();
        $order = app(PosOpenOrderManager::class)->active(request(), $user, $context);
        $preview = app(PosCartSnapshot::class)->build($context)['preview'] ?? null;
        app(PosOpenOrderManager::class)->updateTotals($order, $preview);
        $payable = (string) ($preview['total'] ?? '0.00');
        $this->giftCardPreview = [
            'identifier' => $identifier,
            'balance' => (string) $card->balance,
            'status' => (string) $card->status,
            'expiry' => $card->valid_until?->toDateString() ?? '',
        ];
        if (bccomp($payable, '0.00', 2) <= 0) {
            return;
        }
        if ($method === null) {
            $this->addError('giftCardScan', __('Gift Card payment is currently unavailable.'));

            return;
        }
        $redeemed = bccomp((string) $card->balance, $payable, 2) >= 0 ? $payable : (string) $card->balance;
        $giftLine = $this->emptyLine((string) $method->id);
        $giftLine['amount'] = $redeemed;
        $giftLine['gift_card_identifier'] = $identifier;
        $this->paymentLines = [$giftLine];
        $remaining = bcsub($payable, $redeemed, 2);
        $this->mode = 'other';
        if (bccomp($remaining, '0.00', 2) > 0) {
            $other = PaymentMethod::query()->where('status', 'active')->where('type', '!=', 'gift_card')->orderBy('code')->first();
            if ($other !== null) {
                $line = $this->emptyLine((string) $other->id);
                $line[$other->isCash() ? 'tendered' : 'amount'] = $remaining;
                $this->paymentLines[] = $line;
                $this->mode = 'split';
            }
        }
        $this->giftCardPreview = [
            'identifier' => $identifier,
            'balance' => (string) $card->balance,
            'status' => (string) $card->status,
            'expiry' => $card->valid_until?->toDateString() ?? '',
        ];
        $this->giftCardScan = '';
        $this->savedModeLines[$this->mode] = $this->paymentLines;
        $this->persistDraftUpdate();
        $this->openPaymentDialog();
    }

    public function chooseMode(string $mode, PosOpenOrderManager $orders, PosContextResolver $contexts): void
    {
        Gate::authorize('pos_sales.create');
        if (! in_array($mode, ['cash', 'card', 'split', 'other', 'credit'], true)) {
            return;
        }
        if ($this->mode !== $mode || $this->paymentLines === []) {
            $this->savedModeLines[$this->mode] = $this->paymentLines;
            $this->mode = $mode;
            if (($this->savedModeLines[$mode] ?? []) !== []) {
                $this->paymentLines = $this->savedModeLines[$mode];
            } else {
                $this->prepareMode($mode);
            }
        }
        $this->saveDraft($orders, $contexts);
    }

    /**
     * Lets an authorized cashier allow credit (آجل) for the order's customer straight from the
     * payment window. A cash-only or unset customer becomes "cash and credit"; the change is audited.
     */
    public function enableCustomerCredit(PosOpenOrderManager $orders, PosContextResolver $contexts, bool $keepPayment = false): void
    {
        Gate::authorize('customers.edit');
        /** @var User $user */
        $user = auth()->user();
        $order = $orders->active(request(), $user, $contexts->resolve($user), false);
        $customer = $order?->customer;
        if ($customer === null || $customer->status !== 'active') {
            $this->addError('paymentLines', __('Select an active customer first.'));

            return;
        }
        if (in_array($customer->customer_type, ['credit', 'both'], true)) {
            return;
        }
        $before = $customer->only(['customer_type']);
        $customer->update(['customer_type' => 'both']);
        app(RecordAuditEvent::class)->execute(category: 'customer', event: 'pos_enable_customer_credit', source: $customer,
            before: $before, after: $customer->only(['customer_type']), storeId: $order->store_id);
        // The quick "remaining to customer debt" button keeps the amount already collected.
        if (! $keepPayment) {
            $this->switchCheckoutMode('credit', $orders, $contexts);
        }
    }

    public function switchCheckoutMode(string $mode, PosOpenOrderManager $orders, PosContextResolver $contexts): void
    {
        $this->chooseMode($mode, $orders, $contexts);
        $this->openPaymentDialog();
    }

    public function startCheckout(string $mode, PosOpenOrderManager $orders, PosContextResolver $contexts): void
    {
        Gate::authorize('pos_sales.create');
        if (! in_array($mode, ['cash', 'card', 'split', 'other', 'credit'], true)) {
            return;
        }
        if ($mode === 'cash' && ! PaymentMethod::query()->where('status', 'active')->get()->contains(fn (PaymentMethod $method): bool => $method->isCash())) {
            $mode = 'card';
        }
        $this->chooseMode($mode, $orders, $contexts);
        $this->openPaymentDialog();
    }

    public function addPaymentLine(PosOpenOrderManager $orders, PosContextResolver $contexts): void
    {
        Gate::authorize('pos_sales.create');
        if (count($this->paymentLines) >= 12) {
            $this->addError('paymentLines', __('A split payment supports at most twelve portions.'));

            return;
        }
        if ($this->mode !== 'card') {
            $this->mode = 'split';
        }
        foreach ($this->paymentLines as $index => $existing) {
            if (($existing['auto_remaining'] ?? false) === true) {
                $this->paymentLines[$index]['amount'] = '';
                $this->paymentLines[$index]['auto_remaining'] = false;
            }
        }
        $line = $this->emptyLine();
        $line['amount'] = $this->remainingForNewLine($orders, $contexts);
        $line['auto_remaining'] = true;
        $this->paymentLines[] = $line;
        $this->savedModeLines[$this->mode] = $this->paymentLines;
        $this->saveDraft($orders, $contexts);
        $this->openPaymentDialog();
    }

    public function removePaymentLine(int $index, PosOpenOrderManager $orders, PosContextResolver $contexts): void
    {
        Gate::authorize('pos_sales.create');
        if (count($this->paymentLines) <= 1) {
            return;
        }
        unset($this->paymentLines[$index]);
        $this->paymentLines = array_values($this->paymentLines);
        if ($this->mode !== 'card') {
            if (count($this->paymentLines) > 1) {
                $this->mode = 'split';
            } else {
                $method = PaymentMethod::query()->whereKey((int) ($this->paymentLines[0]['method_id'] ?? 0))->where('status', 'active')->first();
                $this->mode = $method?->isCash() ? 'cash' : 'card';
            }
        }
        $this->saveDraft($orders, $contexts);
        $this->openPaymentDialog();
    }

    public function updatedPaymentLines(mixed $value = null, ?string $key = null): void
    {
        if ($key !== null && str_ends_with($key, '.amount')) {
            $index = (int) explode('.', $key)[0];
            $this->paymentLines[$index]['auto_remaining'] = false;
        }
        if ($key !== null && str_ends_with($key, '.method_id')) {
            $index = (int) explode('.', $key)[0];
            if (isset($this->paymentLines[$index])) {
                $context = app(PosContextResolver::class)->resolve(auth()->user());
                $this->syncLineCashAccount($this->paymentLines[$index], $context);
            }
        }
        foreach ($this->paymentLines as $index => $line) {
            if (($line['auto_remaining'] ?? false) === true) {
                $this->paymentLines[$index]['amount'] = $this->remainingForNewLine(app(PosOpenOrderManager::class), app(PosContextResolver::class), $index);
            }
        }
        $this->savedModeLines[$this->mode] = $this->paymentLines;
        $this->persistDraftUpdate();
    }

    public function updatedNotes(): void
    {
        $this->persistDraftUpdate();
    }

    private function persistDraftUpdate(): void
    {
        try {
            $this->saveDraft(app(PosOpenOrderManager::class), app(PosContextResolver::class));
        } catch (\Throwable $exception) {
            $this->addError('paymentLines', UserSafeError::message($exception));
        }
    }

    public function render(PosCartSnapshot $snapshot, PosContextResolver $contextResolver, PosOpenOrderManager $orders): View
    {
        /** @var User $user */
        $user = auth()->user();
        $context = $contextResolver->resolve($user);
        $store = $context->store;
        $shift = $context->shift;
        $data = $snapshot->build($context);
        $order = $data['activeOrder'] ?? null;
        $orders->updateTotals($order, $data['preview'] ?? null);
        $methods = PaymentMethod::query()->where('status', 'active')->where('type', '!=', 'gift_card')->orderBy('code')->limit(100)->get();
        $cashMethod = $methods->first(fn (PaymentMethod $method): bool => $method->isCash());
        $electronicMethods = $methods->reject(fn (PaymentMethod $method): bool => $method->isCash() || (string) $method->type === 'gift_card')->values();
        [$bankAccounts, $walletAccounts] = $this->activeTreasuryAccounts($context);
        // Ensure draft lines have their single matching bank/wallet account pre-selected.
        foreach ($this->paymentLines as $index => $line) {
            $selected = $methods->firstWhere('id', (int) ($line['method_id'] ?? 0));
            $requiredType = PaymentMethodSemantics::requiredCashAccountType($selected?->type);
            if ($requiredType === null) {
                continue;
            }
            $pool = $requiredType === 'bank' ? $bankAccounts : $walletAccounts;
            $currentAccountId = (int) ($line['cash_account_id'] ?? 0);
            if ($currentAccountId > 0 && $pool->contains('id', $currentAccountId)) {
                continue;
            }
            $this->paymentLines[$index]['cash_account_id'] = $pool->count() === 1 ? (string) $pool->first()->id : '';
        }
        $invoiceTotal = (string) (($data['preview']['total'] ?? null) ?: '0.00');
        $hasCashDraft = collect($this->paymentLines)->contains(fn (array $line): bool => $cashMethod !== null && (int) ($line['method_id'] ?? 0) === (int) $cashMethod->id);
        $cashPayable = null;
        $cashAdjustment = '0.00';
        $cashRoundingError = null;
        if (($this->mode === 'cash' || $hasCashDraft) && ($data['preview'] ?? null) && ($data['giftCardSale'] ?? null) === null) {
            try {
                $cashAdjustment = app(PosCalculationService::class)->cashRoundingAdjustment($invoiceTotal);
                $cashPayable = bcadd($invoiceTotal, $cashAdjustment, 2);
            } catch (PosFinancialConfigurationException $exception) {
                $cashRoundingError = UserSafeError::message($exception);
            }
        }
        $payable = (string) ($cashPayable ?? $invoiceTotal);
        // Current debt of the selected customer, shown in the payment window next to the credit option.
        $customerDebt = ! $this->paymentDialogOpen || $order?->customer === null ? null
            : app(CustomerBalance::class)->for($order->customer, (string) ($store?->company?->currency_code ?: 'EGP'));

        return view('livewire.pos.checkout-panel', array_merge($data, compact(
            'context', 'store', 'shift', 'order', 'methods', 'cashMethod', 'electronicMethods',
            'bankAccounts', 'walletAccounts',
            'invoiceTotal', 'cashPayable', 'cashAdjustment', 'cashRoundingError', 'payable', 'customerDebt',
        )));
    }

    private function openPaymentDialog(): void
    {
        $this->paymentDialogOpen = true;
        $this->dispatch('open-pos-checkout');
    }

    private function prepareMode(string $mode): void
    {
        $methods = PaymentMethod::query()->where('status', 'active')->where('type', '!=', 'gift_card')->orderBy('code')->limit(100)->get();
        $cash = $methods->first(fn (PaymentMethod $method): bool => $method->isCash());
        $card = $methods->first(fn (PaymentMethod $method): bool => ! $method->isCash() && (string) $method->type !== 'gift_card');
        if ($mode === 'credit') {
            $this->paymentLines = [];
        } elseif ($mode === 'cash' && $cash !== null) {
            $this->paymentLines = [$this->emptyLine((string) $cash->id)];
        } elseif ($mode === 'card' && $card !== null) {
            $this->paymentLines = [$this->emptyLine((string) $card->id)];
        } elseif ($mode === 'split') {
            if (count($this->paymentLines) < 2) {
                $first = $this->paymentLines[0] ?? ($cash ? $this->emptyLine((string) $cash->id) : null);
                $firstIsCash = $cash !== null && (int) ($first['method_id'] ?? 0) === (int) $cash->id;
                $second = $firstIsCash && $card ? $this->emptyLine((string) $card->id) : ($cash ? $this->emptyLine((string) $cash->id) : null);
                $this->paymentLines = array_values(array_filter([$first, $second]));
                if (isset($this->paymentLines[1])) {
                    $this->paymentLines[1]['amount'] = $this->remainingForNewLine(app(PosOpenOrderManager::class), app(PosContextResolver::class), 1);
                    $this->paymentLines[1]['auto_remaining'] = true;
                }
            }
        } elseif ($this->paymentLines === []) {
            $this->paymentLines = [$this->emptyLine()];
        }
    }

    /** @return array<string, string> */
    private function emptyLine(string $methodId = ''): array
    {
        $line = ['method_id' => $methodId, 'cash_account_id' => '', 'amount' => '', 'tendered' => '', 'evidence_reference' => '', 'gift_card_identifier' => ''];
        if ($methodId !== '' && auth()->user() !== null) {
            $context = app(PosContextResolver::class)->resolve(auth()->user());
            $this->syncLineCashAccount($line, $context);
        }

        return $line;
    }

    /**
     * @return array{0: \Illuminate\Support\Collection<int, CashAccount>, 1: \Illuminate\Support\Collection<int, CashAccount>}
     */
    private function activeTreasuryAccounts(\App\Modules\Retail\Data\PosContext $context): array
    {
        $store = $context->store;
        if ($store === null) {
            return [collect(), collect()];
        }
        $currency = strtoupper(trim((string) ($store->company?->currency_code ?? $context->shift?->currency_code ?? 'EGP')));
        $accounts = CashAccount::query()
            ->where('company_id', (int) $store->company_id)
            ->whereIn('type', ['bank', 'wallet'])
            ->where('status', 'active')
            ->whereRaw('UPPER(currency_code) = ?', [$currency])
            ->orderBy('id')
            ->get();

        return [
            $accounts->where('type', 'bank')->values(),
            $accounts->where('type', 'wallet')->values(),
        ];
    }

    /** @param array<string, mixed> $line */
    private function syncLineCashAccount(array &$line, \App\Modules\Retail\Data\PosContext $context): void
    {
        $method = PaymentMethod::query()->whereKey((int) ($line['method_id'] ?? 0))->where('status', 'active')->first();
        $requiredType = PaymentMethodSemantics::requiredCashAccountType($method?->type);
        if ($requiredType === null) {
            $line['cash_account_id'] = '';

            return;
        }
        [$bankAccounts, $walletAccounts] = $this->activeTreasuryAccounts($context);
        $pool = $requiredType === 'bank' ? $bankAccounts : $walletAccounts;
        $currentId = (int) ($line['cash_account_id'] ?? 0);
        if ($currentId > 0 && $pool->contains('id', $currentId)) {
            return;
        }
        $line['cash_account_id'] = $pool->count() === 1 ? (string) $pool->first()->id : '';
    }

    private function remainingForNewLine(PosOpenOrderManager $orders, PosContextResolver $contexts, ?int $excludeIndex = null): string
    {
        /** @var User $user */
        $user = auth()->user();
        $order = $orders->active(request(), $user, $contexts->resolve($user));
        $remaining = (string) ($order?->total ?? '0.00');
        $methods = PaymentMethod::query()->whereIn('id', array_filter(array_map(fn (array $line): int => (int) ($line['method_id'] ?? 0), $this->paymentLines)))->get()->keyBy('id');
        foreach ($this->paymentLines as $index => $line) {
            if ($index === $excludeIndex) {
                continue;
            }
            $method = $methods->get((int) ($line['method_id'] ?? 0));
            $amount = $method?->isCash() ? ($line['tendered'] ?? '') : ($line['amount'] ?? '');
            if (is_numeric($amount) && bccomp((string) $amount, '0', 2) > 0) {
                $remaining = bcsub($remaining, (string) $amount, 2);
            }
        }

        return bccomp($remaining, '0', 2) > 0 ? $remaining : '0.00';
    }

    private function saveDraft(PosOpenOrderManager $orders, PosContextResolver $contexts): void
    {
        /** @var User $user */
        $user = auth()->user();
        $orders->savePaymentDraft(request(), $user, $contexts->resolve($user), $this->mode, $this->notes, $this->paymentLines);
    }
}
