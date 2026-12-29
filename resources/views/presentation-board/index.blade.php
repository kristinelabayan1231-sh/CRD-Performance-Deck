@php
    // Colours are CSS variables (--pb-*) set below for Light and for Dark (<html data-theme>, the top bar's switch), so the
    // board keeps its own glass look in both and the generated dark theme doesn't restyle it.
    $number = fn (int|float|null $value) => $value === null ? '—' : number_format($value);
    $signed = fn (int|float $value) => ($value > 0 ? '+' : ($value < 0 ? '−' : '')).number_format(abs($value));
    $peso = fn (int|float|null $value) => $value === null ? '—' : '₱'.number_format($value);
    // Short sales label: ₱2.99M from a million, ₱460K below it.
    $millions = fn (int|float $value) => abs($value) >= 1000000 ? '₱'.number_format($value / 1000000, 2).'M' : '₱'.number_format($value / 1000).'K';
    // Short money that stays exact for small amounts: ₱8,450 under ₱10K, ₱352K or ₱1.46M above.
    $pesoShort = fn (int|float $value) => abs($value) >= 10000 ? $millions($value) : $peso($value);
    // Short count: 12K from ten thousand.
    $compact = fn (int|float $value) => abs($value) >= 10000 ? number_format($value / 1000).'K' : number_format($value);
    $percent = fn (?float $value) => $value === null ? '—' : number_format($value * 100, 1).'%';
    // A rate with what it is out of.
    $of = fn (int|float $part, int|float $base) => $base ? number_format($part / $base * 100, 1).'% ('.number_format($part).' of '.number_format($base).')' : '—';
    $text = 'var(--pb-text)';
    $small = 'display: block; font-size: 11px; font-weight: 400; color: var(--pb-muted); white-space: nowrap';
    $blur = '-webkit-backdrop-filter: blur(18px) saturate(1.4); backdrop-filter: blur(18px) saturate(1.4)';
    $glass = 'background: var(--pb-glass); '.$blur.'; border: 1px solid var(--pb-line); border-radius: 16px';
    $hero = 'background: var(--pb-hero); '.$blur.'; border: 1px solid var(--pb-hero-line); border-radius: 16px; box-shadow: var(--pb-hero-glow)';
    $head = 'background: var(--pb-head); border-bottom: 1px solid var(--pb-line); border-radius: 16px 16px 0 0; padding: 12px 16px';
    $cell = 'background: var(--pb-cell); border: 1px solid var(--pb-line); border-radius: 12px';
    $h2 = 'margin: 0; font-size: 16px; font-weight: 700';
    $muted = 'color: var(--pb-muted)';
    $note = 'margin: 0; font-size: 13px; line-height: 1.5; color: var(--pb-muted)';
    $fsd = 'var(--pb-fsd)';
    $fsdTint = 'var(--pb-fsd-tint)';
    $crd = 'var(--pb-crd)';
    $crdTint = 'var(--pb-crd-tint)';
    $added = 'var(--pb-added)';
    $addedTint = 'var(--pb-added-tint)';
    $lost = 'var(--pb-lost)';
    $reactivation = 'var(--pb-react)';
    $accent = 'var(--pb-accent)';
    $broadcast = 'var(--pb-bc)';
    $exclusiveColor = 'var(--pb-excl)';
    $sales = 'var(--pb-sales)';
    $good = 'var(--pb-good)';
    $eyebrow = 'font-size: 11px; font-weight: 700; letter-spacing: .07em; text-transform: uppercase';
    // Gold, silver and bronze for the top three of a ranking; a plain badge after that.
    $medal = fn (int $rank) => match ($rank) {
        1 => 'background: var(--pb-gold); color: var(--pb-gold-text)',
        2 => 'background: var(--pb-silver); color: var(--pb-silver-text)',
        3 => 'background: var(--pb-bronze); color: var(--pb-bronze-text)',
        default => 'background: var(--pb-chip); color: var(--pb-soft)',
    };
    $axis = 'border-bottom: 1px solid var(--pb-axis)';
    $rowLine = 'border-bottom: 1px solid var(--pb-row)';
    $swatch = 'width: 10px; height: 10px; border-radius: 3px';
    $palette = ['var(--pb-crd)', 'var(--pb-fsd)', 'var(--pb-added)', 'var(--pb-bc)', 'var(--pb-excl)', 'var(--pb-lost)'];

    // The change of the last month against the one before: counts in %, rates in points.
    $chip = function (int|float|null $current, int|float|null $before, bool $rate = false, bool $lowerIsBetter = false, bool $neutral = false): array {
        $base = 'display: inline-block; align-self: flex-start; max-width: 100%; padding: 2px 8px; border-radius: 999px; font-size: 12px; font-weight: 700; line-height: 1.4; white-space: normal; ';
        if ($current === null || $before === null || (! $rate && (float) $before === 0.0)) {
            return ['text' => 'no earlier month', 'style' => $base.'background: var(--pb-chip); color: var(--pb-muted)'];
        }
        $change = $rate ? ($current - $before) * 100 : ($current - $before) / $before * 100;
        $up = $change > .05;
        $down = $change < -.05;
        $good = ! $neutral && ($lowerIsBetter ? $down : $up);
        $bad = ! $neutral && ($lowerIsBetter ? $up : $down);

        // A count that grew more than tenfold reads as a multiple (15.1×), so the chip stays short and on one line.
        $isMultiple = ! $rate && $before > 0 && $change > 999;

        return [
            'text' => $isMultiple ? '▲ '.number_format($current / $before, 1).'×' : ($up ? '▲ +' : ($down ? '▼ −' : '')).number_format(abs($change), 1).($rate ? ' pts' : '%'),
            'style' => $base.($isMultiple ? 'white-space: nowrap; ' : '').($good ? 'background: var(--pb-good-bg); color: var(--pb-good)' : ($bad ? 'background: var(--pb-bad-bg); color: var(--pb-bad)' : 'background: var(--pb-chip); color: var(--pb-soft)')),
        ];
    };

    // A trend line, one point per value (null = no point), the last one bigger; hollow when that month isn't over.
    $sparkline = function (array $values, string $color, bool $openLast = false): string {
        $real = array_values(array_filter($values, fn ($value) => $value !== null));
        if ($real === []) {
            return '';
        }
        $max = max($real);
        $min = min($real);
        $low = $max == $min ? 0 : max(0, $min - ($max - $min) * .6);
        $count = count($values);
        $points = [];
        $dots = '';
        foreach (array_values($values) as $index => $value) {
            if ($value === null) {
                continue;
            }
            $x = round(($index + .5) / $count * 300, 1);
            $y = round(62 - ($value - $low) / (($max - $low) ?: 1) * 52, 1);
            $points[] = [$x, $y];
            $isLast = $index === $count - 1;
            $dots .= '<circle cx="'.$x.'" cy="'.$y.'" r="'.($isLast ? 6 : 4).'" style="fill: '.($isLast && $openLast ? 'var(--pb-solid)' : $color).'; stroke: '.$color.'; stroke-width: 2.5"></circle>';
        }
        $line = implode(' ', array_map(fn (array $point) => $point[0].','.$point[1], $points));
        $area = count($points) > 1 ? '<path d="M'.$points[0][0].',70 L'.str_replace(' ', ' L', $line).' L'.end($points)[0].',70 Z" style="fill: '.$color.'; opacity: .14"></path>' : '';

        return '<svg viewBox="0 0 300 70" aria-hidden="true" style="display: block; width: 100%; height: auto; overflow: visible">'.$area
            .'<polyline points="'.$line.'" style="fill: none; stroke: '.$color.'; stroke-width: 3; stroke-linejoin: round; stroke-linecap: round"></polyline>'.$dots.'</svg>';
    };

    // A donut: $parts = list of [name, value, color, text]; the centre shows $center over $sub.
    $donut = function (array $parts, string $center, string $sub, string $label, int $size = 150): string {
        $total = array_sum(array_column($parts, 1));
        $done = 0;
        $segments = '';
        foreach ($parts as [$name, $value, $color, $shown]) {
            if ($total <= 0 || $value <= 0) {
                continue;
            }
            $share = $value / $total * 100;
            $segments .= '<circle cx="21" cy="21" r="15.9155" style="fill: none; stroke: '.$color.'; stroke-width: 6; stroke-dasharray: '.round(max(0, $share - .4), 2).' '.round(100 - $share + .4, 2).'; stroke-dashoffset: '.round(125 - $done, 2).'"><title>'.e($name.': '.$shown.' ('.number_format($share, 1).'%)').'</title></circle>';
            $done += $share;
        }

        return '<svg viewBox="0 0 42 42" role="img" aria-label="'.e($label).'" style="display: block; width: '.$size.'px; height: '.$size.'px; flex: none">'
            .'<circle cx="21" cy="21" r="15.9155" style="fill: none; stroke: var(--pb-track); stroke-width: 6"></circle>'.$segments
            .'<text x="21" y="21" style="fill: var(--pb-text); font-size: 4.4px; font-weight: 700; text-anchor: middle">'.e($center).'</text>'
            .'<text x="21" y="26" style="fill: var(--pb-muted); font-size: 2.8px; text-anchor: middle">'.e($sub).'</text></svg>';
    };
@endphp

<x-layouts.app title="Presentation Board">
    <style>
        /* Black + gold: neutral surfaces, black buttons (gold in Dark), a distinct colour per chart series. */
        [data-presentation-board] {
            --pb-page: #f4f4f3;
            --pb-glow: none;
            --pb-text: #111111; --pb-muted: #5f5d58; --pb-soft: #3f3d39; --pb-strong: #111111;
            --pb-glass: #ffffff; --pb-solid: #ffffff; --pb-cell: #f7f7f6; --pb-drawer: #f7f7f6;
            --pb-line: #e6e6e4; --pb-line2: #d9d9d6; --pb-row: rgb(17 17 17 / .07);
            --pb-hero: #ffffff; --pb-hero-line: #e6e6e4; --pb-hero-glow: 0 10px 28px -18px rgb(23 21 15 / .22);
            --pb-head: #ffffff;
            --pb-pill: #fff4cc; --pb-pill-text: #5c4100; --pb-chip: rgb(17 17 17 / .06);
            --pb-pos-bg: rgb(20 184 166 / .12); --pb-pos-text: #0f766e;
            --pb-field: #ffffff; --pb-field-line: #d9d9d6; --pb-btn: #111111; --pb-btn-text: #ffffff; --pb-on: rgb(17 17 17 / .08);
            --pb-accent: #111111; --pb-track: rgb(17 17 17 / .07); --pb-grid: rgb(17 17 17 / .08); --pb-axis: rgb(17 17 17 / .25);
            --pb-mark: rgb(255 194 26 / .12); --pb-link-line: rgb(17 17 17 / .35);
            --pb-good-bg: rgb(20 184 166 / .12); --pb-good: #0f766e; --pb-bad-bg: rgb(214 60 70 / .1); --pb-bad: #b3263a;
            --pb-crd: #8b5cf6; --pb-crd-tint: rgb(139 92 246 / .28); --pb-fsd: #0ea5e9; --pb-fsd-tint: rgb(14 165 233 / .28);
            --pb-added: #14b8a6; --pb-added-tint: rgb(20 184 166 / .3); --pb-crd-text: #6d28d9; --pb-added-text: #0f766e; --pb-lost: #e0564f; --pb-react: rgb(17 17 17 / .22); --pb-bar-text: #ffffff;
            --pb-bc: #f97316; --pb-excl: #c99400;
            --pb-sales: #a87b00; --pb-sales-bg: rgb(255 194 26 / .16); --pb-gold: #ffc21a; --pb-gold-text: #3b2a00; --pb-silver: #d9d9d6; --pb-silver-text: #22252c; --pb-bronze: #e0a070; --pb-bronze-text: #3a1d06; --pb-best: rgb(255 194 26 / .2);
            color-scheme: light;
        }
        html[data-theme="dark"] [data-presentation-board] {
            --pb-page: #0f0f0f;
            --pb-glow: none;
            --pb-text: #f4efe3; --pb-muted: #b0b0ab; --pb-soft: #d6d3cc; --pb-strong: #f4efe3;
            --pb-glass: #1a1a1a; --pb-solid: #1a1a1a; --pb-cell: rgb(255 255 255 / .04); --pb-drawer: #151515;
            --pb-line: #2c2c2c; --pb-line2: #3a3a3a; --pb-row: rgb(255 255 255 / .07);
            --pb-hero: #1a1a1a; --pb-hero-line: #2c2c2c; --pb-hero-glow: 0 18px 40px rgb(0 0 0 / .45);
            --pb-head: #1a1a1a;
            --pb-pill: #2b2512; --pb-pill-text: #ffd95c; --pb-chip: rgb(255 255 255 / .09);
            --pb-pos-bg: rgb(45 212 191 / .16); --pb-pos-text: #5eead4;
            --pb-field: #1a1a1a; --pb-field-line: #3a3a3a; --pb-btn: #ffc21a; --pb-btn-text: #111111; --pb-on: rgb(255 255 255 / .12);
            --pb-accent: #ffd95c; --pb-track: rgb(255 255 255 / .1); --pb-grid: rgb(255 255 255 / .1); --pb-axis: rgb(255 255 255 / .3);
            --pb-mark: rgb(255 194 26 / .1); --pb-link-line: rgb(255 255 255 / .45);
            --pb-good-bg: rgb(94 234 212 / .14); --pb-good: #5eead4; --pb-bad-bg: rgb(255 154 157 / .16); --pb-bad: #ffb3b5;
            --pb-crd: #a78bfa; --pb-crd-tint: rgb(167 139 250 / .35); --pb-fsd: #38bdf8; --pb-fsd-tint: rgb(56 189 248 / .32);
            --pb-added: #2dd4bf; --pb-added-tint: rgb(45 212 191 / .38); --pb-crd-text: #c4b5fd; --pb-added-text: #5eead4; --pb-lost: #ff9a9d; --pb-react: rgb(255 255 255 / .28); --pb-bar-text: #111111;
            --pb-bc: #fb923c; --pb-excl: #ffc21a;
            --pb-sales: #ffc21a; --pb-sales-bg: rgb(255 194 26 / .14); --pb-gold: #ffc21a; --pb-gold-text: #3b2a00; --pb-silver: #d9d9d6; --pb-silver-text: #22252c; --pb-bronze: #e0a070; --pb-bronze-text: #3a1d06; --pb-best: rgb(255 194 26 / .18);
            color-scheme: dark;
        }
        [data-presentation-board] summary { list-style: none; }
        /* Top products: By sales shows the .pb-by-sales parts, By upsell % the .pb-by-upsell ones (presentation-board.js sets data-sort). */
        [data-products-section]:not([data-sort="upsell"]) .pb-by-upsell, [data-products-section][data-sort="upsell"] .pb-by-sales { display: none !important; }
        [data-presentation-board] dialog[data-upsell-dialog]::backdrop { background: rgb(31 27 46 / .45); }
        [data-presentation-board] summary::-webkit-details-marker { display: none; }
        [data-presentation-board] details[open] > summary .pb-chevron { transform: rotate(90deg); }
        /* The board is drawn in px; the rest of the app is at 87.5% (html font-size), so the board matches it. */
        [data-presentation-board] { zoom: .875; }
        [data-presentation-board] .pb-tip-box { display: none; }
        [data-presentation-board] .pb-dot { position: absolute; display: flex; align-items: center; justify-content: center; width: 22px; height: 22px; margin: 0 0 -11px -11px; padding: 0; border: 0; background: transparent; cursor: pointer; }
        [data-presentation-board] .pb-dot-mark { display: block; width: 9px; height: 9px; box-sizing: border-box; border: 2px solid; border-radius: 50%; transition: transform .12s; }
        [data-presentation-board] .pb-dot:hover .pb-dot-mark, [data-presentation-board] .pb-dot:focus-visible .pb-dot-mark { transform: scale(1.45); }
        [data-presentation-board] .pb-dot:focus-visible { outline: 2px solid var(--pb-accent-line, currentColor); outline-offset: 1px; border-radius: 50%; }
        [data-presentation-board] .pb-dot-tip { display: none; position: absolute; bottom: 22px; z-index: 30; min-width: 150px; padding: 8px 10px; border-radius: 10px; background: var(--pb-text); color: var(--pb-solid); box-shadow: 0 8px 24px rgb(0 0 0 / .22); text-align: left; white-space: nowrap; pointer-events: none; }
        [data-presentation-board] .pb-dot:hover .pb-dot-tip, [data-presentation-board] .pb-dot:focus-visible .pb-dot-tip { display: block; }
        [data-presentation-board] [data-cra-card]:hover, [data-presentation-board] [data-cra-card]:focus-within { position: relative; z-index: 5; }
        [data-presentation-board] .pb-tile:hover, [data-presentation-board] .pb-tile:focus-within { z-index: 30; }
        [data-presentation-board] .pb-tip:hover .pb-tip-box, [data-presentation-board] .pb-tip:focus-within .pb-tip-box { display: block; }
        [data-presentation-board] [data-product-sort][aria-pressed="true"], [data-presentation-board] [data-side-mode][aria-pressed="true"] { background: var(--pb-on); color: var(--pb-text); font-weight: 600; }
        [data-presentation-board] [data-product-sort][aria-pressed="false"], [data-presentation-board] [data-side-mode][aria-pressed="false"] { background: transparent; color: var(--pb-muted); font-weight: 400; }
        /* Gold, silver and bronze for the top three products; the place follows the sort (presentation-board.js). */
        [data-presentation-board] [data-rank] { display: inline-flex; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: 50%; font-size: 12px; font-weight: 700; background: var(--pb-chip); color: var(--pb-soft); }
        [data-presentation-board] [data-rank][data-place="1"] { background: var(--pb-gold); color: var(--pb-gold-text); }
        [data-presentation-board] [data-rank][data-place="2"] { background: var(--pb-silver); color: var(--pb-silver-text); }
        [data-presentation-board] [data-rank][data-place="3"] { background: var(--pb-bronze); color: var(--pb-bronze-text); }
    </style>

    <div data-presentation-board class="flex flex-col gap-4 tabular-nums"
         style="margin: -4px; padding: 20px; border-radius: 22px; color: var(--pb-text); background-color: var(--pb-page); background-image: var(--pb-glow)">

        @if (! $snapshot)
            <h1 style="margin: 0; font-size: 28px; font-weight: 700">Presentation Board</h1>
            <p role="status" style="{{ $glass }}; margin: 0; padding: 20px">The year's figures are being prepared. They appear here after the next scheduled refresh, within {{ \App\Services\PresentationBoard::EVERY_HOURS }} hours.</p>
        @else
            @php
                $linkQuery = ['from' => $from, 'to' => $to];
                $link = 'color: inherit; text-decoration: underline; text-decoration-style: dotted; text-decoration-color: var(--pb-link-line); text-underline-offset: 3px';
                $listUrl = fn (string $metric, ?string $month = null) => route('presentation-board.customers', ['metric' => $metric, 'from' => $month ?? $from, 'to' => $month ?? $to]);
                $dates = fn (?string $month = null) => [
                    'from' => ($month ?? $from).'-01',
                    'to' => \Carbon\CarbonImmutable::parse(($month ?? $to).'-01')->endOfMonth()->min(\Carbon\CarbonImmutable::parse($snapshot['today']))->toDateString(),
                ];
                $churnUrl = fn (string $status, string $list, ?string $month = null) => route('customers.churn', [...$dates($month), 'status' => $status, 'list' => $list]);
                // The cards' rates cover complete months only, so their lists do too.
                $churnFrom = collect($months)->firstWhere('churn_partial', false)['key'] ?? $from;
                $cardUrl = fn (string $status, string $list) => route('customers.churn', ['from' => $churnFrom.'-01', 'to' => $dates()['to'], 'status' => $status, 'list' => $list]);
                $ordersUrl = fn (?string $month = null) => route('conversion.orders', $dates($month));
                $col = fn (string $key) => array_column($months, $key);
                // A snapshot taken before the Segmentation / Broadcast split has no tag figures: say so rather than show ₱0.
                $hasSplit = array_key_exists('sc_gross', reset($snapshot['days']) ?: []);
                $monthCount = count($months);
                $lastMonth = $months[$monthCount - 1];
                $firstMonth = $monthCount > 1 ? $months[0] : null;
                $lastKey = $lastMonth['key'];
                $hasPartial = $totals['churn_partial'];
                $star = fn (array $month) => $month['churn_partial'] ? '*' : '';
                // The month still running: counts that build up day by day are compared at its full-month pace.
                $today = \Carbon\CarbonImmutable::parse($snapshot['today']);
                $isRunning = $lastKey === $today->format('Y-m') && ! $today->isLastOfMonth();
                $paceFactor = $isRunning ? $today->daysInMonth / $today->day : 1;
                $paced = fn (?float $value) => $value === null ? null : $value * $paceFactor;
                // The running month shows its days so far (Nov 1–21) wherever it is named.
                $monthName = fn (array $month) => $isRunning && $month['key'] === $lastKey ? $month['label'].' 1–'.$today->day : $month['label'];
                $versus = $firstMonth ? $monthName($lastMonth).' vs '.$firstMonth['label'] : 'one month picked';
                // The last month against the first month picked that has a figure (a count may be 0 early on): the chip and the months it names, or null when there is nothing earlier to compare.
                $changeOf = function (array $values, bool $rate = false, bool $flow = false, bool $lowerIsBetter = false, bool $neutral = false) use ($chip, $paced, $months, $monthCount, $monthName, $isRunning) {
                    $values = array_values($values);
                    $last = $values[$monthCount - 1] ?? null;
                    $base = collect($values)->search(fn ($value, int $index) => $index < $monthCount - 1 && $value !== null && (float) $value != 0.0);
                    if ($last === null || $base === false) {
                        return null;
                    }
                    $change = $chip($flow && $isRunning ? $paced($last) : $last, $values[$base], $rate, $lowerIsBetter, $neutral);

                    return [...$change, 'text' => $change['text'].' · '.$monthName($months[$monthCount - 1]).' vs '.$months[$base]['label']];
                };
                $noChange = $monthCount > 1 ? 'No earlier month with a figure' : 'One month picked';
                $monthGrid = 'display: grid; grid-template-columns: repeat('.$monthCount.', minmax(0, 1fr)); gap: 4px';
                // Values under a trend line: every month for up to six, else the first and last, so long ranges stay readable.
                $everyValue = $monthCount <= 6;
                // Values under a trend line, one column per label (the months picked unless $labels is given). Every value for
                // up to six columns, else the first and last, pinned to the edges so long numbers aren't cut off.
                $valueRow = function (array $values, callable $format, ?array $labels = null, bool $narrow = false) use ($months, $monthName) {
                    $labels ??= array_column($months, 'label');
                    $count = count($labels);
                    $every = $count <= 6;
                    $cells = '';
                    foreach (array_values($labels) as $index => $label) {
                        $value = array_values($values)[$index] ?? null;
                        $isEdge = $index === 0 || $index === $count - 1;
                        $align = $every || ! $isEdge ? 'center' : ($index === 0 ? 'flex-start' : 'flex-end');
                        $cells .= '<span style="display: flex; flex-direction: column; align-items: '.$align.'; min-width: 0; font-size: 10px; color: var(--pb-muted); white-space: nowrap; overflow: '.($every || ! $isEdge ? 'hidden' : 'visible').'">'
                            .'<strong style="font-size: 11px; color: var(--pb-soft)">'.(($every || $isEdge) && $value !== null ? e($format($value)) : '&nbsp;').'</strong>'.($narrow && ! $every && ! $isEdge ? '&nbsp;' : e($label)).'</span>';
                    }

                    return '<div style="display: grid; grid-template-columns: repeat('.$count.', minmax(0, 1fr)); gap: 4px; padding-top: 3px; border-top: 1px solid var(--pb-line2)">'.$cells.'</div>';
                };
                $window = \App\Services\PresentationBoard::ORDER_WINDOW_DAYS;
                // Under retained / repeat: the leads that ordered after their 30 days (still retained / repeat, late), and the
                // customers of that team who ordered while their supply was still running (early, once a month).
                $lateNote = fn (int $late, int $early, int $total) => ' + '.$number($late).' more ordered late (after '.$window.' days) · '.$number($early).' ordered early (before running out) · '.$number($total).' in all';
                // Where the orders came from: they add up to Orders.
                // Every CRA order by when it came against the customer's est. out-of-stock date; they add up to Orders.
                // [figure, name, colour, the part it belongs to (null: a part of Orders itself), note]
                $orderSources = [
                    ['orders_in_range', 'Reordered within range', $good, null, '0–30 days after running out'],
                    ['orders_fsd', 'FSD leads', $fsd, 'orders_in_range', ''],
                    ['orders_crd', 'CRD leads', $crd, 'orders_in_range', ''],
                    ['orders_within', 'Not a due lead', 'var(--pb-soft)', 'orders_in_range', ''],
                    ['orders_early', 'Reordered early', $exclusiveColor, null, 'supply still running'],
                    ['orders_late', 'Reordered late', $lost, null, '31+ days after running out'],
                    // Late, still FSD retained / CRD repeat customers: the lead they were due as.
                    ['orders_late_fsd', 'FSD leads', $fsd, 'orders_late', ''],
                    ['orders_late_crd', 'CRD leads', $crd, 'orders_late', ''],
                    ['orders_late_other', 'Not a due lead', 'var(--pb-soft)', 'orders_late', ''],
                    ['orders_reorder', 'Bought before, no supply record', $reactivation, null, ''],
                    ['orders_new', 'No earlier order on record', $broadcast, null, 'records start mid-2025'],
                ];
                // A part's note names what it holds: "Of which: FSD leads 123 · CRD leads 129 · Not a due lead 32".
                $ofWhich = fn (string $parent, array $figures) => collect($orderSources)->where(3, $parent)->map(fn (array $inner) => $inner[1].' '.$number($figures[$inner[0]] ?? 0))->implode(' · ');
                $daysEarly = fn (?float $average) => $average === null ? '—' : number_format($average).' '.Str::plural('day', (int) round($average));
                $tiles = [
                    ['label' => 'New leads', 'about' => 'FSD, first order', 'dot' => $added, 'value' => $number($totals['added']), 'url' => $listUrl('added'), 'sub' => "Customer's first delivery on record, from FSD",
                        'values' => $col('added'), 'format' => $compact, 'flow' => true],
                    ['label' => 'Due to reorder · FSD leads', 'about' => 'Supply ran out, no CRA yet', 'dot' => $fsd, 'value' => $number($totals['fsd_leads']), 'url' => $listUrl('fsd_leads'), 'sub' => 'By est. out-of-stock date',
                        'values' => $col('fsd_leads'), 'format' => $compact, 'neutral' => true],
                    ['label' => 'Due to reorder · CRD leads', 'about' => "A CRA's customer, ran out again", 'dot' => $crd, 'value' => $number($totals['crd_leads']), 'url' => $listUrl('crd_leads'), 'sub' => 'By est. out-of-stock date',
                        'values' => $col('crd_leads'), 'format' => $compact, 'neutral' => true],
                    ['label' => 'FSD retained', 'about' => $percent($totals['retained_rate']).' of '.$number($totals['fsd_leads']).' FSD leads due', 'dot' => $fsd, 'value' => $number($totals['retained']), 'url' => $listUrl('retained'), 'sub' => 'First CRA order within '.$window.' days of running out.'.$lateNote($totals['fsd_late'], $totals['fsd_early'], $totals['retained_total']),
                        'values' => $col('retained_rate'), 'format' => $percent, 'rate' => true],
                    ['label' => 'CRD repeat', 'about' => $percent($totals['repeat_rate']).' of '.$number($totals['crd_leads']).' CRD leads due', 'dot' => $crd, 'value' => $number($totals['repeat']), 'url' => $listUrl('repeat'), 'sub' => 'CRA order within '.$window.' days of running out.'.$lateNote($totals['crd_late'], $totals['crd_early'], $totals['repeat_total']),
                        'values' => $col('repeat_rate'), 'format' => $percent, 'rate' => true],
                    ['label' => 'Conversion', 'span' => 2, 'newRow' => true, 'dot' => $accent, 'value' => $percent($totals['conversion_rate']), 'valueNote' => 'overall',
                        'about' => $number($totals['conversion_customers']).' of '.$number($totals['conversion_base']).' ordered through a CRA: leads due plus customers who ordered late or early that month',
                        'sub' => 'Leads due only: '.$percent($totals['due_conversion_rate']).' ('.$number($totals['due_conversion_customers']).' of '.$number($totals['due_conversion_base']).')',
                        'values' => $col('conversion_rate'), 'format' => $percent, 'rate' => true,
                        'parts' => [
                            ['FSD leads due', $fsd, $totals['retained'], $totals['fsd_leads']],
                            ['CRD leads due', $crd, $totals['repeat'], $totals['crd_leads']],
                            ['Ordered late (after '.$window.' days)', $sales, $totals['late_customers'], null],
                            ['Ordered early (before running out)', $exclusiveColor, $totals['early_total'], null],
                        ]],
                    ['label' => 'Orders', 'span' => 3, 'about' => 'Every CRA · AOV '.$peso($totals['aov']), 'dot' => $sales, 'value' => $number($totals['orders']), 'url' => $ordersUrl(), 'sub' => '',
                        'values' => $col('orders'), 'format' => $compact, 'flow' => true,
                        'noChip' => true,
                        // The parts that add up to Orders; within range names what it holds on its own line, so nothing counts twice.
                        'split' => array_values(array_map(fn (array $source) => [$source[1], $source[2], $totals[$source[0]], match ($source[0]) {
                            'orders_early' => $totals['orders_early'] ? 'avg '.$daysEarly($totals['early_days_average']).' early' : $source[4],
                            'orders_in_range', 'orders_late' => $source[4].'. Of which: '.$ofWhich($source[0], $totals),
                            default => $source[4],
                        }], array_filter($orderSources, fn (array $source) => $source[3] === null)))],
                ];
                $rateCards = [
                    ['label' => 'Conversion', 'color' => $accent, 'value' => $totals['conversion_rate'], 'key' => 'conversion_rate', 'sub' => $number($totals['conversion_customers']).' of '.$number($totals['conversion_base']).' leads due, late and early customers ordered through a CRA · leads due only '.$percent($totals['due_conversion_rate'])],
                    ['label' => 'FSD retained', 'color' => $fsd, 'value' => $totals['retained_rate'], 'key' => 'retained_rate', 'sub' => $number($totals['retained']).' of '.$number($totals['fsd_leads']).' FSD leads due placed their first CRA order'],
                    ['label' => 'CRD repeat', 'color' => $crd, 'value' => $totals['repeat_rate'], 'key' => 'repeat_rate', 'sub' => $number($totals['repeat']).' of '.$number($totals['crd_leads']).' CRD leads due ordered through a CRA again'],
                ];
                $teams = [
                    ['name' => 'FSD leads', 'leads' => 'fsd_leads', 'wait' => 'fsd_waiting', 'bought' => 'retained', 'base' => 'retained_base', 'rate' => 'retained_rate', 'lost' => 'fsd_lost', 'due' => 'fsd_due', 'churn' => 'fsd_churn_rate', 'boughtName' => 'Retained', 'color' => $fsd, 'tint' => $fsdTint, 'added' => true, 'id' => 'fsd'],
                    ['name' => 'CRD leads', 'leads' => 'crd_leads', 'wait' => 'crd_waiting', 'bought' => 'repeat', 'base' => 'repeat_base', 'rate' => 'repeat_rate', 'lost' => 'crd_lost', 'due' => 'crd_due', 'churn' => 'crd_churn_rate', 'boughtName' => 'Repeat', 'color' => $crd, 'tint' => $crdTint, 'added' => false, 'id' => 'crd'],
                ];
                $sections = ['totals' => 'Totals'] + ($texting ? ['texting' => 'Texting + AI'] : []) + (($pageLeads['pages'] ?? []) !== [] ? ['page-leads' => 'Unpublished pages'] : []) + ($firstMonth ? ['side-by-side' => 'Side by side'] : []) + ['short' => 'In short', 'rates' => 'Rates', 'months' => 'Month by month', 'sales-split' => 'Seg vs Broadcast', 'products-title' => 'Top products', 'cra-performance' => 'CRAs']
                    + ($exclusive ? ['exclusive' => 'Exclusive leads'] : [])
                    + ['customers' => 'Leads', 'details' => 'Daily / weekly', 'churn' => 'Churn', 'counted' => 'How counted'];
            @endphp

            <header class="flex flex-wrap items-end justify-between gap-4">
                <div class="flex flex-col gap-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 style="margin: 0; font-size: 28px; font-weight: 700">Presentation Board</h1>
                        <span style="border-radius: 999px; background: var(--pb-pill); color: var(--pb-pill-text); padding: 3px 10px; font-size: 12px; font-weight: 600">{{ $monthOptions[$from] }}@if ($from !== $to) – {{ $monthOptions[$to] }}@endif</span>
                        <span style="border-radius: 999px; background: var(--pb-chip); color: var(--pb-soft); padding: 3px 10px; font-size: 12px; font-weight: 600">{{ $monthCount }} {{ Str::plural('month', $monthCount) }}</span>
                        <span class="flex items-center gap-1.5" style="border-radius: 999px; background: var(--pb-pos-bg); color: var(--pb-pos-text); padding: 3px 10px; font-size: 12px; font-weight: 600"><span aria-hidden="true" style="width: 7px; height: 7px; border-radius: 50%; background: {{ $added }}"></span>Based on real POS data</span>
                    </div>
                    <p style="margin: 0; font-size: 14px; {{ $muted }}">Every month in the range side by side: what the CRD team sold, who came in, who was due, and who bought again.</p>
                </div>
                <form method="GET" action="{{ route('presentation-board.index') }}" class="flex flex-wrap items-end gap-2">
                    <input type="hidden" name="period" value="{{ $period }}">
                    @foreach (['from' => 'From', 'to' => 'To'] as $field => $label)
                        <label class="flex flex-col gap-1" style="font-size: 12px; font-weight: 600; {{ $muted }}">{{ $label }}
                            <select name="{{ $field }}" style="height: 44px; min-width: 110px; border: 1px solid var(--pb-field-line); border-radius: 8px; background: var(--pb-field); padding: 0 10px; font-size: 14px; color: var(--pb-text)">
                                @foreach ($monthOptions as $value => $name)
                                    <option value="{{ $value }}" @selected(${$field} === $value)>{{ $name }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endforeach
                    <button type="submit" style="height: 44px; border-radius: 8px; background: var(--pb-btn); color: var(--pb-btn-text); padding: 0 16px; font-size: 14px; font-weight: 700; cursor: pointer">Apply</button>
                    <a href="{{ route('presentation-board.index', ['period' => $period]) }}" style="display: flex; align-items: center; height: 44px; border: 1px solid var(--pb-field-line); border-radius: 8px; padding: 0 14px; font-size: 14px; font-weight: 600; color: var(--pb-text)">Year to date</a>
                </form>
            </header>

            @error('to')
                <p role="alert" style="margin: 0; color: {{ $lost }}; font-size: 14px">{{ $message }}</p>
            @enderror

            <nav aria-label="Board sections" class="flex flex-wrap gap-1.5">
                @foreach ($sections as $anchor => $name)
                    <a href="#{{ $anchor }}" style="padding: 6px 10px; border-radius: 999px; {{ $glass }}; font-size: 12px; font-weight: 600; color: var(--pb-soft)">{{ $name }}</a>
                @endforeach
            </nav>

            <section aria-label="Data status" class="flex flex-wrap items-center gap-x-5 gap-y-2" style="{{ $glass }}; padding: 10px 16px; font-size: 13px">
                <span class="flex items-center gap-2" style="font-weight: 600"><span aria-hidden="true" style="width: 9px; height: 9px; border-radius: 50%; background: {{ $added }}"></span>Updated {{ \Carbon\CarbonImmutable::parse($snapshot['built_at'])->timezone(config('segmentation.timezone'))->format('M j, g:i A') }}</span>
                @if ($isRunning)
                    <span style="color: var(--pb-soft)"><strong style="color: var(--pb-text)">{{ $monthName($lastMonth) }} so far</strong> ({{ $lastMonth['label'] }} runs to the {{ $today->format('jS') }}, striped bars). Its change is compared at its full-month pace: so far × {{ $today->daysInMonth }} ÷ {{ $today->day }}. Rates are never paced.</span>
                @endif
                @unless ($progress['complete'])
                    <span style="font-weight: 700">Backfill ongoing: {{ number_format($progress['done']) }} of {{ number_format($progress['total']) }} page-months loaded.</span>
                    <span>Older months may still go up or down until it finishes.</span>
                    <span aria-hidden="true" class="min-w-20 flex-1" style="height: 8px; border-radius: 999px; background: var(--pb-track)"><span style="display: block; width: {{ $progress['total'] ? round($progress['done'] / $progress['total'] * 100) : 0 }}%; height: 8px; border-radius: 999px; background: {{ $accent }}"></span></span>
                @endunless
            </section>

            {{-- Totals: sales by month, then a tile per figure with its trend and the last month's change against the first. --}}
            <section id="totals" aria-label="Totals" class="flex flex-wrap gap-3">
                @php
                    $salesPeak = max(1, ...array_map(fn (array $month) => $month['gross'], $months));
                    $salesChip = $changeOf($col('gross'), flow: true);
                    $stripes = 'background-image: repeating-linear-gradient(135deg, transparent 0 4px, rgb(255 255 255 / .35) 4px 6px)';
                @endphp
                <div class="flex flex-wrap" style="flex: 1 1 100%; gap: 16px 24px; {{ $hero }}; background: linear-gradient(90deg, var(--pb-sales-bg), transparent 45%), var(--pb-hero); padding: 16px">
                    <div class="flex flex-col gap-1.5" style="flex: 1 1 260px">
                        <span style="font-size: 13px; font-weight: 600; color: {{ $sales }}">Overall total sales, every CRA</span>
                        <a href="{{ $ordersUrl() }}" title="See these orders" style="font-size: 44px; line-height: 1.1; font-weight: 700; letter-spacing: -1px; font-variant-numeric: normal; {{ $link }}; color: {{ $sales }}">{{ $peso($totals['gross']) }}</a>
                        <span style="font-size: 13px; {{ $muted }}">{{ $number($totals['orders']) }} orders · AOV {{ $peso($totals['aov']) }}</span>
                        <span style="{{ $salesChip['style'] ?? $muted }}">{{ $salesChip['text'] ?? $noChange }}</span>
                        @if ($isRunning)
                            <span style="font-size: 12px; {{ $muted }}">{{ $monthName($lastMonth) }} so far {{ $peso($lastMonth['gross']) }} · full-month pace ≈ {{ $peso($paced($lastMonth['gross'])) }}</span>
                        @endif
                        <span class="flex flex-wrap gap-3" style="margin-top: 4px; font-size: 12px; {{ $muted }}">
                            <span class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $crd }}"></span>Segmentation</span>
                            <span class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $broadcast }}"></span>Broadcast</span>
                            @if ($totals['untagged_gross'])
                                <span class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $reactivation }}"></span>Untagged</span>
                            @endif
                        </span>
                    </div>
                    <div class="flex min-w-0 flex-col gap-1" style="flex: 3 1 420px">
                        <div id="board-read-sales" data-read-default="Point at a month for its sales" style="min-height: 18px; font-size: 13px; font-weight: 600">Point at a month for its sales</div>
                        <div data-chart style="{{ $monthGrid }}; align-items: end; height: 190px">
                            @foreach ($months as $month)
                                @php
                                    $read = $month['label'].': '.$peso($month['gross']).' · '.$number($month['orders']).' orders · AOV '.$peso($month['aov']);
                                    $isOpen = $isRunning && $month['key'] === $lastKey;
                                @endphp
                                <a href="{{ $ordersUrl($month['key']) }}" data-point="{{ $month['key'] }}" data-read="{{ $read }}" data-read-target="board-read-sales" title="{{ $read }}. Click for the orders." class="flex h-full min-w-0 flex-col items-center justify-end gap-1" style="background: transparent; border-radius: 6px; color: inherit">
                                    <span style="font-size: 12px; font-weight: 700; white-space: nowrap">{{ $everyValue || $month['gross'] == $salesPeak || $month['key'] === $lastKey ? $millions($month['gross']) : '' }}</span>
                                    <span class="flex flex-col-reverse overflow-hidden" style="width: 100%; max-width: 64px; height: {{ round($month['gross'] / $salesPeak * 82) }}%; border-radius: 6px 6px 0 0">
                                        @foreach ($hasSplit ? [['sc_gross', $crd], ['bc_gross', $broadcast], ['untagged_gross', $reactivation]] : [['gross', $crd]] as [$part, $color])
                                            @if ($month['gross'] > 0 && $month[$part] > 0)
                                                <span style="display: block; flex: {{ round($month[$part] / $month['gross'], 4) }}; background-color: {{ $color }}; {{ $isOpen ? $stripes : '' }}"></span>
                                            @endif
                                        @endforeach
                                    </span>
                                </a>
                            @endforeach
                        </div>
                        <div aria-hidden="true" style="{{ $monthGrid }}; padding-top: 4px; border-top: 1px solid var(--pb-line2)">
                            @foreach ($months as $month)
                                <span class="flex flex-col items-center text-center" style="min-width: 0"><span style="font-size: 12px; font-weight: 700; color: var(--pb-soft)">{{ $monthName($month) }}</span><span style="font-size: 11px; white-space: nowrap; {{ $muted }}">{{ $everyValue ? $compact($month['orders']).' orders' : '' }}</span></span>
                            @endforeach
                        </div>
                    </div>
                </div>

                @foreach ($tiles as $tile)
                    @php
                        $values = $tile['values'];
                        $last = $values[$monthCount - 1] ?? null;
                        $tileChip = $changeOf($values, $tile['rate'] ?? false, $tile['flow'] ?? false, false, $tile['neutral'] ?? false);
                        // A wide card (Conversion, Orders) puts its trend beside its figures; one month has no trend to show.
                        $span = $tile['span'] ?? 1;
                        $showTrend = $monthCount > 1;
                    @endphp
                    @if ($tile['newRow'] ?? false)
                        <div aria-hidden="true" style="flex-basis: 100%; height: 0"></div>
                    @endif
                    <div class="pb-tile flex min-w-0 flex-col gap-1.5" style="flex: {{ $span }} 1 {{ $span * 220 }}px; position: relative; {{ $glass }}; padding: 14px 16px; overflow: visible">
                        <div class="grid gap-x-6 gap-y-1.5" style="grid-template-columns: {{ $span > 1 && $showTrend ? 'repeat(auto-fit, minmax(240px, 1fr))' : '1fr' }}">
                        <div class="flex min-w-0 flex-col gap-1.5">
                        <span class="flex flex-wrap items-center gap-1.5" style="font-size: 13px; font-weight: 600; {{ $muted }}">
                            <span aria-hidden="true" style="width: 9px; height: 9px; border-radius: 50%; background: {{ $tile['dot'] }}"></span>{{ $tile['label'] }}
                            @if ($tile['info'] ?? null)
                                <span class="pb-tip" style="position: relative; display: inline-flex">
                                    <button type="button" aria-label="About {{ $tile['label'] }}" aria-describedby="tip-{{ Str::slug($tile['label']) }}" style="display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; padding: 0; border: 1px solid var(--pb-field-line); border-radius: 50%; background: var(--pb-field); color: var(--pb-muted); cursor: help">
                                        <svg viewBox="0 0 16 16" aria-hidden="true" style="width: 12px; height: 12px"><circle cx="8" cy="4.2" r="1.1" style="fill: currentColor"></circle><path d="M8 7v5.2" style="stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; fill: none"></path></svg>
                                    </button>
                                    <span role="tooltip" id="tip-{{ Str::slug($tile['label']) }}" class="pb-tip-box" style="position: absolute; top: 26px; left: -12px; z-index: 20; width: 300px; padding: 12px 14px; border-radius: 12px; background: var(--pb-solid); border: 1px solid var(--pb-line2); box-shadow: 0 10px 30px rgb(0 0 0 / .18); font-size: 12px; font-weight: 400; line-height: 1.5; color: var(--pb-soft)">
                                        <strong style="display: block; margin-bottom: 2px; font-size: 13px; color: var(--pb-text)">{{ $tile['label'] }}</strong>
                                        @foreach ($tile['info'] as $line)
                                            <span style="display: block; margin-top: 4px">{{ $line }}</span>
                                        @endforeach
                                    </span>
                                </span>
                            @endif
                        </span>
                        @if ($tile['url'] ?? null)
                            <a href="{{ $tile['url'] }}" title="See these customers" style="font-size: 28px; line-height: 1.1; font-weight: 700; letter-spacing: -.5px; font-variant-numeric: normal; {{ $link }}">{{ $tile['value'] }}</a>
                        @else
                            <span style="font-size: 28px; line-height: 1.1; font-weight: 700; letter-spacing: -.5px; font-variant-numeric: normal">{{ $tile['value'] }}@if ($tile['valueNote'] ?? null) <span style="font-size: 13px; font-weight: 600; letter-spacing: 0; {{ $muted }}">{{ $tile['valueNote'] }}</span>@endif</span>
                        @endif
                        @if ($tile['about'] ?? null)
                            <span style="font-size: 12px; font-weight: 600; color: var(--pb-soft)">{{ $tile['about'] }}</span>
                        @endif
                        @foreach ($tile['parts'] ?? [] as [$partName, $partColor, $partCount, $partBase])
                            <span class="flex flex-wrap items-baseline gap-x-1.5" style="font-size: 13px">
                                <span aria-hidden="true" style="width: 7px; height: 7px; border-radius: 50%; background: {{ $partColor }}; align-self: center"></span>
                                <span style="{{ $muted }}">{{ $partName }}</span>
                                @if ($partBase === null)
                                    <strong style="font-size: 15px">{{ $number($partCount) }}</strong>
                                    <span style="font-size: 12px; {{ $muted }}">{{ Str::plural('customer', $partCount) }}</span>
                                @else
                                    <strong style="font-size: 15px">{{ $percent($partBase ? $partCount / $partBase : null) }}</strong>
                                    <span style="font-size: 12px; {{ $muted }}">{{ $number($partCount) }} of {{ $number($partBase) }}</span>
                                @endif
                            </span>
                        @endforeach
                        {{-- The parts flow into columns when the card is wide, so each number stays beside its name. --}}
                        <div class="grid gap-x-8 gap-y-1.5" style="grid-template-columns: repeat(auto-fit, minmax(260px, 1fr))">
                        @foreach ($tile['split'] ?? [] as [$partName, $partColor, $partCount, $partNote])
                            <span class="flex items-baseline justify-between gap-2" style="font-size: 13px">
                                <span class="flex flex-col" style="color: var(--pb-text)"><span class="flex items-center gap-1.5"><span aria-hidden="true" style="width: 7px; height: 7px; flex: none; border-radius: 50%; background: {{ $partColor }}"></span>{{ $partName }}</span>@if ($partNote)<span style="padding-left: 13px; font-size: 11px; {{ $muted }}">{{ $partNote }}</span>@endif</span>
                                <span style="flex: none; white-space: nowrap; text-align: right"><strong>{{ $number($partCount) }}</strong> <span style="font-size: 12px; {{ $muted }}">{{ $percent($totals['orders'] ? $partCount / $totals['orders'] : null) }}</span></span>
                            </span>
                        @endforeach
                        </div>
                        @if ($tile['split'] ?? null)
                            <span class="flex items-baseline justify-between gap-2" style="padding-top: 4px; border-top: 1px solid var(--pb-line2); font-size: 13px; font-weight: 700"><span>Total orders</span><span>{{ $number(array_sum(array_column($tile['split'], 2))) }} <span style="font-size: 12px; font-weight: 400; {{ $muted }}">100%</span></span></span>
                        @endif
                        @if ($tile['sub'] !== '')
                            <span style="font-size: 13px; {{ $muted }}">{{ $tile['sub'] }}</span>
                        @endif
                        </div>
                        @if ($showTrend)
                            <div class="flex min-w-0 flex-col justify-end gap-1.5">
                                {!! $sparkline($values, $tile['dot'], $isRunning && ($tile['flow'] ?? false)) !!}
                                {!! $valueRow($values, $tile['format']) !!}
                                @unless ($tile['noChip'] ?? false)
                                    <span style="{{ $tileChip['style'] ?? 'font-size: 12px; '.$muted }}">{{ $tileChip['text'] ?? $noChange }}</span>
                                @endunless
                            </div>
                        @endif
                        </div>
                    </div>
                @endforeach
            </section>

            @includeWhen($texting !== null, 'presentation-board._texting')

            @includeWhen(($pageLeads['pages'] ?? []) !== [], 'presentation-board._page-leads')

            {{-- Side by side: every month of the range as a column, or two months picked; only when a range is picked. --}}
            @if ($firstMonth)
                @php
                    $sideRows = [
                        ['group' => 'Leads', 'color' => $added],
                        ['label' => 'New leads', 'about' => 'FSD, first order', 'color' => $added, 'value' => fn (array $m) => $m['added'], 'format' => $number, 'flow' => true],
                        ['label' => 'Due to reorder · FSD', 'about' => 'supply ran out, no CRA yet', 'color' => $fsd, 'value' => fn (array $m) => $m['fsd_leads'], 'format' => $number, 'neutral' => true],
                        ['label' => 'Due to reorder · CRD', 'about' => "a CRA's customer, ran out again", 'color' => $crd, 'value' => fn (array $m) => $m['crd_leads'], 'format' => $number, 'neutral' => true],
                        ['group' => 'Ordered within '.$window.' days', 'color' => $good],
                        ['label' => 'FSD retained %', 'about' => 'of FSD leads', 'color' => $fsd, 'value' => fn (array $m) => $m['retained_rate'], 'format' => $percent, 'rate' => true,
                            'detail' => fn (array $m) => $number($m['retained']).' of '.$number($m['fsd_leads']).' FSD leads'],
                        ['label' => 'CRD repeat %', 'about' => 'of CRD leads', 'color' => $crd, 'value' => fn (array $m) => $m['repeat_rate'], 'format' => $percent, 'rate' => true,
                            'detail' => fn (array $m) => $number($m['repeat']).' of '.$number($m['crd_leads']).' CRD leads'],
                        ['label' => 'Conversion', 'about' => 'leads + late + early', 'color' => $accent, 'value' => fn (array $m) => $m['conversion_rate'], 'format' => $percent, 'rate' => true,
                            'detail' => fn (array $m) => $number($m['conversion_customers']).' of '.$number($m['conversion_base']).' ('.$number($m['retained'] + $m['repeat']).' of '.$number($m['fsd_leads'] + $m['crd_leads']).' leads + '.$number($m['late_customers']).' late + '.$number($m['early_total']).' early)'],
                        ['group' => 'Sales', 'color' => $sales],
                        ['label' => 'Orders', 'about' => 'every CRA', 'color' => $sales, 'value' => fn (array $m) => $m['orders'], 'format' => $number, 'flow' => true],
                        ...array_map(fn (array $source) => ['label' => ($source[3] ? 'of which ' : '').$source[1], 'about' => $source[4] ?: 'orders', 'color' => $source[2], 'value' => fn (array $m) => $m[$source[0]], 'format' => $number,
                            'detail' => fn (array $m) => $percent($m['orders'] ? $m[$source[0]] / $m['orders'] : null).' of '.$number($m['orders']).' orders'.($source[0] === 'orders_early' && $m['orders_early'] ? ' · avg '.$daysEarly($m['early_days_average']).' early' : ''), 'flow' => true, 'neutral' => true], $orderSources),
                        ['label' => 'Total sales', 'about' => 'every CRA', 'color' => $sales, 'value' => fn (array $m) => $m['gross'], 'format' => $pesoShort, 'flow' => true],
                        ['label' => 'AOV', 'about' => 'average order', 'color' => $sales, 'value' => fn (array $m) => $m['aov'], 'format' => $peso],
                        ['group' => 'Lost', 'color' => $lost],
                        ['later' => true, 'label' => 'Churned', 'about' => 'reached, no order in 30 days', 'color' => $lost, 'value' => fn (array $m) => $m['churn_partial'] ? null : $m['all_lost'], 'format' => $number, 'flow' => true, 'lower' => true],
                        ['label' => 'Net', 'about' => 'new leads − churned', 'color' => $good, 'value' => fn (array $m) => $m['net'], 'format' => $signed, 'flow' => true],
                    ];
                    // Each figure's months: the shown value, the value compared (a count of the running month at its pace) and
                    // the change against the month before; the best month is starred (fewest for a lower-is-better figure).
                    $sideFigures = collect($sideRows)->map(function (array $row) use ($months, $monthCount, $isRunning, $paced, $chip) {
                        if (isset($row['group'])) {
                            return $row;
                        }
                        $values = array_map($row['value'], $months);
                        $compared = array_map(fn ($value, int $index) => $value === null ? null : (($row['flow'] ?? false) && $isRunning && $index === $monthCount - 1 ? $paced($value) : $value), $values, array_keys($values));
                        $real = array_filter($compared, fn ($value) => $value !== null);
                        // A best month only when the months differ (all equal, e.g. all 0, has none).
                        $best = count(array_unique(array_map('floatval', $real))) > 1 && ! ($row['neutral'] ?? false) ? (($row['lower'] ?? false) ? min($real) : max($real)) : null;
                        $cells = [];
                        foreach ($values as $index => $value) {
                            $before = $index > 0 ? $compared[$index - 1] : null;
                            // No chip when there is nothing to compare: the first month, a figure that starts here, or a count after a month of 0.
                            $change = $value === null || $before === null || (! ($row['rate'] ?? false) && (float) $before === 0.0) ? null : $chip($compared[$index], $before, $row['rate'] ?? false, $row['lower'] ?? false, $row['neutral'] ?? false);
                            $noChange = $index === 0 ? 'first month' : ($before === null ? 'starts here' : '—');
                            $cells[] = [
                                'text' => $value === null ? null : ($row['format'])($value),
                                // What a rate is out of, or a part's share: "142 of 10,029 FSD leads due".
                                'detail' => $value === null || ! isset($row['detail']) ? null : ($row['detail'])($months[$index]),
                                'compared' => $compared[$index],
                                'change' => $change,
                                'noChange' => $noChange,
                                'best' => $best !== null && $compared[$index] !== null && (float) $compared[$index] === (float) $best,
                            ];
                        }

                        return [...$row, 'cells' => $cells];
                    })->all();
                    $sideData = [
                        'months' => array_map(fn (array $month) => $monthName($month), $months),
                        'figures' => collect($sideFigures)->map(fn (array $row) => isset($row['group'])
                            ? ['group' => $row['group']]
                            : ['label' => $row['label'], 'later' => $row['later'] ?? false, 'rate' => $row['rate'] ?? false, 'lower' => $row['lower'] ?? false, 'neutral' => $row['neutral'] ?? false, 'cells' => array_map(fn (array $cell) => ['text' => $cell['text'], 'detail' => $cell['detail'], 'value' => $cell['compared']], $row['cells'])])->values()->all(),
                    ];
                    $sideGrid = 'display: grid; grid-template-columns: minmax(190px, 1.2fr) repeat('.$monthCount.', minmax(118px, 1fr)); column-gap: 6px; min-width: '.(200 + $monthCount * 124).'px';
                @endphp
                <section id="side-by-side" aria-labelledby="side-by-side-title" data-side-by-side style="{{ $glass }}">
                    <header class="flex flex-wrap items-center justify-between gap-3" style="{{ $head }}">
                        <div class="flex flex-col gap-0.5">
                            <h2 id="side-by-side-title" style="{{ $h2 }}">Side by side, {{ $monthOptions[$from] }} – {{ $monthOptions[$to] }}</h2>
                            <span style="font-size: 12px; {{ $muted }}">Chips compare each month with the one before @if ($isRunning)· {{ $monthName($lastMonth) }} at its full-month pace @endif</span>
                        </div>
                        <div class="flex flex-wrap items-end gap-2.5">
                            <div data-side-pick hidden><div class="flex flex-wrap items-end gap-2" style="font-size: 12px; font-weight: 600; {{ $muted }}">
                                <label class="flex flex-col gap-1">Compare
                                    <select data-side-a style="height: 36px; border: 1px solid var(--pb-field-line); border-radius: 8px; background: var(--pb-field); padding: 0 8px; font-size: 13px; color: var(--pb-text)">
                                        @foreach ($months as $index => $month)
                                            <option value="{{ $index }}" @selected($index === $monthCount - 2)>{{ $monthName($month) }}</option>
                                        @endforeach
                                    </select>
                                </label>
                                <span style="padding-bottom: 9px">vs</span>
                                <label class="flex flex-col gap-1">With
                                    <select data-side-b style="height: 36px; border: 1px solid var(--pb-field-line); border-radius: 8px; background: var(--pb-field); padding: 0 8px; font-size: 13px; color: var(--pb-text)">
                                        @foreach ($months as $index => $month)
                                            <option value="{{ $index }}" @selected($index === $monthCount - 1)>{{ $monthName($month) }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            </div></div>
                            <div role="group" aria-label="Comparison view" class="inline-flex" style="padding: 2px; border: 1px solid var(--pb-line2); border-radius: 999px; font-size: 12px">
                                <button type="button" data-side-mode="all" aria-pressed="true" class="cursor-pointer" style="padding: 6px 12px; border-radius: 999px">Every month</button>
                                <button type="button" data-side-mode="two" aria-pressed="false" class="cursor-pointer" style="padding: 6px 12px; border-radius: 999px">Two months</button>
                            </div>
                        </div>
                    </header>

                    <div data-side-view="all" class="overflow-x-auto" style="padding: 12px 16px 14px">
                        <div style="{{ $sideGrid }}">
                            <span style="position: sticky; left: 0; z-index: 1; background: var(--pb-solid)"></span>
                            @foreach ($months as $month)
                                @php
                                    $isOpen = $isRunning && $month['key'] === $lastKey;
                                @endphp
                                <div class="flex flex-col items-center gap-0.5 text-center" style="padding: 9px 6px; border-radius: 12px 12px 0 0; background: {{ $isOpen ? 'var(--pb-btn)' : 'var(--pb-on)' }}; color: {{ $isOpen ? 'var(--pb-btn-text)' : 'var(--pb-text)' }}">
                                    <strong style="font-size: 14px">{{ $monthName($month) }}</strong>
                                    <span style="font-size: 11px; opacity: .85">{{ $isOpen ? 'so far · day '.$today->day.' of '.$today->daysInMonth : \Carbon\CarbonImmutable::parse($month['key'].'-01')->format('Y') }}</span>
                                </div>
                            @endforeach
                            @foreach ($sideFigures as $sideRow)
                                @if (isset($sideRow['group']))
                                    <div style="grid-column: 1 / -1; padding: 14px 4px 6px; border-bottom: 1px solid var(--pb-line2); color: {{ $sideRow['color'] }}; {{ $eyebrow }}">{{ $sideRow['group'] }}</div>
                                @else
                                    <div class="flex flex-col justify-center gap-0.5" style="position: sticky; left: 0; z-index: 1; padding: 9px 6px 9px 2px; background: var(--pb-solid); {{ $rowLine }}">
                                        <span class="flex items-center gap-2" style="font-size: 13px; font-weight: 600"><span aria-hidden="true" style="width: 8px; height: 8px; border-radius: 50%; flex: none; background: {{ $sideRow['color'] }}"></span>{{ $sideRow['label'] }}</span>
                                        <span style="padding-left: 16px; font-size: 11px; {{ $muted }}">{{ $sideRow['about'] }}</span>
                                    </div>
                                    @foreach ($sideRow['cells'] as $index => $sideCell)
                                        <div class="flex flex-col items-center justify-center gap-1 text-center" style="padding: 8px 4px; {{ $rowLine }}; background: {{ $sideCell['best'] ? 'var(--pb-best)' : 'transparent' }}">
                                            @if ($sideCell['text'] === null)
                                                <span style="font-size: 12px; {{ $muted }}">{{ ($sideRow['later'] ?? false) ? 'Not tracked yet' : '—' }}</span>
                                            @else
                                                <strong style="font-size: 16px">{{ $sideCell['text'] }}</strong>
                                                @if ($sideCell['detail'])
                                                    <span style="font-size: 11px; line-height: 1.3; {{ $muted }}">{{ $sideCell['detail'] }}</span>
                                                @endif
                                                <span class="flex flex-wrap justify-center gap-1">
                                                    @if ($sideCell['change'])
                                                        <span style="{{ $sideCell['change']['style'] }}; font-size: 11px; padding: 1px 7px">{{ $sideCell['change']['text'] }}</span>
                                                    @else
                                                        <span style="font-size: 11px; {{ $muted }}">{{ $sideCell['noChange'] }}</span>
                                                    @endif
                                                    @if ($sideCell['best'])
                                                        <span style="padding: 1px 7px; border-radius: 999px; font-size: 11px; font-weight: 700; background: var(--pb-gold); color: var(--pb-gold-text)">★ Best</span>
                                                    @endif
                                                </span>
                                            @endif
                                        </div>
                                    @endforeach
                                @endif
                            @endforeach
                        </div>
                        <p style="{{ $note }}; margin-top: 10px">★ Best = the strongest month picked for that figure (fewest for churned). "Not tracked yet" = the figure starts later (churn from July). Counts in %, rates in points (pts).</p>
                    </div>

                    <div data-side-view="two" hidden style="padding: 6px 16px 14px">
                        <script type="application/json" data-side-data>@json($sideData)</script>
                        <div class="overflow-x-auto">
                            <table style="width: 100%; min-width: 560px; border-collapse: collapse; font-size: 13px">
                                <thead>
                                    <tr style="text-align: right; font-size: 12px; {{ $muted }}">
                                        <th scope="col" style="text-align: left; padding: 8px 10px; font-weight: 600; border-bottom: 1px solid var(--pb-line2)">Figure</th>
                                        <th scope="col" data-side-a-name style="padding: 8px 10px; font-weight: 600; border-bottom: 1px solid var(--pb-line2)"></th>
                                        <th scope="col" data-side-b-name style="padding: 8px 10px; font-weight: 700; color: var(--pb-text); border-bottom: 1px solid var(--pb-line2)"></th>
                                        <th scope="col" style="padding: 8px 10px; font-weight: 600; border-bottom: 1px solid var(--pb-line2)">Change</th>
                                    </tr>
                                </thead>
                                <tbody data-side-rows></tbody>
                            </table>
                        </div>
                    </div>
                </section>
            @endif


            @if ($wins || $insights)
                @php
                    $winLook = [
                        'sales' => ['color' => $sales, 'icon' => '₱'],
                        'crd' => ['color' => $crd, 'icon' => '↻'],
                        'fsd' => ['color' => $fsd, 'icon' => '★'],
                        'conversion' => ['color' => $accent, 'icon' => '✓'],
                    ];
                @endphp
                <section id="short" aria-labelledby="short-title" class="flex flex-col gap-2.5">
                    <h2 id="short-title" class="flex flex-wrap items-center gap-2" style="{{ $h2 }}">In short <span style="padding: 2px 10px; border-radius: 999px; background: var(--pb-good-bg); color: {{ $good }}; font-size: 12px; font-weight: 700">CRD wins · {{ $monthOptions[$from] }}@if ($from !== $to) – {{ $monthOptions[$to] }}@endif</span></h2>
                    @if ($wins)
                        <div class="grid gap-3" style="grid-template-columns: repeat(auto-fit, minmax(240px, 1fr))">
                            @foreach ($wins as $win)
                                @php
                                    $look = $winLook[$win['kind']];
                                @endphp
                                <div class="flex flex-col gap-1.5" style="padding: 14px 16px; border-radius: 14px; border: 1px solid var(--pb-line); background: color-mix(in srgb, {{ $look['color'] }} 11%, var(--pb-glass))">
                                    <span class="flex items-center gap-2" style="font-size: 12px; font-weight: 700; color: {{ $look['color'] }}"><span aria-hidden="true" class="flex items-center justify-center" style="width: 26px; height: 26px; border-radius: 8px; background: var(--pb-solid)">{{ $look['icon'] }}</span>{{ $win['title'] }}</span>
                                    <span style="font-size: 26px; font-weight: 700; letter-spacing: -.5px; color: {{ $look['color'] }}">{{ $win['value'] }}</span>
                                    <p style="margin: 0; font-size: 13px; line-height: 1.45; color: var(--pb-soft)">{{ $win['line'] }}</p>
                                    @if ($win['change'])
                                        <span style="align-self: flex-start; padding: 2px 9px; border-radius: 999px; font-size: 12px; font-weight: 700; background: var(--pb-good-bg); color: {{ $good }}">{{ $win['change'] }}</span>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                    @if ($insights)
                        <div class="flex flex-col gap-1" style="padding: 10px 14px; border-radius: 12px; background: var(--pb-chip); font-size: 13px">
                            <strong style="font-size: 12px; color: var(--pb-soft)">Good to know · click a dotted number to see the customers behind it</strong>
                            <ul class="grid gap-x-6 gap-y-0.5" style="margin: 0; padding: 0; list-style: none; color: var(--pb-soft); grid-template-columns: repeat(auto-fit, minmax(380px, 1fr))">
                                @foreach ($insights as $line)
                                    <li>{{ $line }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </section>
            @endif

            <section id="rates" aria-labelledby="rates-title" style="{{ $glass }}">
                <header class="flex flex-wrap items-center justify-between gap-2" style="{{ $head }}">
                    <h2 id="rates-title" style="{{ $h2 }}">Conversion, retained and repeat by month</h2>
                    <span id="board-read-rates" data-read-default="Point at a month for its rates" style="font-size: 13px; {{ $muted }}">Point at a month for its rates</span>
                </header>
                <div class="flex flex-wrap gap-5" style="padding: 16px">
                    <div class="flex flex-col gap-4" style="flex: 1 1 280px">
                        @foreach ($rateCards as $card)
                            @php
                                $rateChip = $changeOf($col($card['key']), rate: true);
                            @endphp
                            <div class="flex flex-col gap-1">
                                <div class="flex items-baseline justify-between gap-3">
                                    <span class="flex items-center gap-2" style="font-size: 14px; font-weight: 600"><span aria-hidden="true" style="width: 14px; height: 3px; border-radius: 2px; background: {{ $card['color'] }}"></span>{{ $card['label'] }}</span>
                                    <span style="font-size: 26px; font-weight: 700; font-variant-numeric: normal">{{ $percent($card['value']) }}</span>
                                </div>
                                <span style="font-size: 13px; {{ $muted }}">{{ $card['sub'] }}</span>
                                <span style="{{ $rateChip['style'] ?? 'font-size: 12px; '.$muted }}">{{ $rateChip['text'] ?? $noChange }}</span>
                            </div>
                        @endforeach
                        <p style="{{ $note }}">Out of the leads due that month. A lead counts as ordered with a CRA order within {{ $window }} days of running out.</p>
                    </div>
                    <div class="min-w-0" style="flex: 999 1 560px">
                        <x-presentation-board.line-chart
                            :months="$months" read-target="board-read-rates"
                            :series="[['key' => 'conversion_rate', 'color' => $accent, 'name' => 'Conversion'], ['key' => 'retained_rate', 'color' => $fsd, 'name' => 'FSD retained'], ['key' => 'repeat_rate', 'color' => $crd, 'name' => 'CRD repeat']]"
                            :read="fn (array $month) => $month['label'].': conversion '.$of($month['conversion_customers'], $month['conversion_base']).' · FSD retained '.$of($month['retained'], $month['retained_base']).' · CRD repeat '.$of($month['repeat'], $month['repeat_base'])" />
                    </div>
                </div>
            </section>

            {{-- Month by month: months across, figures down, so any number of months reads the same; the first column stays put. --}}
            <section id="months" aria-labelledby="months-title" style="{{ $glass }}">
                <header class="flex flex-wrap items-center justify-between gap-2" style="{{ $head }}">
                    <h2 id="months-title" style="{{ $h2 }}">Month by month</h2>
                    <span style="font-size: 13px; {{ $muted }}">Darker cell = higher in its row · scrolls sideways for long ranges @if ($totals['fsd_waiting'] || $totals['crd_waiting'])· + = waiting for page check, not in the lead count @endif</span>
                </header>
                @php
                    $sticky = 'position: sticky; left: 0; z-index: 1; background: var(--pb-solid); text-align: left; white-space: nowrap';
                    $key = fn (string $color) => '<span aria-hidden="true" style="display: inline-block; width: 8px; height: 8px; margin-right: 6px; border-radius: 50%; background: '.$color.'"></span>';
                    $waiting = fn (int|float $count, ?string $url = null) => $count ? ($url ? '<a href="'.e($url).'" style="'.$small.'; '.$link.'">+'.e($number($count)).'</a>' : '<span style="'.$small.'">+'.e($number($count)).'</span>') : '';
                    $ofDue = fn (?float $rate, int|float $base) => e($percent($rate)).'<span style="'.$small.'">of '.e($number($base)).'</span>';
                    // A row per part of Orders, with its share of orders; the average days early goes under Reordered early.
                    $splitRow = fn (array $source) => [($source[3] ? '· · of which ' : '· ').$source[1], $source[2], fn (array $m) => e($number($m[$source[0]])).'<span style="'.$small.'">'.e($percent($m['orders'] ? $m[$source[0]] / $m['orders'] : null)).' of orders</span>', e($number($totals[$source[0]])).'<span style="'.$small.'">'.e($percent($totals['orders'] ? $totals[$source[0]] / $totals['orders'] : null)).' of orders</span>', [$source[0], false, true, false, true]];
                    $daysEarlyRow = ['· · Days early (average)', $exclusiveColor, fn (array $m) => e($daysEarly($m['early_days_average'])), e($daysEarly($totals['early_days_average'])), ['early_days_average', false, false, false, true]];
                    $ledgerRows = [
                        ['group' => 'Leads', 'color' => $added],
                        ['New leads', $added, fn (array $m) => '<a href="'.e($listUrl('added', $m['key'])).'" style="'.$link.'">'.e($number($m['added'])).'</a>'.$waiting($m['added_waiting'], $listUrl('added_waiting', $m['key'])), e($number($totals['added'])).$waiting($totals['added_waiting']), ['added', false, true]],
                        ['Due to reorder · FSD', $fsd, fn (array $m) => '<a href="'.e($listUrl('fsd_leads', $m['key'])).'" style="'.$link.'">'.e($number($m['fsd_leads'])).'</a>'.$waiting($m['fsd_waiting'], $listUrl('fsd_waiting', $m['key'])), e($number($totals['fsd_leads'])).$waiting($totals['fsd_waiting']), ['fsd_leads', false, false, false, true]],
                        ['Due to reorder · CRD', $crd, fn (array $m) => '<a href="'.e($listUrl('crd_leads', $m['key'])).'" style="'.$link.'">'.e($number($m['crd_leads'])).'</a>'.$waiting($m['crd_waiting'], $listUrl('crd_waiting', $m['key'])), e($number($totals['crd_leads'])).$waiting($totals['crd_waiting']), ['crd_leads', false, false, false, true]],
                        ['group' => 'Ordered within '.$window.' days', 'color' => $good],
                        ['FSD retained', $fsd, fn (array $m) => '<a href="'.e($listUrl('retained', $m['key'])).'" style="'.$link.'">'.e($number($m['retained'])).'</a>', e($number($totals['retained'])), ['retained', false, true]],
                        ['Retained %', $fsd, fn (array $m) => $ofDue($m['retained_rate'], $m['fsd_leads']), $ofDue($totals['retained_rate'], $totals['fsd_leads']), ['retained_rate', true, false]],
                        ['CRD repeat', $crd, fn (array $m) => '<a href="'.e($listUrl('repeat', $m['key'])).'" style="'.$link.'">'.e($number($m['repeat'])).'</a>', e($number($totals['repeat'])), ['repeat', false, true]],
                        ['Repeat %', $crd, fn (array $m) => $ofDue($m['repeat_rate'], $m['crd_leads']), $ofDue($totals['repeat_rate'], $totals['crd_leads']), ['repeat_rate', true, false]],
                        ['Ordered late (after '.$window.' days)', $sales, fn (array $m) => e($number($m['late_customers'])), e($number($totals['late_customers'])), ['late_customers', false, true]],
                        ['Ordered early (before running out)', $exclusiveColor, fn (array $m) => e($number($m['early_total'])), e($number($totals['early_total'])), ['early_total', false, true]],
                        ['Conversion · overall', $accent, fn (array $m) => $ofDue($m['conversion_rate'], $m['conversion_base']), $ofDue($totals['conversion_rate'], $totals['conversion_base']), ['conversion_rate', true, false]],
                        ['Conversion · leads due only', $accent, fn (array $m) => $ofDue($m['due_conversion_rate'], $m['due_conversion_base']), $ofDue($totals['due_conversion_rate'], $totals['due_conversion_base']), ['due_conversion_rate', true, false]],
                        ['group' => 'Sales', 'color' => $sales],
                        ['Orders', $sales, fn (array $m) => '<a href="'.e($ordersUrl($m['key'])).'" style="'.$link.'">'.e($number($m['orders'])).'</a>', e($number($totals['orders'])), ['orders', false, true]],
                        ...collect($orderSources)->flatMap(fn (array $source) => [$splitRow($source), ...($source[0] === 'orders_early' ? [$daysEarlyRow] : [])])->all(),
                        ['Gross sales', $sales, fn (array $m) => e($peso($m['gross'])), e($peso($totals['gross'])), ['gross', false, true]],
                        ['AOV', $sales, fn (array $m) => e($peso($m['aov'])), e($peso($totals['aov'])), ['aov', false, false]],
                        ['group' => 'Lost', 'color' => $lost],
                        ['Churn', $lost, fn (array $m) => '<a href="'.e($churnUrl('lost', 'all', $m['key'])).'" style="'.$link.'">'.e($number($m['all_lost'])).'</a>'.e($star($m)).'<span style="'.$small.'">'.e($percent($m['churn_rate'])).' of '.e($number($m['all_due'])).' due</span>', e($number($totals['all_lost'])).'<span style="'.$small.'">'.e($percent($totals['churn_rate'])).' '.e($totals['churn_label']).'</span>', ['all_lost', false, false, true]],
                        ['Net', $good, fn (array $m) => '<span style="font-weight: 700; color: '.($m['net'] < 0 ? $lost : $good).'">'.e($signed($m['net'])).'</span>', '<span style="font-weight: 700; color: '.($totals['net'] < 0 ? $lost : $good).'">'.e($signed($totals['net'])).'</span>', null],
                    ];
                    // A light shade per cell: darker = higher within its row, in the row's colour (the running month's counts at its pace).
                    $heat = function (?array $change, string $color, int $index) use ($months, $monthCount, $isRunning, $paced) {
                        if (! $change) {
                            return '';
                        }
                        [$key, $isRate, $isFlow] = [...$change, false, false];
                        $values = array_map(fn (array $month, int $at) => $month[$key] === null ? null : ($isFlow && $isRunning && $at === $monthCount - 1 ? $paced($month[$key]) : $month[$key]), $months, array_keys($months));
                        $real = array_filter($values, fn ($value) => $value !== null);
                        if (count($real) < 2 || $values[$index] === null || max($real) == min($real)) {
                            return '';
                        }
                        $share = ($values[$index] - min($real)) / (max($real) - min($real));

                        return 'background: color-mix(in srgb, '.$color.' '.round(4 + $share * 22).'%, transparent);'.($share > .99 ? ' font-weight: 700;' : '');
                    };
                @endphp
                <div style="padding: 12px 16px 6px">
                    <div class="overflow-x-auto" style="border: 1px solid var(--pb-line); border-radius: 12px">
                        <table style="width: 100%; min-width: {{ 210 + ($monthCount + 1 + ($firstMonth ? 1 : 0)) * 112 }}px; table-layout: fixed; border-collapse: collapse; font-size: 13px">
                            <colgroup>
                                <col style="width: 210px">
                                @for ($column = 0; $column < $monthCount + 1 + ($firstMonth ? 1 : 0); $column++)
                                    <col>
                                @endfor
                            </colgroup>
                            <thead>
                                <tr style="text-align: right; font-size: 12px; {{ $muted }}">
                                    <th scope="col" style="{{ $sticky }}; padding: 8px 10px; font-weight: 600; border-bottom: 1px solid var(--pb-line2)">Figure</th>
                                    @foreach ($months as $month)
                                        <th scope="col" style="padding: 8px 10px; white-space: nowrap; border-bottom: 1px solid var(--pb-line2); font-weight: {{ $month['key'] === $lastKey ? 700 : 600 }}; {{ $month['key'] === $lastKey ? 'color: var(--pb-text); background: var(--pb-on)' : '' }}">{{ $monthName($month) }}</th>
                                    @endforeach
                                    <th scope="col" style="padding: 8px 10px; font-weight: 700; color: var(--pb-text); border-bottom: 1px solid var(--pb-line2)">Total</th>
                                    @if ($firstMonth)
                                        <th scope="col" style="padding: 8px 10px; white-space: nowrap; font-weight: 600; border-bottom: 1px solid var(--pb-line2)">{{ $monthName($lastMonth) }} vs {{ $firstMonth['label'] }}</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($ledgerRows as $ledgerRow)
                                    @if (isset($ledgerRow['group']))
                                        <tr>
                                            <th scope="colgroup" colspan="{{ $monthCount + ($firstMonth ? 3 : 2) }}" style="position: sticky; left: 0; padding: 12px 10px 5px; text-align: left; color: {{ $ledgerRow['color'] }}; border-bottom: 1px solid var(--pb-line2); {{ $eyebrow }}">{{ $ledgerRow['group'] }}</th>
                                        </tr>
                                        @continue
                                    @endif
                                    @php
                                        [$label, $color, $cellFor, $total, $change] = $ledgerRow;
                                    @endphp
                                    <tr style="text-align: right; {{ $rowLine }}">
                                        <th scope="row" style="{{ $sticky }}; padding: 8px 10px; font-weight: 600">{!! $key($color) !!}{{ $label }}</th>
                                        @foreach ($months as $index => $month)
                                            <td style="padding: 8px 10px; white-space: nowrap; {{ $heat($change, $color, $index) }}">{!! $cellFor($month) !!}</td>
                                        @endforeach
                                        <td style="padding: 8px 10px; white-space: nowrap; font-weight: 700; background: var(--pb-chip)">{!! $total !!}</td>
                                        @if ($firstMonth)
                                            @php
                                                [$changeKey, $changeRate, $changeFlow, $changeLower, $changeNeutral] = [...($change ?? [null]), false, false, false, false];
                                                // Against the first month picked that has a figure, as the tiles' chips (conversion starts in October).
                                                $rowBase = $changeKey ? collect($months)->search(fn (array $month, int $index) => $index < $monthCount - 1 && $month[$changeKey] !== null && (float) $month[$changeKey] != 0.0) : false;
                                                $rowChip = $changeKey && $rowBase !== false && $lastMonth[$changeKey] !== null ? $chip($changeFlow ? $paced($lastMonth[$changeKey]) : $lastMonth[$changeKey], $months[$rowBase][$changeKey], $changeRate, $changeLower, $changeNeutral) : null;
                                            @endphp
                                            <td style="padding: 8px 10px; white-space: nowrap">@if ($rowChip)<span style="{{ $rowChip['style'] }}">{{ $rowChip['text'] }}</span>@if ($rowBase > 0)<span style="{{ $small }}">vs {{ $months[$rowBase]['label'] }}</span>@endif @else<span style="{{ $muted }}">—</span>@endif</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="flex flex-col gap-1" style="padding: 8px 16px 14px">
                    @if ($firstMonth)
                        <p style="{{ $note }}"><strong style="color: {{ $text }}">{{ $monthName($lastMonth) }} vs {{ $firstMonth['label'] }}</strong>: the last month picked against the first, as the chips above; a figure that starts later (churn) against its first month, named under the change. Counts in %, rates in points (pts).@if ($isRunning) Counts that build up day by day (new leads, orders, sales, retained, repeat) use {{ $lastMonth['label'] }}'s full-month pace.@endif</p>
                    @endif
                    <p style="{{ $note }}"><strong style="color: {{ $text }}">New leads</strong>: a customer's first delivery on record, from FSD. <strong style="color: {{ $text }}">Retained / Repeat</strong>: leads due that month with a CRA order within {{ $window }} days of running out; <strong style="color: {{ $text }}">Conversion</strong> overall = those plus customers who ordered late (31+ days after running out) or early (supply still running) that month, ÷ the leads due plus those customers (each once a month), so it matches the FSD retained and CRD repeat totals; leads due only leaves them out. <strong style="color: {{ $text }}">Orders</strong> split by where each came from and add up to the total: by when each came against the customer's est. out-of-stock date: <strong style="color: {{ $text }}">within range</strong> = 0–30 days after (FSD leads, CRD leads, or not a due lead); <strong style="color: {{ $text }}">early</strong> = supply still running, with the average days left; <strong style="color: {{ $text }}">late</strong> = 31+ days after (FSD leads, CRD leads, or not a due lead); then bought before with no supply record, and no earlier order on record (records start mid-2025, so some are older customers or used another number). <strong style="color: {{ $text }}">Net</strong>: new leads minus churned. <strong style="color: {{ $text }}">Churn</strong>: churned customers, with the rate of those due.</p>
                    @if ($hasPartial)
                        <p style="{{ $note }}">* Churn is partial before July: tracker leads start in June. The total's rate uses {{ $totals['churn_label'] }} only.</p>
                    @endif
                </div>
            </section>

            <section id="sales-split" aria-labelledby="sales-split-title" style="{{ $glass }}">
                @php
                    $untaggedColor = $reactivation;
                    $salesTypes = [
                        ['key' => 'sc', 'name' => 'Segmentation', 'about' => "sales from CRA customer lists", 'color' => $crd],
                        ['key' => 'bc', 'name' => 'Broadcast', 'about' => 'sales from mass messages', 'color' => $broadcast],
                    ];
                    $tagged = $totals['sc_gross'] + $totals['bc_gross'];
                    $splitRead = $tagged ? 'Segmentation '.number_format($totals['sc_gross'] / $tagged * 100, 1).'% · Broadcast '.number_format($totals['bc_gross'] / $tagged * 100, 1).'% of tagged sales' : 'No tagged sales in these months';
                    $tagsFrom = \Carbon\CarbonImmutable::parse(config('segmentation.conversion_tags_from'))->format('M j');
                    $splitParts = array_map(fn (array $type) => [$type['name'], $totals[$type['key'].'_gross'], $type['color'], $peso($totals[$type['key'].'_gross'])], $salesTypes);
                @endphp
                <header class="flex flex-wrap items-center justify-between gap-2" style="{{ $head }}">
                    <h2 id="sales-split-title" style="{{ $h2 }}">Segmentation vs Broadcast sales</h2>
                    <span id="board-read-split" data-read-default="{{ $splitRead }}" style="font-size: 13px; {{ $muted }}">{{ $splitRead }}</span>
                </header>
                @if (! $hasSplit)
                    <p role="status" style="{{ $note }}; padding: 16px">These figures appear after the board's next refresh (every {{ \App\Services\PresentationBoard::EVERY_HOURS }} hours). Total sales above already include them.</p>
                @else
                <div class="flex flex-wrap gap-5" style="padding: 16px">
                    <div class="flex flex-col gap-4" style="flex: 1 1 280px">
                        @if ($tagged > 0)
                            <div class="flex overflow-hidden" role="img" aria-label="{{ $splitRead }}" style="min-height: 64px; border-radius: 12px; color: var(--pb-bar-text)">
                                @foreach ($salesTypes as $type)
                                    @php
                                        $typeShare = $totals[$type['key'].'_gross'] / $tagged * 100;
                                    @endphp
                                    @if ($typeShare > 0)
                                        <div class="flex min-w-0 flex-col justify-center" style="width: {{ round($typeShare, 2) }}%; padding: 8px 12px; background: {{ $type['color'] }}">
                                            <strong style="font-size: 17px; white-space: nowrap">{{ $typeShare >= 18 ? number_format($typeShare).'%' : '' }}</strong>
                                            <span style="font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis">{{ $typeShare >= 18 ? $type['name'] : '' }}</span>
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                        @foreach ($salesTypes as $type)
                            <div class="flex flex-col gap-1">
                                <div class="flex items-baseline justify-between gap-3">
                                    <span class="flex flex-col" style="font-size: 14px; font-weight: 600"><span class="flex items-center gap-2"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $type['color'] }}"></span>{{ $type['name'] }}</span><span style="padding-left: 18px; font-size: 12px; font-weight: 500; {{ $muted }}">{{ $type['about'] }}</span></span>
                                    <span style="font-size: 26px; font-weight: 700; font-variant-numeric: normal">{{ $peso($totals[$type['key'].'_gross']) }}</span>
                                </div>
                                <span style="font-size: 13px; {{ $muted }}">{{ $tagged ? number_format($totals[$type['key'].'_gross'] / $tagged * 100, 1).'%' : '—' }} of tagged sales · {{ $number($totals[$type['key'].'_orders']) }} {{ Str::plural('order', $totals[$type['key'].'_orders']) }} · AOV {{ $peso($totals[$type['key'].'_aov']) }}</span>
                            </div>
                        @endforeach
                        @if ($totals['untagged_gross'])
                            <p style="{{ $note }}"><span aria-hidden="true" style="display: inline-block; {{ $swatch }}; margin-right: 5px; background: {{ $untaggedColor }}"></span><strong style="color: {{ $text }}">{{ $peso($totals['untagged_gross']) }}</strong> ({{ $number($totals['untagged_orders']) }} {{ Str::plural('order', $totals['untagged_orders']) }}) without a CRD - SEGMENTATION / BROADCAST tag (every order before the tags started on {{ $tagsFrom }}, and any CRA order still untagged after), so not split. Shares are of tagged sales.</p>
                        @endif
                        <p style="{{ $note }}">By each order's CRD - SEGMENTATION / CRD - BROADCAST tag; the CVR Tracker's Type of Order wins over it. Together they make the total sales above.</p>
                    </div>
                    <div class="flex min-w-0 flex-col gap-2" data-chart style="flex: 999 1 560px">
                        <div class="mb-1 flex flex-wrap gap-3" style="font-size: 13px; {{ $muted }}">
                            @foreach ($salesTypes as $type)
                                <span class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $type['color'] }}"></span>{{ $type['name'] }}</span>
                            @endforeach
                            @if ($totals['untagged_gross'])
                                <span class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $untaggedColor }}"></span>Untagged</span>
                            @endif
                            <span>Bar = each month's sales, by share</span>
                        </div>
                        @foreach ($months as $month)
                            @php
                                $monthTagged = $month['sc_gross'] + $month['bc_gross'];
                                $read = $month['label'].': Segmentation '.$peso($month['sc_gross']).' ('.$number($month['sc_orders']).' orders) · Broadcast '.$peso($month['bc_gross']).' ('.$number($month['bc_orders']).' orders)'
                                    .($monthTagged ? ' · Broadcast '.number_format($month['bc_gross'] / $monthTagged * 100, 1).'%' : '')
                                    .($month['untagged_gross'] ? ' · untagged '.$peso($month['untagged_gross']) : '');
                                $monthAll = $monthTagged + $month['untagged_gross'];
                            @endphp
                            <a href="{{ $ordersUrl($month['key']) }}" data-point="split-{{ $month['key'] }}" data-read="{{ $read }}" data-read-target="board-read-split" title="{{ $read }}. Click for the orders." class="grid items-center gap-2.5" style="grid-template-columns: 48px minmax(0, 1fr) 84px; padding: 3px 4px; border-radius: 6px; background: transparent; color: inherit; font-size: 12px">
                                <span style="font-weight: 700; color: var(--pb-soft)">{{ $month['label'] }}</span>
                                <span class="flex overflow-hidden" style="height: 22px; border-radius: 6px; background: var(--pb-track)">
                                    @foreach ([...$salesTypes, ['key' => 'untagged', 'color' => $untaggedColor]] as $type)
                                        @if ($monthAll > 0 && $month[$type['key'].'_gross'] > 0)
                                            @php
                                                $share = $month[$type['key'].'_gross'] / $monthAll * 100;
                                            @endphp
                                            <span class="flex items-center justify-center" style="width: {{ round($share, 2) }}%; background: {{ $type['color'] }}; font-size: 11px; font-weight: 700; color: {{ $type['key'] === 'untagged' ? 'var(--pb-text)' : 'var(--pb-bar-text)' }}">{{ $share >= 12 ? number_format($share).'%' : '' }}</span>
                                        @endif
                                    @endforeach
                                </span>
                                <span style="text-align: right; font-weight: 700">{{ $millions($monthAll) }}</span>
                            </a>
                        @endforeach
                    </div>
                </div>
                @endif
            </section>

            <section aria-labelledby="products-title" data-products-section data-sort="sales" class="min-w-0" style="{{ $glass }}">
                @php
                    $othersName = \App\Services\PresentationBoard::OTHERS;
                    // TSD products are always an upsell, so they leave the list for the TSD row (UpsellBreakdown).
                    $tsdNames ??= [];
                    $split = $upsellSplit ?? \App\Support\UpsellBreakdown::totals(['products' => $products], $tsdNames);
                    $products = collect($products)->reject(fn (array $product) => in_array($product['name'], $tsdNames, true))->values()->all();
                    $listed = collect(\App\Support\UpsellBreakdown::listed($products, $tsdNames));
                    // Main vs TSD: the green part of a product is the TSD products upsold on its orders; other products added to
                    // them (new to the customer) stay in its breakdown, apart.
                    $tsdItems = fn (array $product) => collect($product['upsold'] ?? [])->filter(fn (array $item) => in_array($item['name'], $tsdNames, true))->values();
                    $tsdOf = fn (array $product) => (float) $tsdItems($product)->sum('value');
                    $otherOf = fn (array $product) => max(0.0, (float) $product['upsold_value'] - $tsdOf($product));
                    $rates = fn (array $product) => \App\Support\UpsellBreakdown::rates((float) $product['sales'], $tsdOf($product));
                    $splitRate = fn (float $part) => $split['total'] > 0 ? number_format($part / $split['total'] * 100, 1).'%' : '—';
                    $listedMain = (float) $listed->sum('sales');
                    $listedTsd = (float) $listed->sum(fn (array $product) => $tsdOf($product));
                    $listedOther = (float) $listed->sum(fn (array $product) => $otherOf($product));
                    $listedTsdOrders = (int) $listed->sum(fn (array $product) => $tsdItems($product)->sum('orders'));
                    $averageUpsold = $listedMain + $listedTsd > 0 ? $listedTsd / ($listedMain + $listedTsd) : 0.0;
                    $tsdSales = (float) collect($topProducts['products'] ?? [])->filter(fn (array $product) => in_array($product['name'], $tsdNames, true))->sum('sales');
                    $rateText = fn (float $rate) => number_format($rate * 100, 1).'%';
                    // The bar: a product's own sales, then the TSD upsold on its orders (the "+… TSD" under it), on one scale.
                    $productPeak = max(1, $listed->max(fn (array $product) => $product['sales'] + $tsdOf($product)) ?? 1);
                    $upsell = $added;
                    // A product's Upsell % is what was upsold on its orders; for Others and its items, the share of their own sales that came as an upsell.
                    $upsellRate = fn (array $row, bool $own) => $own ? ($row['value'] ? $row['upsell_value'] / $row['value'] : 0.0) : ($row['sales'] ? $row['upsold_value'] / $row['sales'] : 0.0);
                    $upsellPill = fn (float $rate) => $rate > 0
                        ? '<span style="justify-self: end; padding: 2px 8px; border-radius: 999px; font-size: 12px; font-weight: 700; background: var(--pb-good-bg); color: '.$upsell.'">'.($rate < .001 ? '<0.1%' : number_format($rate * 100, 1).'%').'</span>'
                        : '<span style="justify-self: end; font-size: 12px; '.$muted.'">0%</span>';
                    $chevron = '<span aria-hidden="true" class="pb-chevron" style="display: inline-block; width: 14px; font-size: 11px; transition: transform .15s; '.$muted.'">▸</span>';
                    $monthlySales = fn (string $name) => array_map(fn (array $month) => $productMonths[$month['key']][$name]['sales'] ?? 0.0, $months);
                    $monthlyOrders = fn (string $name) => array_map(fn (array $month) => $productMonths[$month['key']][$name]['orders'] ?? 0, $months);
                    // Rank among the month's products; Others isn't a product and TSD products have their own row, so they never take a place.
                    $rankIn = fn (string $month, string $name) => isset($productMonths[$month][$name]) ? collect($productMonths[$month])->except([$othersName, ...$tsdNames])->filter(fn (array $figures) => $figures['sales'] > $productMonths[$month][$name]['sales'])->count() + 1 : null;
                    $donutParts = $listed->take(6)->values()->map(fn (array $product, int $index) => [$product['name'], $product['sales'], $palette[$index], $peso($product['sales'])])->all();
                    $rest = $listed->slice(6)->sum('sales') + (collect($products)->firstWhere('name', $othersName)['sales'] ?? 0) + $tsdSales;
                    if ($rest > 0) {
                        $restName = collect([$listed->count() > 6 ? 'Next '.($listed->count() - 6).' products' : null, 'Others', $tsdSales > 0 ? 'TSD' : null])->filter()->join(', ', ' and ');
                        $donutParts[] = [$restName, $rest, $reactivation, $peso($rest)];
                    }
                    $monthlyUpsold = fn (string $name) => array_map(function (array $month) use ($productMonths, $name) {
                        $figures = $productMonths[$month['key']][$name] ?? null;

                        return $figures && $figures['sales'] + ($figures['tsd'] ?? 0) > 0 ? \App\Support\UpsellBreakdown::rates($figures['sales'], $figures['tsd'] ?? 0)['upsold'] : null;
                    }, $months);
                    $donutTotal = array_sum(array_column($donutParts, 1));
                    // By upsell %: the rates don't add up, so the ring is the products' main vs TSD and the legend follows the
                    // ranking below (the same order presentation-board.js sorts the rows in).
                    $upsellRanked = $listed->sort(fn (array $a, array $b) => [$rates($b)['upsold'], $b['sales']] <=> [$rates($a)['upsold'], $a['sales']])->values();
                    $upsellParts = [['Main', $listedMain, $crd, $peso($listedMain)], ['TSD upsold', $listedTsd, $upsell, $peso($listedTsd)]];
                @endphp
                <header class="flex flex-wrap items-center justify-between gap-2" style="{{ $head }}">
                    <h2 id="products-title" style="{{ $h2 }}">Top products</h2>
                    <form method="GET" action="{{ route('presentation-board.index') }}#products-title" class="flex flex-wrap items-center gap-1.5" style="font-size: 12px">
                        <input type="hidden" name="from" value="{{ $from }}"><input type="hidden" name="to" value="{{ $to }}"><input type="hidden" name="period" value="{{ $period }}">
                        @foreach (['products_from' => ['From', $topProducts['from']], 'products_to' => ['To', $topProducts['to']]] as $field => [$label, $value])
                            <label class="flex items-center gap-1" style="{{ $muted }}">{{ $label }}
                                <input type="date" id="{{ $field }}" name="{{ $field }}" value="{{ $value }}" min="{{ $topProducts['first_day'] }}" max="{{ $topProducts['last_day'] }}" style="height: 32px; border: 1px solid var(--pb-field-line); border-radius: 8px; background: var(--pb-field); padding: 0 6px; font-size: 13px; color: var(--pb-text)">
                            </label>
                        @endforeach
                        <button type="submit" class="cursor-pointer" style="height: 32px; border-radius: 8px; background: var(--pb-btn); color: var(--pb-btn-text); padding: 0 10px; font-weight: 700">Apply</button>
                        @if ($topProducts['picked'])
                            <a href="{{ route('presentation-board.index', ['from' => $from, 'to' => $to, 'period' => $period]) }}#products-title" style="font-weight: 600; {{ $link }}">Same as the months</a>
                        @endif
                    </form>
                    <div role="group" aria-label="Sort products" class="inline-flex" style="padding: 2px; border: 1px solid var(--pb-line2); border-radius: 999px; font-size: 12px">
                        <button type="button" data-product-sort="sales" aria-pressed="true" class="cursor-pointer" style="padding: 3px 10px; border-radius: 999px">By sales</button>
                        <button type="button" data-product-sort="upsell" aria-pressed="false" class="cursor-pointer" style="padding: 3px 10px; border-radius: 999px">By upsell %</button>
                    </div>
                </header>
                <div class="flex flex-wrap items-center gap-x-5 gap-y-1" style="padding: 12px 16px 0; font-size: 13px; {{ $muted }}">
                    <span><strong style="color: {{ $text }}">{{ \Carbon\CarbonImmutable::parse($topProducts['from'])->format('M j') }} – {{ \Carbon\CarbonImmutable::parse($topProducts['to'])->format('M j, Y') }}</strong> · gross {{ $peso($topProducts['gross']) }}</span>
                    <span class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $crd }}"></span>Main <strong style="color: {{ $text }}">{{ $peso($listedMain) }}</strong> · <strong style="color: var(--pb-crd-text)">{{ $rateText(1 - $averageUpsold) }}</strong></span>
                    <span class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $upsell }}"></span>TSD upsold <strong style="color: {{ $text }}">{{ $peso($listedTsd) }}</strong> · <strong style="color: var(--pb-added-text)">{{ $rateText($averageUpsold) }}</strong> · on {{ $number($listedTsdOrders) }} {{ Str::plural('order', $listedTsdOrders) }}</span>
                    @if ($listedOther > 0)
                        <span title="Other products new to the customer added to these orders: in each product's breakdown, not in the bars">other products added {{ $peso($listedOther) }}</span>
                    @endif
                    @if ($split['total'] > 0)
                        <button type="button" data-upsell-open aria-haspopup="dialog" class="cursor-pointer" style="height: 28px; padding: 0 10px; border-radius: 999px; border: 1px solid var(--pb-line2); background: var(--pb-field); font-size: 12px; font-weight: 700; color: var(--pb-text)">Breakdown ›</button>
                    @endif
                </div>
                @if ($split['total'] > 0)
                    {{-- The dates' main vs upsell; opened by Breakdown (presentation-board.js). --}}
                    <dialog data-upsell-dialog aria-labelledby="upsell-dialog-title" style="margin: auto; width: min(500px, calc(100vw - 32px)); max-width: none; padding: 20px; border-radius: 16px; border: 1px solid var(--pb-line); background: var(--pb-solid); color: var(--pb-text); box-shadow: 0 20px 50px rgb(0 0 0 / .3)">
                        <div class="flex flex-col gap-3.5">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <h3 id="upsell-dialog-title" style="margin: 0; font-size: 16px; font-weight: 700">Sales breakdown</h3>
                                    <p style="margin: 2px 0 0; font-size: 12px; {{ $muted }}">{{ \Carbon\CarbonImmutable::parse($topProducts['from'])->format('M j') }} – {{ \Carbon\CarbonImmutable::parse($topProducts['to'])->format('M j, Y') }} · Top products' dates</p>
                                </div>
                                <form method="dialog"><button type="submit" aria-label="Close" class="cursor-pointer" style="display: grid; place-items: center; width: 34px; height: 34px; border-radius: 8px; border: 1px solid var(--pb-line2); background: transparent; color: var(--pb-text)">✕</button></form>
                            </div>
                            <div>
                                <span style="{{ $eyebrow }}; {{ $muted }}">Total</span>
                                <p style="margin: 0; font-size: 30px; font-weight: 700">{{ $peso($split['total']) }}</p>
                            </div>
                            <span aria-hidden="true" class="flex overflow-hidden" style="height: 14px; border-radius: 4px; background: var(--pb-track)">
                                @foreach ([[$split['main'], $crd], [$split['upsold'], $upsell], [$split['tsd'], 'var(--pb-added-tint)']] as [$part, $color])
                                    <span style="width: {{ round($part / $split['total'] * 100, 2) }}%; background: {{ $color }}"></span>
                                @endforeach
                            </span>
                            <table style="width: 100%; border-collapse: collapse; font-size: 13px">
                                <thead><tr style="font-size: 11px; {{ $muted }}"><th scope="col" style="padding: 0 0 6px; text-align: left; font-weight: 600">Category</th><th scope="col" style="padding: 0 0 6px; text-align: right; font-weight: 600">Sales</th><th scope="col" style="padding: 0 0 6px; text-align: right; font-weight: 600">% of total</th></tr></thead>
                                <tbody>
                                    <tr style="border-top: 1px solid var(--pb-row)"><th scope="row" style="padding: 9px 0; text-align: left; font-weight: 700"><span class="inline-flex items-center gap-2"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $crd }}"></span>Main product</span></th><td style="padding: 9px 0; text-align: right; font-weight: 700">{{ $peso($split['main']) }}</td><td style="padding: 9px 0; text-align: right; font-weight: 700; color: var(--pb-crd-text)">{{ $splitRate($split['main']) }}</td></tr>
                                    <tr style="border-top: 1px solid var(--pb-row)"><th scope="row" style="padding: 9px 0 3px; text-align: left; font-weight: 700"><span class="inline-flex items-center gap-2"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $upsell }}"></span>Upsell</span></th><td style="padding: 9px 0 3px; text-align: right; font-weight: 700">{{ $peso($split['upsell']) }}</td><td style="padding: 9px 0 3px; text-align: right"><span style="padding: 2px 9px; border-radius: 999px; background: var(--pb-good-bg); font-weight: 700; color: var(--pb-added-text)">{{ $splitRate($split['upsell']) }}</span></td></tr>
                                    <tr><th scope="row" style="padding: 3px 0 3px 18px; text-align: left; font-weight: 500; {{ $muted }}">Added to a main product</th><td style="padding: 3px 0; text-align: right; {{ $muted }}">{{ $peso($split['upsold']) }}</td><td style="padding: 3px 0; text-align: right; {{ $muted }}">{{ $splitRate($split['upsold']) }}</td></tr>
                                    <tr><th scope="row" style="padding: 3px 0 9px 18px; text-align: left; font-weight: 500; {{ $muted }}"><span class="inline-flex items-center gap-1.5"><span aria-hidden="true" style="width: 8px; height: 8px; border-radius: 2px; background: var(--pb-added-tint)"></span>TSD Product</span></th><td style="padding: 3px 0 9px; text-align: right; {{ $muted }}">{{ $peso($split['tsd']) }}</td><td style="padding: 3px 0 9px; text-align: right; {{ $muted }}">{{ $splitRate($split['tsd']) }}</td></tr>
                                    <tr style="border-top: 2px solid var(--pb-text)"><th scope="row" style="padding: 9px 0 0; text-align: left; font-weight: 700">Total</th><td style="padding: 9px 0 0; text-align: right; font-weight: 700">{{ $peso($split['total']) }}</td><td style="padding: 9px 0 0; text-align: right; font-weight: 700">100%</td></tr>
                                </tbody>
                            </table>
                            <p style="margin: 0; font-size: 12px; line-height: 1.5; {{ $muted }}">Main + Upsell = Total = gross ({{ $peso($topProducts['gross']) }}), each item at its share of the CRA's Shecom sale. A TSD product the CRA sold is always Upsell, also bought with no main product; an add-on TSD processed (Telesales) is TSD's sale and is left out.</p>
                        </div>
                    </dialog>
                @endif
                @if ($donutTotal > 0)
                    <div class="pb-by-sales flex flex-wrap items-center gap-4" style="padding: 12px 16px 0">
                        {!! $donut($donutParts, $millions($donutTotal), 'sales', 'Donut: each top product\'s share of these dates\' product sales') !!}
                        <ul class="grid gap-x-8 gap-y-2" style="flex: 0 1 34rem; margin: 0; padding: 0; list-style: none; grid-template-columns: repeat(auto-fill, minmax(13rem, 16rem)); font-size: 13px">
                            @php
                                $legendPeak = max(1, max(array_column($donutParts, 1)));
                            @endphp
                            @foreach ($donutParts as [$name, $value, $color])
                                <li style="display: grid; grid-template-columns: 20px minmax(0, 1fr) 3.25rem; align-items: center; column-gap: 8px"><span aria-hidden="true" style="{{ $swatch }}; justify-self: center; background: {{ $color }}"></span><span style="min-width: 0; overflow-wrap: anywhere; font-weight: 600">{{ $name }}</span><strong style="text-align: right">{{ number_format($value / $donutTotal * 100, 1) }}%</strong><span aria-hidden="true" style="grid-column: 2; display: block; height: 4px; margin-top: 3px; border-radius: 999px; background: var(--pb-track)"><span style="display: block; height: 4px; border-radius: 999px; width: {{ round($value / $legendPeak * 100, 2) }}%; background: {{ $color }}"></span></span></li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                @if ($split['total'] > 0)
                    <div class="pb-by-upsell flex flex-wrap items-center gap-4" style="padding: 12px 16px 0">
                        {!! $donut($upsellParts, $rateText($averageUpsold), 'TSD', 'Donut: main vs TSD upsold of these dates; the legend ranks the products by TSD %') !!}
                        <ul class="grid gap-x-8 gap-y-2" style="flex: 0 1 34rem; margin: 0; padding: 0; list-style: none; grid-template-columns: repeat(auto-fill, minmax(13rem, 16rem)); font-size: 13px">
                            @php
                                $legendPeak = max(0.0001, (float) $upsellRanked->take(6)->max(fn (array $product) => $rates($product)['upsold']));
                            @endphp
                            @foreach ($upsellRanked->take(6) as $index => $product)
                                <li style="display: grid; grid-template-columns: 20px minmax(0, 1fr) 3.25rem; align-items: center; column-gap: 8px"><span style="display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; border-radius: 50%; font-size: 11px; font-weight: 700; {{ $medal($index + 1) }}">{{ $index + 1 }}</span><span style="min-width: 0; overflow-wrap: anywhere; font-weight: 600">{{ $product['name'] }}</span><strong style="text-align: right; color: var(--pb-added-text)">{{ $rateText($rates($product)['upsold']) }}</strong><span aria-hidden="true" style="grid-column: 2; display: block; height: 4px; margin-top: 3px; border-radius: 999px; background: var(--pb-track)"><span style="display: block; height: 4px; border-radius: 999px; width: {{ round($rates($product)['upsold'] / $legendPeak * 100, 2) }}%; background: {{ $upsell }}"></span></span></li>
                            @endforeach
                            @if ($upsellRanked->count() > 6)
                                <li style="grid-column: 1 / -1; {{ $muted }}">Next {{ $upsellRanked->count() - 6 }} {{ Str::plural('product', $upsellRanked->count() - 6) }} in the list below</li>
                            @endif
                        </ul>
                    </div>
                @endif
                @php
                    $rowColumns = 'display: grid; grid-template-columns: 26px minmax(130px, 190px) minmax(120px, 1fr) 96px 112px 64px 64px minmax(110px, 150px); align-items: center; gap: 10px';
                    $h3 = 'margin: 0; font-size: 12px; font-weight: 700; letter-spacing: .02em; text-transform: uppercase; color: var(--pb-muted)';
                    $miniCell = 'padding: 4px 0 4px 10px; white-space: nowrap';
                @endphp
                <div class="flex flex-col gap-2" style="padding: 12px 16px 16px; font-size: 13px">
                    <div class="flex flex-wrap gap-x-4 gap-y-1" style="font-size: 12px; color: var(--pb-soft)">
                        <span class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $crd }}"></span>Main: the product's own sales</span>
                        <span class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $upsell }}"></span>TSD upsold on its orders</span>
                        <span style="{{ $muted }}">Other products added: in each breakdown</span>
                        <span class="pb-by-sales" style="{{ $muted }}">Right: each product's sales by month, {{ $months[0]['label'] }}–{{ $monthName($lastMonth) }}</span>
                        <span class="pb-by-upsell" style="{{ $muted }}">Highest TSD % first · right: each product's TSD % by month, {{ $months[0]['label'] }}–{{ $monthName($lastMonth) }}</span>
                    </div>
                    <div class="overflow-x-auto">
                        <div style="min-width: 880px">
                            <div style="{{ $rowColumns }}; padding: 0 10px 6px 32px; font-size: 11px; font-weight: 600; text-align: right; {{ $muted }}">
                                <span></span><span class="text-left">Product</span>
                                <span class="text-left"><span class="pb-by-sales">Main + TSD upsold</span><span class="pb-by-upsell">Main vs TSD · line = average {{ $rateText($averageUpsold) }}</span></span>
                                <span>Sales</span><span>Main · TSD</span><span>Orders</span><span>Qty</span>
                                <span style="text-align: center"><span class="pb-by-sales">By month</span><span class="pb-by-upsell">TSD % by month</span></span>
                            </div>
                            <div data-product-rows role="region" aria-label="Product list, scrolls" tabindex="0" class="flex flex-col gap-2" style="max-height: 470px; overflow-y: auto; padding: 2px 4px 2px 0">
                                @foreach ($products as $rank => $product)
                                    @php
                                        $isOthers = $product['name'] === $othersName;
                                        $rate = $rates($product);
                                        $byMonth = $isOthers ? [] : $monthlySales($product['name']);
                                        $upsoldByMonth = $isOthers ? [] : $monthlyUpsold($product['name']);
                                        $hasMonths = array_sum($byMonth) > 0;
                                        $hasDrawer = $product['upsell_value'] > 0 || $product['upsold'] || ($isOthers && $others) || $hasMonths;
                                        $mainWidth = min(100, round($product['sales'] / $productPeak * 100, 2));
                                        $tsd = $tsdOf($product);
                                        $other = $otherOf($product);
                                        $tsdOrders = (int) $tsdItems($product)->sum('orders');
                                        $upWidth = min(100 - $mainWidth, round($tsd / $productPeak * 100, 2));
                                        $upsoldPeak = max(1, collect($product['upsold'])->max('value') ?? 1);
                                        $onItsOrders = $product['sales'] + $product['upsold_value'];
                                        $aboveAverage = $rate['upsold'] >= $averageUpsold && $rate['upsold'] > 0;
                                    @endphp
                                    @if ($isOthers)
                                        <details data-others style="border-radius: 10px; background: var(--pb-cell); border: 1px dashed var(--pb-line2)" @if (! $others) data-empty @endif>
                                            <summary class="{{ $others ? 'cursor-pointer' : '' }} flex items-center gap-2" style="padding: 8px 10px; list-style: none">
                                                {!! $others ? $chevron : '<span style="display: inline-block; width: 14px"></span>' !!}
                                                {{-- The product rows' columns, so sales, orders and qty line up with theirs. --}}
                                                <span style="flex: 1; min-width: 0; {{ $rowColumns }}">
                                                    <span></span>
                                                    <span style="grid-column: span 2; min-width: 0"><strong>Others</strong><span style="display: block; font-size: 11px; {{ $muted }}">{{ number_format(count($others)) }} {{ Str::plural('item', count($others)) }} not in Product Consumption{{ $others ? ', click to see' : '' }}</span></span>
                                                    <span style="text-align: right; font-weight: 700" title="{{ $peso($product['sales']) }}">{{ $pesoShort($product['sales']) }}<span style="display: block; font-size: 11px; font-weight: 500; {{ $muted }}">{{ number_format($product['share'] * 100, 1) }}% share</span></span>
                                                    <span></span>
                                                    <span style="text-align: right">{{ $number($product['orders']) }}</span>
                                                    <span style="text-align: right">{{ $number($product['qty']) }}</span>
                                                    <span></span>
                                                </span>
                                            </summary>
                                            @if ($others)
                                                @php
                                                    $otherPeak = max(1, collect($others)->max('sales') ?? 1);
                                                @endphp
                                                <div class="flex flex-col gap-1" style="padding: 0 12px 12px 32px; font-size: 12px">
                                                    @foreach ($others as $other)
                                                        <div style="display: grid; grid-template-columns: minmax(140px, 240px) minmax(0, 1fr) 90px 64px 54px; align-items: center; gap: 8px">
                                                            <span style="overflow-wrap: anywhere">{{ $other['name'] }}</span>
                                                            <span aria-hidden="true" style="display: block; height: 6px; border-radius: 999px; background: var(--pb-track)"><span style="display: block; height: 6px; border-radius: 999px; width: {{ round($other['sales'] / $otherPeak * 100, 2) }}%; background: {{ $reactivation }}"></span></span>
                                                            <span style="text-align: right; font-weight: 700">{{ $peso($other['sales']) }}</span>
                                                            <span style="text-align: right; {{ $muted }}">{{ $number($other['orders']) }} {{ Str::plural('order', $other['orders']) }}</span>
                                                            {!! $upsellPill($upsellRate($other, true)) !!}
                                                        </div>
                                                    @endforeach
                                                </div>
                                            @endif
                                        </details>
                                    @else
                                    <details data-product data-sales="{{ round($product['sales'], 2) }}" data-upsell="{{ round($rate['upsold'], 6) }}" style="border-radius: 10px; background: var(--pb-cell); border: 1px solid var(--pb-line)" @if (! $hasDrawer) data-empty @endif>
                                        <summary class="{{ $hasDrawer ? 'cursor-pointer' : '' }} flex items-center gap-2" style="padding: 8px 10px; list-style: none">
                                            {!! $hasDrawer ? $chevron : '<span style="display: inline-block; width: 14px"></span>' !!}
                                            <span style="flex: 1; min-width: 0; {{ $rowColumns }}">
                                                <span data-rank data-place="{{ $rank + 1 }}">{{ $rank + 1 }}</span>
                                                <span style="min-width: 0; font-weight: 700; overflow-wrap: anywhere">{{ $product['name'] }}
                                                    <span style="display: block; font-size: 11px; font-weight: 500; {{ $muted }}">{{ number_format($product['share'] * 100, 1) }}% share</span>
                                                    @if ($product['value'] - $product['sales'] >= 1)
                                                        <span style="display: block; font-size: 11px; font-weight: 500; {{ $muted }}" title="Shecom leaves a TSD add-on next to a CRD product out of gross">Sold for {{ $peso($product['value']) }}</span>
                                                    @endif
                                                </span>
                                                {{-- By sales: own sales then upsold, on one scale. By upsell %: main vs upsold of its orders, with the average. --}}
                                                <span class="pb-by-sales flex flex-col gap-1" style="min-width: 0">
                                                    <span aria-hidden="true" class="flex overflow-hidden" style="height: 14px; border-radius: 4px; background: var(--pb-track)" title="{{ $product['name'] }} sales {{ $peso($product['sales']) }} · TSD upsold on its orders {{ $peso($tsd) }}">
                                                        <span style="width: {{ $mainWidth }}%; background: {{ $crd }}"></span><span style="width: {{ $upWidth }}%; background: {{ $upsell }}"></span>
                                                    </span>
                                                    @if ($tsd > 0)
                                                        <span style="font-size: 11px; font-weight: 600; color: var(--pb-added-text)">+{{ $pesoShort($tsd) }} TSD</span>
                                                    @endif
                                                </span>
                                                <span class="pb-by-upsell" aria-hidden="true" style="position: relative; height: 18px; border-radius: 5px; background: var(--pb-track)" title="{{ $product['name'] }}: {{ $rateText($rate['main']) }} main, {{ $rateText($rate['upsold']) }} TSD">
                                                    <span class="flex overflow-hidden" style="height: 18px; border-radius: 5px"><span style="width: {{ round($rate['main'] * 100, 2) }}%; background: {{ $crd }}"></span><span style="width: {{ round($rate['upsold'] * 100, 2) }}%; background: {{ $upsell }}"></span></span>
                                                    <span style="position: absolute; top: -3px; bottom: -3px; right: {{ round($averageUpsold * 100, 2) }}%; width: 2px; background: var(--pb-text)"></span>
                                                </span>
                                                <span style="text-align: right; font-weight: 700" title="{{ $peso($product['sales']) }}">{{ $pesoShort($product['sales']) }}
                                                    <span style="display: block; font-size: 11px; font-weight: 500; {{ $muted }}">main sales</span>
                                                </span>
                                                <span class="pb-by-sales flex flex-col items-end gap-0.5" style="font-size: 12px; font-weight: 700">
                                                    <span style="color: var(--pb-crd-text)">{{ $rateText($rate['main']) }} main</span>
                                                    <span style="color: var(--pb-added-text)">{{ $rateText($rate['upsold']) }} TSD</span>
                                                </span>
                                                <span class="pb-by-upsell flex flex-col items-end gap-1">
                                                    <span style="padding: 2px 9px; border-radius: 999px; border: 1px solid {{ $aboveAverage ? $upsell : 'var(--pb-line2)' }}; background: {{ $aboveAverage ? 'var(--pb-good-bg)' : 'transparent' }}; font-size: 14px; font-weight: 700; color: var(--pb-added-text)" title="TSD upsold">{{ $rateText($rate['upsold']) }}</span>
                                                    <span style="font-size: 11px; font-weight: 700; color: var(--pb-crd-text)">{{ $rateText($rate['main']) }} main</span>
                                                </span>
                                                <span style="text-align: right">{{ $number($product['orders']) }}</span>
                                                <span style="text-align: right">{{ $number($product['qty']) }}</span>
                                                <span class="pb-by-sales" title="{{ $product['name'] }} by month: {{ collect($months)->map(fn (array $month, int $index) => $month['label'].' '.$peso($byMonth[$index] ?? 0))->join(', ') }}">{!! $hasMonths ? $sparkline($byMonth, $crd, $isRunning) : '' !!}</span>
                                                <span class="pb-by-upsell" title="{{ $product['name'] }} TSD % by month: {{ collect($months)->map(fn (array $month, int $index) => $month['label'].' '.($upsoldByMonth[$index] === null ? '—' : $rateText($upsoldByMonth[$index])))->join(', ') }}">{!! array_filter($upsoldByMonth, fn ($value) => $value !== null) ? $sparkline($upsoldByMonth, $upsell, $isRunning) : '' !!}</span>
                                            </span>
                                        </summary>
                                        @if ($hasDrawer)
                                            <div class="grid gap-3" style="padding: 4px 12px 14px 32px; font-size: 12px">
                                                {{-- Main vs TSD on its orders, and how often a TSD product was added (TSD orders ÷ its orders) --}}
                                                <div class="flex flex-col gap-2.5" style="border-radius: 12px; background: var(--pb-solid); border: 1px solid var(--pb-line); padding: 14px 16px">
                                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                                        <h3 style="{{ $h3 }}">Main vs TSD on {{ $product['name'] }} orders</h3>
                                                        @if ($tsd > 0)
                                                            <span style="padding: 3px 10px; border-radius: 999px; background: var(--pb-pos-bg); color: var(--pb-added-text); font-size: 12px; font-weight: 700" title="{{ $number($tsdOrders) }} of {{ $number($product['orders']) }} orders had a TSD product added">TSD added on {{ $product['orders'] ? $rateText($tsdOrders / $product['orders']) : '—' }} of orders</span>
                                                        @endif
                                                    </div>
                                                    <span aria-hidden="true" class="flex overflow-hidden" style="height: 12px; border-radius: 6px; background: var(--pb-track)"><span style="width: {{ round($rate['main'] * 100, 2) }}%; background: {{ $crd }}"></span><span style="width: {{ round($rate['upsold'] * 100, 2) }}%; min-width: {{ $tsd > 0 ? '4px' : '0' }}; background: {{ $upsell }}"></span></span>
                                                    <div class="flex flex-wrap justify-between gap-x-6 gap-y-2">
                                                        <div class="flex flex-col gap-0.5">
                                                            <span class="flex items-center gap-1.5" style="font-weight: 600; color: var(--pb-soft)"><span aria-hidden="true" style="width: 9px; height: 9px; border-radius: 50%; background: {{ $crd }}"></span>{{ $product['name'] }} · main</span>
                                                            <strong style="font-size: 22px; line-height: 1.1">{{ $peso($product['sales']) }}</strong>
                                                            <span style="{{ $muted }}">{{ $rateText($rate['main']) }} · {{ $number($product['orders']) }} {{ Str::plural('order', $product['orders']) }}</span>
                                                        </div>
                                                        <div class="flex flex-col items-end gap-0.5" style="text-align: right">
                                                            <span class="flex items-center gap-1.5" style="font-weight: 600; color: var(--pb-soft)"><span aria-hidden="true" style="width: 9px; height: 9px; border-radius: 50%; background: {{ $upsell }}"></span>TSD upsold</span>
                                                            <strong style="font-size: 22px; line-height: 1.1; color: var(--pb-added-text)">{{ $peso($tsd) }}</strong>
                                                            <span style="{{ $muted }}">{{ $rateText($rate['upsold']) }} · {{ $number($tsdOrders) }} {{ Str::plural('order', $tsdOrders) }}</span>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="grid gap-3" style="grid-template-columns: repeat(auto-fit, minmax(280px, 1fr))">
                                                    @php
                                                        $tsdList = $tsdItems($product);
                                                    @endphp
                                                    @php
                                                        $tsdPeakItem = max(1, $tsdList->max('value') ?? 1);
                                                    @endphp
                                                    <div class="flex min-w-0 flex-col gap-2" style="border-radius: 12px; background: var(--pb-solid); border: 1px solid var(--pb-line); padding: 14px 16px">
                                                        <h3 style="{{ $h3 }}">TSD products added</h3>
                                                        @forelse ($tsdList as $item)
                                                            <div style="display: grid; grid-template-columns: minmax(80px, 140px) minmax(0, 1fr) auto; align-items: center; gap: 4px 10px">
                                                                <span style="font-weight: 600; overflow-wrap: anywhere">{{ $item['name'] }}</span>
                                                                <span aria-hidden="true" style="display: block; height: 8px; border-radius: 999px; background: var(--pb-track)"><span style="display: block; height: 8px; border-radius: 999px; width: {{ round($item['value'] / $tsdPeakItem * 100, 2) }}%; background: {{ $upsell }}"></span></span>
                                                                <strong title="{{ $peso($item['value']) }}">{{ $pesoShort($item['value']) }}</strong>
                                                                <span style="grid-column: 2 / -1; margin-top: -2px; font-size: 11px; {{ $muted }}">{{ $number($item['orders']) }} {{ Str::plural('order', $item['orders']) }} · {{ $number($item['qty']) }} qty · {{ $tsd > 0 ? $rateText($item['value'] / $tsd) : '—' }} of TSD</span>
                                                            </div>
                                                        @empty
                                                            <p style="margin: 0; {{ $muted }}">No TSD product added on its orders in these dates.</p>
                                                        @endforelse
                                                    </div>
                                                    @if ($product['upsell_value'] > 0)
                                                        @php
                                                            $soldParts = [['Main / reorder', $crd, ['value' => $product['value'] - $product['upsell_value'], 'orders' => $product['orders'] - $product['upsell_orders'], 'qty' => $product['qty'] - $product['upsell_qty']]], ['Added to another product', 'var(--pb-crd-tint)', ['value' => $product['upsell_value'], 'orders' => $product['upsell_orders'], 'qty' => $product['upsell_qty']]]];
                                                        @endphp
                                                        <div class="flex min-w-0 flex-col gap-2" style="border-radius: 12px; background: var(--pb-solid); border: 1px solid var(--pb-line); padding: 14px 16px">
                                                            <h3 style="{{ $h3 }}">How {{ $product['name'] }} itself sold</h3>
                                                            <span aria-hidden="true" class="flex overflow-hidden" style="height: 8px; border-radius: 4px; background: var(--pb-track)">
                                                                @foreach ($soldParts as [$soldLabel, $soldColor, $part])
                                                                    <span style="width: {{ $product['value'] ? round($part['value'] / $product['value'] * 100, 2) : 0 }}%; background: {{ $soldColor }}"></span>
                                                                @endforeach
                                                            </span>
                                                            <div style="display: grid; grid-template-columns: minmax(0, 1fr) auto auto; gap: 4px 14px; align-items: baseline">
                                                                @foreach ($soldParts as [$soldLabel, $soldColor, $part])
                                                                    <span class="flex items-center gap-1.5" style="font-weight: 600"><span aria-hidden="true" style="width: 9px; height: 9px; border-radius: 50%; background: {{ $soldColor }}"></span>{{ $soldLabel }}</span>
                                                                    <strong>{{ $peso($part['value']) }}</strong>
                                                                    <span style="{{ $muted }}">{{ $product['value'] ? number_format($part['value'] / $product['value'] * 100, 1).'%' : '—' }}</span>
                                                                    <span style="grid-column: 1 / -1; margin-top: -3px; padding-left: 15px; font-size: 11px; {{ $muted }}">{{ $number($part['orders']) }} {{ Str::plural('order', $part['orders']) }} · {{ $number($part['qty']) }} qty</span>
                                                                @endforeach
                                                            </div>
                                                        </div>
                                                    @endif
                                                </div>
                                                @php
                                                    $otherList = collect($product['upsold'] ?? [])->reject(fn (array $item) => in_array($item['name'], $tsdNames, true))->values();
                                                @endphp
                                                @if ($otherList->isNotEmpty())
                                                    {{-- Other products new to the customer added to its orders: for reference, not in the bar --}}
                                                    <details style="border-radius: 12px; background: var(--pb-solid); border: 1px solid var(--pb-line)">
                                                        <summary class="flex cursor-pointer flex-wrap items-center justify-between gap-2" style="padding: 10px 16px; list-style: none">
                                                            <span style="font-weight: 600; color: var(--pb-soft)">Other products added on {{ $product['name'] }} orders <span style="font-weight: 500; {{ $muted }}">· not TSD, not in the bar</span></span>
                                                            <span style="font-weight: 700; color: var(--pb-soft)">{{ $peso($other) }} <span style="font-weight: 500; {{ $muted }}">· {{ $otherList->count() }} {{ Str::plural('product', $otherList->count()) }} ›</span></span>
                                                        </summary>
                                                        <div class="flex flex-wrap gap-1.5" style="padding: 0 16px 14px">
                                                            @foreach ($otherList as $item)
                                                                <span style="padding: 4px 10px; border-radius: 999px; background: var(--pb-chip); color: var(--pb-soft)" title="{{ $peso($item['value']) }} · {{ $onItsOrders ? number_format($item['value'] / $onItsOrders * 100, 1).'%' : '—' }} of everything on its orders"><strong style="color: var(--pb-text)">{{ $item['name'] }}</strong> {{ $pesoShort($item['value']) }} · {{ $number($item['orders']) }} {{ Str::plural('order', $item['orders']) }}</span>
                                                            @endforeach
                                                        </div>
                                                    </details>
                                                @endif
                                                @if ($hasMonths)
                                                    <div class="flex min-w-0 flex-col gap-1.5" style="padding: 2px 4px">
                                                        <h3 style="{{ $h3 }}">By month</h3>
                                                        <div class="overflow-x-auto">
                                                            {{-- As wide as its months need, so a short range keeps each value beside its label. --}}
                                                            <table style="width: auto; border-collapse: collapse">
                                                                <thead><tr style="text-align: right; {{ $muted }}"><th scope="col" style="text-align: left; font-weight: 600; padding: 3px 24px 3px 0; min-width: 72px"><span class="sr-only">Figure</span></th>@foreach ($months as $month)<th scope="col" style="font-weight: 600; padding: 3px 0 3px 10px; min-width: 64px; white-space: nowrap">{{ $monthName($month) }}</th>@endforeach</tr></thead>
                                                                <tbody>
                                                                    <tr style="text-align: right; border-top: 1px solid var(--pb-row)"><th scope="row" style="text-align: left; font-weight: 600; padding: 4px 0">Sales</th>@foreach ($byMonth as $value)<td style="{{ $miniCell }}" title="{{ $peso($value) }}">{{ $pesoShort($value) }}</td>@endforeach</tr>
                                                                    <tr style="text-align: right; border-top: 1px solid var(--pb-row)"><th scope="row" style="text-align: left; font-weight: 600; padding: 4px 0">Orders</th>@foreach ($monthlyOrders($product['name']) as $value)<td style="{{ $miniCell }}">{{ $number($value) }}</td>@endforeach</tr>
                                                                    <tr style="text-align: right; border-top: 1px solid var(--pb-row)"><th scope="row" style="text-align: left; font-weight: 600; padding: 4px 0">Rank</th>@foreach ($months as $month)<td style="{{ $miniCell }}">{{ ($place = $rankIn($month['key'], $product['name'])) ? '#'.$place : '—' }}</td>@endforeach</tr>
                                                                    <tr style="text-align: right; border-top: 1px solid var(--pb-row)"><th scope="row" style="text-align: left; font-weight: 600; padding: 4px 0; color: var(--pb-crd-text)">Main %</th>@foreach ($upsoldByMonth as $value)<td style="{{ $miniCell }}; font-weight: 600; color: var(--pb-crd-text)">{{ $value === null ? '—' : $rateText(1 - $value) }}</td>@endforeach</tr>
                                                                    <tr style="text-align: right; border-top: 1px solid var(--pb-row)"><th scope="row" style="text-align: left; font-weight: 600; padding: 4px 0; color: var(--pb-added-text)">TSD %</th>@foreach ($upsoldByMonth as $value)<td style="{{ $miniCell }}; font-weight: 600; color: var(--pb-added-text)">{{ $value === null ? '—' : $rateText($value) }}</td>@endforeach</tr>
                                                                </tbody>
                                                            </table>
                                                        </div>
                                                        </div>
                                                @endif
                                            </div>
                                        @endif
                                    </details>
                                    @endif
                                @endforeach
                                @if ($split['tsd_products'])
                                    @php
                                        $tsdPeak = max(1, collect($split['tsd_products'])->max('value'));
                                    @endphp
                                    {{-- TSD products: always an upsell, also bought with no main product; first By upsell %, last By sales (presentation-board.js). --}}
                                    <details data-tsd style="border-radius: 10px; background: var(--pb-good-bg); border: 1px dashed {{ $upsell }}">
                                        <summary class="flex cursor-pointer items-center gap-2" style="padding: 8px 10px; list-style: none">
                                            {!! $chevron !!}
                                            <span style="flex: 1; min-width: 0; {{ $rowColumns }}">
                                                <span></span>
                                                <span style="min-width: 0"><strong>TSD Product</strong><span style="display: block; font-size: 11px; {{ $muted }}">No main product · counts as Upsell</span></span>
                                                <span class="flex flex-col gap-1" style="min-width: 0">
                                                    <span aria-hidden="true" class="flex overflow-hidden" style="height: 14px; border-radius: 4px; background: var(--pb-track)"><span style="width: {{ min(100, round($split['tsd'] / $productPeak * 100, 2)) }}%; background: {{ $upsell }}"></span></span>
                                                    <span style="font-size: 11px; font-weight: 600; color: var(--pb-added-text)">all upsell</span>
                                                </span>
                                                <span style="text-align: right; font-weight: 700" title="{{ $peso($split['tsd']) }}">{{ $pesoShort($split['tsd']) }}<span style="display: block; font-size: 11px; font-weight: 500; {{ $muted }}">TSD only</span></span>
                                                <span class="flex flex-col items-end gap-0.5" style="font-size: 12px; font-weight: 700"><span style="color: var(--pb-crd-text)">0.0% main</span><span style="color: var(--pb-added-text)">100% upsold</span></span>
                                                <span style="text-align: right">{{ $number(array_sum(array_column($split['tsd_products'], 'orders'))) }}</span>
                                                <span style="text-align: right">{{ $number(array_sum(array_column($split['tsd_products'], 'qty'))) }}</span>
                                                <span></span>
                                            </span>
                                        </summary>
                                        <div class="flex flex-col gap-1.5" style="padding: 0 12px 12px 32px; font-size: 12px">
                                            <h3 style="{{ $h3 }}">TSD products</h3>
                                            @foreach ($split['tsd_products'] as $tsdProduct)
                                                <div style="display: grid; grid-template-columns: minmax(140px, 240px) minmax(0, 1fr) 90px 48px; align-items: center; gap: 4px 8px">
                                                    <span style="font-weight: 600; overflow-wrap: anywhere">{{ $tsdProduct['name'] }}</span>
                                                    <span aria-hidden="true" style="display: block; height: 8px; border-radius: 999px; background: var(--pb-track)"><span style="display: block; height: 8px; border-radius: 999px; width: {{ round($tsdProduct['value'] / $tsdPeak * 100, 2) }}%; background: {{ $upsell }}"></span></span>
                                                    <span style="text-align: right; font-weight: 700">{{ $peso($tsdProduct['value']) }}</span>
                                                    <span style="text-align: right; {{ $muted }}">{{ number_format($tsdProduct['value'] / $split['tsd'] * 100, 1) }}%</span>
                                                    <span style="grid-column: 2 / -1; margin-top: -3px; font-size: 11px; {{ $muted }}">{{ $number($tsdProduct['orders']) }} {{ Str::plural('order', $tsdProduct['orders']) }} · {{ $number($tsdProduct['qty']) }} qty</span>
                                                </div>
                                            @endforeach
                                            <p style="margin: 0; line-height: 1.4; {{ $muted }}">The TSD products' own sales. Next to a CRD product Shecom leaves a TSD add-on out of gross, so this is mostly TSD bought with no main product; each counts 100% as Upsell.</p>
                                        </div>
                                    </details>
                                @endif
                            </div>
                        </div>
                    </div>
                    <p style="margin: 0; font-size: 12px; font-weight: 600; color: var(--pb-soft)">{{ $listed->count() }} {{ Str::plural('product', $listed->count()) }}@if (collect($products)->contains('name', $othersName)) + Others @endif @if ($split['tsd_products']) + TSD Product @endif · the list scrolls</p>
                    <p style="margin: 0; font-size: 12px; line-height: 1.5; {{ $muted }}">Click a product for its breakdown. The bar compares each product's own sales (main) with the TSD products the CRA upsold on its orders, at their share of the CRA's Shecom sale (add-ons TSD processed are TSD's sale, left out). Main % = the product's own sales ÷ main + TSD; TSD % = the TSD upsold ÷ the same, so the two add up to 100%. Other products new to the customer added to its orders are in each breakdown, not in the bars or the ranking. Under Others, the pill is the share of the item's own value that came as an upsell.</p>
                </div>
                @php
                    // Side by side by month: the month before the range (for comparison), each month picked, then Overall.
                    $rangeKeys = array_column($months, 'key');
                    $gridColumns = [
                        ...($monthBefore ? [['key' => $monthBefore, 'label' => \Carbon\CarbonImmutable::parse($monthBefore.'-01')->format('M'), 'note' => 'month before', 'before' => true, 'open' => false]] : []),
                        ...array_map(fn (array $month) => ['key' => $month['key'], 'label' => $monthName($month), 'note' => $isRunning && $month['key'] === $lastKey ? 'so far' : \Carbon\CarbonImmutable::parse($month['key'].'-01')->format('Y'), 'before' => false, 'open' => $isRunning && $month['key'] === $lastKey], $months),
                    ];
                    // One row: its months' sales and orders, Overall over the months picked, and its best month (running month at its pace).
                    $gridRowOf = function (string $name, callable $figuresIn) use ($gridColumns, $rangeKeys, $isRunning, $lastKey, $paced) {
                        $values = [];
                        foreach ($gridColumns as $column) {
                            $values[$column['key']] = $figuresIn($column['key']);
                        }
                        $inRange = array_intersect_key($values, array_flip($rangeKeys));
                        $compared = array_map(fn (array $value, string $key) => $isRunning && $key === $lastKey ? $paced($value['gross']) : $value['gross'], $inRange, array_keys($inRange));
                        $withSales = array_filter($compared, fn (float $value) => $value > 0);

                        return [
                            'name' => $name,
                            'values' => $values,
                            'overall' => array_sum(array_column($inRange, 'gross')),
                            'overallOrders' => array_sum(array_column($inRange, 'orders')),
                            'best' => count($withSales) > 1 ? max($withSales) : null,
                        ];
                    };
                    $productGrid = collect($rangeKeys)->flatMap(fn (string $key) => array_keys($productMonths[$key] ?? []))->unique()
                        ->reject(fn (string $name) => $name === $othersName)
                        ->map(fn (string $name) => $gridRowOf($name, fn (string $key) => [
                            'gross' => (float) ($productMonths[$key][$name]['sales'] ?? 0),
                            'orders' => (int) ($productMonths[$key][$name]['orders'] ?? 0),
                        ]))
                        ->sortByDesc('overall')->take(10)->values()
                        ->map(fn (array $row, int $index) => [...$row, 'rank' => $index + 1])->all();
                    // By upsell %: each month's TSD % (TSD upsold ÷ the product's main + TSD), the top 10 by the months' TSD %.
                    $upsellGrid = collect($rangeKeys)->flatMap(fn (string $key) => array_keys($productMonths[$key] ?? []))->unique()
                        ->reject(fn (string $name) => $name === $othersName || in_array($name, $tsdNames, true))
                        ->map(function (string $name) use ($gridColumns, $rangeKeys, $productMonths) {
                            $values = [];
                            foreach ($gridColumns as $column) {
                                $figures = $productMonths[$column['key']][$name] ?? null;
                                $sales = (float) ($figures['sales'] ?? 0);
                                $upsold = (float) ($figures['tsd'] ?? 0);
                                $values[$column['key']] = ['upsold' => $upsold, 'total' => $sales + $upsold, 'rate' => $sales + $upsold > 0 ? $upsold / ($sales + $upsold) : null];
                            }
                            $inRange = array_intersect_key($values, array_flip($rangeKeys));
                            $upsold = array_sum(array_column($inRange, 'upsold'));
                            $total = array_sum(array_column($inRange, 'total'));
                            $rated = array_filter(array_column($inRange, 'rate'), fn (?float $rate) => $rate !== null && $rate > 0);

                            return ['name' => $name, 'values' => $values, 'overall' => $total > 0 ? $upsold / $total : 0.0, 'overallUpsold' => $upsold, 'overallTotal' => $total, 'best' => count($rated) > 1 ? max($rated) : null];
                        })
                        ->filter(fn (array $row) => $row['overallUpsold'] > 0)
                        ->sort(fn (array $a, array $b) => [$b['overall'], $b['overallTotal']] <=> [$a['overall'], $a['overallTotal']])->take(10)->values()
                        ->map(fn (array $row, int $index) => [...$row, 'rank' => $index + 1])->all();
                @endphp
                @if (count($gridColumns) > 1 && $productGrid)
                    <div class="flex flex-col gap-2" style="padding: 12px 16px 16px; border-top: 1px solid var(--pb-line)">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <h3 style="margin: 0; font-size: 14px; font-weight: 700">Top products by month, side by side</h3>
                            <span class="pb-by-sales" style="font-size: 12px; {{ $muted }}">Top 10 by sales in the months picked · chips compare each month with the one before @if ($monthBefore)· {{ \Carbon\CarbonImmutable::parse($monthBefore.'-01')->format('M') }} shown for comparison @endif</span>
                            <span class="pb-by-upsell" style="font-size: 12px; {{ $muted }}">Top 10 by TSD % in the months picked · TSD upsold on each product's orders · chips: points vs the month before · ★ Best = the highest TSD % month</span>
                        </div>
                        <div class="pb-by-sales">
                            @include('presentation-board._by-month', ['gridRows' => $productGrid, 'gridFirst' => 'Product'])
                        </div>
                        <div class="pb-by-upsell" data-upsell-by-month>
                            @if ($upsellGrid)
                                @include('presentation-board._by-month', ['gridRows' => $upsellGrid, 'gridFirst' => 'Product', 'gridMode' => 'upsell'])
                            @else
                                <p style="margin: 0; padding: 12px 0; font-size: 13px; {{ $muted }}">No TSD product was upsold on the products' orders in the months picked.</p>
                            @endif
                        </div>
                    </div>
                @endif
            </section>

            <section id="cra-performance" aria-labelledby="cra-performance-title" style="{{ $glass }}">
                <header class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2" style="{{ $head }}">
                    <h2 id="cra-performance-title" style="{{ $h2 }}">CRA performance, {{ $from === array_key_first($monthOptions) && $to === array_key_last($monthOptions) ? 'year to date' : ($from === $to ? $monthOptions[$from] : $monthOptions[$from].' – '.$monthOptions[$to]) }}</h2>
                    @if ($craPerformance)
                        <p style="margin: 0; font-size: 13px; {{ $muted }}">Team: <strong style="color: {{ $text }}">{{ $peso($craPerformance['gross']) }}</strong> gross · <strong style="color: {{ $text }}">{{ $number($craPerformance['high_aov']) }}</strong> High AOV · <strong style="color: {{ $text }}">{{ $number($craPerformance['vip']) }}</strong> VIP</p>
                    @endif
                </header>

                @if (! $craPerformance)
                    <p role="status" style="{{ $note }}; padding: 16px">These figures appear after the next scheduled refresh.</p>
                @else
                    @php
                        $craSharers = collect($craPerformance['rows'])->filter(fn (array $row) => $row['gross'] > 0)->values();
                        // One colour per CRA, kept whatever months are picked (by the CRA, not the rank), so each is easy to follow.
                        $craColors = ['var(--pb-crd)', 'var(--pb-added)', 'var(--pb-bc)', 'var(--pb-fsd)', 'var(--pb-excl)', 'var(--pb-lost)'];
                        $craOrder = \App\Models\User::whereHas('role', fn ($query) => $query->where('slug', \App\Models\Role::CRA))->orderBy('id')->pluck('id')->flip();
                        $craColor = fn (\App\Models\User $user) => $craColors[($craOrder[$user->id] ?? 0) % count($craColors)];
                        $craParts = $craSharers->map(fn (array $row) => [$row['user']->displayName(), $row['gross'], $craColor($row['user']), $peso($row['gross'])])->all();
                        $craTopShare = max(.0001, $craSharers->max('share') ?? 0);
                    @endphp
                    @if ($craParts && $craPerformance['gross'] > 0)
                        {{-- The donut's key as a ranked list: each CRA's share bar, gross and orders on one line, so name and share sit together. --}}
                        <div class="flex flex-wrap items-center gap-x-8 gap-y-4" style="padding: 16px 16px 0">
                            {!! $donut($craParts, $millions($craPerformance['gross']), 'team gross', "Donut: each CRA's share of team gross sales") !!}
                            {{-- One grid for every row (rows are display: contents), so the bars start and end together. --}}
                            <ol class="grid min-w-0 items-center gap-x-3 gap-y-2.5" style="flex: 1 1 300px; max-width: 900px; margin: 0; padding: 0; list-style: none; font-size: 13px; grid-template-columns: 22px minmax(70px, 150px) minmax(40px, 1fr) max-content max-content">
                                @foreach ($craSharers as $index => $sharer)
                                    <li class="contents">
                                        <span class="flex items-center justify-center" style="width: 22px; height: 22px; border-radius: 50%; font-size: 11px; font-weight: 700; {{ $medal($sharer['rank']) }}">{{ $sharer['rank'] }}</span>
                                        <span class="flex min-w-0 items-center gap-2" style="font-weight: 600"><span aria-hidden="true" style="{{ $swatch }}; flex: none; background: {{ $craParts[$index][2] }}"></span><span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ $sharer['user']->displayName() }}</span></span>
                                        <span aria-hidden="true" style="display: block; height: 8px; border-radius: 999px; background: var(--pb-track)"><span style="display: block; height: 8px; border-radius: 999px; width: {{ round($sharer['share'] / $craTopShare * 100, 1) }}%; background: {{ $craParts[$index][2] }}"></span></span>
                                        <span style="text-align: right; white-space: nowrap"><strong title="{{ $peso($sharer['gross']) }}">{{ $pesoShort($sharer['gross']) }}</strong><span class="hidden sm:inline" style="font-size: 12px; {{ $muted }}"> · {{ $number($sharer['orders']) }} {{ Str::plural('order', $sharer['orders']) }}</span></span>
                                        <strong style="min-width: 44px; text-align: right">{{ number_format($sharer['share'] * 100, 1) }}%</strong>
                                    </li>
                                @endforeach
                            </ol>
                        </div>
                    @endif
                    <div class="grid gap-3" style="grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); padding: 16px">
                        @foreach ($craPerformance['rows'] as $row)
                            @php
                                $craFigures = array_map(fn (array $month) => $craMonths[$month['key']][$row['user']->id] ?? ['gross' => 0.0, 'orders' => 0, 'aov' => null, 'convert_per_day' => null, 'leads_per_day' => null, 'segmentation_per_day' => null, 'broadcast_per_day' => null, 'untagged_per_day' => null, 'engagements_per_day' => null, 'ni' => null, 'part_month' => false], $months);
                                $color = $craColor($row['user']);
                                $craValues = array_column($craFigures, 'gross');
                                // By default against her first full month with sales in the range: a month she started partway
                                // through (Lhea's account counts from Jul 29) would make the change meaningless. With no full month
                                // yet, her first month with sales, named as a part month.
                                $craFirst = collect($craValues)->search(fn (float $value) => $value > 0);
                                $craFull = collect($craFigures)->search(fn (array $figures, int $index) => $index < $monthCount - 1 && $figures['gross'] > 0 && ! $figures['part_month']);
                                $craBase = $craFull !== false ? $craFull : ($craFirst !== false && $craFirst < $monthCount - 1 ? $craFirst : null);
                                $craHint = match (true) {
                                    $craBase === null => 'No earlier month with sales',
                                    $craFigures[$craBase]['part_month'] => 'vs '.$months[$craBase]['label'].', a part month: no full month yet',
                                    $craBase !== $craFirst => 'vs '.$months[$craBase]['label'].', her first full month',
                                    $craBase > 0 => 'vs '.$months[$craBase]['label'].', the first month with sales',
                                    default => 'last month vs first month picked',
                                };
                                $craPeak = max(1, ...$craValues);
                                $craY = fn (float $value) => round($value / $craPeak * 88, 2);
                                $craX = fn (int $index) => round(($index + .5) / $monthCount * 100, 2);
                                $craPoints = collect($craValues)->map(fn (float $value, int $index) => $craX($index).','.(100 - $craY($value)))->join(' ');
                            @endphp
                            <article data-cra-card class="flex min-w-0 flex-col gap-3.5" style="padding: 16px; {{ $cell }}; border-radius: 14px; {{ $row['rank'] === 1 ? 'background: color-mix(in srgb, var(--pb-gold) 14%, var(--pb-glass))' : '' }}">
                                <div class="flex items-center gap-3">
                                    <x-avatar :user="$row['user']" style="width: 64px; height: 64px; font-size: 20px; font-weight: 700; color: var(--pb-text); background: color-mix(in srgb, {{ $color }} 18%, var(--pb-solid)); border: 3px solid {{ $color }}" />
                                    <div class="min-w-0">
                                        <p class="flex items-center gap-1.5" style="margin: 0; font-size: 12px; font-weight: 600; color: var(--pb-soft)"><span class="flex items-center justify-center" style="width: 20px; height: 20px; border-radius: 50%; font-size: 11px; font-weight: 700; {{ $medal($row['rank']) }}">{{ $row['rank'] }}</span>Rank {{ $row['rank'] }}</p>
                                        <h3 class="flex items-center gap-1.5" style="margin: 1px 0 0; font-size: 16px; font-weight: 700"><span aria-hidden="true" style="width: 10px; height: 10px; flex: none; border-radius: 50%; background: {{ $color }}"></span>{{ $row['user']->displayName() }}</h3>
                                        @if ($row['user']->isOnExclusiveTracker())
                                            <p style="margin: 2px 0 0; font-size: 12px; {{ $muted }}">Exclusive leads @if ($exclusive) · <a href="#exclusive" style="{{ $link }}">see the section</a>@endif</p>
                                        @endif
                                    </div>
                                    {{-- High AOV and VIP customers assigned to her now: beside her name, out of the month table. --}}
                                    <div class="ml-auto flex flex-col items-end gap-1" style="flex: none; text-align: right">
                                        @foreach ([['High AOV', $row['high_aov']], ['VIP', $row['vip']]] as [$valueName, $valueCount])
                                            <span style="padding: 3px 9px; border-radius: 999px; background: var(--pb-chip); font-size: 12px; white-space: nowrap"><span style="{{ $muted }}">{{ $valueName }}</span> <strong>{{ $number($valueCount) }}</strong></span>
                                        @endforeach
                                    </div>
                                </div>

                                <div>
                                    <p style="margin: 0; font-size: 12px; font-weight: 600; {{ $muted }}">Gross sales</p>
                                    <p style="margin: 2px 0 8px; font-size: 26px; font-weight: 700">{{ $peso($row['gross']) }}</p>
                                    <div aria-hidden="true" style="height: 6px; border-radius: 999px; background: var(--pb-track)">
                                        <div style="width: {{ round($row['share'] * 100, 1) }}%; height: 6px; border-radius: 999px; background: {{ $color }}"></div>
                                    </div>
                                    <p style="margin: 5px 0 0; font-size: 12px; {{ $muted }}">{{ number_format($row['share'] * 100, 1) }}% of team gross</p>
                                </div>

                                @if (array_sum($craValues) > 0)
                                    {{-- Each month's dot opens its gross; pointing at one swaps the table below to that month vs the one before. --}}
                                    <div>
                                        <div style="position: relative; height: 96px; margin: 18px 6px 0">
                                            <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true" style="position: absolute; inset: 0; width: 100%; height: 100%; overflow: visible">
                                                <path d="M{{ $craX(0) }},100 L{{ str_replace(' ', ' L', $craPoints) }} L{{ $craX($monthCount - 1) }},100 Z" style="fill: {{ $color }}; opacity: .14"></path>
                                                <polyline points="{{ $craPoints }}" vector-effect="non-scaling-stroke" style="fill: none; stroke: {{ $color }}; stroke-width: 2.5; stroke-linejoin: round; stroke-linecap: round"></polyline>
                                            </svg>
                                            @foreach ($craFigures as $index => $figures)
                                                @php
                                                    $isOpen = $isRunning && $index === $monthCount - 1;
                                                    $before = $index > 0 ? $craFigures[$index - 1] : null;
                                                    $dotChange = $index === 0 ? 'First month picked' : ($before['part_month'] ? 'vs '.$months[$index - 1]['label'].', a part month' : ($before['gross'] > 0 ? 'vs '.$months[$index - 1]['label'].' '.$chip($isOpen ? $paced($figures['gross']) : $figures['gross'], $before['gross'])['text'].($isOpen ? ', at its pace' : '') : 'No sales in '.$months[$index - 1]['label']));
                                                    $left = $craX($index);
                                                    $tipShift = $left < 25 ? '0' : ($left > 75 ? '-100%' : '-50%');
                                                @endphp
                                                <button type="button" data-cra-dot="{{ $index }}" class="pb-dot" style="left: {{ $left }}%; bottom: {{ $craY($figures['gross']) }}%" aria-label="{{ $monthName($months[$index]) }}: gross {{ $peso($figures['gross']) }}, {{ $number($figures['orders']) }} orders">
                                                    <span aria-hidden="true" class="pb-dot-mark" style="background: {{ $isOpen ? 'var(--pb-solid)' : $color }}; border-color: {{ $color }}"></span>
                                                    <span aria-hidden="true" class="pb-dot-tip" style="left: {{ $left < 25 ? '-4px' : ($left > 75 ? 'calc(100% + 4px)' : '50%') }}; transform: translateX({{ $tipShift }})">
                                                        <strong style="display: block; font-size: 12px">{{ $monthName($months[$index]) }} {{ \Carbon\CarbonImmutable::parse($months[$index]['key'].'-01')->format('Y') }}</strong>
                                                        <span style="display: block; margin-top: 1px; font-size: 15px; font-weight: 700">{{ $figures['gross'] > 0 ? $peso($figures['gross']) : 'No sales' }}</span>
                                                        @if ($figures['gross'] > 0)
                                                            <span style="display: block; margin-top: 2px; font-size: 11px; opacity: .8">{{ $number($figures['orders']) }} {{ Str::plural('order', $figures['orders']) }} · AOV {{ $peso($figures['aov']) }}</span>
                                                        @endif
                                                        <span style="display: block; font-size: 11px; opacity: .8">{{ $dotChange }}</span>
                                                    </span>
                                                </button>
                                            @endforeach
                                        </div>
                                        <div aria-hidden="true" style="display: grid; grid-template-columns: repeat({{ $monthCount }}, minmax(0, 1fr)); padding-top: 4px; border-top: 1px solid var(--pb-line2)">
                                            @foreach ($months as $index => $month)
                                                <span data-cra-axis="{{ $index }}" style="overflow: hidden; text-align: center; font-size: 10px; {{ $muted }}">{{ $monthCount > 8 && $index % 2 && $index !== $monthCount - 1 ? '' : $month['label'] }}</span>
                                            @endforeach
                                        </div>
                                    </div>
                                @endif

                                <div style="padding-top: 12px; border-top: 1px solid var(--pb-line)">
                                    <div data-cra-compare="default">
                                        @include('presentation-board._cra-compare', ['cur' => $monthCount - 1, 'base' => $craBase, 'craRow' => $row, 'hint' => $craHint])
                                    </div>
                                    @foreach ($craFigures as $index => $figures)
                                        <div data-cra-compare="{{ $index }}" hidden>
                                            @include('presentation-board._cra-compare', ['cur' => $index, 'base' => $index > 0 ? $index - 1 : null, 'craRow' => $row, 'hint' => 'the month you point at vs the one before'])
                                        </div>
                                    @endforeach
                                </div>
                            </article>
                        @endforeach
                    </div>

                    @php
                        $craGrid = collect($craPerformance['rows'])->map(fn (array $row) => [
                            ...$gridRowOf($row['user']->displayName(), fn (string $key) => [
                                'gross' => (float) ($craMonths[$key][$row['user']->id]['gross'] ?? 0),
                                'orders' => (int) ($craMonths[$key][$row['user']->id]['orders'] ?? 0),
                                'part' => (bool) ($craMonths[$key][$row['user']->id]['part_month'] ?? false),
                            ]),
                            'rank' => $row['rank'],
                            'color' => $craColor($row['user']),
                        ])->all();
                    @endphp
                    @if (count($gridColumns) > 1 && $craGrid)
                        <div class="flex flex-col gap-2" style="padding: 12px 16px 16px; border-top: 1px solid var(--pb-line)">
                            <div class="flex flex-wrap items-baseline justify-between gap-2">
                                <h3 style="margin: 0; font-size: 14px; font-weight: 700">CRAs by month, side by side</h3>
                                <span style="font-size: 12px; {{ $muted }}">Gross sales per month · chips compare each month with the one before @if ($monthBefore)· {{ \Carbon\CarbonImmutable::parse($monthBefore.'-01')->format('M') }} shown for comparison @endif</span>
                            </div>
                            @include('presentation-board._by-month', ['gridRows' => $craGrid, 'gridFirst' => 'CRA'])
                        </div>
                    @endif
                    <div class="grid gap-x-6 gap-y-2" style="grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); padding: 14px 16px; border-top: 1px solid var(--pb-line)">
                        <p style="{{ $note }}"><strong style="color: {{ $text }}">NI:</strong> the Daily I.S. CRA card's Net Income. Shows only when November or later is in the months picked.</p>
                        <p style="{{ $note }}"><strong style="color: {{ $text }}">Average capacity to convert a day:</strong> the average customers she converted a day (each once a day, on days she converted any) out of her leads a day: the leads on her tracker list, or for an exclusive CRA the new leads her lists got. Segmentation and Broadcast as the CVR Tracker labels the orders. Pancake engagements a day = Pancake's Customer engagement report for her accounts, for context.</p>
                        <p style="{{ $note }}"><strong style="color: {{ $text }}">High AOV and VIP</strong> (beside each name): customers assigned to the CRA now, from all their orders. Don't change with the months picked. The trend line is each month's gross.</p>
                    </div>
                @endif
            </section>

            @foreach ($exclusive as $exclusiveCra)
                @include('presentation-board._exclusive', ['exclusiveCra' => $exclusiveCra, 'isFirstExclusive' => $loop->first])
            @endforeach

            <section id="customers" aria-labelledby="customers-title" style="{{ $glass }}">
                @php
                    $leadSeries = [
                        ['New leads', $added, $col('added'), 'added', true],
                        ['Due to reorder · FSD', $fsd, $col('fsd_leads'), 'fsd_leads', false],
                        ['Due to reorder · CRD', $crd, $col('crd_leads'), 'crd_leads', false],
                    ];
                    $leadPeak = max(1, ...$col('added'), ...$col('fsd_leads'), ...$col('crd_leads'));
                    $leadStep = $leadPeak > 4000 ? 2000 : ($leadPeak > 2000 ? 1000 : ($leadPeak > 400 ? 200 : 50));
                    $leadTop = max($leadStep, (int) ceil($leadPeak / $leadStep) * $leadStep);
                    // Lines in a stretched SVG; dots, numbers and labels are HTML so they stay their size at any width.
                    $leadHeight = 240;
                    $lx = fn (int $index) => round(($index + .5) / $monthCount * 100, 2);
                    $ly = fn (float $value) => round($value / $leadTop * 100, 2);
                    // Each labelled month's values, highest first, pushed apart so no two labels overlap.
                    $leadLabels = [];
                    foreach ($months as $index => $month) {
                        if (! ($everyValue || $index === 0 || $index === $monthCount - 1)) {
                            continue;
                        }
                        $placed = [];
                        foreach (collect($leadSeries)->map(fn (array $line) => ['value' => $line[2][$index], 'color' => $line[1]])->sortByDesc('value') as $label) {
                            if ($placed !== [] && $compact(end($placed)['value']) === $compact($label['value'])) {
                                continue;
                            }
                            $top = $leadHeight * (1 - $label['value'] / $leadTop);
                            $placed[] = [...$label, 'top' => $placed === [] ? $top : max($top, end($placed)['top'] + 16)];
                        }
                        // Keep the lowest label inside the chart, then push the ones above it up if they now overlap.
                        for ($at = count($placed) - 1; $at >= 0; $at--) {
                            $placed[$at]['top'] = round(min($placed[$at]['top'], $at === count($placed) - 1 ? $leadHeight - 9 : $placed[$at + 1]['top'] - 16), 1);
                        }
                        $leadLabels[$index] = $placed;
                    }
                @endphp
                <header class="flex flex-wrap items-center justify-between gap-2" style="{{ $head }}">
                    <h2 id="customers-title" style="{{ $h2 }}">Leads and customers</h2>
                    <span id="board-read-leads" data-read-default="1 customer = 1 lead per month" style="font-size: 13px; {{ $muted }}">1 customer = 1 lead per month</span>
                </header>
                <div class="flex flex-col gap-2" style="padding: 16px">
                    <div class="flex flex-wrap gap-x-5 gap-y-1" style="font-size: 13px">
                        @foreach ([['New leads', 'added', 'added_waiting', $added], ['Due to reorder · FSD', 'fsd_leads', 'fsd_waiting', $fsd], ['Due to reorder · CRD', 'crd_leads', 'crd_waiting', $crd]] as [$name, $metric, $wait, $color])
                            <span class="flex flex-wrap items-baseline gap-x-2">
                                <a href="{{ $listUrl($metric) }}" class="flex items-center gap-1.5" style="font-size: 15px; font-weight: 700; {{ $link }}"><span aria-hidden="true" style="width: 14px; height: 3px; border-radius: 2px; background: {{ $color }}"></span>{{ $name }} {{ $number($totals[$metric]) }}</a>
                                @if ($totals[$wait])
                                    <a href="{{ $listUrl($wait) }}" style="{{ $muted }}; {{ $link }}">+{{ $number($totals[$wait]) }} waiting for page check</a>
                                @endif
                            </span>
                        @endforeach
                    </div>
                    <div class="flex min-w-0 gap-2">
                        <div aria-hidden="true" style="position: relative; width: 44px; flex: none; height: {{ $leadHeight }}px; font-size: 12px; text-align: right; {{ $muted }}">
                            @for ($step = 0; $step <= $leadTop; $step += $leadStep)
                                <span style="position: absolute; right: 0; bottom: {{ $ly($step) }}%; transform: translateY(50%); white-space: nowrap">{{ $compact($step) }}</span>
                            @endfor
                        </div>
                        <div class="min-w-0 flex-1">
                            <div data-chart style="position: relative; height: {{ $leadHeight }}px; border-bottom: 1px solid var(--pb-axis)">
                                @for ($step = $leadStep; $step <= $leadTop; $step += $leadStep)
                                    <span aria-hidden="true" style="position: absolute; left: 0; right: 0; bottom: {{ $ly($step) }}%; height: 1px; background: var(--pb-grid)"></span>
                                @endfor
                                <svg role="img" aria-label="Line chart: new customers and customers due to reorder, FSD and CRD, by month; the numbers are in Month by month" viewBox="0 0 100 100" preserveAspectRatio="none" style="position: absolute; inset: 0; width: 100%; height: 100%; overflow: visible">
                                    @foreach ($leadSeries as $seriesIndex => [$name, $color, $values])
                                        @php
                                            $points = collect($values)->map(fn ($value, int $index) => $lx($index).','.(100 - $ly($value)))->join(' ');
                                        @endphp
                                        @if ($seriesIndex === 0 && $monthCount > 1)
                                            <path d="M{{ $lx(0) }},100 L{{ str_replace(' ', ' L', $points) }} L{{ $lx($monthCount - 1) }},100 Z" style="fill: {{ $color }}; opacity: .08"></path>
                                        @endif
                                        <polyline points="{{ $points }}" vector-effect="non-scaling-stroke" style="fill: none; stroke: {{ $color }}; stroke-width: 2.5; stroke-linejoin: round; stroke-linecap: round"></polyline>
                                    @endforeach
                                </svg>
                                @foreach ($leadSeries as $seriesIndex => [$name, $color, $values])
                                    @foreach ($values as $index => $value)
                                        <span aria-hidden="true" style="position: absolute; left: {{ $lx($index) }}%; bottom: {{ $ly($value) }}%; width: 9px; height: 9px; margin: 0 0 -4.5px -4.5px; border-radius: 50%; background: {{ $isRunning && $index === $monthCount - 1 ? 'var(--pb-solid)' : $color }}; border: 2px solid {{ $color }}; box-sizing: border-box"></span>
                                    @endforeach
                                @endforeach
                                @foreach ($leadLabels as $index => $labels)
                                    @foreach ($labels as $label)
                                        <span aria-hidden="true" style="position: absolute; left: {{ $lx($index) }}%; top: {{ $label['top'] }}px; transform: translate({{ $index === $monthCount - 1 && $monthCount > 1 ? 'calc(-100% - 9px)' : '9px' }}, -50%); padding: 0 3px; border-radius: 4px; background: var(--pb-solid); font-size: 12px; font-weight: 700; line-height: 15px; white-space: nowrap; color: {{ $label['color'] }}">{{ $compact($label['value']) }}</span>
                                    @endforeach
                                @endforeach
                                <div class="flex" style="position: absolute; inset: 0">
                                    @foreach ($months as $month)
                                        @php
                                            $read = $month['label'].': new customers '.$number($month['added']).' · due FSD '.$number($month['fsd_leads']).' · due CRD '.$number($month['crd_leads']).' · waiting '.$number($month['fsd_waiting'] + $month['crd_waiting']);
                                        @endphp
                                        <span data-point="{{ $month['key'] }}" data-read="{{ $read }}" data-read-target="board-read-leads" title="{{ $read }}" class="flex-1" style="background: transparent; border-radius: 6px"></span>
                                    @endforeach
                                </div>
                            </div>
                            <div aria-hidden="true" style="{{ $monthGrid }}; padding-top: 4px; font-size: 12px; font-weight: 600; {{ $muted }}">
                                @foreach ($months as $month)
                                    <span class="text-center">{{ $monthName($month) }}</span>
                                @endforeach
                            </div>
                        </div>
                    </div>
                    <p style="{{ $note }}">New leads are counted when they first buy from FSD; due to reorder when their supply runs out, so the lines differ. Each month's customers open from Month by month.</p>
                </div>
            </section>

            <section id="details" style="{{ $glass }}">
                <header class="flex flex-wrap items-center justify-between gap-2" style="{{ $head }}">
                    <h2 style="{{ $h2 }}">Daily and weekly, FSD and CRD</h2>
                    <nav aria-label="Period" class="flex w-fit gap-0.5" style="border-radius: 8px; background: var(--pb-chip); padding: 2px">
                        @foreach (\App\Services\PresentationBoard::PERIODS as $value => $label)
                            <a href="{{ route('presentation-board.index', [...$linkQuery, 'period' => $value]) }}#details" @if ($period === $value) aria-current="page" @endif
                               class="flex items-center" style="min-height: 40px; border-radius: 6px; padding: 0 14px; font-size: 14px; font-weight: 600; {{ $period === $value ? 'background: var(--pb-btn); color: var(--pb-btn-text)' : 'color: var(--pb-text)' }}">{{ $label }}</a>
                        @endforeach
                    </nav>
                </header>
                <div class="flex flex-wrap">
                    @foreach ($teams as $team)
                        @php
                            $peak = max(1, ...array_map(fn (array $row) => max($row[$team['leads']] + $row[$team['wait']], $row[$team['bought']]), $periods));
                            $readId = 'board-read-'.$team['id'];
                            $defaultRead = 'Point at the chart for its numbers';
                            $columns = 'display: grid; grid-template-columns: 1.3fr repeat('.($team['added'] ? 6 : 5).', 1fr); gap: 4px; min-width: 470px; padding: 6px; text-align: right';
                            $periodCount = count($periods);
                            $px = fn (int $index) => $periodCount === 1 ? 300 : round($index / ($periodCount - 1) * 600, 1);
                            $py = fn (float $value) => round(150 - $value / $peak * 140, 1);
                            $duePoints = collect($periods)->map(fn (array $row, int $index) => $px($index).','.$py($row[$team['leads']] + $row[$team['wait']]))->join(' ');
                            $boughtPoints = collect($periods)->map(fn (array $row, int $index) => $px($index).','.$py($row[$team['bought']]))->join(' ');
                            $areaOf = fn (string $points) => 'M'.$px(0).',150 L'.str_replace(' ', ' L', $points).' L'.$px($periodCount - 1).',150 Z';
                        @endphp
                        <div class="flex min-w-0 flex-col gap-2.5" style="flex: 1 1 520px; padding: 14px 16px">
                            <div class="flex flex-wrap items-center justify-between gap-2" style="font-size: 13px">
                                <h3 style="margin: 0; font-size: 15px; font-weight: 700">{{ $team['name'] }}</h3>
                                <span class="flex flex-wrap gap-3" style="{{ $muted }}">
                                    <span class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $team['tint'] }}"></span>Leads, with waiting</span>
                                    <span class="flex items-center gap-1.5"><span aria-hidden="true" style="width: 14px; height: 3px; border-radius: 2px; background: {{ $team['color'] }}"></span>{{ $team['boughtName'] }}</span>
                                </span>
                            </div>
                            <div id="{{ $readId }}" data-read-default="{{ $defaultRead }}" style="min-height: 18px; font-size: 13px; font-weight: 600">{{ $defaultRead }}</div>
                            <div data-chart style="position: relative; {{ $axis }}">
                                <svg viewBox="0 0 600 150" role="img" aria-label="Area chart: {{ $team['name'] }}, leads and {{ strtolower($team['boughtName']) }} per {{ ['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month'][$period] }}; the numbers are in the table below" preserveAspectRatio="none" style="display: block; width: 100%; height: 140px">
                                    <path d="{{ $areaOf($duePoints) }}" style="fill: {{ $team['tint'] }}"></path>
                                    <path d="{{ $areaOf($boughtPoints) }}" style="fill: {{ $team['color'] }}; opacity: .35"></path>
                                    <polyline points="{{ $boughtPoints }}" vector-effect="non-scaling-stroke" style="fill: none; stroke: {{ $team['color'] }}; stroke-width: 2.5; stroke-linejoin: round"></polyline>
                                </svg>
                                <div class="flex" style="position: absolute; inset: 0">
                                    @foreach ($periods as $index => $row)
                                        @php
                                            $read = $row['label'].': '.$number($row[$team['leads']]).' leads · '.$number($row[$team['wait']]).' waiting · '.$number($row[$team['bought']]).' '.strtolower($team['boughtName']).' · '.$number($row[$team['lost']]).' churned';
                                        @endphp
                                        <span data-point="{{ $team['id'] }}-{{ $index }}" data-read="{{ $read }}" data-read-target="{{ $readId }}" title="{{ $read }}" class="min-w-0 flex-1" style="background: transparent"></span>
                                    @endforeach
                                </div>
                            </div>
                            <div aria-hidden="true" class="flex justify-between" style="font-size: 12px; font-weight: 600; {{ $muted }}"><span>{{ $periods[0]['label'] }}</span><span>{{ $periods[array_key_last($periods)]['label'] }}</span></div>
                            @php
                                $periodName = ['daily' => 'Day', 'weekly' => 'Week', 'monthly' => 'Month'][$period];
                                // The latest day, week or month that has customers counted (a week still to come has none).
                                $latestRow = collect($periods)->last(fn (array $row) => $row[$team['base']] > 0) ?? $periods[array_key_last($periods)];
                                $tableHead = 'position: sticky; top: 0; z-index: 1; background: var(--pb-solid); padding: 6px 8px; font-weight: 600; text-align: right; vertical-align: bottom; color: var(--pb-soft); border-bottom: 1px solid var(--pb-line2)';
                                $headNote = 'display: block; font-size: 10px; font-weight: 400; color: var(--pb-muted); white-space: normal';
                                $tableCell = 'padding: 6px 8px; text-align: right; white-space: nowrap';
                            @endphp
                            {{-- Two questions, two tables: the first counts customers by the day they were counted (delivered, or given to a CRA from the tracker), the second by the day their supply ran out. --}}
                            <div class="flex flex-col gap-1.5">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <strong style="font-size: 14px">{{ $team['id'] === 'fsd' ? 'Were FSD customers retained?' : 'Did CRD customers repeat?' }}</strong>
                                    <span style="padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 700; background: {{ $team['tint'] }}; color: var(--pb-text)">{{ $team['id'] === 'fsd' ? 'Retained = first order through a CRA' : 'Repeat = 2+ orders through a CRA' }}</span>
                                </div>
                                <p style="margin: 0; font-size: 12px; color: var(--pb-soft)">{{ $latestRow['label'] }}: <strong>{{ $number($latestRow[$team['bought']]) }}</strong> of <strong>{{ $number($latestRow[$team['base']]) }}</strong> {{ $team['id'] === 'fsd' ? 'FSD customers were retained' : 'CRD customers repeated' }} ({{ $percent($latestRow[$team['rate']]) }}).</p>
                                <div class="overflow-auto" style="max-height: 260px; border-radius: 8px">
                                    <table style="width: 100%; min-width: 420px; border-collapse: collapse; font-size: 13px">
                                        <thead>
                                            <tr>
                                                <th scope="col" style="{{ $tableHead }}; text-align: left">{{ $periodName }}</th>
                                                <th scope="col" style="{{ $tableHead }}">Due to reorder · {{ strtoupper($team['id']) }}<span style="{{ $headNote }}">supply ran out that {{ $period === 'daily' ? 'day' : ($period === 'monthly' ? 'month' : 'week') }}</span></th>
                                                <th scope="col" style="{{ $tableHead }}">{{ $team['boughtName'] }}<span style="{{ $headNote }}">{{ $team['id'] === 'fsd' ? 'ordered via a CRA' : 'ordered via a CRA again' }}</span></th>
                                                <th scope="col" style="{{ $tableHead }}">Rate<span style="{{ $headNote }}">{{ strtolower($team['boughtName']) }} ÷ due</span></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($periods as $row)
                                                <tr style="{{ $rowLine }}">
                                                    <th scope="row" style="{{ $tableCell }}; text-align: left; font-weight: 600">{{ $row['label'] }}</th>
                                                    <td style="{{ $tableCell }}">{{ $number($row[$team['base']]) }}</td>
                                                    <td style="{{ $tableCell }}">{{ $number($row[$team['bought']]) }}</td>
                                                    <td style="{{ $tableCell }}"><span style="padding: 1px 8px; border-radius: 999px; font-weight: 700; background: {{ $team['tint'] }}">{{ $percent($row[$team['rate']]) }}</span></td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div class="flex flex-col gap-1.5">
                                <strong style="font-size: 14px">Did customers who ran out reorder?</strong>
                                <div class="overflow-auto" style="max-height: 260px; border-radius: 8px">
                                    <table style="width: 100%; min-width: 420px; border-collapse: collapse; font-size: 13px">
                                        <thead>
                                            <tr>
                                                <th scope="col" style="{{ $tableHead }}; text-align: left">{{ $periodName }}</th>
                                                <th scope="col" style="{{ $tableHead }}">Ran out<span style="{{ $headNote }}">due to reorder (leads)</span></th>
                                                <th scope="col" style="{{ $tableHead }}">Churned<span style="{{ $headNote }}">reached, no order in 30 days</span></th>
                                                <th scope="col" style="{{ $tableHead }}">Churn %<span style="{{ $headNote }}">churned ÷ due</span></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($periods as $row)
                                                <tr style="{{ $rowLine }}">
                                                    <th scope="row" style="{{ $tableCell }}; text-align: left; font-weight: 600">{{ $row['label'] }}</th>
                                                    <td style="{{ $tableCell }}">{{ $number($row[$team['leads']]) }}@if ($row[$team['wait']])<span style="{{ $small }}">+{{ $number($row[$team['wait']]) }} waiting</span>@endif</td>
                                                    @if ($row[$team['due']])
                                                        <td style="{{ $tableCell }}">{{ $number($row[$team['lost']]) }}</td>
                                                        <td style="{{ $tableCell }}"><span style="padding: 1px 8px; border-radius: 999px; font-weight: 700; background: var(--pb-bad-bg); color: var(--pb-bad)">{{ $percent($row[$team['churn']]) }}</span><span style="{{ $small }}">{{ $number($row[$team['lost']]) }} of {{ $number($row[$team['due']]) }}</span></td>
                                                    @else
                                                        <td colspan="2" style="{{ $tableCell }}; text-align: center; font-size: 12px; {{ $muted }}">Not tracked yet</td>
                                                    @endif
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>

            <section id="churn" aria-labelledby="churn-title" style="{{ $glass }}">
                @php
                    $churnPeak = max(1, ...array_map(fn (array $month) => max($month['added'] + $month['added_waiting'], $month['all_lost'] + $month['all_reactivation']), $months));
                @endphp
                <header class="flex flex-wrap items-center justify-between gap-2" style="{{ $head }}">
                    <h2 id="churn-title" class="flex flex-wrap items-center gap-2.5" style="{{ $h2 }}">New leads vs churn <span title="New leads minus churned" style="padding: 3px 12px; border-radius: 999px; font-size: 14px; font-weight: 700; background: {{ $totals['net'] < 0 ? 'var(--pb-bad-bg)' : 'var(--pb-good-bg)' }}; color: {{ $totals['net'] < 0 ? 'var(--pb-bad)' : $good }}">Customer growth {{ $signed($totals['net']) }}</span></h2>
                    <ul class="flex flex-wrap gap-3.5" style="margin: 0; padding: 0; list-style: none; font-size: 13px">
                        <li class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $added }}"></span>New leads {{ $number($totals['added']) }}</li>
                        @if ($totals['added_waiting'])
                            <li class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $addedTint }}"></span>New leads, waiting {{ $number($totals['added_waiting']) }}</li>
                        @endif
                        <li class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $lost }}"></span>Churned {{ $number($totals['all_lost']) }}</li>
                        <li class="flex items-center gap-1.5"><span aria-hidden="true" style="{{ $swatch }}; background: {{ $reactivation }}"></span>Not reached yet {{ $number($totals['all_reactivation']) }}</li>
                    </ul>
                </header>
                <div class="flex flex-col gap-4" style="padding: 16px">
                    <div class="grid gap-3" style="grid-template-columns: repeat(auto-fit, minmax(260px, 1fr))">
                        @foreach (['all', 'fsd', 'crd'] as $list)
                            @php
                                $figures = $totals['churn_lists'][$list];
                                $churnShare = $figures['due'] ? min(1, $figures['lost'] / $figures['due']) : 0;
                            @endphp
                            <div class="flex items-center gap-3.5" style="{{ $cell }}; border-radius: 14px; padding: 12px 14px">
                                <svg viewBox="0 0 42 42" role="img" aria-label="{{ $figures['name'] }} churn {{ $percent($figures['rate']) }}" style="display: block; width: 76px; height: 76px; flex: none">
                                    <circle cx="21" cy="21" r="15.9155" style="fill: none; stroke: var(--pb-track); stroke-width: 5"></circle>
                                    <circle cx="21" cy="21" r="15.9155" style="fill: none; stroke: {{ $lost }}; stroke-width: 5; stroke-linecap: round; stroke-dasharray: {{ round($churnShare * 100, 2) }} {{ round(100 - $churnShare * 100, 2) }}; stroke-dashoffset: 25"></circle>
                                    <text x="21" y="23.5" style="fill: var(--pb-text); font-size: 7px; font-weight: 700; text-anchor: middle">{{ $percent($figures['rate']) }}</text>
                                </svg>
                                <div class="flex flex-col gap-1">
                                    <h3 style="margin: 0; font-size: 14px; font-weight: 600">{{ $figures['name'] }} churn</h3>
                                    <span style="font-size: 13px; {{ $muted }}"><a href="{{ $cardUrl('lost', $list) }}" style="{{ $link }}">{{ $number($figures['lost']) }}</a> of <a href="{{ $cardUrl('due', $list) }}" style="{{ $link }}">{{ $number($figures['due']) }}</a> due · <a href="{{ $cardUrl('back', $list) }}" style="{{ $link }}">{{ $number($figures['back']) }}</a> ordered in time · <a href="{{ $cardUrl('reactivation', $list) }}" style="{{ $link }}">{{ $number($figures['reactivation']) }}</a> not reached yet</span>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <div class="overflow-x-auto">
                        <div data-chart class="flex gap-1" style="min-width: {{ max(560, 90 + $monthCount * 70) }}px; font-size: 13px">
                            <div style="width: 100px; flex: none; font-weight: 600; {{ $muted }}">
                                <div style="height: 222px"></div>
                                @foreach (['Month', 'New leads', 'Churned', 'Not reached yet', 'Net'] as $label)
                                    <div style="height: 24px; line-height: 24px">{{ $label }}</div>
                                @endforeach
                                @foreach (['Churn %', 'FSD %', 'CRD %'] as $label)
                                    <div style="height: 38px; line-height: 19px">{{ $label }}</div>
                                @endforeach
                            </div>
                            @foreach ($months as $month)
                                <div data-point="{{ $month['key'] }}" title="{{ $month['label'] }}: new customers {{ $number($month['added']) }}, plus {{ $number($month['added_waiting']) }} waiting, {{ $number($month['all_lost']) }} churned and {{ $number($month['all_reactivation']) }} for reactivation of {{ $number($month['all_due']) }} due" class="min-w-0 flex-1 text-center" style="background: transparent; border-radius: 6px">
                                    <span class="flex flex-col items-center justify-end gap-0.5" style="height: 110px"><span style="display: block; width: 100%; max-width: 24px; height: {{ round($month['added_waiting'] / $churnPeak * 100) }}%; border-radius: 4px 4px 0 0; background: {{ $addedTint }}"></span><span style="display: block; width: 100%; max-width: 24px; height: {{ round($month['added'] / $churnPeak * 100) }}%; background: {{ $added }}"></span></span>
                                    <span style="display: block; height: 2px; background: var(--pb-axis)"></span>
                                    <span class="flex flex-col items-center justify-start gap-0.5" style="height: 110px"><span style="display: block; width: 100%; max-width: 24px; height: {{ round($month['all_lost'] / $churnPeak * 100) }}%; background: {{ $lost }}"></span><span style="display: block; width: 100%; max-width: 24px; height: {{ round($month['all_reactivation'] / $churnPeak * 100) }}%; border-radius: 0 0 4px 4px; background: {{ $reactivation }}"></span></span>
                                    <span style="display: block; height: 24px; line-height: 24px; font-weight: 700">{{ $month['label'] }}</span>
                                    <a href="{{ $listUrl('added', $month['key']) }}" style="display: block; height: 24px; line-height: 24px; {{ $link }}">{{ $number($month['added'] + $month['added_waiting']) }}</a>
                                    <a href="{{ $churnUrl('lost', 'all', $month['key']) }}" style="display: block; height: 24px; line-height: 24px; {{ $link }}">{{ $number($month['all_lost']) }}{{ $star($month) }}</a>
                                    <a href="{{ $churnUrl('reactivation', 'all', $month['key']) }}" style="display: block; height: 24px; line-height: 24px; {{ $link }}">{{ $number($month['all_reactivation']) }}</a>
                                    <span style="display: block; height: 24px; line-height: 24px; font-weight: 700; color: {{ $month['net'] < 0 ? $lost : $added }}">{{ $signed($month['net']) }}</span>
                                    <span style="display: block; height: 38px; line-height: 19px; font-weight: 700">{{ $percent($month['churn_rate']) }}{{ $star($month) }}<span style="{{ $small }}">{{ $number($month['all_lost']) }} of {{ $number($month['all_due']) }}</span></span>
                                    <a href="{{ $churnUrl('lost', 'fsd', $month['key']) }}" style="display: block; height: 38px; line-height: 19px; {{ $link }}">{{ $percent($month['fsd_churn_rate']) }}{{ $star($month) }}<span style="{{ $small }}">{{ $number($month['fsd_lost']) }} of {{ $number($month['fsd_due']) }}</span></a>
                                    <a href="{{ $churnUrl('lost', 'crd', $month['key']) }}" style="display: block; height: 38px; line-height: 19px; {{ $link }}">{{ $percent($month['crd_churn_rate']) }}{{ $star($month) }}<span style="{{ $small }}">{{ $number($month['crd_lost']) }} of {{ $number($month['crd_due']) }}</span></a>
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <div class="flex flex-col gap-1">
                        <p style="{{ $note }}">Above the line: new customers. Below: churned and not reached yet. Monthly numbers open exactly those customers. Card lists cover the whole range and show each customer once, so they can be shorter.</p>
                        <p style="{{ $note }}"><strong style="color: {{ $text }}">Churned</strong>: a CRA reached them, 30 days passed, no order. <strong style="color: {{ $text }}">Not reached yet</strong> (was For reactivation): everyone else due, mostly not reached yet, not in the rate.</p>
                        @if ($hasPartial)
                            <p style="{{ $note }}">* Partial: tracker leads start in June. Rates above use {{ $totals['churn_label'] }} only.</p>
                        @endif
                        @if ($totals['added_waiting'])
                            <p style="{{ $note }}">New leads and Net rows include customers waiting for their page check.</p>
                        @endif
                    </div>
                </div>
            </section>

            <details id="counted" open style="{{ $glass }}">
                <summary class="flex cursor-pointer flex-wrap items-center justify-between gap-2" style="{{ $head }}">
                    <h2 style="{{ $h2 }}">How each number is counted</h2>
                    <span style="font-size: 13px; {{ $muted }}">Click to show or hide</span>
                </summary>
                <dl class="grid gap-x-4 gap-y-2" style="margin: 0; padding: 12px 16px 16px; grid-template-columns: minmax(110px, 190px) minmax(0, 1fr); font-size: 14px">
                    @foreach ([
                        'Due to reorder · FSD / CRD leads' => '1 customer = 1 lead per month, by est. out-of-stock date. CRD-catered products and listed pages only. FSD = no CRA has handled them yet; CRD = a CRA sold to them before. In both teams: counts under CRD. Jan–Mar months are approximate (quantity from order items).',
                        'Waiting' => 'Page not confirmed yet. Not in the totals until the backfill checks it.',
                        'New leads (FSD, first order)' => 'First delivery on record (from June 2025), from FSD. Counted once, in the month delivered.',
                        'Change chip' => 'The last month picked against the first month picked (Month by month has the same change for every figure): counts in %, rates in points (pts). A month still running is compared at its full-month pace (so far × days in the month ÷ days so far); rates never are.',
                        'Churned' => 'A CRA reached them (contact date, status or attempt), 30 days passed, no order since, not marked bought or Reserve.',
                        'Churn rate' => 'Churned ÷ due, for FSD, CRD and overall. Range totals, not an average of months. Overall counts a customer on both lists once.',
                        'Not reached yet (was For reactivation)' => 'Everyone else due with no order in time, mostly not reached by a CRA yet. Not in the rate.',
                        'FSD retained' => 'An FSD lead due that month (supply ran out, no CRA yet) whose first CRA order came within 30 days of running out. Retained % is out of the FSD leads due.',
                        'CRD repeat' => 'A CRD lead due that month with a CRA order within 30 days of running out. Repeat % is out of the CRD leads due.',
                        'Conversion' => 'Overall = (FSD retained + CRD repeat + late + early customers) ÷ (all leads due + late + early customers), the same totals as the FSD retained and CRD repeat cards. Late = ordered 31+ days after running out; early = a delivery\'s supply was still running when they ordered through a CRA; both counted once a month on the month they ordered. Leads due only = retained + repeat ÷ leads due. Leads from the last 30 days can still order, so recent months can go up.',
                        'Side by side' => 'Every month picked as a column, each compared with the month before; ★ Best = the strongest month for that figure. Top products and CRAs also show the month before the range.',
                        'Orders split' => 'Each CRA order once, by when it came against the customer\'s est. out-of-stock date (delivered + qty × consumption days − 1). Within range = 0–30 days after: FSD or CRD leads when it falls in a due lead\'s 30 days, else not a due lead (e.g. a page or product not counted, or an FSD lead already handled by a CRA). Early = a delivery\'s supply still running on the order day; days early = days left on it. Late = 31+ days after their last supply ran out, still shown as the FSD or CRD lead they were last due as (retained / repeat, late), or not a due lead. Then bought before with no supply record, and no earlier order on record (no Pancake order or delivery before it; records start mid-2025, so some are older customers or a different number). They add up to Orders.',
                        'Sales' => "Every CRA order but deleted ones, canceled and untagged too, as Shecom's Retention sales count them, by every CRA who worked that month. Shecom's amount per order, Pancake's until synced.",
                        'Segmentation vs Broadcast' => "The same sales split by each order's CRD - SEGMENTATION / CRD - BROADCAST tag (the CVR Tracker's Type of Order wins). Untagged orders (before the tags started, or never tagged) aren't split. AOV = gross ÷ orders of that type.",
                        'Top products' => "The same orders split by each item's Pancake price × qty (SRP when an item has none). Unlisted items go under Others.",
                        'Upsell' => "A product the customer hasn't bought before (in any earlier Pancake order, canceled left out, named as on the new order's day) on an order with one they have. It's filed under the biggest of those as upsold on its orders, at its Pancake price (Shecom's sales leave TSD add-ons out, so its value can be on top of gross); Upsell % = upsold ÷ the product's sales. Top products has its own dates; they follow the months until you pick some.",
                        'Exclusive leads' => "As the Exclusive Leads Dashboard: the CRA's month list (leads still theirs), its targets, Repeat + Retained bought from it, confirmed orders, and sales split Exclusive (her exclusive leads, assigned or tagged in POS) vs Normal.",
                    ] as $name => $how)
                        <dt style="font-weight: 700">{{ $name }}</dt>
                        <dd style="margin: 0; {{ $muted }}">{{ $how }}</dd>
                    @endforeach
                </dl>
            </details>
        @endif
    </div>
</x-layouts.app>
