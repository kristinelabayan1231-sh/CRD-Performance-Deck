<?php

namespace App\Support;

use App\Models\SmsAiFlow;
use Illuminate\Support\Str;

/**
 * The AI conversation flow drawn as a node canvas (Settings → SMS Reminders → AI conversation flow): the AI router of
 * customer replies on the left, a row per path, If / else splits, and the quiet mid-order follow-up chains, which grow
 * or shrink with the follow-ups set. Positions are in canvas pixels; the page scales them to the zoom.
 */
class SmsAiFlowCanvas
{
    public const NODE_W = 172;

    public const NODE_H = 64;

    public const IF_X = 330;

    public const IF_W = 160;

    public const ROUTER_X = 40;

    public const ROUTER_W = 230;

    private const COLUMNS = [560, 840, 1120, 1400, 1680, 1960];

    /** Sample values for previews. */
    public const SAMPLE = [
        '{first_name}' => 'Maria', '{cra_name}' => 'Anna', '{name}' => 'Maria Santos', '{address}' => '123 Rizal St., San Isidro, Antipolo, Rizal',
        '{landmark}' => 'Near the barangay hall', '{contact}' => '09170000001', '{order}' => '3x CanPro Guyabano (2 box + 1 free)',
        '{total}' => 'Php 899 (FREE SHIPPING)', '{delivery_days}' => 'MINIMUM OF 2 - MAXIMUM OF 3 DAYS', '{last_order}' => '2 CanPro Guyabano',
        '{date}' => 'Dec 16', '{product}' => 'CanPro Guyabano', '{amount}' => '899', '{min}' => '2', '{max}' => '3',
        '{choices}' => '1) 2 box + 1 free P899 o 2) 3 box + 2 free P1,299', '{numbers}' => '1 o 2',
    ];

    /** @var list<array<string, mixed>> */
    public array $nodes = [];

    /** @var list<array{d: string, dashed: bool}> */
    public array $paths = [];

    /** @var list<array{x: float, y: float, text: string}> */
    public array $labels = [];

    /** @var list<array{x: float, y: float, stage: string}> */
    public array $plus = [];

    /** @var list<array{label: string, y: int, key: ?string, on: bool}> */
    public array $outs = [];

    public int $width = 1620;

    public int $height = 1310;

    public int $routerTop = 40;

    public int $routerHeight = 0;

    /** @var array<string, array{0: int, 1: int, 2: int}> id => [x, y, width] */
    private array $pos = [];

    /**
     * @param  array<string, mixed>  $flow  SmsAiFlowSettings::draft()
     */
    public function __construct(private array $flow)
    {
        $this->build();
    }

    public static function fill(string $text): string
    {
        return strtr($text, self::SAMPLE);
    }

    public static function excerpt(string $text, int $length = 34): string
    {
        return Str::limit(trim(preg_replace('/\s+/', ' ', self::fill($text))), $length, '…');
    }

    private static function rowY(float $row): int
    {
        return (int) (60 + $row * 100);
    }

    private function build(): void
    {
        $texts = $this->flow['texts'];
        $quiet = $this->flow['quiet'];
        [$c1, $c2, $c3] = self::COLUMNS;

        $this->node('ifpromo', 'if', self::IF_X, 0.5, 'Promos in effect?', count($this->flow['promo_rules']['rules']) ? 'Promos + '.count($this->flow['promo_rules']['rules']).' condition(s)' : 'For their product');
        $starts = [
            SmsAiFlow::OFFERED => ['a', 0, 'Promo message', 'Her promos, numbered', true],
            SmsAiFlow::ASKED_SAME => ['b', 1, 'Same as last order?', self::excerpt($texts['same_as_last']), false],
            SmsAiFlow::CONFIRMING => ['c', 2, 'Final order request', 'Free shipping · delivery days', false],
        ];
        $firstLabel = self::short((int) $quiet['first_after_minutes']).', no reply';
        $laterLabel = 'next day '.SmsAiSettings::timeLabel($quiet['later_at']);
        $endSub = match ($quiet['end']) {
            'cra' => 'Went quiet · Needs an answer',
            'follow_up' => "Went quiet · in {$quiet['end_days']} days",
            default => 'Went quiet · CRA calls',
        };
        $endTitle = match ($quiet['end']) {
            'cra' => 'The CRA',
            'follow_up' => 'Follow up again',
            default => 'Ready to order',
        };

        foreach ($starts as $stage => [$row, $index, $title, $sub, $lock]) {
            $this->node("{$row}1", 'sms', $c1, $index, $title, $sub, $lock);
            $previous = "{$row}1";
            $followUps = SmsAiFlowSettings::quietTexts($stage, $this->flow);
            foreach ($followUps as $i => $text) {
                $id = "q.{$stage}.{$i}";
                $this->node($id, 'sms', self::COLUMNS[1 + $i], $index, 'Follow-up '.($i + 1), self::excerpt($text));
                $this->edge($previous, $id, $i === 0 ? $firstLabel : $laterLabel);
                $previous = $id;
            }
            $endId = "qend.{$stage}";
            $this->node($endId, 'end', self::COLUMNS[1 + count($followUps)], $index, $endTitle, $endSub);
            $this->edge($previous, $endId, SmsAiSettings::timeLabel('21:00').', no reply',
                count($followUps) < SmsAiFlowSettings::MAX_FOLLOW_UPS ? $stage : null);
        }

        $this->node('y1', 'sms', $c1, 3, 'Thank you', self::excerpt($texts['confirmed']));
        $this->node('y2', 'end', $c2, 3, 'Ready to order', 'Confirmed · draft saved', true);
        $this->node('ifchange', 'if', self::IF_X, 4.5, 'First change?', 'Up to '.$this->flow['changes'].' '.Str::plural('change', $this->flow['changes']));
        $this->node('ch1', 'goto', $c1, 4, 'Go to: Final order request', 'Sent again, updated', true);
        $this->node('ch2', 'sms', $c1, 5, 'Hand to the CRA', self::excerpt($texts['hand_over']));
        $this->node('ch3', 'end', $c2, 5, 'The CRA', 'Needs an answer', true);
        $this->node('d1', 'sms', $c1, 6, 'Ask why', self::excerpt($texts['ask_why']));
        $this->node('d3', 'sms', $c2, 6, 'Thanks for the reason', self::excerpt($texts['thanks_reason']));
        $this->node('d4', 'end', $c3, 6, 'Follow up again', 'In '.$this->flow['follow_up_days']['no'].' days');
        $this->node('e1', 'sms', $c1, 7, 'Later', self::excerpt($texts['later']));
        $this->node('e2', 'end', $c2, 7, 'Follow up again', 'Their date, else in '.$this->flow['follow_up_days']['later'].' days');
        $this->node('f1', 'sms', $c1, 8, 'Ask why they stopped', '1) May stock 2) … 3) …');
        $this->node('f3', 'end', $c2, 8, 'Opted out', '1) → back in 3 days', true);
        $this->node('g1', 'sms', $c1, 9, 'Sorry text', self::excerpt($texts['wrong_number']));
        $this->node('g2', 'end', $c2, 9, 'Opted out', 'Never texted again', true);
        $this->node('h1', 'sms', $c1, 10, 'Hand to the CRA', 'No text · “Call me” only: '.self::excerpt($texts['hand_over_other']));
        $this->node('h2', 'end', $c2, 10, 'The CRA', 'Needs an answer · AI reads on, no promos', true);
        $nudge = $this->flow['nudge'];
        $this->node('t2', 'trigger', self::ROUTER_X, 11.5, $nudge['on'] ? 'Every day, '.SmsAiSettings::timeLabel($nudge['at']) : 'Nudge: off', 'Said YES yesterday, no order');
        $this->node('i2', 'sms', $c1, 11.5, 'Nudge', self::excerpt($texts['yes_nudge']));
        $this->node('i3', 'end', $c2, 11.5, 'Ready to order', 'Stays for the CRA’s call');

        // The router's outlets, one per kind of reply.
        $replies = $this->flow['replies'];
        foreach ([
            ['Says yes', self::rowY(0.5) + 32, 'ifpromo', 'ready_to_order'],
            ['Picks an order', self::rowY(2) + 32, 'c1', 'picked'],
            ['Confirms (YES / OK)', self::rowY(3) + 32, 'y1', 'confirmed'],
            ['Changes the order', self::rowY(4.5) + 32, 'ifchange', 'change'],
            ['No / not interested', self::rowY(6) + 32, 'd1', 'not_interested'],
            ['Later / has stock', self::rowY(7) + 32, 'e1', 'later'],
            ['STOP', self::rowY(8) + 32, 'f1', null],
            ['Wrong number', self::rowY(9) + 32, 'g1', null],
            ['Question / unclear', self::rowY(10) + 32, 'h1', null],
        ] as [$label, $y, $target, $key]) {
            $on = $key === null || ($replies[$key] ?? true);
            $this->outs[] = ['label' => $label, 'y' => $y - $this->routerTop - 12, 'key' => $key, 'on' => $on];
            [$tx, $ty] = $this->pos[$target];
            $this->line(self::ROUTER_X + self::ROUTER_W, $y, $tx, $ty + self::NODE_H / 2, ! $on);
        }
        $this->routerHeight = self::rowY(10) + self::NODE_H + 10 - $this->routerTop;

        foreach ([['ifpromo', 'a1', 'yes'], ['ifpromo', 'b1', 'no'], ['ifchange', 'ch1', 'yes'], ['ifchange', 'ch2', 'no']] as [$a, $b, $label]) {
            [$ax, $ay, $aw] = $this->pos[$a];
            [$bx, $by] = $this->pos[$b];
            $this->line($ax + $aw, $ay + self::NODE_H / 2, $bx, $by + self::NODE_H / 2);
            $this->labels[] = ['x' => $ax + $aw + 34, 'y' => $by + self::NODE_H / 2 - 14, 'text' => $label];
        }
        $this->edge('y1', 'y2');
        $this->edge('ch2', 'ch3');
        $this->edge('d1', 'd3', 'they answer');
        $this->edge('d3', 'd4');
        $this->edge('e1', 'e2');
        $this->edge('f1', 'f3', '1, 2 or 3');
        $this->edge('g1', 'g2');
        $this->edge('h1', 'h2');
        $this->edge('t2', 'i2');
        $this->edge('i2', 'i3');
        [$ax, $ay] = $this->pos['d1'];
        [$bx, $by] = $this->pos['d4'];
        $half = self::NODE_W / 2;
        $bottom = self::NODE_H;
        $this->paths[] = ['d' => 'M'.($ax + $half).' '.($ay + $bottom).' C'.($ax + $half).' '.($ay + $bottom + 26).' '.($bx + $half).' '.($by + $bottom + 26).' '.($bx + $half).' '.($by + $bottom), 'dashed' => true];
        $this->labels[] = ['x' => ($ax + $bx + self::NODE_W) / 2, 'y' => $ay + $bottom + 12, 'text' => 'no answer'];

        $this->width = max(1620, max(array_map(fn (array $p) => $p[0] + $p[2], $this->pos)) + 60);
    }

    private static function short(int $minutes): string
    {
        return $minutes % 60 === 0 ? ($minutes / 60).'h' : "{$minutes} min";
    }

    private function node(string $id, string $kind, int $x, float $row, string $title, string $sub, bool $lock = false): void
    {
        $width = match ($kind) {
            'if' => self::IF_W,
            'trigger' => self::ROUTER_W,
            default => self::NODE_W,
        };
        $y = self::rowY($row);
        $this->pos[$id] = [$x, $y, $width];
        $this->nodes[] = compact('id', 'kind', 'x', 'y', 'width', 'title', 'sub', 'lock');
    }

    private function line(float $x1, float $y1, float $x2, float $y2, bool $dashed = false): void
    {
        $dx = ($x2 - $x1) / 2;
        $d = $y1 === $y2 ? "M{$x1} {$y1} L{$x2} {$y2}" : "M{$x1} {$y1} C".($x1 + $dx)." {$y1} ".($x2 - $dx)." {$y2} {$x2} {$y2}";
        $this->paths[] = ['d' => $d, 'dashed' => $dashed];
    }

    private function edge(string $a, string $b, ?string $label = null, ?string $plusStage = null): void
    {
        [$ax, $ay, $aw] = $this->pos[$a];
        [$bx, $by] = $this->pos[$b];
        $x1 = $ax + $aw;
        $y1 = $ay + self::NODE_H / 2;
        $x2 = $bx;
        $y2 = $by + self::NODE_H / 2;
        $this->line($x1, $y1, $x2, $y2);
        if ($label !== null) {
            // Above the + button when the line has one.
            $this->labels[] = ['x' => ($x1 + $x2) / 2, 'y' => ($y1 + $y2) / 2 - ($plusStage !== null ? 30 : 15), 'text' => $label];
        }
        if ($plusStage !== null) {
            $this->plus[] = ['x' => ($x1 + $x2) / 2, 'y' => ($y1 + $y2) / 2, 'stage' => $plusStage];
        }
    }
}
