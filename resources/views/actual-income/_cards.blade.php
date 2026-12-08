@use('App\Services\ActualIncome')
{{--
    The CRD card and a card per CRA, laid out like the CRD sheet. Re-drawn after each amount is saved
    (X-Actual-Income-Cards). Money lines show their % of the card's Gross Sales; breakdown lines (ActualIncome::PARENTS)
    sit indented under their line and show their % of it.
--}}
@php
    $cards = collect([['title' => 'Customer Retention Department', 'sub' => 'All CRAs', 'cra' => null, 'staff' => null, 'figures' => $data['department'], 'typed' => $data['typed']['department'], 'filled' => [], 'department' => true]])
        ->concat($cras->map(fn ($cra) => ['title' => $cra->displayName(), 'sub' => 'CRA', 'cra' => $cra->id, 'staff' => null, 'figures' => $data['cras'][$cra->id], 'typed' => $data['typed']['cras'][$cra->id] ?? [], 'filled' => $data['fromOrders'][$cra->id] ?? [], 'department' => false]))
        // Staff cards (config actual_income.staff): their CRD - MC name and position
        ->concat($data['staff']->map(fn ($row) => ['title' => $row->name ?: $row->position, 'sub' => $row->position, 'cra' => null, 'staff' => $row->id, 'figures' => $data['staffCards'][$row->id], 'typed' => $data['typed']['staff'][$row->id] ?? [], 'filled' => [], 'department' => false]));
    $box = 'h-7 w-full rounded-md border border-line bg-white px-1.5 text-right text-[0.8125rem] font-semibold tabular-nums placeholder:font-normal placeholder:text-muted/60 focus:border-brand-400 focus:bg-white focus:ring-2 focus:ring-brand-200 focus:outline-none';
@endphp

<div class="x-scrollbar flex snap-x items-start gap-3 overflow-x-auto pb-2" tabindex="0" aria-label="CRD and CRA cards, scroll sideways">
    @foreach ($cards as $card)
        @php
            $f = $card['figures'];
        @endphp
        <article class="w-[350px] shrink-0 snap-start overflow-hidden rounded-2xl border border-line bg-white shadow-sm" aria-label="{{ $card['title'] }}">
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
                                $kind === 'ratio' => number_format($value, 2),
                                default => number_format($value, 2),
                            };
                            $isKpi = in_array($key, ['roas', 'standard_cost_per_message', 'actual_cost_per_message', 'target_leads', 'orders', 'conversion', 'aov'], true);
                            $parent = ActualIncome::PARENTS[$key] ?? null;
                            $base = $parent !== null ? $f[$parent] : $f['gross'];
                            // A sheet month's lines are typed over as they are; a typed month's boxes hold what was typed.
                            $typable = $canEdit && ($data['fromSheet'] ? in_array($key, $sheetInputs, true) : $source === 'input');
                            $boxValue = $data['fromSheet'] ? ($value ? number_format($value, 2) : '') : (isset($card['typed'][$key]) ? number_format($card['typed'][$key], 2) : '');
                            // A line filled from the CRA's orders shows that amount until one is typed (empty goes back to it).
                            $fromOrders = $card['filled'][$key] ?? null;
                        @endphp
                        <tr @class([
                            'font-semibold text-ink' => $isKpi || $key === 'gross',
                            'text-[#5f5b6b]' => $kind === 'money' && ! $isKpi && $key !== 'gross' && $parent === null,
                            'text-muted italic' => $parent !== null,
                            'border-y-[1.5px] border-ink font-bold' => $kind === 'subtotal',
                            'border-t-[1.5px] border-ink font-bold' => $kind === 'total',
                            'border-y-[3px] border-double border-ink font-bold' => $kind === 'net',
                            'text-coral-700' => $kind === 'net' && $value < 0,
                        ])>
                            <td @class(['truncate py-0.5 pr-1.5', 'pl-3' => $parent === null, 'pl-7' => $parent !== null]) title="{{ $label }}">{{ $label }}</td>
                            @if ($typable)
                                <td class="py-0.5 pr-1.5">
                                    <input type="text" inputmode="decimal" data-actual-income-input data-cra="{{ $card['cra'] }}" data-staff="{{ $card['staff'] }}" data-field="{{ $key }}"
                                           value="{{ $boxValue }}" placeholder="{{ $fromOrders !== null ? number_format($fromOrders, 2) : '0.00' }}"
                                           @if ($fromOrders !== null) title="From the orders: {{ number_format($fromOrders, 2) }}. Type to replace it; empty goes back to it." @endif
                                           aria-label="{{ $label }} for {{ $card['title'] }}" class="{{ $box }}">
                                </td>
                            @else
                                <td class="py-0.5 pr-1.5 text-right"><span class="block px-1.5 py-0.5">{{ $shown }}</span></td>
                            @endif
                            <td class="py-0.5 pr-3 text-right text-xs">
                                @if (! $isKpi && $base > 0)
                                    {{ number_format($value / $base * 100, 2) }}%
                                @endif
                            </td>
                        </tr>
                        @if ($key === 'gross_profit')
                            {{-- Gross Sales again under Gross Profit, as on the sheet --}}
                            <tr class="font-semibold text-ink">
                                <td class="py-0.5 pr-1.5 pl-3"></td>
                                <td class="py-0.5 pr-1.5 text-right"><span class="block px-1.5 py-0.5">{{ number_format($f['gross'], 2) }}</span></td>
                                <td class="py-0.5 pr-3 text-right text-xs">@if ($f['gross'] > 0)100.00%@endif</td>
                            </tr>
                        @endif
                        @if ($key === 'aov')
                            <tr><td colspan="3" class="h-2"></td></tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </article>
    @endforeach
</div>
