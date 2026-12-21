{{-- What texting and the AI agent contributed to the last month shown (PresentationBoardTexting). The cards load with the
     page; the customers behind them are fetched on the first click (presentation-board-texting.js). $texting = the
     month's summary, $textingSales = the board's own CRA sales of that month, so the shares match the Totals. --}}
@php
    $fromDay = \Carbon\CarbonImmutable::parse($texting['from']);
    $toDay = \Carbon\CarbonImmutable::parse($texting['to']);
    $monthName = $fromDay->format('F');
    $rangeLabel = $fromDay->format('F j').($toDay->isSameDay($fromDay) ? '' : ' – '.$toDay->format('j'));
    $share = fn (float $sales) => $textingSales['gross'] > 0 ? $sales / $textingSales['gross'] * 100 : 0.0;
    $pct = fn (int|float $part, int|float $whole) => $whole > 0 ? number_format($part / $whole * 100, 1).'%' : '—';
    $agent = $texting['agent'];
    $sinceDay = $agent['since'] ? \Carbon\CarbonImmutable::parse($agent['since']) : null;
    $sinceLabel = $sinceDay?->gt($fromDay) && ! $sinceDay->isSameDay($toDay) ? $sinceDay->format('F j').' – '.$toDay->format('j').', since launch' : $rangeLabel;
    ['after' => $after, 'confirmed' => $sure, 'ai' => $byAi, 'texts' => $texts, 'replied' => $replied, 'backlog' => $backlog, 'follow_up_orders' => $followUp] = $texting;
    $parts = [
        ['after', '#ffc21a', 'SMS sending', 'Ordered within 7 days of our text. Some may have ordered anyway', $after],
        ['sure', 'var(--pb-added)', 'Confirmed from a text', 'Surely from the text. Already part of the SMS number above', $sure],
        ['orders', 'var(--pb-crd)', 'AI agent', 'The AI read or answered the customer first. Part of the confirmed orders', $byAi],
    ];
    // [pop-up, colour, label, value, out of, of what, line]
    $smsCards = [
        ['cras', '--pb-crd', 'Customers texted', $texts['customers'], $texts['listed'], 'of customers on the '.$monthName.' text lists', $number($texts['sent']).' texts, '.$number($texts['follow_ups']).' of them follow-ups'],
        ['followups', '--pb-fsd', 'Confirmed orders from follow-ups', $followUp['confirmed'], $sure['orders'], 'of confirmed orders', 'The other '.$number($sure['orders'] - $followUp['confirmed']).' came from the first text'],
        ['replies', '--pb-added', 'Customers who replied', $replied['customers'], $texts['customers'], 'of customers texted', $number($replied['yes']).' want to reorder, '.$number($replied['stop']).' asked to stop'],
        ['backlog', '--pb-bc', 'Backlog customers reached', $backlog['reached'], $backlog['reached'] + $backlog['left'], 'of customers in the backlog', $number($backlog['reordered']).' of those reached have reordered'],
    ];
    $aiCards = [
        ['orders', '--pb-sales', 'Orders the AI helped bring in', $byAi['orders'], $agent['wanted'], 'of customers who told the AI they want to reorder', $peso($byAi['sales']).' in sales'],
        ['full', '--pb-crd', 'Full orders taken by text', $agent['full']['orders'], $byAi['orders'], 'of the orders the AI helped with', $peso($agent['full']['sales']).'. Details confirmed before a CRA called'],
        ['fast', '--pb-added', 'Answered within a minute', $agent['quick'], $agent['read'], 'of the replies the AI read', $number($agent['quick_stops']).' were requests to stop'],
        ['late', '--pb-fsd', 'Answered while the CRA was off', $agent['late'], $agent['quick'], 'of the AI’s quick answers', 'No wait until the next shift'],
        ['cost', '--pb-sales', 'AI cost so far', '$'.number_format($agent['cost'], 2), 0, 'For reading '.$number($agent['read']).' replies', 'From '.$number($agent['read_customers']).' customers'],
    ];
    $topTexts = max(1, ...array_map(fn (array $day) => $day['restock'] + $day['follow_ups'], $texting['days']));
    $topOrders = max(1, ...array_column($texting['days'], 'orders'));
    $topReason = max(1, ...array_map(fn (array $reason) => $reason['on'] + $reason['out'], $texting['reasons']) ?: [1]);
    $reasonCustomers = array_sum(array_map(fn (array $reason) => $reason['on'] + $reason['out'], $texting['reasons']));
    $optedOut = array_sum(array_column($texting['reasons'], 'out'));
    $forPopups = ['url' => route('presentation-board.texting', ['month' => $fromDay->format('Y-m')]), 'month' => $monthName, 'range' => $rangeLabel, 'gross' => $textingSales['gross'], ...\Illuminate\Support\Arr::except($texting, ['built_at', 'from', 'to'])];
@endphp

<style>
    .ai-wrap{background:var(--pb-glass);border:1px solid var(--pb-line);border-radius:16px;scroll-margin-top:16px}
    .ai-head{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px 16px;padding:12px 16px;border-bottom:1px solid var(--pb-line)}
    .ai-head h2{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0;font-size:16px;font-weight:700}
    .ai-mut,.ai-line{font-size:13px;line-height:1.45;color:var(--pb-muted)}
    .ai-pill{padding:3px 10px;border-radius:999px;background:var(--pb-pill);color:var(--pb-pill-text);font-size:12px;font-weight:600}
    .ai-hero{display:grid;grid-template-columns:minmax(0,5fr) minmax(0,7fr);gap:12px;padding:16px 16px 0}
    .ai-grid{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:12px;padding:12px 16px 16px}
    .ai-card{display:flex;flex-direction:column;align-items:flex-start;gap:5px;width:100%;padding:14px 16px;border:1px solid var(--pb-line);border-radius:14px;background:var(--pb-glass);color:var(--pb-text);font:inherit;text-align:left;cursor:pointer;transition:border-color .12s,box-shadow .12s}
    .ai-card:hover{border-color:var(--pb-excl);box-shadow:var(--pb-hero-glow)}
    .ai-wrap button:focus-visible,.ai-wrap select:focus-visible,.ai-wrap summary:focus-visible{outline:2px solid var(--pb-excl);outline-offset:2px}
    .ai-sales{background:linear-gradient(90deg,var(--pb-sales-bg),transparent),var(--pb-glass)}
    .ai-lab{display:flex;align-items:center;gap:7px;font-size:13px;font-weight:600;color:var(--pb-soft)}
    .ai-lab i,.ai-key i{flex:none;width:9px;height:9px;border-radius:50%}
    .ai-big{font-size:42px;line-height:1.1;letter-spacing:-1px;color:var(--pb-sales)}
    .ai-num{font-size:28px;line-height:1.15;letter-spacing:-.5px}
    .ai-go{margin-top:auto;padding-top:6px;font-size:12px;font-weight:700;color:var(--pb-text)}
    .ai-goalhead{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;width:100%}
    .ai-track{display:block;height:12px;margin-top:5px;border-radius:4px;background:var(--pb-track);overflow:hidden}
    .ai-track i{display:block;height:100%;border-radius:0 4px 4px 0;background:#ffc21a}
    .ai-dialog{margin:auto;width:min(860px,calc(100vw - 32px));max-width:none;max-height:86vh;padding:0;overflow:auto;border:1px solid var(--pb-line);border-radius:16px;background:var(--pb-solid);color:var(--pb-text);box-shadow:0 20px 50px rgb(0 0 0/.3)}
    .ai-dialog::backdrop{background:rgb(17 17 17/.5)}
    .ai-body{display:grid;gap:14px;padding:20px}
    .ai-dh{display:flex;justify-content:space-between;gap:12px}.ai-dh h3{margin:0;font-size:18px;font-weight:700}.ai-dh p{margin:3px 0 0}
    .ai-x{flex:none;display:grid;place-items:center;width:38px;height:38px;border:1px solid var(--pb-line2);border-radius:8px;background:transparent;color:inherit;cursor:pointer}
    .ai-facts{display:flex;flex-wrap:wrap;gap:10px}.ai-facts span{flex:1 1 130px;padding:10px 12px;border:1px solid var(--pb-line);border-radius:12px;background:var(--pb-cell);font-size:12px;color:var(--pb-muted)}.ai-facts b{display:block;font-size:20px;color:var(--pb-text)}
    .ai-filter{display:flex;flex-wrap:wrap;gap:8px;align-items:center;font-size:13px}
    .ai-filter select,.ai-chip{height:36px;padding:0 12px;border:1px solid var(--pb-line2);border-radius:999px;background:var(--pb-field);color:var(--pb-text);font:600 13px inherit;font-family:inherit;cursor:pointer}
    .ai-filter select{padding-right:30px}.ai-chip[aria-pressed=true]{background:var(--pb-btn);border-color:var(--pb-btn);color:var(--pb-btn-text)}
    .ai-tbl{width:100%;border-collapse:collapse;font-size:13px}.ai-tbl th{padding:0 10px 7px 0;text-align:left;font-size:12px;font-weight:600;color:var(--pb-muted)}.ai-tbl td{padding:9px 10px 9px 0;border-top:1px solid var(--pb-row);vertical-align:top}.ai-tbl .r{text-align:right;white-space:nowrap}.ai-tbl small{display:block;font-size:12px;color:var(--pb-muted)}
    .ai-ord{border:1px solid var(--pb-line);border-radius:12px;background:var(--pb-cell)}.ai-ord+.ai-ord{margin-top:8px}
    .ai-ord summary{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(0,1.6fr) auto;gap:4px 12px;align-items:center;padding:12px 14px;cursor:pointer;font-size:13px}.ai-ord summary b{font-size:14px}.ai-ord summary small{display:block;font-size:12px;color:var(--pb-muted)}.ai-ord .r{text-align:right}
    .ai-tag{display:inline-block;padding:2px 9px;border-radius:999px;font-size:12px;font-weight:700;background:var(--pb-good-bg);color:var(--pb-good)}.ai-tag.p{background:var(--pb-chip);color:var(--pb-soft)}
    .ai-chat{display:grid;gap:7px;padding:4px 14px 14px}.ai-msg{max-width:78%;padding:8px 12px;border-radius:12px;font-size:13px;line-height:1.45;white-space:pre-line;overflow-wrap:anywhere}.ai-msg small{display:block;margin-bottom:2px;font-size:11px;opacity:.75}
    .ai-msg.c{justify-self:start;background:var(--pb-solid);border:1px solid var(--pb-line)}.ai-msg.a{justify-self:end;background:var(--pb-pill);color:var(--pb-pill-text)}.ai-msg.e{justify-self:center;background:var(--pb-good-bg);color:var(--pb-good);font-weight:700}
    .ai-wk{display:grid;grid-template-columns:128px minmax(0,1fr) 74px;gap:8px 10px;align-items:center;font-size:13px}.ai-wk .ai-track{margin:0}
    .ai-note{margin:0;padding:10px 12px;border-radius:10px;background:var(--pb-chip);font-size:13px;line-height:1.5;color:var(--pb-soft)}
    .ai-h4{margin:4px 0 -4px;font-size:14px;font-weight:700}
    @@media(max-width:1000px){.ai-hero{grid-template-columns:minmax(0,1fr)}.ai-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @@media(max-width:560px){.ai-grid{grid-template-columns:minmax(0,1fr)}.ai-ord summary{grid-template-columns:minmax(0,1fr) auto}.ai-ord summary>span:nth-child(2){grid-column:1/-1;grid-row:2}.ai-msg{max-width:92%}}
    @@media(prefers-reduced-motion:reduce){.ai-card{transition:none}}
    .ai-four{grid-template-columns:repeat(4,minmax(0,1fr))}
    .ai-sub{border-top:1px solid var(--pb-line)}.ai-sub h3{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0;font-size:15px;font-weight:700}
    .ai-scroll{overflow-x:auto}.ai-scroll .ai-tbl{min-width:560px}.ai-tbl .n{text-align:right}.ai-tbl th.n{padding-right:10px}
    @@media(max-width:1000px){.ai-four{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @@media(max-width:560px){.ai-four{grid-template-columns:minmax(0,1fr)}}
    .ai-hero+.ai-grid{padding-top:12px}.ai-sub+.ai-grid{padding-top:16px}
    .ai-card .ai-track{width:100%}
    @@media(max-width:1000px){.ai-five{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @@media(max-width:560px){.ai-five{grid-template-columns:minmax(0,1fr)}}
    .ai-days{padding:12px 16px 0}.ai-goalhead{align-items:center}.ai-key{display:flex;flex-wrap:wrap;gap:4px 14px;font-size:12px;color:var(--pb-soft)}.ai-key>span{display:flex;align-items:center;gap:6px}
    .ai-chart{display:grid;gap:0 5px;width:100%;padding-top:6px;font-size:11px;text-align:center;color:var(--pb-muted)}
    .ai-chart>span{display:grid;grid-template-rows:14px 84px 14px 14px 40px;gap:2px;border-radius:6px}.ai-chart>span:hover{background:var(--pb-chip)}
    .ai-col{display:flex;flex-direction:column;justify-content:flex-end;align-items:center;gap:2px}.ai-col i{display:block;width:min(100%,26px);border-radius:3px 3px 0 0}.ai-col i+i{border-radius:0}.ai-chart em{font-style:normal;align-self:end}.ai-chart b{color:var(--pb-text)}.ai-chart .ax{border-top:1px solid var(--pb-axis);padding-top:1px}
    @@media(max-width:760px){.ai-chart{gap:0 2px;font-size:9px}.ai-chart .t{visibility:hidden}.ai-chart>span:nth-child(3n+2) .ax,.ai-chart>span:nth-child(3n) .ax{color:transparent}}
    .ai-share{display:flex;width:100%;height:16px;margin-top:6px;border-radius:4px;overflow:hidden;background:var(--pb-track);gap:2px}.ai-share i{display:block;height:100%}
    .ai-parts{display:grid;gap:12px}.ai-part{display:grid;grid-template-columns:112px minmax(0,1fr) auto;gap:4px 16px;align-items:center}
    .ai-part .pc{font-size:32px;font-weight:700;letter-spacing:-.8px;line-height:1.1}.ai-part .am{text-align:right;font-size:18px;font-weight:700}.ai-part .am small{display:block;font-size:12px;font-weight:500;color:var(--pb-muted)}.ai-part .ds b{display:flex;align-items:center;gap:7px;font-size:14px}.ai-part .ds i{width:9px;height:9px;border-radius:50%;flex:none}
    .ai-why{padding-bottom:16px}.ai-reasons{display:grid;grid-template-columns:minmax(0,210px) minmax(0,1fr) 34px;gap:8px 12px;align-items:center;width:100%;padding:6px 0;font-size:13px}.ai-reasons .bar{display:flex;gap:2px;height:16px}.ai-reasons .bar i{display:block;height:100%;border-radius:0 3px 3px 0}.ai-reasons b{text-align:right}
    .ai-five{grid-template-columns:repeat(5,minmax(0,1fr))}
    @@media(max-width:1000px){.ai-four,.ai-five{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @@media(max-width:560px){.ai-four,.ai-five{grid-template-columns:minmax(0,1fr)}.ai-part{grid-template-columns:minmax(0,1fr) auto}.ai-part .ds{grid-column:1/-1;grid-row:2}.ai-reasons{grid-template-columns:minmax(0,128px) minmax(0,1fr) 28px}.ai-part .pc{font-size:27px}}
    .ai-num small{font-size:16px;font-weight:500;letter-spacing:0;color:var(--pb-muted)}.ai-of b{color:var(--pb-text)}.ai-card .ai-track{height:8px;margin:2px 0}
    .ai-down{display:flex;justify-content:center;align-items:flex-start}.ai-down i{display:block;width:min(100%,26px);border-radius:0 0 3px 3px;background:#ffc21a}
</style>

<section id="texting" aria-labelledby="texting-title" class="ai-wrap" data-board-texting>
    <header class="ai-head">
        <h2 id="texting-title">{{ $monthName }} sales: what texting and the AI contributed <span class="ai-pill">{{ $rangeLabel }}</span></h2>
        <span class="ai-mut">Click any card for the customers behind it</span>
    </header>

    <div class="ai-hero">
        <button type="button" class="ai-card ai-sales" data-texting-open="after" aria-haspopup="dialog">
            <span class="ai-lab"><i style="background: var(--pb-sales)"></i>{{ $monthName }} sales, all CRAs</span>
            <strong class="ai-big">{{ $peso($textingSales['gross']) }}</strong>
            <span class="ai-line">{{ $number($textingSales['orders']) }} orders, {{ $rangeLabel }}</span>
            <span class="ai-share" aria-hidden="true">
                <i title="With the AI’s help" style="width: {{ $share($byAi['sales']) }}%; background: var(--pb-crd)"></i>
                <i title="Other confirmed orders" style="width: {{ $share($sure['sales'] - $byAi['sales']) }}%; background: var(--pb-added)"></i>
                <i title="Other orders within 7 days of a text" style="width: {{ $share($after['sales'] - $sure['sales']) }}%; background: #ffc21a"></i>
            </span>
            <span class="ai-line">The coloured part, {{ number_format($share($after['sales']), 1) }}%, came within 7 days of our text</span>
            <span class="ai-go">See the orders behind it ›</span>
        </button>
        <div class="ai-parts">
            @foreach ($parts as [$open, $color, $label, $line, $figure])
                <button type="button" class="ai-card ai-part" data-texting-open="{{ $open }}" aria-haspopup="dialog">
                    <span class="pc">{{ number_format($share($figure['sales']), 1) }}%</span>
                    <span class="ds"><b><i style="background: {{ $color }}"></i>{{ $label }}</b><span class="ai-line">{{ $line }}</span></span>
                    <span class="am">{{ $peso($figure['sales']) }}<small>{{ $number($figure['orders']) }} of {{ $number($textingSales['orders']) }} orders ›</small></span>
                </button>
            @endforeach
        </div>
    </div>

    <div class="ai-days"><button type="button" class="ai-card" data-texting-open="days" aria-haspopup="dialog">
        <span class="ai-goalhead"><span class="ai-lab"><i style="background: var(--pb-fsd)"></i>{{ $monthName }} day by day</span>
            <span class="ai-key"><span><i style="background: var(--pb-crd)"></i>Restock texts</span><span><i style="background: var(--pb-fsd)"></i>Follow-ups</span><span><i style="background: #ffc21a"></i>Orders after a text</span></span></span>
        <span class="ai-chart" style="grid-template-columns: repeat({{ count($texting['days']) }}, minmax(0, 1fr))">
            @foreach ($texting['days'] as $day)
                @php $sentThatDay = $day['restock'] + $day['follow_ups']; @endphp
                <span title="{{ $day['day'] }}: {{ $number($day['restock']) }} restock texts, {{ $number($day['follow_ups']) }} follow-ups, {{ $number($day['replied']) }} customers replied, {{ $day['orders'] }} orders, {{ $peso($day['sales']) }}">
                    <em class="t">{{ $sentThatDay ? $number($sentThatDay) : '' }}</em>
                    <span class="ai-col"><i style="height: {{ round($day['follow_ups'] / $topTexts * 100, 1) }}%; background: var(--pb-fsd)"></i><i style="height: {{ round($day['restock'] / $topTexts * 100, 1) }}%; background: var(--pb-crd)"></i></span>
                    <span class="ax">{{ $loop->iteration }}</span>
                    <b>{{ $day['orders'] ?: '' }}</b>
                    <span class="ai-down"><i style="height: {{ round($day['orders'] / $topOrders * 100, 1) }}%"></i></span>
                </span>
            @endforeach
        </span>
        <span class="ai-go">See every day’s numbers ›</span>
    </button></div>

    @foreach ([[$smsCards, 'ai-four'], [$aiCards, 'ai-five']] as [$cards, $columns])
        @if ($loop->last)
            @if ($reasonCustomers > 0)
                <div class="ai-days ai-why"><button type="button" class="ai-card" data-texting-open="why" aria-haspopup="dialog">
                    <span class="ai-goalhead"><span class="ai-lab"><i style="background: var(--pb-lost)"></i>Why customers did not reorder or opted out</span>
                        <span class="ai-key"><span><i style="background: var(--pb-added)"></i>Can still be texted</span><span><i style="background: var(--pb-bc)"></i>Opted out</span></span></span>
                    <span class="ai-reasons" data-texting-reasons>
                        @foreach ($texting['reasons'] as $reason)
                            <span>{{ $reason['label'] }}</span>
                            <span class="bar" title="{{ $reason['on'] }} can still be texted, {{ $reason['out'] }} opted out">
                                @if ($reason['on'])<i style="width: {{ $reason['on'] / $topReason * 100 }}%; background: var(--pb-added)"></i>@endif
                                @if ($reason['out'])<i style="width: {{ $reason['out'] / $topReason * 100 }}%; background: var(--pb-bc)"></i>@endif
                            </span>
                            <b>{{ $number($reason['on'] + $reason['out']) }}</b>
                        @endforeach
                    </span>
                    <span class="ai-line">{{ $number($reasonCustomers) }} customers who replied, each counted once. {{ $number($optedOut) }} opted out.</span>
                    <span class="ai-go">Read what they said ›</span>
                </button></div>
            @endif
            <div class="ai-head ai-sub"><h3>AI follow-up agent <span class="ai-pill">{{ $sinceLabel }}</span></h3><span class="ai-mut">Part of the texting results above</span></div>
        @endif
        <div class="ai-grid {{ $columns }}">
            @foreach ($cards as [$open, $color, $label, $value, $whole, $noun, $line])
                <button type="button" class="ai-card" data-texting-open="{{ $open }}" aria-haspopup="dialog">
                    <span class="ai-lab"><i style="background: var({{ $color }})"></i>{{ $label }}</span>
                    <strong class="ai-num">{{ is_int($value) ? $number($value) : $value }}@if ($whole)<small> of {{ $number($whole) }}</small>@endif</strong>
                    @if ($whole)
                        <span class="ai-line ai-of"><b>{{ $pct($value, $whole) }}</b> {{ $noun }}</span>
                        <span class="ai-track"><i style="width: {{ min(100, $value / $whole * 100) }}%; background: var({{ $color }})"></i></span>
                    @else
                        <span class="ai-line">{{ $noun }}</span>
                    @endif
                    <span class="ai-line">{{ $line }}</span>
                    <span class="ai-go">See the data ›</span>
                </button>
            @endforeach
        </div>
    @endforeach

    <dialog class="ai-dialog" aria-labelledby="texting-dialog-title" data-texting-dialog><div class="ai-body" data-texting-body></div></dialog>
    <script type="application/json" data-texting-data>@json($forPopups)</script>
</section>
