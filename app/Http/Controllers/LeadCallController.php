<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Services\PhoneDialer;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The tracker's Call button: sends the lead's number to the signed-in CRA's own phone (their MacroDroid webhook link in
 * Settings → Call Recordings), which dials it on its SIM. The lead goes along so the recording comes back to it.
 * Once the phone is dialling, the lead's own CRA calling counts as contacting it: Date and Time of contact follow.
 */
class LeadCallController extends Controller
{
    /** MacroDroid's webhook links all start with this. */
    public const WEBHOOK_HOST = 'https://trigger.macrodroid.com/';

    public function __invoke(Request $request, Lead $lead, PhoneDialer $dialer): JsonResponse
    {
        $user = $request->user();

        abort_unless($lead->assigned_to === $user->id || $user->can('segmentation.manage'), 403);

        $response = $dialer->dial($user, $lead->phone_number, $lead->id, $lead->customer_name);

        if ($response->isSuccessful() && $lead->assigned_to === $user->id) {
            $this->markContacted($lead);

            $response->setData([
                ...$response->getData(true),
                'contact_date' => $lead->contact_date?->toDateString(),
                'contact_time' => $lead->contact_time,
            ]);
        }

        return $response;
    }

    /**
     * Date of contact becomes today (Manila time), and Time of contact the current hour when it is one of the choices.
     * A lead called already today keeps its time. Like any newly catered lead, a carried-over one moves to today.
     */
    private function markContacted(Lead $lead): void
    {
        $now = CarbonImmutable::now(config('segmentation.timezone'));

        if ($lead->contact_date?->toDateString() === $now->toDateString()) {
            return;
        }

        $lead->contact_date = $now->toDateString();

        if (array_key_exists($now->format('H'), config('segmentation.contact_times'))) {
            $lead->contact_time = $now->format('H');
        }

        $lead->countOnDayCatered(Lead::today());
        $lead->save();
    }
}
