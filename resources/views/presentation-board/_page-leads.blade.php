{{-- How far the leads from the unpublished pages have got (PresentationBoardPageLeads, refreshed with the texting
     snapshot). $pageLeads = its last snapshot. --}}
@php
    $plTotals = $pageLeads['totals'];
    $plPct = fn (int|float $part, int|float $whole, int $digits = 1) => $whole > 0 ? number_format($part / $whole * 100, $digits).'%' : '—';
    // A bar's width: never 0 for a figure above 0, so a small one still shows.
    $plWidth = fn (int|float $part, int|float $whole) => $whole > 0 && $part > 0 ? max(1, round($part / $whole * 100, 1)) : 0;
    $plMonth = fn (?string $day) => $day ? \Carbon\CarbonImmutable::parse($day)->format('M Y') : '—';
    $plSplitDays = collect($pageLeads['pages'])->pluck('split_on')->filter()->unique()->sort()
        ->map(fn (string $day) => \Carbon\CarbonImmutable::parse($day)->format('M j'))->values()->all();
    $plBuilt = \Carbon\CarbonImmutable::parse($pageLeads['built_at'])->timezone(config('segmentation.timezone'));
    $plListedOnly = $plTotals['listed'] - min($plTotals['listed'], $plTotals['reached']);
    $plNotListed = max(0, $plTotals['set_aside'] - $plTotals['listed'] - max(0, $plTotals['reached'] - $plTotals['listed']));
    $plShare = \App\Services\ExclusiveLeads::pageDailyShare();
    $plSteps = [
        ['Set aside for a CRA', $plTotals['set_aside'], '100%'],
        ['Put on a CRA’s list', $plTotals['listed'], $plPct($plTotals['listed'], $plTotals['set_aside'])],
        ['Texted or catered', $plTotals['reached'], $plPct($plTotals['reached'], $plTotals['set_aside'])],
        ['Replied to the text', $plTotals['replied'], $plPct($plTotals['replied'], $plTotals['reached']).' of reached'],
        ['Reordered through a CRA', $plTotals['via_cra'], $peso($plTotals['via_cra_sales'])],
        ['Confirmed from our texts', $plTotals['from_texts'] ?? 0, $peso($plTotals['from_texts_sales'] ?? 0)],
    ];
@endphp

<style>
    .pl-wrap{background:var(--pb-glass);border:1px solid var(--pb-line);border-radius:16px;scroll-margin-top:16px}
    .pl-head{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px 16px;padding:12px 16px;border-bottom:1px solid var(--pb-line)}
    .pl-head h2{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0;font-size:16px;font-weight:700}
    .pl-mut{font-size:13px;line-height:1.45;color:var(--pb-muted)}
    .pl-pill{padding:3px 10px;border-radius:999px;background:var(--pb-pill);color:var(--pb-pill-text);font-size:12px;font-weight:600}
    .pl-hero{display:grid;grid-template-columns:minmax(0,5fr) minmax(0,7fr);gap:12px;padding:16px 16px 0}
    .pl-card{display:flex;flex-direction:column;align-items:flex-start;gap:5px;min-width:0;padding:14px 16px;border:1px solid var(--pb-line);border-radius:14px;background:var(--pb-glass);color:var(--pb-text)}
    .pl-sales{background:linear-gradient(90deg,var(--pb-sales-bg),transparent),var(--pb-glass)}
    .pl-lab{display:flex;align-items:center;gap:7px;font-size:13px;font-weight:600;color:var(--pb-soft)}
    .pl-lab i,.pl-key i{flex:none;width:9px;height:9px;border-radius:50%}
    .pl-big{font-size:42px;line-height:1.1;letter-spacing:-1px;color:var(--pb-sales)}
    .pl-num{font-size:28px;line-height:1.15;letter-spacing:-.5px}.pl-num small{font-size:16px;font-weight:500;letter-spacing:0;color:var(--pb-muted)}
    .pl-share{display:flex;width:100%;height:16px;margin-top:6px;border-radius:4px;overflow:hidden;background:var(--pb-track);gap:2px}.pl-share i{display:block;height:100%}
    .pl-key{display:flex;flex-wrap:wrap;gap:4px 14px;font-size:12px;color:var(--pb-soft)}.pl-key>span{display:flex;align-items:center;gap:6px}
    .pl-track{display:block;width:100%;height:12px;border-radius:4px;background:var(--pb-track);overflow:hidden}.pl-track i{display:block;height:100%;border-radius:0 4px 4px 0;background:#ffc21a}
    .pl-steps{display:grid;gap:9px;width:100%;padding:4px 0}.pl-steps>span{display:grid;grid-template-columns:170px minmax(0,1fr) 150px;gap:10px;align-items:center;font-size:13px;color:var(--pb-soft)}.pl-steps b{font-size:15px;color:var(--pb-text)}
    .pl-pages{padding:12px 16px 0}.pl-scroll{width:100%;overflow-x:auto}
    .pl-tbl{width:100%;min-width:900px;border-collapse:collapse;font-size:13px}.pl-tbl th{padding:0 10px 7px 0;text-align:left;font-size:12px;font-weight:600;color:var(--pb-muted);white-space:nowrap}
    .pl-tbl td{padding:9px 10px 9px 0;border-top:1px solid var(--pb-row);vertical-align:top;white-space:nowrap}.pl-tbl td:first-child{white-space:normal;min-width:190px}.pl-tbl .n{text-align:right}
    .pl-tbl small{display:block;font-size:12px;color:var(--pb-muted)}.pl-tbl tr.tot td{font-weight:700;border-top:1px solid var(--pb-line2)}
    .pl-wait{display:inline-block;margin-top:3px;padding:1px 8px;border-radius:999px;font-size:11px;font-weight:700;background:var(--pb-chip);color:var(--pb-soft)}
    .pl-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;padding:12px 16px 16px}
    .pl-row{display:flex;justify-content:space-between;width:100%;font-size:13px;color:var(--pb-muted)}.pl-row b{font-size:15px;color:var(--pb-text)}
    .pl-note{margin:0 16px 16px;padding:10px 12px;border-radius:10px;background:var(--pb-chip);font-size:13px;line-height:1.5;color:var(--pb-soft)}
    @@media(max-width:1000px){.pl-hero{grid-template-columns:minmax(0,1fr)}.pl-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @@media(max-width:560px){.pl-grid{grid-template-columns:minmax(0,1fr)}.pl-steps>span{grid-template-columns:minmax(0,1fr) auto}.pl-steps .pl-track{grid-column:1/-1;grid-row:2}}
</style>

<section id="page-leads" aria-labelledby="page-leads-title" class="pl-wrap">
    <header class="pl-head">
        <h2 id="page-leads-title">Leads from unpublished pages <span class="pl-pill">Split {{ implode(' and ', $plSplitDays) }} · as of {{ $plBuilt->format('M j') }}</span></h2>
        <span class="pl-mut">Old customers of pages that no longer post, split evenly to the CRAs</span>
    </header>

    <div class="pl-hero">
        <div class="pl-card pl-sales">
            <span class="pl-lab"><i style="background: var(--pb-sales)"></i>Reached so far</span>
            <strong class="pl-big">{{ $number($plTotals['reached']) }}</strong>
            <span class="pl-mut">of {{ $number($plTotals['set_aside']) }} leads set aside, {{ $plPct($plTotals['reached'], $plTotals['set_aside']) }}. Texted or catered by their CRA.</span>
            <span class="pl-share" aria-hidden="true">
                <i style="flex: 0 0 {{ $plWidth($plTotals['reached'], $plTotals['set_aside']) }}%; background: #ffc21a"></i>
                <i style="flex: 0 0 {{ $plWidth($plListedOnly, $plTotals['set_aside']) }}%; background: var(--pb-fsd)"></i>
            </span>
            <span class="pl-key">
                <span><i style="background: #ffc21a"></i>Reached {{ $number($plTotals['reached']) }}</span>
                <span><i style="background: var(--pb-fsd)"></i>On a list, not reached {{ $number($plListedOnly) }}</span>
                <span><i style="background: var(--pb-track)"></i>Not on a list yet {{ $number($plNotListed) }}</span>
            </span>
        </div>
        <div class="pl-card">
            <span class="pl-lab"><i style="background: #ffc21a"></i>From set aside to reorder</span>
            <span class="pl-steps">
                @foreach ($plSteps as [$plLabel, $plValue, $plOf])
                    <span>{{ $plLabel }}<span class="pl-track"><i style="width: {{ $plWidth($plValue, $plTotals['set_aside']) }}%"></i></span><span><b>{{ $number($plValue) }}</b> {{ $plOf }}</span></span>
                @endforeach
            </span>
            <span class="pl-mut">@if (($plTotals['from_texts'] ?? 0) > 0){{ $number($plTotals['from_texts']) }} confirmed {{ $plTotals['from_texts'] === 1 ? 'order' : 'orders' }} from our texts came from these leads, also counted in the texting section above. @endif{{ $number($plTotals['own']) }} more bought again on their own, through other sellers, without being reached.</span>
        </div>
    </div>

    <div class="pl-pages">
        <div class="pl-card">
            <span class="pl-lab"><i style="background: var(--pb-crd)"></i>The unpublished pages</span>
            <div class="pl-scroll">
                <table class="pl-tbl">
                    <thead><tr><th>Page</th><th>Delivered</th><th>Split</th><th class="n">Set aside</th><th class="n">On a list</th><th class="n">Reached</th><th class="n">Replied</th><th class="n">Reordered via CRA</th><th class="n">Bought on their own</th><th class="n">Not touched yet</th></tr></thead>
                    <tbody>
                        @foreach ($pageLeads['pages'] as $plPage)
                            <tr>
                                <td><b>{{ $plPage['name'] }}</b><small>Page {{ $plPage['id'] }}</small>@if ($plPage['listed'] === 0)<span class="pl-wait">Waiting its turn: newer leads go first</span>@endif</td>
                                <td>{{ $plMonth($plPage['from']) === $plMonth($plPage['to']) ? $plMonth($plPage['from']) : \Carbon\CarbonImmutable::parse($plPage['from'])->format('M').' – '.$plMonth($plPage['to']) }}</td>
                                <td>{{ $plPage['split_on'] ? \Carbon\CarbonImmutable::parse($plPage['split_on'])->format('M j') : '—' }}</td>
                                <td class="n">{{ $number($plPage['set_aside']) }}</td>
                                <td class="n">{{ $number($plPage['listed']) }}</td>
                                <td class="n">{{ $number($plPage['reached']) }}</td>
                                <td class="n">{{ $number($plPage['replied']) }}</td>
                                <td class="n">{{ $number($plPage['via_cra']) }}@if ($plPage['via_cra'] > 0)<small>{{ $peso($plPage['via_cra_sales']) }}</small>@endif</td>
                                <td class="n">{{ $number($plPage['own']) }}</td>
                                <td class="n">{{ $number($plPage['untouched']) }}</td>
                            </tr>
                        @endforeach
                        @if (count($pageLeads['pages']) > 1)
                            <tr class="tot"><td>All pages</td><td></td><td></td><td class="n">{{ $number($plTotals['set_aside']) }}</td><td class="n">{{ $number($plTotals['listed']) }}</td><td class="n">{{ $number($plTotals['reached']) }}</td><td class="n">{{ $number($plTotals['replied']) }}</td><td class="n">{{ $number($plTotals['via_cra']) }}@if ($plTotals['via_cra'] > 0)<small>{{ $peso($plTotals['via_cra_sales']) }}</small>@endif</td><td class="n">{{ $number($plTotals['own']) }}</td><td class="n">{{ $number($plTotals['untouched']) }}</td></tr>
                        @endif
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="pl-grid">
        @foreach ($pageLeads['cras'] as $plCra)
            <div class="pl-card">
                <span class="pl-lab"><i style="background: #ffc21a"></i>{{ $plCra['name'] }}</span>
                <strong class="pl-num">{{ $number($plCra['reached']) }} <small>reached</small></strong>
                <span class="pl-track" style="height: 8px; margin: 2px 0"><i style="width: {{ $plWidth($plCra['reached'], $plCra['set_aside']) }}%"></i></span>
                <span class="pl-row"><span>Set aside</span><b>{{ $number($plCra['set_aside']) }}</b></span>
                <span class="pl-row"><span>On her list</span><b>{{ $number($plCra['listed']) }}</b></span>
                <span class="pl-row"><span>Bought again</span><b>{{ $number($plCra['via_cra'] + $plCra['own']) }}</b></span>
            </div>
        @endforeach
    </div>

    <p class="pl-note">Each CRA gets up to {{ $plShare }} of these a day, shared with the free buddy split; the newest deliveries go first. “Bought again” counts any seller; {{ $number($plTotals['via_cra']) }} went through a CRA.</p>
</section>
