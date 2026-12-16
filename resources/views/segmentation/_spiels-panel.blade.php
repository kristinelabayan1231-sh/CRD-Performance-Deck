{{--
    The customer panel on the right of the tracker. Clicking a lead's row opens it (and the customer's Pancake chat in its
    own window on the left of the screen, as before); a row's text button opens it on Conversation or Order.
    Gold header: what they need (Wants to order / Needs reply, with the page's other replies), the customer, Call and the Pancake chat.
    It is only as tall as what it shows, up to the screen's height. Tabs: Conversation (their SMS chat, sms-panel.js), Order (their order
    history) and Spiels (the user's spiels, Settings → My Spiels, {name} and {product} filled in to copy; spiels.js).
    $rowOpen = false (the full views): a row click doesn't open it, only the text buttons do.
    The JSON is escaped with {{ }} (not @json, which splits its argument on commas and loses its escaping): an apostrophe
    in a spiel would otherwise end the attribute, and the broken JSON stops every row click on the page.
--}}
@php
    $tabButton = 'flex h-10 flex-1 items-center justify-center gap-1.5 rounded-t-[0.625rem] bg-ink/10 text-xs font-semibold text-ink hover:bg-ink/15 aria-selected:bg-white aria-selected:hover:bg-white';
    $headButton = 'flex h-10 flex-1 items-center justify-center gap-1.5 rounded-[0.625rem] bg-white/45 text-xs font-semibold text-ink hover:bg-white/70 disabled:opacity-60';
    $roundHead = 'grid size-8 shrink-0 place-items-center rounded-full bg-white/45 text-ink hover:bg-white/70';
    $docked ??= false;
@endphp
{{-- $docked (the Segmentation Tracker): on a wide screen it sits beside the list, sticky, instead of over it --}}
<aside hidden data-spiels-panel aria-label="Customer" data-spiels="{{ auth()->user()->spiels->map->only(['id', 'title', 'body'])->values()->toJson() }}"
       @if (! ($rowOpen ?? true)) data-row-open="off" @endif
       @class(['fixed top-2 right-2 z-40 flex max-h-[calc(100dvh-1rem)] w-[calc(100%-1rem)] flex-col overflow-hidden rounded-[1.25rem] bg-white shadow-2xl ring-[3px] ring-brand-500 sm:w-[24rem]',
               'lg:sticky lg:inset-auto lg:top-3 lg:z-10 lg:max-h-[calc(100dvh-1.5rem)] lg:w-auto lg:self-start lg:shadow-[0_22px_50px_-22px_rgb(0_0_0/0.35)]' => $docked])>
    <div data-panel-head class="shrink-0 bg-brand-500 px-3.5 pt-3 text-ink">
        {{-- What the customer needs (Wants to order / Needs reply), the other replies on the page, close --}}
        <div class="flex items-center gap-1.5">
            <p class="flex min-w-0 flex-1 items-center gap-1.5 text-[0.8125rem] font-bold">
                <svg class="size-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linejoin="round" d="M4 5h16v11H9l-5 4z"/></svg>
                <span class="truncate" data-panel-kick>Customer</span>
            </p>
            <span data-panel-pager hidden class="flex items-center gap-1 text-xs font-bold tabular-nums">
                <button type="button" data-panel-prev aria-label="Previous reply" title="Previous reply" class="{{ $roundHead }}">
                    <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m15 6-6 6 6 6"/></svg>
                </button>
                <span data-panel-pos></span>
                <button type="button" data-panel-next aria-label="Next reply" title="Next reply" class="{{ $roundHead }}">
                    <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m9 6 6 6-6 6"/></svg>
                </button>
            </span>
            <button type="button" data-spiels-close aria-label="Close" title="Close" class="{{ $roundHead }}">
                <svg class="size-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path stroke-linecap="round" d="M6 6l12 12M18 6 6 18"/></svg>
            </button>
        </div>

        <div class="mt-2 flex items-center gap-2.5">
            <span aria-hidden="true" data-panel-initials class="grid size-9 shrink-0 place-items-center rounded-full bg-white text-xs font-bold"></span>
            <div class="min-w-0">
                <h2 class="truncate font-display text-base leading-tight font-bold" data-spiels-customer></h2>
                <p class="flex flex-wrap gap-x-2 text-[0.6875rem] text-ink/80">
                    <span data-spiels-lead></span>
                    <span data-panel-cra></span>
                </p>
            </div>
        </div>

        {{-- Call (when the CRA's phone is linked) and the Pancake chat; the order history is the Order tab --}}
        <div class="my-2.5 flex gap-1.5">
            <button type="button" data-panel-call hidden class="{{ $headButton }}">
                <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/></svg>
                <span data-call-label>Call</span>
            </button>
            <p data-spiels-finding class="flex h-10 flex-1 items-center justify-center gap-1.5 rounded-[0.625rem] bg-white/30 text-[0.6875rem] text-ink/80" title="Finding the Pancake chat…">
                <svg class="size-4 animate-spin" fill="none" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                Pancake…
            </p>
            <div data-spiels-chat hidden class="flex flex-1">
                <button type="button" data-spiels-open-chat class="{{ $headButton }}" title="Pancake chat">
                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linejoin="round" d="M4 5h16v11H9l-5 4z"/></svg>
                    Pancake
                </button>
            </div>
            <div data-spiels-no-chat hidden class="flex flex-1" role="status">
                <button type="button" data-spiels-copy-phone class="{{ $headButton }}" title="No Pancake chat for this order: copy the number">Copy number</button>
            </div>
            {{-- Reserve (texted customers): the day their order is to be processed; the reserved day once reserved --}}
            <button type="button" data-panel-reserve hidden class="{{ $headButton }} whitespace-nowrap">
                <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path stroke-linecap="round" d="M16 3v4M8 3v4M3 10h18"/></svg>
                <span data-panel-reserve-label>Reserve</span>
            </button>
        </div>

        <div class="flex gap-1" role="tablist" aria-label="Customer">
            <button type="button" role="tab" data-panel-tab-button="conversation" aria-selected="false" hidden class="{{ $tabButton }}">
                <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linejoin="round" d="M4 5h16v11H9l-5 4z"/></svg>
                Conversation
            </button>
            <button type="button" role="tab" data-panel-tab-button="order" aria-selected="false" class="{{ $tabButton }}">
                <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 4h2l2.4 10.4a2 2 0 0 0 2 1.6h7.7a2 2 0 0 0 2-1.5L21 8H6M10 20h.01M17 20h.01"/></svg>
                Order
            </button>
            <button type="button" role="tab" data-panel-tab-button="spiels" aria-selected="true" class="{{ $tabButton }}">
                <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M7 8h10M7 12h6M5 4h14a1 1 0 0 1 1 1v11a1 1 0 0 1-1 1H9l-5 4V5a1 1 0 0 1 1-1Z"/></svg>
                Spiels
            </button>
        </div>
    </div>

    {{-- Conversation: the customer's SMS chat (sms-panel.js loads it when shown) --}}
    <div data-panel-pane="conversation" hidden class="min-h-0 flex-1 overflow-y-auto">
        {{-- As tall as the chat in it (sms-panel.js), so a short conversation keeps the panel short --}}
        <iframe title="SMS conversation" class="block h-64 w-full border-0" src="about:blank"></iframe>
    </div>

    {{-- Order: what they bought before (loaded when shown) --}}
    <div data-panel-pane="order" hidden class="min-h-0 flex-1 overflow-y-auto p-4">
        <h3 class="mb-3 text-xs font-semibold tracking-wide text-muted uppercase">Order history</h3>
        <ol data-panel-orders class="space-y-2"></ol>
        <p data-panel-orders-empty hidden class="rounded-xl border border-dashed border-line px-4 py-6 text-center text-sm text-muted">No earlier orders found.</p>
    </div>

    {{-- Spiels --}}
    <div data-panel-pane="spiels" class="min-h-0 flex-1 overflow-y-auto p-4">
        <div class="mb-3 flex items-center justify-between">
            <h3 class="text-xs font-semibold tracking-wide text-muted uppercase">My spiels</h3>
            <a href="{{ route('settings.spiels.index') }}" class="text-xs font-semibold text-ink hover:underline">Edit spiels</a>
        </div>
        <input type="search" data-spiels-search placeholder="Search spiels" aria-label="Search spiels"
               class="mb-3 h-10 w-full rounded-xl border border-line bg-white px-3 text-sm focus:border-brand-500 focus:ring-2 focus:ring-brand-200 focus:outline-none">
        <ul class="space-y-2" data-spiels-list></ul>
        <p data-spiels-empty hidden class="rounded-xl border border-dashed border-line px-4 py-6 text-center text-sm text-muted">
            No spiels yet. <a href="{{ route('settings.spiels.index') }}" class="font-semibold text-ink hover:underline">Add them in Settings → My Spiels</a>.
        </p>
        <p class="mt-3 text-xs text-muted">{name} and {product} are filled in for the customer.</p>
    </div>
</aside>
{{-- The panel's Reserve form, loaded when a texted customer's panel opens (reserve.js) --}}
<dialog id="panel-reserve-dialog" data-reserve-dialog aria-label="Reserve" class="m-auto w-[min(30rem,calc(100vw-2rem))] rounded-2xl border border-line bg-white p-0 text-left text-ink shadow-xl backdrop:bg-ink/45"></dialog>
