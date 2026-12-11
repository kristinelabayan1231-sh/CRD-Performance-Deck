{{--
    The CRD card and a card per CRA, laid out like the CRD sheet. Re-drawn after each amount is saved
    (X-Actual-Income-Cards); the data-* attributes let actual-income.js move the totals while a box is typed in. Money lines show their % of the card's Gross Sales (VAT on COD Fee: of Cancelled Sales, ActualIncome::PERCENT_OF).
--}}
@use('App\Services\ActualIncome')
@php
    $cards = collect([['title' => 'Customer Retention Department', 'sub' => 'All CRAs', 'cra' => null, 'staff' => null, 'figures' => $data['department'], 'typed' => $data['typed']['department'], 'filled' => [], 'department' => true]])
        ->concat($cras->map(fn ($cra) => ['title' => $cra->displayName(), 'sub' => 'CRA', 'cra' => $cra->id, 'staff' => null, 'figures' => $data['cras'][$cra->id], 'typed' => $data['typed']['cras'][$cra->id] ?? [], 'filled' => $data['fromOrders'][$cra->id] ?? [], 'department' => false]))
        // Staff cards (config actual_income.staff): their CRD - MC name and position
        ->concat($data['staff']->map(fn ($row) => ['title' => $row->name ?: $row->position, 'sub' => $row->position, 'cra' => null, 'staff' => $row->id, 'figures' => $data['staffCards'][$row->id], 'typed' => $data['typed']['staff'][$row->id] ?? [], 'filled' => [], 'department' => false]));
    // Until the month is locked its Gross Sales can still move (orders, typed amounts), so that line is highlighted on every card.
    $unlocked = ! $data['locked'];
    $box = 'h-7 w-full rounded-md border border-line bg-white px-1.5 text-right text-[0.8125rem] font-semibold tabular-nums placeholder:font-normal placeholder:text-muted/60 focus:border-brand-400 focus:bg-white focus:ring-2 focus:ring-brand-200 focus:outline-none';
@endphp

<div class="x-scrollbar flex snap-x items-start gap-3 overflow-x-auto pb-2" tabindex="0" aria-label="CRD and CRA cards, scroll sideways"
     data-from-sheet="{{ $data['fromSheet'] ? 1 : 0 }}" data-cra-count="{{ max($cras->count(), 1) }}" data-research-split="{{ ActualIncome::PRODUCT_RESEARCH_SPLIT }}"
     data-shipping-per-order="{{ ActualIncome::SHIPPING_PER_ORDER }}" data-fulfillment-per-order="{{ ActualIncome::FULFILLMENT_PER_ORDER }}" data-cod-rate="{{ ActualIncome::COD_RATE }}">
    @foreach ($cards as $card)
        @php
            $f = $card['figures'];
        @endphp
        <article class="w-[350px] shrink-0 snap-start overflow-hidden rounded-2xl border border-line bg-white shadow-sm" aria-label="{{ $card['title'] }}"
                 data-actual-income-card="{{ $card['department'] ? 'department' : ($card['staff'] ? 'staff' : 'cra') }}">
            <header @class([
                'flex min-h-10 items-center justify-between gap-2 border-b px-3 py-2 text-[0.8125rem] font-bold whitespace-nowrap',
                'border-brand-700 bg-gradient-to-r from-brand-600 to-brand-700 text-white' => $card['department'],
                'border-brand-200 bg-gradient-to-r from-brand-100 to-brand-50 text-ink' => ! $card['department'],
            ])>
                <span class="flex min-w-0 items-center gap-2">
                    <span aria-hidden="true" @class(['size-3 shrink-0 rounded', 'bg-white' => $card['department'], 'bg-gradient-to-br from-brand-500 to-brand-700' => ! $card['department']])></span>
                    <span class="truncate uppercase" title="{{ $card['title'] }}{{ $card['staff'] ? ' · '.$card['sub'] : '' }}">{{ $card['title'] }}</span>
                </span>
                <span @class(['shrink-0 text-xs font-medium', 'text-white/80' => $card['department'], 'text-muted' => ! $card['department']])>{{ $month->format('M Y') }}</span>
            </header>
            <table class="w-full table-fixed text-[0.8125rem] tabular-nums">
                <colgroup><col><col class="w-[7.5rem]"><col class="w-16"></colgroup>
                <tbody>
                    @foreach ($data['lines'] as [$label, $key, $kind, $crdSource, $craSource])
                        @if ($kind === 'section')
                            <tr>
                                <td colspan="3" class="truncate px-3 pt-3 pb-1 text-xs font-bold tracking-wide text-muted uppercase">{{ $label }}</td>
                            </tr>
                            @continue
                        @endif
                        @php
                            $source = $card['department'] ? $crdSource : $craSource;
                            $value = $f[$key];
                            $shown = match (true) {
                                $value === null => '—',
                                $kind === 'percent' => number_format($value * 100, 2).'%',
                                default => number_format($value, 2),
                            };
                            $isKpi = in_array($key, ['target_leads', 'orders', 'conversion', 'aov'], true);
                            $base = $f[ActualIncome::PERCENT_OF[$key] ?? 'gross'];
                            // A sheet month's lines are typed over as they are; a typed month's boxes hold what was typed.
                            $typable = $canEdit && ($data['fromSheet'] ? in_array($key, $sheetInputs, true) : $source === 'input');
                            $boxValue = $data['fromSheet'] ? ($value ? number_format($value, 2) : '') : (isset($card['typed'][$key]) ? number_format($card['typed'][$key], 2) : '');
                            // A line filled from the CRA's orders shows that amount until one is typed (empty goes back to it).
                            $fromOrders = $card['filled'][$key] ?? null;
                        @endphp
                        <tr data-line="{{ $key }}" data-kind="{{ $kind }}" data-value="{{ $value }}" data-crd-source="{{ $crdSource }}" data-cra-source="{{ $craSource }}" @class([
                            'font-semibold text-ink' => $isKpi || $key === 'gross',
                            'bg-[#fff6d6] shadow-[inset_3px_0_0_#e0b400]' => $key === 'gross' && $unlocked,
                            'text-[#5f5b6b]' => $kind === 'money' && ! $isKpi && $key !== 'gross',
                            'border-y-[1.5px] border-ink font-bold' => $kind === 'subtotal',
                            'border-t-[1.5px] border-ink font-bold' => $kind === 'total',
                            'border-y-[3px] border-double border-ink font-bold' => $kind === 'net',
                            'text-coral-700' => $kind === 'net' && $value < 0,
                        ])>
                            <td class="truncate py-0.5 pr-1.5 pl-3" title="{{ $key === 'gross' && $unlocked ? $label.': not locked yet, so it can still change' : $label }}">{{ $label }}@if ($key === 'gross' && $unlocked)<span class="sr-only"> (not locked yet)</span>@endif</td>
                            @if ($typable)
                                <td class="py-0.5 pr-1.5">
                                    <input type="text" inputmode="decimal" data-actual-income-input data-cra="{{ $card['cra'] }}" data-staff="{{ $card['staff'] }}" data-field="{{ $key }}"
                                           value="{{ $boxValue }}" placeholder="{{ $fromOrders !== null ? number_format($fromOrders, 2) : '0.00' }}"
                                           @if ($fromOrders !== null) title="From the orders: {{ number_format($fromOrders, 2) }}. Type to replace it; empty goes back to it." @endif
                                           aria-label="{{ $label }} for {{ $card['title'] }}" class="{{ $box }}">
                                </td>
                            @else
                                <td class="py-0.5 pr-1.5 text-right"><span class="block px-1.5 py-0.5" data-shown>{{ $shown }}</span></td>
                            @endif
                            <td class="py-0.5 pr-3 text-right text-xs" @unless ($isKpi) data-percent-of="{{ ActualIncome::PERCENT_OF[$key] ?? 'gross' }}" @endunless>
                                @if (! $isKpi && $base > 0)
                                    {{ number_format($value / $base * 100, 2) }}%
                                @endif
                            </td>
                        </tr>
                        @if ($key === 'aov')
                            <tr><td colspan="3" class="h-2"></td></tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </article>
    @endforeach
</div>
