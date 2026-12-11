@use('Carbon\CarbonImmutable')
@php
    $link = fn (CarbonImmutable $m, ?bool $edit = null) => route('actual-income.index', array_filter(['month' => $m->format('Y-m'), 'edit' => ($edit ?? $canEdit) ? 1 : null]));
@endphp

<x-layouts.app title="Actual Income">
    <div class="space-y-4" data-actual-income data-url="{{ route('actual-income.update') }}" data-cards-url="{{ $link($month) }}" data-month="{{ $month->format('Y-m') }}">
        <header class="flex flex-wrap items-center justify-between gap-4">
            <h1 class="text-xl font-semibold">Actual Income <span class="page-sub text-sm font-normal text-muted">The month's CRD and CRA income statements</span></h1>

            <div class="flex items-center gap-2">
                <form method="GET" action="{{ route('actual-income.index') }}" class="flex h-9 items-center rounded-lg border border-line bg-white text-sm">
                    <a href="{{ $link($month->subMonth()) }}" class="grid h-full w-8 place-items-center rounded-l-lg text-muted hover:text-brand-600" aria-label="Previous month">‹</a>
                    @if ($canEdit)
                        <input type="hidden" name="edit" value="1">
                    @endif
                    <input type="month" name="month" value="{{ $month->format('Y-m') }}" required onchange="this.value && this.form.submit()"
                           aria-label="Month" class="h-full border-0 bg-transparent px-1 text-sm font-semibold text-ink focus:ring-2 focus:ring-brand-200 focus:outline-none">
                    <a href="{{ $link($month->addMonth()) }}" class="grid h-full w-8 place-items-center rounded-r-lg text-muted hover:text-brand-600" aria-label="Next month">›</a>
                </form>
                @if ($data['locked'])
                    <span class="inline-flex h-9 items-center gap-1.5 rounded-full border border-[#e0b400] bg-[#fff6d6] px-3 text-xs font-semibold text-ink">
                        <svg aria-hidden="true" class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
                        Locked {{ $data['locked']['at'] }}@if ($data['locked']['by']) by {{ $data['locked']['by'] }}@endif
                    </span>
                    @if ($canManage)
                        <form method="POST" action="{{ route('actual-income.unlock') }}" data-confirm="Unlock {{ $month->format('F Y') }}? Its cards are worked out again from the orders and typed amounts, so its figures can move."
                              onsubmit="return confirm(this.dataset.confirm)">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="month" value="{{ $month->format('Y-m') }}">
                            <button class="inline-flex h-9 items-center rounded-lg border border-line bg-white px-4 text-sm font-semibold text-brand-700 hover:border-brand-400">Unlock</button>
                        </form>
                    @endif
                @elseif ($canManage)
                    @if ($canEdit)
                        <a href="{{ $link($month, false) }}" class="inline-flex h-9 items-center rounded-lg bg-brand-600 px-4 text-sm font-semibold text-white hover:bg-brand-700">Done</a>
                    @else
                        <a href="{{ $link($month, true) }}" class="inline-flex h-9 items-center rounded-lg border border-line bg-white px-4 text-sm font-semibold text-brand-700 hover:border-brand-400">Edit</a>
                    @endif
                    <form method="POST" action="{{ route('actual-income.lock') }}"
                          data-confirm="Lock {{ $month->format('F Y') }}? Every card's figures are saved as they are now. Order status changes, Monthly MNI and typed amounts will no longer move this month, and Edit is turned off while it's locked."
                          onsubmit="return confirm(this.dataset.confirm)">
                        @csrf
                        <input type="hidden" name="month" value="{{ $month->format('Y-m') }}">
                        <button class="inline-flex h-9 items-center gap-1.5 rounded-lg bg-ink px-4 text-sm font-semibold text-white hover:bg-black"><svg aria-hidden="true" class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg> Lock month</button>
                    </form>
                @endif
            </div>
        </header>

        <details class="hint">
            <summary>How it works</summary>
        <div role="note" class="rounded-lg border border-[#e0b400]/60 bg-[#fff6d6] px-4 py-2 text-sm text-[#473821]">
            @if ($data['locked'])
                <span class="font-semibold">Locked:</span> {{ $month->format('F Y') }} shows the figures saved when it was locked. Orders delivered, returned or cancelled after that, Monthly MNI changes and typed amounts don't change this month.
                @if ($canManage)
                    Click Unlock to work it out again.
                @endif
            @elseif ($data['fromSheet'])
                <span class="font-semibold">From the CRD Sales Report sheet:</span> {{ $month->format('F Y') }} shows the sheet's Actual Income as it is, every line.
                @if ($canEdit)
                    Type over a line in its box; it saves when you leave the box, and that card's AOV, Unfulfilled Sales, Gross Profit, totals and NET INCOME move with it.
                @elseif ($canManage)
                    Click Edit to correct a line.
                @endif
            @else
            <span class="font-semibold">How it works:</span>
            @if (\App\Services\ActualIncome::isFilled($month))
                each CRA card's Orders, Gross, Cancelled, Fulfilled (on the way), Returns/Returning, Delivered and Product Cost come from the CRA's orders by their status now, as the Daily I.S. counts them;
                @if ($canEdit)
                    type in a box to replace one (empty goes back to the orders), and type the other amounts; each saves when you leave the box. Click Done when finished.
                @elseif ($canManage)
                    click Edit to replace one or type the other amounts.
                @else
                    the other amounts are typed in by the CRA Supervisor or Team Lead.
                @endif
            @elseif ($canEdit)
                type the amounts in the boxes; each saves when you leave the box and the cards update. Click Done when finished.
            @elseif ($canManage)
                click Edit to type the amounts.
            @else
                the amounts are typed in by the CRA Supervisor or Team Lead.
            @endif
            @if ($data['staff']->isNotEmpty())
                {{ $data['staff']->map(fn ($row) => $row->position)->implode(', ') }}: own card, Salaries from CRD - MC (not shared into the CRAs' salaries here), other lines typed in; not on the Daily I.S. or CRA Gross Sales & IBSC.
            @endif
            On a CRA card: Unfulfilled Sales = Gross − Cancelled − Fulfilled − Returns/Returning − Delivered; Conversion Rate = Orders ÷ Leads; AOV = Gross Sales ÷ Orders;
            VAT on COD Fee is typed on every card (the CRD's own too) and its % is of Cancelled Sales.
            Shipping Fee = Orders × ₱75, COD Fee = Delivered × 2%, Fulfillment Fee = Orders × ₱25; Product Research = the CRD's ÷ 3;
            Salaries, 13th Month, SIL and Government Benefits are the CRA's 1M Monthly MNI figures.
            Gross Profit = Delivered − Tax Allocation − Product Cost. Income Before OPEX = Gross Profit − Total Selling Costs. NET INCOME = Income Before OPEX − Total Operating Costs.
            @endif
        </div>
        </details>


        @unless ($data['locked'])
            <p class="flex items-center gap-2 text-xs text-muted">
                <span aria-hidden="true" class="inline-block h-3 w-5 rounded-sm bg-[#fff6d6] shadow-[inset_3px_0_0_#e0b400]"></span>
                {{ $month->format('F Y') }} isn't locked yet, so each card's Gross Sales (highlighted) can still change.
            </p>
        @endunless

        <div data-actual-income-cards>
            @include('actual-income._cards')
        </div>
    </div>
</x-layouts.app>
