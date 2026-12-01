{{--
    "Buy X, get Y free" helper for a purchase line. UI only: it fills the line's existing bonus field
    ([data-line-bonus]) from the quantity ([data-line-quantity]); the saved document keeps the bonus quantity.
--}}
<div {{ $attributes->merge(['class' => 'col-span-12 flex flex-wrap items-center gap-x-3 gap-y-1.5 rounded-md border border-dashed border-emerald-300 bg-emerald-50/60 px-2 py-1.5 text-xs text-zinc-700 dark:border-emerald-800 dark:bg-emerald-950/20 dark:text-zinc-200']) }}
    data-bonus-offer
    x-data="{
        every: '', free: '', paid: 0, bonus: 0,
        line() { return this.$root.closest('[data-product-line]') },
        read() {
            this.paid = parseFloat(this.line()?.querySelector('[data-line-quantity]')?.value) || 0;
            this.bonus = parseFloat(this.line()?.querySelector('[data-line-bonus]')?.value) || 0;
        },
        apply() {
            this.read();
            const every = parseFloat(this.every) || 0, free = parseFloat(this.free) || 0;
            if (every <= 0 || free <= 0) return;
            const bonus = Math.floor(this.paid / every + 1e-9) * free;
            const input = this.line()?.querySelector('[data-line-bonus]');
            if (! input || (parseFloat(input.value) || 0) === bonus) { this.bonus = bonus; return; }
            input.value = String(bonus);
            input.dispatchEvent(new Event('input', { bubbles: true }));
            this.bonus = bonus;
        },
        fmt(n) { return Number(n.toFixed(3)).toString() },
    }"
    x-init="read(); line()?.addEventListener('input', (e) => { if (e.target.matches('[data-line-quantity]')) apply(); else if (e.target.matches('[data-line-bonus]')) read(); })"
>
    <span class="font-semibold text-emerald-800 dark:text-emerald-300">{{ __('Quantity offer — every') }}</span>
    <input type="number" min="0" step="any" x-model="every" x-on:input="apply()" class="h-8 w-20 rounded-md border-zinc-300 text-center text-sm dark:border-zinc-700 dark:bg-zinc-900" aria-label="{{ __('Quantity offer — every') }}" data-bonus-offer-every>
    <span>{{ __('units, the supplier gives') }}</span>
    <input type="number" min="0" step="any" x-model="free" x-on:input="apply()" class="h-8 w-16 rounded-md border-zinc-300 text-center text-sm dark:border-zinc-700 dark:bg-zinc-900" aria-label="{{ __('free units') }}" data-bonus-offer-free>
    <span>{{ __('free units') }}</span>
    <span class="ms-auto font-semibold" x-show="paid > 0" data-bonus-offer-summary>
        {{ __('You will receive') }}:
        <bdi class="font-mono text-sm" x-text="fmt(paid + bonus)"></bdi>
        (<bdi class="font-mono" x-text="fmt(paid)"></bdi> {{ __('units paid') }}
        <template x-if="bonus > 0"><span>+ <bdi class="font-mono text-emerald-700 dark:text-emerald-400" x-text="fmt(bonus)"></bdi> {{ __('units free') }}</span></template>)
    </span>
    <span class="basis-full text-[11px] text-zinc-500" x-show="every && free">{{ __('The bonus is calculated from the offer whenever the quantity changes.') }}</span>
</div>
