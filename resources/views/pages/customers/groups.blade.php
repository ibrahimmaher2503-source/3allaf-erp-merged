@php($ar = str_starts_with(app()->getLocale(), 'ar'))
<x-layouts::app :title="__('Customer groups')">
    <div class="mx-auto w-full max-w-7xl space-y-6 p-4 sm:p-6">
        <x-page-header :title="__('Customer groups')" :description="__('Build a company-scoped hierarchy and use it to organize and filter customer profiles.')">
            <x-slot:actions><div class="flex flex-wrap gap-2">@can('customers.edit')<flux:button href="{{ route('customers.groups.index', ['mode' => 'create']) }}" variant="primary" icon="plus">{{ __('Add customer group') }}</flux:button><flux:button href="{{ route('customers.groups.import.template') }}">{{ __('Download template') }}</flux:button>@endcan</div></x-slot:actions>
        </x-page-header>

        @if (session('success'))<flux:callout variant="success" icon="check-circle">{{ session('success') }}</flux:callout>@endif
        @if ($errors->any())<flux:callout variant="danger" icon="exclamation-triangle">{{ $errors->first() }}</flux:callout>@endif

        @can('customers.edit')
            <form method="POST" action="{{ route('customers.groups.import') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3 rounded-2xl border border-border bg-surface p-4">@csrf <flux:input type="file" name="import_file" accept=".xlsx" :label="__('Import customer groups')" required/><flux:button type="submit">{{ __('Import valid rows') }}</flux:button></form>
            @if($showGroupForm)
            <section class="rounded-2xl border border-border bg-surface p-5 shadow-card" aria-labelledby="customer-group-form-heading">
                <div class="mb-4 flex flex-wrap items-start justify-between gap-3 border-b border-border pb-3"><div class="flex items-center gap-2"><flux:heading id="customer-group-form-heading" size="lg">{{ $editingGroup ? __('Edit customer group') : __('Create customer group') }}</flux:heading><x-context-help :title="$editingGroup ? __('Edit customer group') : __('Create customer group')" :label="__('Open contextual help')"><p>{{ __('Use groups to organize customer profiles and simplify searching.') }}</p></x-context-help></div><div class="flex flex-wrap gap-2">@if($editingGroup)<flux:button href="{{ route('customers.groups.index', ['mode' => 'members', 'group' => $editingGroup->id]) }}" size="sm" variant="subtle">{{ $ar ? 'إدارة عملاء هذه المجموعة' : 'Manage group customers' }}</flux:button>@endif<flux:button href="{{ route('customers.groups.index') }}" variant="ghost">{{ __('Close') }}</flux:button></div></div>
                <form method="POST" action="{{ $editingGroup ? route('customers.groups.update', $editingGroup->id) : route('customers.groups.store') }}" novalidate class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    @csrf
                    @if($editingGroup) @method('PUT') @endif
                    <flux:input name="name_ar" :label="__('Arabic group name')" :value="old('name_ar', $editingGroup?->name_ar)" required dir="rtl" />
                    <flux:input name="name_en" :label="__('English group name')" :value="old('name_en', $editingGroup?->name_en)" required dir="ltr" />
                    <flux:input name="code" :label="__('Stable code')" :value="old('code', $editingGroup?->code)" required dir="ltr" />
                    <flux:input name="sort_order" :label="__('Order')" :value="old('sort_order', $editingGroup?->sort_order ?? 0)" type="number" min="0" dir="ltr" />
                    <div>
                        <label for="new-group-parent" class="block text-sm font-semibold">{{ __('Parent group (optional)') }}</label>
                        <select id="new-group-parent" name="parent_id" class="mt-1 block w-full rounded-xl border-slate-300 text-sm shadow-sm focus:border-cyan-500 focus:ring-cyan-500 dark:border-zinc-700 dark:bg-zinc-950">
                            <option value="">{{ __('No parent — root group') }}</option>
                            @foreach ($parentOptions as $parent)
                                <option value="{{ $parent->id }}" @selected((int) old('parent_id', $editingGroup?->parent_id) === $parent->id)>{{ $parent->parent_id ? '↳ ' : '' }}{{ str_starts_with(app()->getLocale(), 'ar') ? $parent->name_ar : $parent->name_en }}</option>
                            @endforeach
                        </select>
                    </div>
                    @can('pricing_lists.assign')
                        <div>
                            <flux:select name="price_list_id" :label="str_starts_with(app()->getLocale(), 'ar') ? 'قائمة الأسعار للمجموعة (اختياري)' : 'Group price list (optional)'">
                                <flux:select.option value="">{{ __('القطاعي الافتراضي') }}</flux:select.option>
                                @foreach ($priceLists as $priceList)
                                    <flux:select.option value="{{ $priceList->id }}" :selected="(string) old('price_list_id', $editingGroup?->price_list_id) === (string) $priceList->id">{{ str_starts_with(app()->getLocale(), 'ar') ? $priceList->name_ar : $priceList->name_en }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                    @endcan
                    @if($editingGroup)<flux:select name="status" :label="__('Status')"><flux:select.option value="active" :selected="old('status', $editingGroup->status) === 'active'">{{ __('Active') }}</flux:select.option><flux:select.option value="inactive" :selected="old('status', $editingGroup->status) === 'inactive'">{{ __('Inactive') }}</flux:select.option></flux:select>@endif
                    <div class="flex sm:col-span-2 lg:col-span-4 sm:justify-end"><flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button></div>
                </form>
            </section>
            @endif
        @endcan

        <section class="rounded-2xl border border-border bg-surface p-4 shadow-card">
            <form method="GET" action="{{ route('customers.groups.index') }}" class="grid gap-3 sm:grid-cols-4 sm:items-end">
                <div>
                    <label for="customer-group-search" class="mb-1 block text-sm font-semibold">{{ __('Search groups') }}</label>
                    <input id="customer-group-search" name="q" value="{{ $term }}" dir="auto" class="block h-11 w-full rounded-xl border border-border bg-surface px-4 text-sm shadow-sm transition focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20" placeholder="{{ __('Arabic or English group name') }}">
                </div>
                <flux:select name="status" :label="__('Status')"><flux:select.option value="">{{ __('All statuses') }}</flux:select.option><flux:select.option value="active" :selected="request('status')==='active'">{{ __('Active') }}</flux:select.option><flux:select.option value="inactive" :selected="request('status')==='inactive'">{{ __('Inactive') }}</flux:select.option></flux:select>
                <flux:select name="hierarchy" :label="__('Hierarchy')"><flux:select.option value="">{{ __('All levels') }}</flux:select.option><flux:select.option value="root" :selected="request('hierarchy')==='root'">{{ __('Root groups') }}</flux:select.option><flux:select.option value="leaf" :selected="request('hierarchy')==='leaf'">{{ __('Leaf groups') }}</flux:select.option></flux:select>
                <flux:button type="submit" variant="primary" icon="magnifying-glass">{{ __('Search') }}</flux:button>
                @if ($term !== '')<flux:button href="{{ route('customers.groups.index') }}" variant="ghost">{{ __('Reset') }}</flux:button>@endif
            </form>
        </section>

        @if($managingGroup)
        <section class="rounded-2xl border border-border bg-surface p-5 shadow-card" aria-labelledby="customer-group-members-heading" data-group-members-panel>
            <div class="mb-4 flex flex-wrap items-start justify-between gap-3 border-b border-border pb-3">
                <div>
                    <flux:heading id="customer-group-members-heading" size="lg">
                        {{ $ar ? 'إدارة عملاء المجموعة' : 'Manage group customers' }}: {{ $ar ? $managingGroup->name_ar : $managingGroup->name_en }}
                    </flux:heading>
                    <p class="mt-1 text-xs text-text-muted"><span class="font-mono" dir="ltr">{{ $managingGroup->code }}</span> · <x-status.badge :status="$managingGroup->status" /></p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <flux:button href="{{ route('customers.groups.index', ['mode' => 'edit', 'group' => $managingGroup->id]) }}" size="sm" variant="subtle">{{ __('Edit') }}</flux:button>
                    <flux:button href="{{ route('customers.groups.index') }}" size="sm" variant="ghost">{{ __('Close') }}</flux:button>
                </div>
            </div>

            @if($managingGroup->status !== 'active')
                <p class="mb-4 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200">
                    {{ $ar ? 'هذه المجموعة غير نشطة حاليًا. فعّل المجموعة من «تعديل» أولًا لإضافة عملاء جدد.' : 'This group is inactive. Activate it in Edit before adding new customers.' }}
                </p>
            @endif

            <div class="grid gap-6 lg:grid-cols-2">
                <div class="space-y-3 rounded-xl border border-border p-4">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-sm font-bold">{{ $ar ? 'إضافة عملاء للمجموعة' : 'Add customers to group' }}</h3>
                        <flux:badge size="sm" color="zinc">{{ $availableCustomers->total() }}</flux:badge>
                    </div>
                    <form method="GET" action="{{ route('customers.groups.index') }}" class="flex flex-wrap gap-2">
                        <input type="hidden" name="mode" value="members">
                        <input type="hidden" name="group" value="{{ $managingGroup->id }}">
                        <input name="member_q" value="{{ $memberQuery }}" dir="auto" class="h-10 min-w-0 flex-1 rounded-xl border border-border bg-surface px-3 text-sm focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20" placeholder="{{ $ar ? 'ابحث باسم العميل أو الموبايل أو الكود' : 'Search customer name, phone, or code' }}">
                        <flux:button type="submit" size="sm" variant="primary" icon="magnifying-glass">{{ __('Search') }}</flux:button>
                        @if($memberQuery !== '')
                            <flux:button href="{{ route('customers.groups.index', ['mode' => 'members', 'group' => $managingGroup->id]) }}" size="sm" variant="ghost">{{ __('Reset') }}</flux:button>
                        @endif
                    </form>

                    @if($availableCustomers->isEmpty())
                        <p class="py-6 text-center text-sm text-text-muted">{{ $ar ? 'لا يوجد عملاء متاحون خارج هذه المجموعة.' : 'No customers available outside this group.' }}</p>
                    @else
                        <form method="POST" action="{{ route('customers.groups.customers.assign', $managingGroup->id) }}" x-data="{ selectedIds: [], ids: @js($availableCustomers->pluck('id')->values()->all()), toggleAll(checked) { this.selectedIds = checked ? this.ids.map(String) : []; } }" class="space-y-3">
                            @csrf
                            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-surface-muted px-3 py-2 text-xs">
                                <label class="inline-flex cursor-pointer items-center gap-2 font-semibold">
                                    <input type="checkbox" class="size-4 rounded border-border text-primary focus:ring-primary" x-on:change="toggleAll($event.target.checked)" x-bind:checked="ids.length > 0 && selectedIds.length === ids.length" @disabled($managingGroup->status !== 'active')>
                                    <span>{{ $ar ? 'تحديد الكل' : 'Select all' }}</span>
                                    <span class="text-text-muted" x-show="selectedIds.length > 0">(<span x-text="selectedIds.length"></span>)</span>
                                </label>
                                <flux:button type="submit" size="sm" variant="primary" x-bind:disabled="selectedIds.length === 0 || {{ $managingGroup->status !== 'active' ? 'true' : 'false' }}">
                                    {{ $ar ? 'إضافة المحددين للمجموعة' : 'Add selected to group' }}
                                </flux:button>
                            </div>
                            <div class="max-h-96 divide-y divide-border overflow-y-auto rounded-xl border border-border">
                                @foreach($availableCustomers as $candidate)
                                    <label class="flex cursor-pointer items-start gap-3 p-3 text-sm hover:bg-surface-muted/60">
                                        <input type="checkbox" name="customer_ids[]" value="{{ $candidate->id }}" x-model="selectedIds" class="mt-0.5 size-4 rounded border-border text-primary focus:ring-primary" @disabled($managingGroup->status !== 'active')>
                                        <span class="min-w-0 flex-1">
                                            <strong class="block truncate">{{ \App\Support\HumanName::name($candidate) }}</strong>
                                            <span class="block text-xs text-text-muted" dir="ltr">{{ $candidate->customer_code }} · {{ $candidate->phone_display }}</span>
                                            @if($candidate->group)
                                                <span class="mt-1 inline-block rounded bg-amber-100 px-1.5 py-0.5 text-[11px] font-semibold text-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                                                    {{ $ar ? 'المجموعة الحالية:' : 'Current group:' }} {{ $ar ? $candidate->group->name_ar : $candidate->group->name_en }}
                                                </span>
                                            @endif
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            <div>{{ $availableCustomers->links() }}</div>
                        </form>
                    @endif
                </div>

                <div class="space-y-3 rounded-xl border border-border p-4">
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="text-sm font-bold">{{ $ar ? 'العملاء الحاليون في المجموعة' : 'Current members' }}</h3>
                        <flux:badge size="sm" color="zinc">{{ $groupMembers->total() }}</flux:badge>
                    </div>
                    @if($groupMembers->isEmpty())
                        <p class="py-6 text-center text-sm text-text-muted">{{ $ar ? 'لا يوجد عملاء في هذه المجموعة بعد.' : 'No customers in this group yet.' }}</p>
                    @else
                        <div class="max-h-96 divide-y divide-border overflow-y-auto rounded-xl border border-border">
                            @foreach($groupMembers as $member)
                                <div class="flex items-center justify-between gap-3 p-3 text-sm">
                                    <div class="min-w-0 flex-1">
                                        <a href="{{ route('customers.show', $member) }}" class="block truncate font-semibold text-primary hover:underline">{{ \App\Support\HumanName::name($member) }}</a>
                                        <span class="block text-xs text-text-muted" dir="ltr">{{ $member->customer_code }} · {{ $member->phone_display }}</span>
                                    </div>
                                    <form method="POST" action="{{ route('customers.groups.customers.remove', [$managingGroup->id, $member->id]) }}">
                                        @csrf
                                        <flux:button type="submit" size="sm" variant="subtle" class="text-rose-700">{{ $ar ? 'إزالة' : 'Remove' }}</flux:button>
                                    </form>
                                </div>
                            @endforeach
                        </div>
                        <div>{{ $groupMembers->links() }}</div>
                    @endif
                </div>
            </div>
        </section>
        @endif

        <x-tables.data-panel :title="__('Company customer-group hierarchy')" :description="__('The list is paginated and filtered on the server.')">
            <x-slot:actions><flux:badge size="sm" color="zinc">{{ $groups->count() }} {{ __('groups') }}</flux:badge></x-slot:actions>
            <div class="overflow-x-auto">
                <table class="data-table min-w-full text-start text-sm">
                    <thead><tr><th>{{ __('Group') }}</th><th>{{ __('Parent') }}</th><th>{{ str_starts_with(app()->getLocale(), 'ar') ? 'قائمة الأسعار' : 'Price list' }}</th><th>{{ __('Customers') }}</th><th>{{ __('Status') }}</th><th class="text-end">{{ __('Action') }}</th></tr></thead>
                    <tbody>
                        @forelse ($groups as $group)
                            <tr>
                                <td style="padding-inline-start: {{ 1.25 + ($group->hierarchy_depth * 1.25) }}rem"><div class="font-semibold">{{ $group->hierarchy_depth ? '↳ ' : '' }}{{ str_starts_with(app()->getLocale(), 'ar') ? $group->name_ar : $group->name_en }}</div><div class="mt-1 text-xs text-text-muted" dir="auto">{{ str_starts_with(app()->getLocale(), 'ar') ? $group->name_en : $group->name_ar }}</div><div class="mt-1 text-xs"><span class="font-mono" dir="ltr">{{ $group->code }}</span> · {{ $group->hierarchy_path }}</div></td>
                                <td>{{ $group->parent ? (str_starts_with(app()->getLocale(), 'ar') ? $group->parent->name_ar : $group->parent->name_en) : __('Root group') }}</td>
                                <td>
                                    @if ($group->priceList)
                                        <flux:badge color="emerald" size="sm">{{ str_starts_with(app()->getLocale(), 'ar') ? $group->priceList->name_ar : $group->priceList->name_en }}</flux:badge>
                                    @else
                                        <span class="text-xs text-text-muted">{{ __('القطاعي الافتراضي') }}</span>
                                    @endif
                                </td>
                                <td class="tabular-nums">{{ $group->active_customers_count }}</td>
                                <td><x-status.badge :status="$group->status" /></td>
                                <td class="text-end">
                                    @can('customers.edit')
                                        <div class="inline-flex flex-wrap justify-end gap-1.5">
                                            <flux:button href="{{ route('customers.groups.index', ['mode' => 'members', 'group' => $group->id]) }}" size="sm" variant="subtle">{{ $ar ? 'إدارة العملاء' : 'Manage customers' }}</flux:button>
                                            <flux:button href="{{ route('customers.groups.index', ['mode' => 'edit', 'group' => $group->id]) }}" size="sm" variant="subtle">{{ __('Edit') }}</flux:button>
                                        </div>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6"><x-state.empty :title="__('No customer groups found.')" :description="__('Create a root group or broaden the search.')"><x-slot:action>@can('customers.edit')<flux:button href="{{ route('customers.groups.index', ['mode' => 'create']) }}" variant="primary" icon="plus">{{ __('Create root group') }}</flux:button>@endcan</x-slot:action></x-state.empty></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-tables.data-panel>
    </div>
</x-layouts::app>
