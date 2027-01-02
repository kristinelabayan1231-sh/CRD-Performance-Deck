<?php

namespace App\Http\Controllers;

use App\Models\PancakeAiDraft;
use App\Models\PancakeAiTrial;
use App\Models\PancakeAiTrialCheck;
use App\Models\PancakePage;
use App\Support\PancakeAiRules;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Pancake Chats → Trial: a page's AI trial. Today shows the day's AI figures and the supervisor's daily checks (a
 * Facebook warning, or complaints reaching the limit, turns the AI off); Review drafts is where CRAs mark what the AI
 * would send Right or Wrong, toward 90% right before going live. The AI agent isn't connected yet, so no drafts or
 * figures come in until it is.
 */
class PancakeTrialController extends Controller
{
    /** Right share needed before a page goes live. */
    public const GOAL_PERCENT = 90;

    public function index(Request $request): View
    {
        $today = WorkingDate::realToday();
        $trials = PancakeAiTrial::with('page:id,page_id,name,ai_mode', 'stopper')->orderByDesc('starts_on')->orderByDesc('id')->get();
        $trial = $trials->firstWhere('id', (int) $request->query('trial'))
            ?? $trials->first(fn (PancakeAiTrial $trial) => $trial->statusOn($today) === 'running')
            ?? $trials->first();
        $tab = $request->query('tab') === 'review' ? 'review' : 'today';
        $data = ['trials' => $trials, 'trial' => $trial, 'tab' => $tab, 'today' => $today, 'pages' => $this->startablePages(),
            'canManage' => $request->user()->can('pancake_chats.ai_manage'), 'goal' => self::GOAL_PERCENT];

        if ($trial === null) {
            return view('pancake-trial.index', $data);
        }

        $drafts = fn () => PancakeAiDraft::where('page_id', $trial->page_id);
        [$dayStart, $dayEnd] = $this->dayRange($today, $today);
        $todayCounts = $drafts()->whereBetween('created_at', [$dayStart, $dayEnd])->selectRaw('action, count(*) as n')->groupBy('action')->pluck('n', 'action');
        $check = $trial->checks()->with('checker')->whereDate('checked_on', $today->toDateString())->first();

        [$trialStart, $trialEnd] = $this->dayRange($trial->starts_on, $trial->endsOn());
        $inTrial = fn () => $drafts()->whereBetween('created_at', [$trialStart, $trialEnd]);
        $marks = $inTrial()->selectRaw("coalesce(mark, 'todo') as m, count(*) as n")->groupBy('m')->pluck('n', 'm');
        $filter = in_array($request->query('f'), ['right', 'wrong'], true) ? $request->query('f') : 'todo';

        return view('pancake-trial.index', [...$data,
            'dayNumber' => $trial->dayOn($today),
            'status' => $trial->statusOn($today),
            'figures' => [
                'replies' => (int) ($todayCounts[PancakeAiDraft::REPLY] ?? 0),
                'handed' => (int) ($todayCounts[PancakeAiDraft::HAND_OVER] ?? 0),
                'orders' => (int) ($todayCounts[PancakeAiDraft::ORDER] ?? 0),
                'warnings' => $check?->facebookWarnings() ?? 0,
            ],
            'dailyLimit' => PancakeAiRules::get()['daily_limit'],
            'check' => $check,
            'marks' => ['todo' => (int) ($marks['todo'] ?? 0), 'right' => (int) ($marks['right'] ?? 0), 'wrong' => (int) ($marks['wrong'] ?? 0)],
            'filter' => $filter,
            'drafts' => $tab === 'review'
                ? $inTrial()->with('marker')->when($filter === 'todo', fn (Builder $query) => $query->whereNull('mark'), fn (Builder $query) => $query->where('mark', $filter))
                    ->orderBy($filter === 'todo' ? 'created_at' : 'marked_at', $filter === 'todo' ? 'asc' : 'desc')->limit(100)->get()
                : collect(),
        ]);
    }

    public function start(Request $request): RedirectResponse
    {
        $today = WorkingDate::realToday();
        $data = $request->validate([
            'page_id' => ['required', Rule::in($this->startablePages()->pluck('page_id'))],
            'starts_on' => ['required', 'date', 'after_or_equal:'.$today->toDateString()],
            'days' => ['required', 'integer', 'between:1,30'],
            'complaint_limit' => ['required', 'integer', 'between:1,20'],
        ]);

        $open = PancakeAiTrial::where('page_id', $data['page_id'])->whereNull('stopped_at')->get()
            ->contains(fn (PancakeAiTrial $trial) => $trial->endsOn()->gte($today));

        if ($open) {
            throw ValidationException::withMessages(['page_id' => 'This page already has a trial that hasn\'t ended. Turn its AI off first.']);
        }

        $trial = PancakeAiTrial::create([...$data, 'started_by' => $request->user()->id]);

        return redirect()->route('pancake-chats.trial.index', ['trial' => $trial->id])
            ->with('status', 'Trial set. Switch the page to Drafts only in Settings → Pages when it starts.');
    }

    public function turnOff(Request $request, PancakeAiTrial $pancakeAiTrial): RedirectResponse
    {
        $pancakeAiTrial->turnOff($request->user(), 'Turned off by '.$request->user()->displayName());

        return redirect()->route('pancake-chats.trial.index', ['trial' => $pancakeAiTrial->id])->with('status', 'The AI is off for this page.');
    }

    /** Today's checks: a Facebook warning, or complaints reaching the limit, turns the AI off. */
    public function saveChecks(Request $request, PancakeAiTrial $pancakeAiTrial): RedirectResponse
    {
        $today = WorkingDate::realToday();
        abort_if($pancakeAiTrial->statusOn($today) !== 'running', 422, 'This trial isn\'t running today.');

        $keys = array_keys(PancakeAiTrialCheck::ITEMS);
        $data = $request->validate([
            'results' => ['required', 'array'],
            ...collect($keys)->mapWithKeys(fn (string $key) => ["results.$key" => ['required', Rule::in(['ok', 'problem'])], "notes.$key" => ['nullable', 'string', 'max:300']])->all(),
            'complaints' => ['required', 'integer', 'between:0,999'],
        ], ['results.*.required' => 'Tick OK or Problem for every check.']);

        $check = $pancakeAiTrial->checks()->whereDate('checked_on', $today->toDateString())->first()
            ?? new PancakeAiTrialCheck(['pancake_ai_trial_id' => $pancakeAiTrial->id, 'checked_on' => $today->toDateString()]);
        $check->fill([
            'results' => collect($keys)->mapWithKeys(fn (string $key) => [$key => ['ok' => $data['results'][$key] === 'ok', 'note' => $request->input("notes.$key") ?: null]])->all(),
            'complaints' => $data['complaints'],
            'checked_by' => $request->user()->id,
        ])->save();

        $status = 'Today\'s checks saved.';

        if ($check->facebookWarnings() > 0) {
            $pancakeAiTrial->turnOff($request->user(), 'Facebook warning in the checks of '.$today->format('M j'));
            $status = 'Facebook warning: the AI is off for this page.';
        } elseif ($check->complaints >= $pancakeAiTrial->complaint_limit) {
            $pancakeAiTrial->turnOff($request->user(), "Complaints about the AI reached {$check->complaints}");
            $status = 'Complaints reached the limit: the AI is off for this page.';
        }

        return redirect()->route('pancake-chats.trial.index', ['trial' => $pancakeAiTrial->id])->with('status', $status);
    }

    public function markRight(Request $request, PancakeAiDraft $pancakeAiDraft): RedirectResponse
    {
        abort_if($pancakeAiDraft->mark !== null, 422, 'Already reviewed.');
        $pancakeAiDraft->update(['mark' => PancakeAiDraft::RIGHT, 'marked_by' => $request->user()->id, 'marked_at' => now()]);

        return back()->with('status', 'Marked right.');
    }

    public function markWrong(Request $request, PancakeAiDraft $pancakeAiDraft): RedirectResponse
    {
        abort_if($pancakeAiDraft->mark !== null, 422, 'Already reviewed.');
        $data = $request->validate([
            'reason' => ['required', Rule::in(PancakeAiDraft::WRONG_REASONS)],
            'should_have' => ['required', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['should_have.required' => 'Say what the AI should have done.']);

        $pancakeAiDraft->update([...$data, 'mark' => PancakeAiDraft::WRONG, 'marked_by' => $request->user()->id, 'marked_at' => now()]);

        return back()->with('status', 'Saved as wrong. The supervisor sees it under Wrong.');
    }

    public function undo(Request $request, PancakeAiDraft $pancakeAiDraft): RedirectResponse
    {
        abort_unless($pancakeAiDraft->marked_by === $request->user()->id || $request->user()->can('pancake_chats.ai_manage'), 403);
        $pancakeAiDraft->update(['mark' => null, 'reason' => null, 'should_have' => null, 'note' => null, 'marked_by' => null, 'marked_at' => null]);

        return back()->with('status', 'Back in To review.');
    }

    /** @return Collection<int, PancakePage> */
    private function startablePages()
    {
        return PancakePage::active()->orderBy('name')->get(['id', 'page_id', 'name', 'access_token'])->filter(fn (PancakePage $page) => filled($page->access_token))->values();
    }

    /**
     * The first and last moment of Manila days $from to $to, in the app's time zone (for created_at).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function dayRange(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tz = config('segmentation.timezone');

        return [
            CarbonImmutable::parse($from->toDateString(), $tz)->startOfDay()->utc(),
            CarbonImmutable::parse($to->toDateString(), $tz)->endOfDay()->utc(),
        ];
    }
}
