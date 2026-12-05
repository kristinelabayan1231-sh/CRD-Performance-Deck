<?php

namespace App\Services;

use App\Models\CustomerLink;
use App\Models\ExclusiveListLead;
use App\Models\Lead;
use App\Models\User;

/**
 * A text the system sent a customer caters their leads on the day's Exclusive Lead Tracker list: any text that went out
 * (the list text, a follow-up, one typed by hand or by the AI agent), so they count as catered on that day and don't carry
 * over to the next. Only leads nobody catered yet: a status, date of contact or processed mark a CRA set stays as it is.
 * Every number of the customer counts (merged numbers, CustomerLink). The Segmentation Tracker's lists aren't touched.
 */
class TextedLeads
{
    /**
     * Mark the texted customer's uncatered leads on the day's exclusive lists as catered.
     *
     * @param  list<int>  $leadIds  leads the text covered (a list text's lead_ids), whatever their number
     * @return int leads marked catered
     */
    public function markCatered(string $phoneNumber, array $leadIds = []): int
    {
        $day = Lead::today();
        $phoneKey = LeadGenerator::normalizePhone($phoneNumber);
        $numbers = $phoneKey === '' ? [] : array_flip(CustomerLink::membersOf(CustomerLink::primaryFor($phoneKey)));
        $covered = array_flip(array_map('intval', $leadIds));

        if ($numbers === [] && $covered === []) {
            return 0;
        }

        $cras = User::exclusiveOn($day)->pluck('id');
        if ($cras->isEmpty()) {
            return 0;
        }

        // Only the id and number of the day's open list leads: a few hundred small rows, then the customer's are loaded.
        $ids = Lead::whereIn('id', ExclusiveListLead::whereIn('user_id', $cras)->whereDate('list_date', $day)->select('lead_id'))
            ->whereIn('assigned_to', $cras)->unprocessed()->toBase()->get(['id', 'phone_number'])
            ->filter(fn (object $lead) => isset($covered[(int) $lead->id]) || isset($numbers[LeadGenerator::normalizePhone((string) $lead->phone_number)]))
            ->pluck('id');

        $marked = 0;
        foreach (Lead::whereIn('id', $ids)->get() as $lead) {
            $lead->forceFill(['processed_at' => now()]);
            $lead->countOnDayCatered($day);
            $lead->save();
            $marked++;
        }

        return $marked;
    }
}
