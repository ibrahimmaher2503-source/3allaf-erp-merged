<?php

use App\Modules\CashControl\Actions\DeleteCashAccountAction;
use App\Modules\CashControl\Actions\SaveCashAccountAction;
use App\Modules\CashControl\Actions\SetCashAccountStatusAction;
use App\Modules\CashControl\Actions\TransferBetweenCashAccountsAction;
use App\Modules\CashControl\Models\CashAccount;
use App\Modules\CashControl\Models\CashTransaction;
use App\Modules\Platform\Models\Company;
use App\Modules\Platform\Models\Store;
use App\Support\UserSafeError;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Treasury accounts')] class extends Component
{
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    #[Url(as: 'type', except: 'all')]
    public string $typeFilter = 'all';

    #[Url(as: 'status', except: 'active')]
    public string $statusFilter = 'active';

    public bool $showAccountModal = false;

    public ?int $editingAccountId = null;

    public bool $editingHasMovements = false;

    /** @var array{company_id: string, code: string, name_ar: string, name_en: string, type: string, currency_code: string, opening_balance: string, opening_date: string} */
    public array $accountForm = [];

    public bool $showTransferModal = false;

    /** @var array{from_id: string, to_id: string, amount: string, date: string, note: string} */
    public array $transferForm = [];

    public string $transferToken = '';

    #[Url(as: 'statement', except: null)]
    public ?int $statementAccountId = null;

    #[Url(as: 'from', except: '')]
    public string $statementFrom = '';

    #[Url(as: 'to', except: '')]
    public string $statementTo = '';

    public function mount(): void
    {
        Gate::authorize('shifts_cash_movements.view');
        $this->resetAccountForm();
        $this->resetTransferForm();
        if ($this->statementAccountId !== null && $this->visibleAccounts()->whereKey($this->statementAccountId)->doesntExist()) {
            $this->statementAccountId = null;
        }
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['search', 'typeFilter', 'statusFilter'], true)) {
            $this->resetPage();
        }
        if (in_array($property, ['statementFrom', 'statementTo'], true)) {
            $this->resetPage('statementPage');
        }
    }

    public function updatedTransferForm(): void
    {
        $this->resetErrorBag();
    }

    public function openCreateModal(): void
    {
        Gate::authorize('shifts_cash_movements.approve');
        $this->resetValidation();
        $this->resetAccountForm();
        $this->showAccountModal = true;
    }

    public function openEditModal(int $id): void
    {
        Gate::authorize('shifts_cash_movements.approve');
        $account = $this->visibleAccounts()->findOrFail($id);
        $this->resetValidation();
        $this->editingAccountId = $account->id;
        $this->editingHasMovements = $account->transactions()->exists();
        $this->accountForm = [
            'company_id' => (string) $account->company_id,
            'code' => $account->code,
            'name_ar' => $account->name_ar,
            'name_en' => (string) $account->name_en,
            'type' => $account->type,
            'currency_code' => $account->currency_code,
            'opening_balance' => '',
            'opening_date' => now()->toDateString(),
        ];
        $this->showAccountModal = true;
    }

    public function saveAccount(SaveCashAccountAction $action): void
    {
        $this->validate([
            'accountForm.company_id' => $this->editingAccountId === null ? 'required|integer' : 'nullable',
            'accountForm.code' => 'required|string|max:50',
            'accountForm.name_ar' => 'required|string|max:255',
            'accountForm.name_en' => 'nullable|string|max:255',
            'accountForm.type' => 'required|in:cash,bank,wallet',
            'accountForm.currency_code' => 'required|alpha:ascii|size:3',
            'accountForm.opening_balance' => 'nullable|decimal:0,4',
            'accountForm.opening_date' => 'nullable|date',
        ], attributes: [
            'accountForm.company_id' => __('Company'),
            'accountForm.code' => __('Code'),
            'accountForm.name_ar' => __('Arabic name'),
            'accountForm.type' => __('Account type'),
            'accountForm.currency_code' => __('Currency'),
            'accountForm.opening_balance' => __('Opening balance'),
        ]);

        try {
            $action->execute(Auth::user(), $this->accountForm, $this->editingAccountId);
            Flux::toast($this->editingAccountId ? __('Treasury account updated.') : __('Treasury account created.'), variant: 'success');
            $this->showAccountModal = false;
            $this->resetAccountForm();
        } catch (\InvalidArgumentException $exception) {
            $this->addError('accountForm.code', $exception->getMessage());
        } catch (Throwable $exception) {
            Flux::toast(UserSafeError::message($exception), variant: 'danger');
        }
    }

    public function setStatus(int $id, bool $active, SetCashAccountStatusAction $action): void
    {
        try {
            $action->execute(Auth::user(), $id, $active);
            Flux::toast($active ? __('Treasury account activated.') : __('Treasury account deactivated.'), variant: 'success');
        } catch (Throwable $exception) {
            Flux::toast(UserSafeError::message($exception), variant: 'danger');
        }
    }

    public function deleteAccount(int $id, DeleteCashAccountAction $action): void
    {
        try {
            $action->execute(Auth::user(), $id);
            if ($this->statementAccountId === $id) {
                $this->statementAccountId = null;
            }
            Flux::toast(__('Treasury account deleted.'), variant: 'success');
        } catch (Throwable $exception) {
            Flux::toast(UserSafeError::message($exception), variant: 'danger');
        }
    }

    public function openTransferModal(?int $fromId = null): void
    {
        Gate::authorize('shifts_cash_movements.approve');
        $this->resetValidation();
        $this->resetTransferForm();
        if ($fromId !== null) {
            $this->transferForm['from_id'] = (string) $fromId;
        }
        $this->showTransferModal = true;
    }

    public function transfer(TransferBetweenCashAccountsAction $action): void
    {
        $this->validate([
            'transferForm.from_id' => 'required|integer',
            'transferForm.to_id' => 'required|integer|different:transferForm.from_id',
            'transferForm.amount' => 'required|decimal:0,4|gt:0',
            'transferForm.date' => 'required|date|before_or_equal:today',
            'transferForm.note' => 'nullable|string|max:500',
        ], attributes: [
            'transferForm.from_id' => __('From account'),
            'transferForm.to_id' => __('To account'),
            'transferForm.amount' => __('Amount'),
            'transferForm.date' => __('Date'),
        ]);

        try {
            $result = $action->execute(
                Auth::user(), (int) $this->transferForm['from_id'], (int) $this->transferForm['to_id'],
                (string) $this->transferForm['amount'], (string) $this->transferForm['date'], (string) $this->transferForm['note'], $this->transferToken,
            );
            Flux::toast(__('Transfer :reference recorded.', ['reference' => $result['reference']]), variant: 'success');
            $this->showTransferModal = false;
            $this->resetTransferForm();
        } catch (\InvalidArgumentException $exception) {
            $this->addError('transferForm.amount', $exception->getMessage());
        } catch (Throwable $exception) {
            Flux::toast(UserSafeError::message($exception), variant: 'danger');
        }
    }

    public function openStatement(int $id): void
    {
        $this->statementAccountId = $this->visibleAccounts()->findOrFail($id)->id;
        $this->statementFrom = now()->startOfMonth()->toDateString();
        $this->statementTo = now()->toDateString();
        $this->resetPage('statementPage');
    }

    public function closeStatement(): void
    {
        $this->statementAccountId = null;
        $this->statementFrom = '';
        $this->statementTo = '';
    }

    private function visibleAccounts()
    {
        return CashAccount::query()->whereIn('company_id', Store::query()->visibleTo(Auth::user())->select('company_id'));
    }

    private function resetAccountForm(): void
    {
        $this->editingAccountId = null;
        $this->editingHasMovements = false;
        $companies = $this->companies();
        $this->accountForm = [
            'company_id' => $companies->count() === 1 ? (string) $companies->first()->id : '',
            'code' => '',
            'name_ar' => '',
            'name_en' => '',
            'type' => 'cash',
            'currency_code' => 'EGP',
            'opening_balance' => '',
            'opening_date' => now()->toDateString(),
        ];
    }

    private function resetTransferForm(): void
    {
        $this->transferForm = ['from_id' => '', 'to_id' => '', 'amount' => '', 'date' => now()->toDateString(), 'note' => ''];
        $this->transferToken = (string) Str::uuid();
    }

    private function companies()
    {
        return Company::query()->whereIn('id', Store::query()->visibleTo(Auth::user())->select('company_id'))->where('status', 'active')->orderBy('name_ar')->get();
    }

    /** @return array<string, string> */
    public function typeLabels(): array
    {
        return ['cash' => __('Cash box'), 'bank' => __('Bank account'), 'wallet' => __('E-wallet')];
    }

    public function movementLabel(string $type): string
    {
        return match ($type) {
            'opening_balance' => __('Opening balance'),
            'transfer_in' => __('Transfer in'),
            'transfer_out' => __('Transfer out'),
            'shift_treasury_transfer' => __('POS shift cash'),
            'customer_receipt' => __('Customer receipt'),
            'supplier_payment' => __('Supplier payment'),
            'expense' => __('Expense'),
            'reversal' => __('Reversal'),
            default => Str::headline($type),
        };
    }

    public function with(): array
    {
        $visible = $this->visibleAccounts();
        $accounts = (clone $visible)
            ->when($this->search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('code', 'like', '%'.$this->search.'%')
                ->orWhere('name_ar', 'like', '%'.$this->search.'%')
                ->orWhere('name_en', 'like', '%'.$this->search.'%')))
            ->when($this->typeFilter !== 'all', fn ($query) => $query->where('type', $this->typeFilter))
            ->when($this->statusFilter !== 'all', fn ($query) => $query->where('status', $this->statusFilter))
            ->with('company')
            ->orderBy('type')->orderBy('code')
            ->paginate(20);

        $pageIds = $accounts->getCollection()->modelKeys();
        $movementStats = DB::table('cash_transactions')->whereIn('cash_account_id', $pageIds)
            ->groupBy('cash_account_id')
            ->selectRaw('cash_account_id, SUM(amount) as balance, MAX(transaction_date) as last_date, COUNT(*) as movements')
            ->get()->keyBy('cash_account_id');
        $drawerLinks = DB::table('cash_drawers')->whereIn('treasury_cash_account_id', $pageIds)
            ->groupBy('treasury_cash_account_id')->selectRaw('treasury_cash_account_id, COUNT(*) as drawers')
            ->pluck('drawers', 'treasury_cash_account_id');
        $usedIds = DeleteCashAccountAction::usedAmong($pageIds);

        $totals = DB::table('cash_accounts')
            ->leftJoin('cash_transactions', 'cash_transactions.cash_account_id', '=', 'cash_accounts.id')
            ->whereIn('cash_accounts.company_id', Store::query()->visibleTo(Auth::user())->select('company_id'))
            ->where('cash_accounts.status', 'active')
            ->groupBy('cash_accounts.type', 'cash_accounts.currency_code')
            ->selectRaw('cash_accounts.type, cash_accounts.currency_code, COALESCE(SUM(cash_transactions.amount), 0) as balance, COUNT(DISTINCT cash_accounts.id) as accounts')
            ->get();

        $activeAccounts = (clone $visible)->where('status', 'active')->orderBy('name_ar')->get();
        $activeBalances = DB::table('cash_transactions')->whereIn('cash_account_id', $activeAccounts->modelKeys())
            ->groupBy('cash_account_id')->selectRaw('cash_account_id, SUM(amount) as balance')->pluck('balance', 'cash_account_id');

        $statement = null;
        if ($this->statementAccountId !== null) {
            $account = (clone $visible)->with('company')->find($this->statementAccountId);
            if ($account !== null) {
                $from = $this->statementFrom !== '' ? $this->statementFrom : null;
                $to = $this->statementTo !== '' ? $this->statementTo : null;
                $base = CashTransaction::query()->where('cash_account_id', $account->id)
                    ->when($from, fn ($query) => $query->whereDate('transaction_date', '>=', $from))
                    ->when($to, fn ($query) => $query->whereDate('transaction_date', '<=', $to));
                $opening = $from === null ? '0' : (string) CashTransaction::query()->where('cash_account_id', $account->id)->whereDate('transaction_date', '<', $from)->sum('amount');
                $rows = (clone $base)->with('creator')->orderBy('transaction_date')->orderBy('id')->paginate(25, pageName: 'statementPage');
                // Running balance: opening + every in-range movement before the first row of this page.
                $offset = ($rows->currentPage() - 1) * $rows->perPage();
                $beforePage = $offset === 0 ? '0' : (string) DB::query()->fromSub((clone $base)->orderBy('transaction_date')->orderBy('id')->limit($offset)->select('amount'), 'earlier')->sum('amount');
                $running = bcadd(bcadd($opening, $beforePage, 4), '0', 4);
                $lines = $rows->getCollection()->map(function (CashTransaction $row) use (&$running): array {
                    $running = bcadd($running, (string) $row->amount, 4);

                    return ['row' => $row, 'balance' => $running];
                });
                $statement = [
                    'account' => $account,
                    'opening' => bcadd($opening, '0', 4),
                    'in' => bcadd((string) (clone $base)->where('amount', '>', 0)->sum('amount'), '0', 4),
                    'out' => bcadd((string) (clone $base)->where('amount', '<', 0)->sum('amount'), '0', 4),
                    'closing' => bcadd(bcadd($opening, (string) (clone $base)->sum('amount'), 4), '0', 4),
                    'rows' => $rows,
                    'lines' => $lines,
                ];
            }
        }

        return [
            'accounts' => $accounts,
            'movementStats' => $movementStats,
            'drawerLinks' => $drawerLinks,
            'usedIds' => $usedIds,
            'totals' => $totals,
            'companies' => $this->companies(),
            'activeAccounts' => $activeAccounts,
            'activeBalances' => $activeBalances,
            'statement' => $statement,
            'isArabic' => str_starts_with(app()->getLocale(), 'ar'),
        ];
    }
}; ?>

@php
    $money = fn ($value): string => number_format((float) $value, 2);
    $name = fn ($account): string => $isArabic ? $account->name_ar : ($account->name_en ?: $account->name_ar);
    $typeLabels = $this->typeLabels();
    $typeIcons = ['cash' => 'banknotes', 'bank' => 'building-library', 'wallet' => 'device-phone-mobile'];
@endphp

<x-app.page
    :title="__('Treasury accounts')"
    :description="__('Cash boxes, bank accounts and e-wallets: balances, statements and transfers in one place.')"
    max-width="7xl"
    class="space-y-6"
>
    <x-context-help :title="__('Treasury accounts')" :label="__('Open contextual help')">
        <p>{{ __('Each account balance is the sum of its movements. Movements are never edited or deleted; a mistake is corrected with a reversal.') }}</p>
        <p>{{ __('Money enters from POS shift closing and customer receipts, and leaves through supplier payments and expenses. Use Transfer to move money between your own accounts, such as depositing cash in the bank.') }}</p>
        <p>{{ __('An account that was never used can be deleted. An account with movements can only be deactivated, so its history is kept.') }}</p>
    </x-context-help>
    <x-slot:actions>
        <x-tables.resource-toolbar>
            @can('shifts_cash_movements.approve')
                <flux:button type="button" variant="filled" icon="arrows-right-left" wire:click="openTransferModal">{{ __('Transfer between accounts') }}</flux:button>
                <flux:button type="button" variant="primary" icon="plus" wire:click="openCreateModal">{{ __('Add treasury account') }}</flux:button>
            @endcan
        </x-tables.resource-toolbar>
    </x-slot:actions>

    {{-- Totals of active accounts per type and currency --}}
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @forelse ($totals as $total)
            <flux:card class="flex items-center gap-4 p-4">
                <div class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary">
                    <flux:icon :name="$typeIcons[$total->type] ?? 'wallet'" class="size-6" />
                </div>
                <div class="min-w-0">
                    <div class="text-sm text-text-muted">{{ $typeLabels[$total->type] ?? $total->type }} · {{ trans_choice(':count account|:count accounts', $total->accounts, ['count' => $total->accounts]) }}</div>
                    <div class="text-xl font-bold tabular-nums {{ bccomp((string) $total->balance, '0', 4) < 0 ? 'text-rose-700 dark:text-rose-300' : '' }}" dir="ltr">{{ $money($total->balance) }} <span class="text-sm font-medium text-text-muted">{{ $total->currency_code }}</span></div>
                </div>
            </flux:card>
        @empty
            <flux:card class="p-4 text-sm text-text-muted sm:col-span-2 lg:col-span-3">{{ __('No active treasury accounts yet. Add your first cash box or bank account.') }}</flux:card>
        @endforelse
    </div>

    {{-- Filters --}}
    <flux:card class="p-4 sm:p-5">
        <div class="grid grid-cols-1 items-end gap-3 sm:grid-cols-3">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :label="__('Search')" :placeholder="__('Code or name')" size="sm" />
            <flux:select wire:model.live="typeFilter" :label="__('Account type')" size="sm">
                <option value="all">{{ __('All types') }}</option>
                @foreach ($typeLabels as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="statusFilter" :label="__('Status')" size="sm">
                <option value="active">{{ __('Active') }}</option>
                <option value="inactive">{{ __('Inactive') }}</option>
                <option value="all">{{ __('All Statuses') }}</option>
            </flux:select>
        </div>
    </flux:card>

    {{-- Accounts --}}
    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white shadow-xs dark:border-zinc-700 dark:bg-zinc-800" wire:loading.class="opacity-60" wire:target="search,typeFilter,statusFilter">
        @if ($accounts->count() > 0)
            <div class="overflow-x-auto">
                <table class="data-table w-full min-w-[56rem] text-start text-sm">
                    <thead class="border-b border-zinc-200 bg-zinc-50 text-xs font-semibold text-zinc-600 dark:border-zinc-700 dark:bg-zinc-900/50 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-3 text-start">{{ __('Account') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('Account type') }}</th>
                            <th class="px-4 py-3 text-end">{{ __('Balance') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('Last movement') }}</th>
                            <th class="px-4 py-3 text-start">{{ __('Status') }}</th>
                            <th class="px-4 py-3 text-end">{{ __('Actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @foreach ($accounts as $account)
                            @php($stats = $movementStats->get($account->id))
                            @php($balance = (string) ($stats->balance ?? '0'))
                            <tr wire:key="account-{{ $account->id }}" class="transition-colors hover:bg-zinc-50/50 dark:hover:bg-zinc-700/30 {{ $statementAccountId === $account->id ? 'bg-primary/5' : '' }}">
                                <td class="px-4 py-3">
                                    <div class="font-semibold text-zinc-900 dark:text-zinc-100">{{ $name($account) }}</div>
                                    <div class="flex flex-wrap items-center gap-x-2 text-xs text-text-muted">
                                        <span class="font-mono text-primary" dir="ltr">{{ $account->code }}</span>
                                        @if ($companies->count() > 1)<span>· {{ $isArabic ? $account->company?->name_ar : ($account->company?->name_en ?: $account->company?->name_ar) }}</span>@endif
                                        @if ($drawerLinks->get($account->id))<span>· {{ trans_choice('Linked to :count drawer|Linked to :count drawers', $drawerLinks->get($account->id), ['count' => $drawerLinks->get($account->id)]) }}</span>@endif
                                    </div>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap">
                                    <span class="inline-flex items-center gap-1.5"><flux:icon :name="$typeIcons[$account->type] ?? 'wallet'" class="size-4 text-zinc-400" />{{ $typeLabels[$account->type] ?? $account->type }}</span>
                                </td>
                                <td class="px-4 py-3 text-end font-mono font-semibold tabular-nums whitespace-nowrap {{ bccomp($balance, '0', 4) < 0 ? 'text-rose-700 dark:text-rose-300' : 'text-zinc-900 dark:text-zinc-100' }}" dir="ltr">{{ $money($balance) }} <span class="text-xs font-normal text-text-muted">{{ $account->currency_code }}</span></td>
                                <td class="px-4 py-3 text-xs text-text-muted whitespace-nowrap">
                                    @if ($stats)
                                        {{ \Illuminate\Support\Carbon::parse($stats->last_date)->format('Y-m-d') }} · {{ trans_choice(':count movement|:count movements', $stats->movements, ['count' => $stats->movements]) }}
                                    @else
                                        {{ __('No movements yet') }}
                                    @endif
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap">
                                    <x-status.badge :status="$account->status === 'active' ? 'active' : 'inactive'" :label="$account->status === 'active' ? __('Active') : __('Inactive')" />
                                </td>
                                <td class="px-4 py-3">
                                    <div class="flex flex-wrap justify-end gap-1.5">
                                        <flux:button size="sm" variant="subtle" icon="document-text" wire:click="openStatement({{ $account->id }})">{{ __('Statement') }}</flux:button>
                                        @can('shifts_cash_movements.approve')
                                            <flux:dropdown position="bottom" align="end">
                                                <flux:button size="sm" variant="ghost" icon="ellipsis-vertical" :aria-label="__('More actions')" />
                                                <flux:menu>
                                                    @if ($account->status === 'active')
                                                        <flux:menu.item icon="arrows-right-left" wire:click="openTransferModal({{ $account->id }})">{{ __('Transfer from this account') }}</flux:menu.item>
                                                    @endif
                                                    <flux:menu.item icon="pencil" wire:click="openEditModal({{ $account->id }})">{{ __('Edit') }}</flux:menu.item>
                                                    @if ($account->status === 'active')
                                                        <flux:menu.item icon="pause" wire:click="setStatus({{ $account->id }}, false)" wire:confirm="{{ __('Deactivate this account? It keeps its history but accepts no new movements.') }}">{{ __('Deactivate') }}</flux:menu.item>
                                                    @else
                                                        <flux:menu.item icon="play" wire:click="setStatus({{ $account->id }}, true)">{{ __('Activate') }}</flux:menu.item>
                                                    @endif
                                                    <flux:menu.separator />
                                                    @if (in_array($account->id, $usedIds, true))
                                                        <flux:menu.item icon="trash" disabled title="{{ __('This account has movements or is linked to other records. Deactivate it instead of deleting.') }}">{{ __('Delete') }}</flux:menu.item>
                                                    @else
                                                        <flux:menu.item icon="trash" variant="danger" wire:click="deleteAccount({{ $account->id }})" wire:confirm="{{ __('Delete this unused account permanently? This cannot be undone.') }}">{{ __('Delete') }}</flux:menu.item>
                                                    @endif
                                                </flux:menu>
                                            </flux:dropdown>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="border-t border-zinc-200 px-4 py-3 dark:border-zinc-700">{{ $accounts->links() }}</div>
        @else
            <div class="flex flex-col items-center gap-3 p-10 text-center">
                <flux:icon name="building-library" class="size-10 text-zinc-300" />
                <flux:heading>{{ __('No treasury accounts match these filters.') }}</flux:heading>
                @can('shifts_cash_movements.approve')
                    <flux:button size="sm" variant="primary" icon="plus" wire:click="openCreateModal">{{ __('Add treasury account') }}</flux:button>
                @endcan
            </div>
        @endif
    </div>

    {{-- Statement --}}
    @if ($statement)
        @php($account = $statement['account'])
        <flux:card id="treasury-statement" class="scroll-mt-24 space-y-4 p-0" x-data x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'start' })">
            <div class="flex flex-wrap items-start justify-between gap-3 border-b border-border p-5">
                <div>
                    <flux:heading size="lg">{{ __('Account statement') }}: {{ $name($account) }}</flux:heading>
                    <flux:text><span class="font-mono" dir="ltr">{{ $account->code }}</span> · {{ $typeLabels[$account->type] ?? $account->type }} · {{ $account->currency_code }}</flux:text>
                </div>
                <div class="flex items-end gap-2">
                    <flux:input type="date" wire:model.live="statementFrom" :label="__('From date')" size="sm" />
                    <flux:input type="date" wire:model.live="statementTo" :label="__('To date')" size="sm" />
                    <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="closeStatement" :aria-label="__('Close')" />
                </div>
            </div>
            <div class="grid gap-3 px-5 sm:grid-cols-4">
                @foreach ([['Opening balance', $statement['opening'], ''], ['Total in', $statement['in'], 'text-emerald-700 dark:text-emerald-300'], ['Total out', $statement['out'], 'text-rose-700 dark:text-rose-300'], ['Closing balance', $statement['closing'], '']] as [$label, $value, $tone])
                    <div class="rounded-lg border border-border bg-surface-muted/30 p-3">
                        <div class="text-xs text-text-muted">{{ __($label) }}</div>
                        <div class="text-lg font-bold tabular-nums {{ $tone }}" dir="ltr">{{ $money($value) }}</div>
                    </div>
                @endforeach
            </div>
            <div class="overflow-x-auto" wire:loading.class="opacity-60" wire:target="statementFrom,statementTo">
                <table class="data-table w-full min-w-[52rem] text-start text-sm">
                    <thead class="border-y border-zinc-200 bg-zinc-50 text-xs font-semibold text-zinc-600 dark:border-zinc-700 dark:bg-zinc-900/50 dark:text-zinc-400">
                        <tr>
                            <th class="px-4 py-2 text-start">{{ __('Date') }}</th>
                            <th class="px-4 py-2 text-start">{{ __('Movement') }}</th>
                            <th class="px-4 py-2 text-start">{{ __('Description') }}</th>
                            <th class="px-4 py-2 text-end">{{ __('In') }}</th>
                            <th class="px-4 py-2 text-end">{{ __('Out') }}</th>
                            <th class="px-4 py-2 text-end">{{ __('Balance') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @forelse ($statement['lines'] as $line)
                            @php($row = $line['row'])
                            <tr wire:key="movement-{{ $row->id }}">
                                <td class="px-4 py-2 whitespace-nowrap tabular-nums">{{ $row->transaction_date?->format('Y-m-d') }}</td>
                                <td class="px-4 py-2 whitespace-nowrap">{{ $this->movementLabel($row->transaction_type) }}</td>
                                <td class="px-4 py-2">
                                    {{ $row->description }}
                                    <div class="text-xs text-text-muted">@if ($row->reference)<span class="font-mono" dir="ltr">{{ $row->reference }}</span> · @endif{{ $row->creator?->name }}</div>
                                </td>
                                <td class="px-4 py-2 text-end font-mono tabular-nums text-emerald-700 dark:text-emerald-300" dir="ltr">{{ bccomp((string) $row->amount, '0', 4) > 0 ? $money($row->amount) : '' }}</td>
                                <td class="px-4 py-2 text-end font-mono tabular-nums text-rose-700 dark:text-rose-300" dir="ltr">{{ bccomp((string) $row->amount, '0', 4) < 0 ? $money(bcmul((string) $row->amount, '-1', 4)) : '' }}</td>
                                <td class="px-4 py-2 text-end font-mono font-semibold tabular-nums" dir="ltr">{{ $money($line['balance']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-8 text-center text-text-muted">{{ __('No movements in this period.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($statement['rows']->hasPages())
                <div class="border-t border-border px-5 py-3">{{ $statement['rows']->links() }}</div>
            @endif
        </flux:card>
    @endif

    @can('shifts_cash_movements.approve')
    {{-- Add / edit account --}}
    <flux:modal wire:model.self="showAccountModal" class="max-w-xl space-y-6">
        <div>
            <flux:heading size="lg">{{ $editingAccountId ? __('Edit treasury account') : __('Add treasury account') }}</flux:heading>
            <flux:text>{{ __('A cash box, bank account or e-wallet that holds your money.') }}</flux:text>
        </div>
        <form wire:submit="saveAccount" class="grid gap-4 sm:grid-cols-2">
            @if ($editingAccountId === null && $companies->count() > 1)
                <flux:select wire:model="accountForm.company_id" :label="__('Company')" class="sm:col-span-2" required>
                    <option value="">{{ __('Select company') }}</option>
                    @foreach ($companies as $company)
                        <option value="{{ $company->id }}">{{ $isArabic ? $company->name_ar : ($company->name_en ?: $company->name_ar) }}</option>
                    @endforeach
                </flux:select>
            @endif
            <flux:input wire:model="accountForm.name_ar" :label="__('Arabic name')" :placeholder="__('Example: Main cash box')" required />
            <flux:input wire:model="accountForm.name_en" :label="__('English name')" />
            <flux:input wire:model="accountForm.code" :label="__('Code')" placeholder="CASH-MAIN" dir="ltr" required />
            <flux:select wire:model="accountForm.type" :label="__('Account type')" :disabled="$editingHasMovements" required>
                @foreach ($typeLabels as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </flux:select>
            <flux:input wire:model="accountForm.currency_code" :label="__('Currency')" maxlength="3" dir="ltr" :disabled="$editingHasMovements" required />
            @if ($editingHasMovements)
                <flux:text class="text-xs sm:col-span-2">{{ __('Type and currency cannot change after the account has movements.') }}</flux:text>
            @endif
            @if ($editingAccountId === null)
                <flux:input wire:model="accountForm.opening_balance" type="number" step="0.01" :label="__('Opening balance')" :description="__('Money already in this account before using the system. Leave empty for zero.')" dir="ltr" />
                <flux:input wire:model="accountForm.opening_date" type="date" :label="__('Opening balance date')" />
            @endif
            <div class="flex justify-end gap-2 sm:col-span-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="saveAccount">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Transfer --}}
    <flux:modal wire:model.self="showTransferModal" class="max-w-xl space-y-6">
        <div>
            <flux:heading size="lg">{{ __('Transfer between accounts') }}</flux:heading>
            <flux:text>{{ __('Move money between two of your accounts, for example depositing cash in the bank. Both accounts must use the same currency.') }}</flux:text>
        </div>
        @php($fromBalance = filled($transferForm['from_id'] ?? '') ? (string) ($activeBalances->get((int) $transferForm['from_id']) ?? '0') : null)
        <form wire:submit="transfer" class="grid gap-4 sm:grid-cols-2">
            <div>
                <flux:select wire:model.live="transferForm.from_id" :label="__('From account')" required>
                    <option value="">{{ __('Select account') }}</option>
                    @foreach ($activeAccounts as $option)
                        <option value="{{ $option->id }}">{{ $name($option) }} ({{ $option->currency_code }})</option>
                    @endforeach
                </flux:select>
                @if ($fromBalance !== null)
                    <flux:text class="mt-1 text-xs">{{ __('Available') }}: <span class="font-mono font-semibold" dir="ltr">{{ $money($fromBalance) }}</span></flux:text>
                @endif
            </div>
            <flux:select wire:model.live="transferForm.to_id" :label="__('To account')" required>
                <option value="">{{ __('Select account') }}</option>
                @foreach ($activeAccounts as $option)
                    @continue((string) $option->id === (string) ($transferForm['from_id'] ?? ''))
                    <option value="{{ $option->id }}">{{ $name($option) }} ({{ $option->currency_code }})</option>
                @endforeach
            </flux:select>
            <flux:input wire:model.live.blur="transferForm.amount" type="number" step="0.01" min="0.01" :label="__('Amount')" dir="ltr" required />
            <flux:input wire:model="transferForm.date" type="date" :label="__('Date')" max="{{ now()->toDateString() }}" required />
            <flux:textarea wire:model="transferForm.note" rows="2" :label="__('Note')" :placeholder="__('Example: daily cash deposit')" class="sm:col-span-2" />
            <div class="flex justify-end gap-2 sm:col-span-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" icon="arrows-right-left" wire:loading.attr="disabled" wire:target="transfer">{{ __('Record transfer') }}</flux:button>
            </div>
        </form>
    </flux:modal>
    @endcan
</x-app.page>
