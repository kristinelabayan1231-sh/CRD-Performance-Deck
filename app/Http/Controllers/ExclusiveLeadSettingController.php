<?php

namespace App\Http\Controllers;

use App\Models\ExclusiveOldTag;
use App\Models\ExclusivePeriod;
use App\Models\ExclusiveReservedLead;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\User;
use App\Services\ExclusiveLeads;
use App\Services\LeadGenerator;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Settings of the Exclusive Lead Tracker: move a CRA to it from the Segmentation Tracker and back, each from a date. A
 * move only changes the days from its date on: earlier days keep the tracker the CRA worked on (users.exclusive_from /
 * exclusive_until, ExclusivePeriod). Their leads stay assigned to them either way. Also each CRA's own POS order tag.
 */
class ExclusiveLeadSettingController extends Controller
{
    /**
     * Move to Exclusive from the real day picked (effective_on), today by default. exclusive_from (a lead day) is still
     * taken as it was before dates were picked as real days.
     */
    public function store(Request $request, User $user, ExclusiveLeads $exclusive): RedirectResponse|JsonResponse
    {
        abort_unless(LeadGenerator::cras()->contains('id', $user->id), 422, 'Only active CRAs can be transferred.');

        $data = $request->validate([
            'effective_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.WorkingDate::realToday()->toDateString()],
            'exclusive_from' => ['nullable', 'date_format:Y-m-d'],
        ], ['effective_on.after_or_equal' => 'Pick today or a later day: earlier days stay as they were.']);

        $from = $this->leadDay($data);
        abort_if($user->isOnExclusiveTracker() && $user->exclusive_until === null, 422, "{$user->displayName()} is already on the Exclusive Lead Tracker.");

        $this->moveIn($user, $from);

        // Their list is ready straight away; the hourly build retries if this fails.
        rescue(fn () => $exclusive->syncCra($user->fresh(), Lead::today()));

        return $this->saved($request, "{$user->displayName()} moves to the Exclusive Lead Tracker from ".WorkingDate::realDayFor($from)->format('M j, Y').'.');
    }

    /**
     * Move to the Segmentation Tracker from the real day picked (effective_on), today by default. The exclusive days
     * before it stay exclusive; a move that hadn't started yet is cancelled.
     */
    public function destroy(Request $request, User $user, LeadGenerator $generator): RedirectResponse|JsonResponse
    {
        abort_unless($user->isOnExclusiveTracker(), 422, "{$user->displayName()} is not on the Exclusive Lead Tracker.");

        $data = $request->validate([
            'effective_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.WorkingDate::realToday()->toDateString()],
        ], ['effective_on.after_or_equal' => 'Pick today or a later day: earlier days stay as they were.']);

        $back = $this->leadDay($data);
        $today = Lead::today();

        DB::transaction(function () use ($user, $back) {
            if ($back->lessThanOrEqualTo($user->exclusive_from)) {
                // The stint hadn't started by then: no exclusive day to keep.
                $user->update(['exclusive_from' => null, 'exclusive_until' => null]);
            } else {
                $user->update(['exclusive_until' => $back->subDay()->toDateString()]);
            }
        });
        User::refreshExclusiveStints();

        if ($back->lessThanOrEqualTo($today)) {
            // Back from today: nothing is held for their days ahead any more, and they join today's split.
            ExclusiveReservedLead::where('user_id', $user->id)->delete();
            rescue(fn () => $generator->assign($today));
        }

        $when = $back->lessThanOrEqualTo($today) ? 'from today' : 'from '.WorkingDate::realDayFor($back)->format('M j, Y');

        return $this->saved($request, "{$user->displayName()} moves back to the Segmentation Tracker {$when}. Their leads and earlier days stay as they were.");
    }

    /**
     * Move every active CRA not on the Exclusive Lead Tracker (or leaving it) there from the real day picked.
     */
    public function storeAll(Request $request, ExclusiveLeads $exclusive): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'effective_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.WorkingDate::realToday()->toDateString()],
        ], ['effective_on.after_or_equal' => 'Pick today or a later day: earlier days stay as they were.']);

        $from = $this->leadDay($data);
        $moved = LeadGenerator::cras()->reject(fn (User $cra) => $cra->isOnExclusiveTracker() && $cra->exclusive_until === null)->values();

        foreach ($moved as $cra) {
            $this->moveIn($cra, $from);
        }
        foreach ($moved as $cra) {
            rescue(fn () => $exclusive->syncCra($cra->fresh(), Lead::today()));
        }

        $names = $moved->map(fn (User $cra) => $cra->displayName())->join(', ', ' and ');

        return $this->saved($request, $moved->isEmpty()
            ? 'Every CRA is already on the Exclusive Lead Tracker.'
            : "{$names} move to the Exclusive Lead Tracker from ".WorkingDate::realDayFor($from)->format('M j, Y').'.');
    }

    /**
     * The CRA's own POS order tag (its id and name in Pancake). Orders already carrying it never pull a lead: only a tag
     * a supervisor adds from now on does (ExclusiveOldTag).
     */
    public function tag(Request $request, User $user): RedirectResponse|JsonResponse
    {
        abort_unless(LeadGenerator::cras()->contains('id', $user->id), 422, 'Only active CRAs can have an exclusive tag.');

        $data = $request->validate([
            'exclusive_tag_id' => ['nullable', 'integer', 'min:1', Rule::unique('users', 'exclusive_tag_id')->ignore($user->id),
                Rule::notIn(array_values(config('segmentation.conversion_tags')))],
            'exclusive_tag_name' => ['nullable', 'required_with:exclusive_tag_id', 'string', 'max:120'],
        ], [
            'exclusive_tag_id.unique' => 'Another CRA already uses that tag. Each CRA needs their own.',
            'exclusive_tag_id.not_in' => 'That is the CRD - BROADCAST or CRD - SEGMENTATION tag. Pick the CRA\'s exclusive tag.',
        ]);

        $tagId = isset($data['exclusive_tag_id']) ? (int) $data['exclusive_tag_id'] : null;
        $isNew = $tagId !== null && $tagId !== (int) $user->exclusive_tag_id;

        $user->update(['exclusive_tag_id' => $tagId, 'exclusive_tag_name' => $tagId ? trim((string) $data['exclusive_tag_name']) : null]);

        if ($isNew) {
            $now = now();
            PancakeOrder::whereJsonContains('tags', $tagId)->select(['id', 'pancake_order_id'])->orderBy('id')
                ->chunk(1000, fn ($orders) => ExclusiveOldTag::insertOrIgnore($orders->map(fn (PancakeOrder $order) => [
                    'pancake_order_id' => $order->pancake_order_id, 'created_at' => $now, 'updated_at' => $now,
                ])->all()));
        }

        return $this->saved($request, $tagId ? "{$user->displayName()}'s POS tag is {$user->exclusive_tag_name}." : "{$user->displayName()} has no POS tag now.");
    }

    /**
     * Start a stint on lead day $from: an ended stint is filed away first; one still running or planned to end carries on.
     */
    private function moveIn(User $user, CarbonImmutable $from): void
    {
        DB::transaction(function () use ($user, $from) {
            if ($user->exclusive_from !== null && $user->exclusive_until !== null && $user->exclusive_until->lessThan($from->subDay())) {
                ExclusivePeriod::create(['user_id' => $user->id, 'starts_on' => $user->exclusive_from, 'ends_on' => $user->exclusive_until]);
                $user->update(['exclusive_from' => $from->toDateString(), 'exclusive_until' => null]);
            } elseif ($user->exclusive_from !== null && $user->exclusive_until !== null) {
                // Moving back hadn't happened yet, or ends the day before: the stint simply goes on.
                $user->update(['exclusive_until' => null]);
            } else {
                $user->update(['exclusive_from' => $from->toDateString(), 'exclusive_until' => null]);
            }
        });
        User::refreshExclusiveStints();
    }

    /**
     * The lead day a move starts on: the real day picked (effective_on), else a lead day given as exclusive_from, else today.
     *
     * @param  array<string, mixed>  $data
     */
    private function leadDay(array $data): CarbonImmutable
    {
        if (! empty($data['effective_on'])) {
            return WorkingDate::leadDayFor(CarbonImmutable::parse($data['effective_on']))->startOfDay();
        }

        return ! empty($data['exclusive_from']) ? CarbonImmutable::parse($data['exclusive_from'])->startOfDay() : Lead::today();
    }

    private function saved(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['saved' => true, 'message' => $message]);
        }

        return back()->with('status', $message);
    }
}
