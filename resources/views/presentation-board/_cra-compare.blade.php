{{-- One CRA card's comparison: month $cur against month $base (null: nothing to compare), from $craFigures (one per board month). Uses the board's helpers. --}}
@php
    $now = $craFigures[$cur];
    $was = $base === null ? null : $craFigures[$base];
    $isOpenMonth = $isRunning && $cur === $monthCount - 1;
    $chipBase = 'display: inline-block; padding: 2px 7px; border-radius: 999px; font-size: 11px; font-weight: 700; white-space: nowrap; ';
    $tag = fn (string $text) => ['text' => $text, 'style' => $chipBase.'background: var(--pb-chip); color: var(--pb-muted)'];
    // Counts that build up day by day are compared at the running month's full-month pace, as the board's other chips.
    // Against a month she started partway through, gross and orders have no fair change, so that month is named instead.
    $flowChip = fn (string $key) => $was && ($was['part_month'] ?? false) && $now[$key] && $was[$key] ? $tag('part month')
        : ($was && $now[$key] && $was[$key] ? $chip($isOpenMonth ? $paced($now[$key]) : $now[$key], $was[$key]) : null);
    $plainChip = fn (string $key) => $was && $now[$key] !== null && $was[$key] ? $chip($now[$key], $was[$key]) : null;
    // Counts a day, whole numbers.
    $perDay = fn (?float $value) => $value === null ? '—' : number_format($value);
    $signedPeso = fn (?float $value) => $value === null ? '—' : ($value < 0 ? '−' : '').$peso(abs($value));
    // NI can be negative, so its change is in pesos, not %.
    $niChange = $was && $now['ni'] !== null && $was['ni'] !== null ? $now['ni'] - $was['ni'] : null;
    $compareRows = [
        ['Gross', $isOpenMonth ? 'paced in the change' : '', $now['gross'] ? $pesoShort($now['gross']) : '—', $was && $was['gross'] ? $pesoShort($was['gross']) : '—', $flowChip('gross')],
        ['Orders', '', $now['orders'] ? $number($now['orders']) : '—', $was && $was['orders'] ? $number($was['orders']) : '—', $flowChip('orders')],
        ['AOV', '', $peso($now['aov']), $was ? $peso($was['aov']) : '—', $plainChip('aov')],
        ['NI', 'from Nov', $signedPeso($now['ni']), $was ? $signedPeso($was['ni']) : '—', $niChange === null
            ? $tag($now['ni'] === null ? 'not yet' : 'first month')
            : ['text' => ($niChange > 0 ? '▲ +' : ($niChange < 0 ? '▼ −' : '')).$peso(abs($niChange)), 'style' => $chipBase.($niChange > 0 ? 'background: var(--pb-good-bg); color: var(--pb-good)' : ($niChange < 0 ? 'background: var(--pb-bad-bg); color: var(--pb-bad)' : 'background: var(--pb-chip); color: var(--pb-soft)'))]],
        // Capacity to convert: orders a day she had orders. Its parts (as the CVR Tracker labels them) only for the month shown, whole numbers.
        ['Average capacity to convert a day', ($now['leads_per_day'] ?? null) ? 'of an average of '.$perDay($now['leads_per_day']).' leads a day · '.number_format(($now['convert_per_day'] ?? 0) / $now['leads_per_day'] * 100).'%' : 'customers a day', $perDay($now['convert_per_day'] ?? null), $was ? $perDay($was['convert_per_day'] ?? null) : '—', $plainChip('convert_per_day')],
        ...(($now['convert_per_day'] ?? null) === null ? [] : array_values(array_filter([
            ['Segmentation', '', $perDay($now['segmentation_per_day']), '', null, true],
            ['Broadcast', '', $perDay($now['broadcast_per_day']), '', null, true],
            // Only months before the tags started (Jul 9, 2026) have untagged orders.
            ($now['untagged_per_day'] ?? 0) >= .5 ? ['Not tagged yet', '', $perDay($now['untagged_per_day']), '', null, true] : null,
            ['Pancake engagements', '', $perDay($now['engagements_per_day']), '', null, true],
        ]))),
    ];
@endphp
<div class="flex flex-col gap-1.5">
    <div class="flex flex-wrap items-baseline justify-between gap-1.5">
        <h4 style="margin: 0; font-size: 12px; font-weight: 700; letter-spacing: .02em; text-transform: uppercase; color: var(--pb-muted)">{{ $monthName($months[$cur]) }} vs {{ $base === null ? '—' : $months[$base]['label'] }}</h4>
        <span style="font-size: 11px; color: var(--pb-muted)">{{ $hint }}</span>
    </div>
    {{-- Labels wrap so the Change column stays inside the card; the wrapper scrolls rather than spill into the next card. --}}
    <div style="overflow-x: auto; max-width: 100%">
    <table style="width: 100%; border-collapse: collapse; font-size: 13px">
        <thead>
            <tr style="font-size: 11px; text-align: right; color: var(--pb-muted)">
                <th scope="col" style="text-align: left; font-weight: 600; padding: 4px 0">Figure</th>
                <th scope="col" style="font-weight: 700; padding: 4px 4px; color: var(--pb-text); white-space: nowrap">{{ $monthName($months[$cur]) }}</th>
                <th scope="col" style="font-weight: 600; padding: 4px 4px; white-space: nowrap">{{ $base === null ? '—' : $months[$base]['label'] }}</th>
                <th scope="col" style="font-weight: 600; padding: 4px 0 4px 4px; white-space: nowrap">Change</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($compareRows as $compareRow)
                @php
                    [$label, $about, $nowText, $wasText, $change] = $compareRow;
                    // A part of the row above (capacity's calls and chats): indented and lighter, without a change.
                    $isPart = $compareRow[5] ?? false;
                @endphp
                <tr style="text-align: right; {{ $isPart ? 'font-size: 12px; color: var(--pb-soft)' : 'border-top: 1px solid var(--pb-row)' }}">
                    <th scope="row" style="text-align: left; font-weight: {{ $isPart ? 500 : 600 }}; padding: {{ $isPart ? '2px 0 2px 12px' : '6px 0' }}; white-space: normal; min-width: 96px">{{ $isPart ? '· ' : '' }}{{ $label }}@if ($about)<span style="{{ $isPart ? 'margin-left: 4px' : 'display: block' }}; font-size: 10px; font-weight: 500; color: var(--pb-muted)">{{ $about }}</span>@endif</th>
                    <td style="padding: {{ $isPart ? '2px 4px' : '6px 4px' }}; font-weight: {{ $isPart ? 600 : 700 }}; white-space: nowrap; {{ $label === 'NI' && $now['ni'] !== null ? 'color: '.($now['ni'] < 0 ? $lost : $added) : '' }}">{{ $nowText }}</td>
                    <td style="padding: {{ $isPart ? '2px 4px' : '6px 4px' }}; white-space: nowrap; color: var(--pb-soft)">{{ $wasText }}</td>
                    <td style="padding: {{ $isPart ? '2px 0 2px 4px' : '6px 0 6px 4px' }}; white-space: nowrap">@if ($change)<span style="{{ $change['style'] }}">{{ $change['text'] }}</span>@elseif (! $isPart)<span style="font-size: 12px; color: var(--pb-muted)">—</span>@endif</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    </div>
</div>
