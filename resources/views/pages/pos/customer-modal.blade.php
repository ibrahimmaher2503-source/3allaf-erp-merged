<dialog id="pos-new-customer"
    @if($errors->hasAny(['phone','secondary_phone','first_name_ar','last_name_ar','email','invoice_delivery_method','customer','opening_debt','opening_debt_note']))x-data x-init="$nextTick(() => $el.showModal())" @endif
    class="m-auto h-[min(82vh,46rem)] max-h-[82vh] w-[min(96vw,74rem)] max-w-none overflow-hidden border border-border bg-surface p-0 text-start text-text-primary shadow-2xl backdrop:bg-slate-950/75"
    aria-labelledby="pos-customer-modal-title">
    <form method="POST" action="{{ route('pos.customer.create') }}" class="flex h-full min-h-0 flex-col"
        x-data="{ submitting: false }"
        x-on:submit="if (submitting) { $event.preventDefault() } else { submitting = true }">
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) \Illuminate\Support\Str::uuid()) }}">
        <header class="relative flex h-10 shrink-0 items-center border-b border-border bg-surface-muted px-4">
            <h2 id="pos-customer-modal-title" class="text-sm font-black">{{ __('Add New Customer') }}</h2>
            <button type="button" onclick="this.closest('dialog').close()" class="absolute right-3 top-1.5 flex size-7 items-center justify-center rounded-full border-2 border-surface bg-text-primary text-surface shadow focus-visible:outline-2 focus-visible:outline-primary" aria-label="{{ __('Close') }}"><flux:icon name="x-mark" class="size-4" /></button>
        </header>
        @error('customer')<p role="alert" class="mx-3 mt-2 border border-rose-200 bg-rose-50 p-2 text-xs font-bold text-rose-800 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-200">{{ $message }}</p>@enderror
        <div class="grid min-h-0 flex-1 overflow-y-auto bg-surface md:grid-cols-2" data-pos-customer-fields>
            <section class="space-y-2 border-b border-border p-3 md:border-b-0 md:border-e" aria-label="{{ __('Customer details') }}">
                <h3 class="border-b border-border bg-surface-muted px-2 py-1 text-xs font-bold text-text-primary">{{ __('Customer details') }}</h3>
                <div class="grid grid-cols-2 gap-x-2 gap-y-2">
                    <label class="col-span-2 text-[11px] font-semibold text-text-primary">{{ __('First name (Arabic)') }} *<input name="first_name_ar" value="{{ old('first_name_ar') }}" required dir="rtl" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"></label>
                    @error('first_name_ar')<p class="col-span-2 text-xs font-semibold text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
                    <label class="col-span-2 text-[11px] font-semibold text-text-primary">{{ __('Last name (Arabic)') }} *<input name="last_name_ar" value="{{ old('last_name_ar') }}" required dir="rtl" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"></label>
                    @error('last_name_ar')<p class="col-span-2 text-xs font-semibold text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
                    <label class="text-[11px] font-semibold text-text-primary">{{ __('Phone (mobile or landline)') }} *<input name="phone" value="{{ old('phone') }}" inputmode="tel" dir="ltr" placeholder="{{ __('e.g. 01012345678 or 0223456789') }}" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"></label>
                    <label class="text-[11px] font-semibold text-text-primary">{{ __('Secondary phone') }}<input name="secondary_phone" value="{{ old('secondary_phone') }}" inputmode="tel" dir="ltr" placeholder="{{ __('Optional mobile or landline number') }}" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"></label>
                    @error('phone')<p class="col-span-2 text-xs font-semibold text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
                    @error('secondary_phone')<p class="col-span-2 text-xs font-semibold text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
                    <label class="text-[11px] font-semibold text-text-primary">{{ __('First name (English, optional)') }}<input name="first_name_en" value="{{ old('first_name_en') }}" dir="ltr" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"></label>
                    <label class="text-[11px] font-semibold text-text-primary">{{ __('Last name (English, optional)') }}<input name="last_name_en" value="{{ old('last_name_en') }}" dir="ltr" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"></label>
                    <label class="col-span-2 text-[11px] font-semibold text-text-primary">{{ __('Arabic address') }}<input name="address_ar" value="{{ old('address_ar') }}" dir="rtl" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"></label>
                </div>
            </section>
            <section class="space-y-2 p-3" aria-label="{{ __('Account details') }}">
                <h3 class="border-b border-border bg-surface-muted px-2 py-1 text-xs font-bold text-text-primary">{{ __('Account details') }}</h3>
                <div class="grid grid-cols-2 gap-2">
                    <label class="text-[11px] font-semibold text-text-primary">{{ __('Customer code') }}<input readonly value="{{ __('Automatic after saving') }}" class="mt-0.5 h-8 w-full border border-border bg-surface-muted px-2 text-xs text-text-muted"></label>
                    <label class="text-[11px] font-semibold text-text-primary">{{ __('Invoice delivery') }}<select name="invoice_delivery_method" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"><option value="print" @selected(old('invoice_delivery_method', 'print')==='print')>{{ __('Print') }}</option><option value="email" @selected(old('invoice_delivery_method')==='email')>{{ __('Send by email') }}</option></select></label>
                    @error('invoice_delivery_method')<p class="col-span-2 text-xs font-semibold text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
                    <label class="col-span-2 text-[11px] font-semibold text-text-primary">{{ __('Email') }}<input name="email" type="email" value="{{ old('email') }}" dir="ltr" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"></label>
                    @error('email')<p class="col-span-2 text-xs font-semibold text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
                    <label class="col-span-2 text-[11px] font-semibold text-text-primary">{{ __('Customer group') }}<select name="customer_group_id" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"><option value="">{{ __('No group assigned') }}</option>@foreach($customerGroups as $group)<option value="{{ $group->id }}" @selected(old('customer_group_id')==$group->id)>{{ str_starts_with(app()->getLocale(), 'ar') ? $group->name_ar : $group->name_en }}</option>@endforeach</select></label>
                    @error('customer_group_id')<p class="col-span-2 text-xs font-semibold text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
                    <label class="col-span-2 text-[11px] font-semibold text-text-primary">{{ __('English address') }}<input name="address_en" value="{{ old('address_en') }}" dir="ltr" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"></label>
                    @can('customers.sensitive')
                        <div class="col-span-2 grid grid-cols-2 gap-2 border border-rose-200 bg-rose-50/60 p-2 dark:border-rose-900 dark:bg-rose-950/20">
                            <label class="text-[11px] font-semibold text-text-primary">{{ __('Previous debt (optional)') }}<input name="opening_debt" type="number" min="0.0001" step="0.0001" value="{{ old('opening_debt') }}" dir="ltr" placeholder="0.00" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"></label>
                            <label class="text-[11px] font-semibold text-text-primary">{{ __('Debt note') }}<input name="opening_debt_note" value="{{ old('opening_debt_note') }}" maxlength="500" class="mt-0.5 h-8 w-full border border-border bg-surface px-2 text-xs text-text-primary placeholder:text-text-muted focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"></label>
                            <p class="col-span-2 text-[11px] text-text-muted">{{ __('An amount the customer already owes from before. It is added to the customer account and shown in the customer profile.') }}</p>
                            @error('opening_debt')<p class="col-span-2 text-xs font-semibold text-rose-700 dark:text-rose-300">{{ $message }}</p>@enderror
                        </div>
                    @endcan
                    <p class="col-span-2 border-t border-border pt-2 text-[11px] text-text-muted">{{ __('Email delivery without an address falls back to print.') }}</p>
                </div>
            </section>
        </div>
        <footer class="grid h-11 shrink-0 grid-cols-2 border-t border-border text-sm font-black"><button type="button" onclick="this.closest('dialog').close()" class="bg-surface-muted text-text-primary hover:bg-border focus-visible:outline-2 focus-visible:outline-primary">{{ __('Cancel') }}</button><button type="submit" x-bind:disabled="submitting" class="bg-green-700 text-white hover:bg-green-800 focus-visible:outline-2 focus-visible:outline-green-300 disabled:cursor-not-allowed disabled:bg-zinc-400 disabled:text-zinc-100">{{ __('Save') }}</button></footer>
    </form>
</dialog>
