{{-- One exclusive CRA's leads, as the Exclusive Leads Dashboard counts them, a month at a time. Uses the board's helpers. --}}
@php
    $cra = $exclusiveCra['user'];
    $byMonth = $exclusiveCra['months'];
    $sourceLabels = \App\Http\Controllers\ExclusiveLeadController::SOURCE_LABELS;
    // Board months, null before the CRA's exclusive start.
    $per = fn (callable $value) => array_map(fn (array $month) => isset($byMonth[$month['key']]) ? $value($byMonth[$month['key']]) : null, $months);
    $sum = fn (callable $value) => array_sum(array_map($value, $byMonth));
    $bought = fn (array $entry) => $entry['figures']['actual']['repeat'] + $entry['figures']['actual']['retained'];
    $latestKey = array_key_last($byMonth);
    $latest = $byMonth[$latestKey];
    $latestLabel = \Carbon\CarbonImmutable::parse($latestKey.'-01')->format('M');
    $latestRunning = $isRunning && $latestKey === $lastKey;
    // Her months within the range (the board's month indexes), named as the board names them.
    $ownIndexes = collect($months)->filter(fn (array $month) => isset($byMonth[$month['key']]))->map(fn () => true)->all();
    $ownLabels = array_values(array_column(array_intersect_key($months, $ownIndexes), 'label'));
    $ownVersus = count($ownLabels) > 1 ? ($latestRunning ? $monthName($lastMonth) : end($ownLabels)).' vs '.$ownLabels[0] : '';
    $leadsTotal = $sum(fn (array $entry) => $entry['figures']['actual']['unique_leads']);
    $exclusiveGross = $sum(fn (array $entry) => $entry['sales']['exclusive']['gross']);
    $exclusiveOrders = $sum(fn (array $entry) => $entry['sales']['exclusive']['orders']);
    $exTiles = [
        ['Leads on her list', 'Leads still hers on the month\'s lists, each once. Target '.$number($latest['figures']['targets']['leads']).' a month.',
            $per(fn (array $entry) => $entry['figures']['actual']['unique_leads']), $compact, true, false, $number($leadsTotal), 'of '.$number($sum(fn (array $entry) => $entry['figures']['targets']['leads'])).' target'],
        ['Confirmed orders', 'From customers on her lists, POS sales included; November also counts her normal orders. Target '.$number($latest['figures']['targets']['confirmed_orders']).' this month.',
            $per(fn (array $entry) => $entry['figures']['actual']['confirmed']), $compact, true, false, $number($sum(fn (array $entry) => $entry['figures']['actual']['confirmed'])),
            // How many came from repeat (CRD) and retained (FSD) customers.
            'orders · '.$number($sum(fn (array $entry) => $entry['figures']['actual']['confirmed_by_type']['repeat'] ?? 0)).' repeat · '.$number($sum(fn (array $entry) => $entry['figures']['actual']['confirmed_by_type']['retained'] ?? 0)).' retained'],
        // How many of her leads ordered: confirmed orders ÷ leads on her list.
        ['Conversion', 'Confirmed orders ÷ leads on her list: how many of her leads ordered.',
            $per(fn (array $entry) => $entry['figures']['actual']['unique_leads'] ? $entry['figures']['actual']['confirmed'] / $entry['figures']['actual']['unique_leads'] : null), $percent, false, true,
            $percent($leadsTotal ? $sum(fn (array $entry) => $entry['figures']['actual']['confirmed']) / $leadsTotal : null),
            $number($sum(fn (array $entry) => $entry['figures']['actual']['confirmed'])).' orders of '.$number($leadsTotal).' leads'],
        ['Exclusive sales', 'Her sales to her exclusive leads (assigned or tagged in POS).',
            $per(fn (array $entry) => $entry['sales']['exclusive']['gross']), $millions, true, false, $peso($exclusiveGross), $number($exclusiveOrders).' '.Str::plural('order', $exclusiveOrders).' · AOV '.$peso($exclusiveOrders ? $exclusiveGross / $exclusiveOrders : null)],
    ];
    // Her latest month against the team.
    $craRow = collect($craPerformance['rows'] ?? [])->first(fn (array $row) => $row['user']->id === $cra->id);
    $latestTeam = collect($months)->firstWhere('key', $latestKey);
    // The Exclusive Lead Tracker's AOV for the month: her exclusive leads' gross ÷ their confirmed orders.
    $herAov = $latest['figures']['actual']['aov'];
    // [label, hers, the team's, format, what the chip compares with, lines under the figure]. Capacity's parts: Segmentation =
    // tracker leads she reached, Broadcast = her Pancake chats.
    // Her latest figures: [label, hers, the team's, format, what the chip compares with (null: no chip), lines under the
    // figure, the figure shown (when not hers formatted), a note right under the figure].
    $versusTeam = array_values(array_filter([
        ['Exclusive AOV · '.$latestLabel, $herAov, $latestTeam['aov'] ?? null, $peso, 'team AOV', []],
        // Capacity to convert: the customers she converted a day, out of her leads a day (both averages), split as the CVR Tracker labels the orders.
        ['Average capacity to convert a day', $craRow['convert_per_day'] ?? null, null, fn ($value) => $value === null ? '—' : number_format($value), null,
            ($craRow['convert_per_day'] ?? null) === null ? [] : [
                ['Segmentation', number_format($craRow['segmentation_per_day'])],
                ['Broadcast', number_format($craRow['broadcast_per_day'])],
                ['Pancake engagements', $craRow['engagements_per_day'] === null ? '—' : number_format($craRow['engagements_per_day'])],
            ],
            null,
            ($craRow['leads_per_day'] ?? null) ? ['customers out of an average of', number_format($craRow['leads_per_day']), 'leads a day · '.number_format($craRow['convert_per_day'] / $craRow['leads_per_day'] * 100).'% converted'] : null],
        // Her gross ÷ every CRA's gross in the months picked: her revenue as the figure, the share under it.
        ['CRA revenue share', $craRow['share'] ?? null, null, $percent, null,
            $craRow ? [[$percent($craRow['share']).' of '.$pesoShort($craPerformance['gross']).' CRA revenue', '']] : [],
            $craRow ? $peso($craRow['gross']) : null],
    ], fn (array $row) => $row[1] !== null));
    // The latest month's days: leads added to her list so far against the month's target, and buyers on a second scale.
    $days = $latest['figures']['days'];
    $dayCount = count($days);
    $target = max(1, $latest['figures']['targets']['leads']);
    $realToday = \App\Support\WorkingDate::realToday()->toDateString();
    $addedSoFar = 0;
    $boughtSoFar = 0;
    $leadPoints = ['0,200'];
    $boughtPoints = ['0,200'];
    $hits = [];
    $boughtPeak = max(1, (int) ceil(max($latest['figures']['targets']['repeat'], $bought($latest)) * 1.1));
    $dx = fn (int $day) => round($day / max(1, $dayCount) * 640, 1);
    $lastDay = 0;
    foreach ($days as $index => $day) {
        if ($day['date'] > $realToday) {
            break;
        }
        $addedSoFar += $day['new'];
        $boughtSoFar += $day['repeat'] + $day['retained'];
        $leadPoints[] = $dx($index + 1).','.round(200 - min($addedSoFar, $target * 1.2) / ($target * 1.2) * 180, 1);
        $boughtPoints[] = $dx($index + 1).','.round(200 - min($boughtSoFar, $boughtPeak) / $boughtPeak * 180, 1);
        $hits[] = [$dx($index), \Carbon\CarbonImmutable::parse($day['date'])->format('M j').': '.$number($day['new']).' added ('.$number($day['quota']).' quota) · running '.$number($addedSoFar).' of '.$number($target).' · '.$number($day['repeat'] + $day['retained']).' bought'];
        $lastDay = $index + 1;
    }
    $ty = fn (float $leads) => round(200 - $leads / ($target * 1.2) * 180, 1);
    $mixParts = collect($latest['figures']['actual']['mix'])->filter()->map(fn (int $count, string $source) => [$sourceLabels[$source] ?? $source, $count, ['leftover' => 'var(--pb-bc)', 'tagged' => 'var(--pb-excl)', 'page' => 'var(--pb-react)', 'high_value' => 'var(--pb-crd)', 'handled' => 'var(--pb-added)', 'fsa' => 'var(--pb-accent)', 'random' => 'var(--pb-fsd)'][$source] ?? 'var(--pb-react)', $number($count)])->values()->all();
@endphp

<section @if ($isFirstExclusive) id="exclusive" @endif aria-labelledby="exclusive-title-{{ $cra->id }}" style="{{ $glass }}">
    <header class="flex flex-wrap items-baseline justify-between gap-2" style="{{ $head }}">
        <h2 id="exclusive-title-{{ $cra->id }}" class="flex items-center gap-2" style="{{ $h2 }}"><span aria-hidden="true" style="width: 10px; height: 10px; border-radius: 50%; background: {{ $exclusiveColor }}"></span>Exclusive leads · {{ $cra->displayName() }}</h2>
        <span style="font-size: 13px; {{ $muted }}">{{ $number($latest['figures']['targets']['leads']) }} leads a month, {{ $number($latest['figures']['limits']['daily_leads']) }} a day · as the Exclusive Leads Dashboard @can('exclusive_leads.view_all')· <a href="{{ route('exclusive-leads.dashboard', ['cra' => $cra->id]) }}" style="{{ $link }}">open it</a>@endcan</span>
    </header>
    <div class="flex flex-col gap-3.5" style="padding: 14px 16px 16px">
        @if (count($byMonth) < $monthCount)
            <p style="margin: 0; padding: 8px 12px; border-radius: 8px; background: var(--pb-chip); font-size: 12px; color: var(--pb-soft)">Exclusive leads started in {{ \App\Support\WorkingDate::realDayFor($cra->exclusive_from)->format('F Y') }}. Earlier months in the range show — here.</p>
        @endif

        @php
            // Her month goals as the Exclusive Lead Tracker shows them: leads, repeat purchases, confirmed orders.
            $goalTargets = $latest['figures']['targets'];
            $goalActual = $latest['figures']['actual'];
            $goals = [
                ['Leads', $goalActual['unique_leads'], $goalTargets['leads'], $number($latest['figures']['limits']['daily_leads']).' a day', $exclusiveColor],
                ['Repeat purchases', $goalActual['repeat'] + $goalActual['retained'], $goalTargets['repeat'], $number($goalActual['repeat']).' repeat · '.$number($goalActual['retained']).' retained', $added],
                ['Confirmed orders', $goalActual['confirmed'], $goalTargets['confirmed_orders'], $number($goalTargets['confirmed_orders_per_day']).' a day × '.$number($goalTargets['working_days']).' working days', 'var(--pb-bc)'],
            ];
        @endphp
        <div class="flex flex-col gap-3" style="{{ $cell }}; padding: 14px">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h3 style="margin: 0; font-size: 14px; font-weight: 700">Month goals · {{ $latestLabel }}{{ $latestRunning ? ' so far' : '' }}</h3>
                <a href="{{ route('exclusive-leads.index', ['cra' => $cra->id, 'view' => 'month', 'month' => $latestKey]) }}" style="font-size: 13px; font-weight: 600; {{ $link }}">Open in the Exclusive Lead Tracker →</a>
            </div>
            <div class="grid gap-3" style="grid-template-columns: repeat(auto-fit, minmax(180px, 1fr))">
                @foreach ($goals as [$goalName, $goalValue, $goalTarget, $goalNote, $goalColor])
                    @php
                        $goalShare = $goalTarget > 0 ? min(1, $goalValue / $goalTarget) : 0;
                    @endphp
                    <div class="flex items-center gap-3">
                        <svg viewBox="0 0 42 42" role="img" aria-label="{{ $goalName }}: {{ $number($goalValue) }} of {{ $number($goalTarget) }}" style="display: block; width: 72px; height: 72px; flex: none">
                            <circle cx="21" cy="21" r="15.9155" style="fill: none; stroke: var(--pb-track); stroke-width: 5"></circle>
                            @if ($goalShare > 0)
                                <circle cx="21" cy="21" r="15.9155" style="fill: none; stroke: {{ $goalColor }}; stroke-width: 5; stroke-linecap: round; stroke-dasharray: {{ round($goalShare * 100, 2) }} {{ round(100 - $goalShare * 100, 2) }}; stroke-dashoffset: 25"></circle>
                            @endif
                            <text x="21" y="23.5" style="fill: var(--pb-text); font-size: 8px; font-weight: 700; text-anchor: middle">{{ $goalTarget > 0 ? number_format($goalValue / $goalTarget * 100) : 0 }}%</text>
                        </svg>
                        <span class="flex min-w-0 flex-col gap-0.5">
                            <strong style="font-size: 13px">{{ $goalName }}</strong>
                            <span style="font-size: 13px"><strong>{{ $number($goalValue) }}</strong> <span style="{{ $muted }}">of {{ $number($goalTarget) }}</span></span>
                            <span style="font-size: 11px; {{ $muted }}">{{ $goalNote }}</span>
                        </span>
                    </div>
                @endforeach
            </div>
        </div>

        @if ($versusTeam)
            <div class="grid gap-2.5" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr))">
                @foreach ($versusTeam as $versusRow)
                    @php
                        [$label, $hers, $team, $format, $teamName, $lines] = $versusRow;
                        // The figure shown, when it isn't the value compared (CRA revenue share shows her revenue).
                        $shown = $versusRow[6] ?? $format($hers);
                        $underFigure = $versusRow[7] ?? null;
                        $teamChip = $teamName !== null && $team !== null ? $chip($hers, $team) : null;
                    @endphp
                    <div class="flex flex-col gap-1.5" style="{{ $cell }}; padding: 12px 14px">
                        <span style="font-size: 12px; font-weight: 700; {{ $muted }}">{{ $label }}</span>
                        <span style="font-size: 22px; font-weight: 700">{{ $shown }}</span>
                        @if ($underFigure)
                            <span style="margin-top: -4px; font-size: 12px; {{ $muted }}">{{ $underFigure[0] }} <strong style="color: var(--pb-soft)">{{ $underFigure[1] }}</strong> {{ $underFigure[2] }}</span>
                        @endif
                        @foreach ($lines as [$lineName, $lineValue])
                            <span class="flex items-baseline justify-between gap-2" style="font-size: 12px; {{ $muted }}"><span>{{ $lineName }}</span><strong style="color: var(--pb-soft)">{{ $lineValue }}</strong></span>
                        @endforeach
                        @if ($teamChip)
                            <span style="{{ $teamChip['style'] }}">{{ $teamChip['text'] }} vs {{ $teamName }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        <div class="flex flex-col gap-2" style="{{ $cell }}; padding: 14px">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h3 style="margin: 0; font-size: 14px; font-weight: 700">Leads added to her list · {{ $latestLabel }}{{ $latestRunning ? ' so far' : '' }}</h3>
                <span class="flex flex-wrap gap-3.5" style="font-size: 12px; color: var(--pb-soft)">
                    <span class="flex items-center gap-1.5"><span aria-hidden="true" style="width: 14px; height: 3px; border-radius: 2px; background: {{ $exclusiveColor }}"></span>Added, running total</span>
                    <span class="flex items-center gap-1.5"><span aria-hidden="true" style="width: 14px; border-top: 2px dashed var(--pb-muted)"></span>Target {{ $number($target) }}</span>
                    <span class="flex items-center gap-1.5"><span aria-hidden="true" style="width: 14px; height: 3px; border-radius: 2px; background: {{ $added }}"></span>Bought, running total (right scale)</span>
                </span>
            </div>
            <div style="position: relative; height: 210px">
                <svg viewBox="0 0 640 210" preserveAspectRatio="none" role="img" aria-label="Line chart: leads added to {{ $cra->displayName() }}'s list each day of {{ $latestLabel }}, running total against the month's target, with buyers" style="position: absolute; inset: 0; width: 100%; height: 100%; overflow: visible">
                    @foreach ([0, .25, .5, .75, 1] as $share)
                        <line x1="0" x2="640" y1="{{ $ty($target * $share) }}" y2="{{ $ty($target * $share) }}" vector-effect="non-scaling-stroke" style="stroke: var(--pb-grid); stroke-width: 1"></line>
                    @endforeach
                    <polyline points="0,200 640,{{ $ty($target) }}" vector-effect="non-scaling-stroke" style="fill: none; stroke: var(--pb-muted); stroke-width: 2; stroke-dasharray: 6 5"></polyline>
                    @if (count($leadPoints) > 1)
                        <path d="M{{ implode(' L', $leadPoints) }} L{{ $dx($lastDay) }},200 Z" style="fill: {{ $exclusiveColor }}; opacity: .14"></path>
                        <polyline points="{{ implode(' ', $leadPoints) }}" vector-effect="non-scaling-stroke" style="fill: none; stroke: {{ $exclusiveColor }}; stroke-width: 3; stroke-linejoin: round"></polyline>
                        <polyline points="{{ implode(' ', $boughtPoints) }}" vector-effect="non-scaling-stroke" style="fill: none; stroke: {{ $added }}; stroke-width: 2.5; stroke-linejoin: round"></polyline>
                    @endif
                    @if ($latestRunning && $lastDay)
                        <line x1="{{ $dx($lastDay) }}" x2="{{ $dx($lastDay) }}" y1="14" y2="200" vector-effect="non-scaling-stroke" style="stroke: var(--pb-line2); stroke-width: 1"></line>
                    @endif
                    @foreach ($hits as [$x, $read])
                        <rect x="{{ $x }}" y="0" width="{{ round(640 / max(1, $dayCount), 1) }}" height="200" style="fill: transparent"><title>{{ $read }}</title></rect>
                    @endforeach
                </svg>
                @foreach ([.25, .5, .75, 1] as $share)
                    <span aria-hidden="true" style="position: absolute; left: 0; top: {{ $ty($target * $share) - 15 }}px; font-size: 11px; line-height: 13px; {{ $muted }}">{{ $compact($target * $share) }}</span>
                    <span aria-hidden="true" style="position: absolute; right: 0; top: {{ $ty($target * $share) - 15 }}px; font-size: 11px; line-height: 13px; color: {{ $added }}">{{ $number(round($boughtPeak * $share / 1.2)) }}</span>
                @endforeach
                @if ($latestRunning && $lastDay)
                    <span aria-hidden="true" style="position: absolute; left: {{ round($dx($lastDay) / 640 * 100, 2) }}%; top: 0; transform: translateX(-50%); font-size: 11px; line-height: 13px; {{ $muted }}">today</span>
                @endif
            </div>
            <div aria-hidden="true" class="flex justify-between" style="font-size: 11px; {{ $muted }}"><span>Day 1</span><span>Day {{ $dayCount }}</span></div>
            <p style="{{ $note }}; font-size: 12px">{{ $number($addedSoFar) }} added by day {{ $lastDay }}{{ $lastDay ? ' ('.$percent($addedSoFar / $target).' of the target)' : '' }} · {{ $number($latest['figures']['planned']['leads']) }} planned for the month{{ $latest['figures']['planned']['short_of_target'] ? ', '.$number($latest['figures']['planned']['short_of_target']).' short of the target' : '' }}. Hover a day for its numbers.</p>
        </div>

        {{-- The four tiles two by two, with where the month's leads came from beside them; they stack on a narrow screen. --}}
        <div class="flex flex-wrap items-stretch" style="gap: 10px">
        <div class="grid gap-2.5" style="flex: 1.6 1 520px; min-width: 0; align-content: start; grid-template-columns: repeat(auto-fit, minmax(max(220px, calc((100% - 10px) / 2)), 1fr))">
            @foreach ($exTiles as [$label, $about, $values, $format, $flow, $isRate, $total, $totalNote])
                @php
                    // Only her own months (from her exclusive start): her latest against her first.
                    $own = array_values(array_intersect_key($values, $ownIndexes));
                    $ownCount = count($own);
                    $tileChip = $ownCount > 1 ? $chip($flow && $latestRunning ? $paced($own[$ownCount - 1]) : $own[$ownCount - 1], $own[0], $isRate) : null;
                @endphp
                <div class="flex flex-col gap-2" style="{{ $cell }}; padding: 12px 14px">
                    <div class="flex flex-col gap-0.5">
                        <span style="font-size: 13px; font-weight: 700">{{ $label }}</span>
                        <span style="font-size: 12px; line-height: 1.4; {{ $muted }}">{{ $about }}</span>
                    </div>
                    <span class="flex flex-wrap items-baseline gap-2"><span style="font-size: 22px; line-height: 1.1; font-weight: 700">{{ $total }}</span><span style="font-size: 12px; {{ $muted }}">{{ $totalNote }}</span></span>
                    @if ($ownCount > 1)
                        {!! $sparkline($own, $exclusiveColor, $latestRunning && $flow) !!}
                        {!! $valueRow($own, $format, $ownLabels, narrow: true) !!}
                        <span style="{{ $tileChip['style'] }}">{{ $tileChip['text'] }} · {{ $ownVersus }}</span>
                    @else
                        <span style="font-size: 12px; {{ $muted }}">Only {{ $ownLabels[0] ?? $latestLabel }} so far, no earlier month to compare.</span>
                    @endif
                </div>
            @endforeach
        </div>

            @if ($mixParts)
                <div class="flex flex-col gap-2.5" style="flex: 1 1 300px; min-width: 0; {{ $cell }}; padding: 14px">
                    <h3 style="margin: 0; font-size: 14px; font-weight: 700">Where {{ $latestLabel }}'s leads came from</h3>
                    <div class="flex flex-col items-center justify-center gap-4" style="flex: 1">
                        {!! $donut($mixParts, $number(array_sum(array_column($mixParts, 1))), 'leads listed', 'Donut: '.$latestLabel.' list by why each lead is on it') !!}
                        <ul class="flex flex-col gap-1.5" style="width: 100%; max-width: 260px; margin: 0; padding: 0; list-style: none; font-size: 12px">
                            @foreach ($mixParts as [$name, $count, $color])
                                <li class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $color }}"></span><span style="flex: 1">{{ $name }}</span><strong>{{ $number($count) }}</strong></li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            @endif
        </div>
    </div>
</section>
