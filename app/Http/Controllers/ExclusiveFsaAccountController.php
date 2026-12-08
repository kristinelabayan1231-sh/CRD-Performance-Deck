<?php

namespace App\Http\Controllers;

use App\Models\ExclusiveFsaAccount;
use App\Models\PancakeOrder;
use App\Models\User;
use App\Services\LeadGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Exclusive Lead Tracker → Settings → Buddy system: the FSA Pancake accounts whose customers belong to an exclusive CRA
 * while no CRA has sold to them (ExclusiveFsaCustomers), one of them the CRA's main buddy. A change applies from the next
 * list build; leads already handed out stay. Managers (exclusive_leads.manage) set any CRA's; a CRA adds, removes and picks
 * the main one of their own.
 */
class ExclusiveFsaAccountController extends Controller
{
    /** How long the list of Pancake seller accounts to pick from is kept. */
    private const SELLERS_SECONDS = 3600;

    public function store(Request $request, User $user): RedirectResponse
    {
        $this->authorizeFor($request->user(), $user->id);
        // Set ahead of a move too: the accounts count from the CRA's first day on the Exclusive Lead Tracker.
        abort_unless(LeadGenerator::cras()->contains('id', $user->id), 422, 'Only active CRAs can have FSA accounts.');

        $data = $request->validate([
            'seller_name' => ['required', 'string', 'max:255', Rule::in(self::sellerNames())],
        ], ['seller_name.in' => 'Pick an FSA account from the list: it has to be a Pancake seller that is not a CRD account.']);

        // One account's customers go to one CRA only.
        $holder = ExclusiveFsaAccount::where('seller_name', $data['seller_name'])->where('user_id', '!=', $user->id)->with('user')->first();
        if ($holder !== null) {
            return back()->withErrors(['seller_name' => "{$data['seller_name']} is already {$holder->user?->displayName()}'s. Remove it there first."]);
        }

        ExclusiveFsaAccount::firstOrCreate(
            ['user_id' => $user->id, 'seller_name' => $data['seller_name']],
            ['set_by' => $request->user()->id],
        );

        return back()->with('status', "{$data['seller_name']} is now {$user->displayName()}'s buddy: its customers go to them while no CRA has handled them.");
    }

    /**
     * Make the account its CRA's main buddy (the CRA's other accounts stop being main).
     */
    public function main(Request $request, ExclusiveFsaAccount $account): RedirectResponse
    {
        $this->authorizeFor($request->user(), $account->user_id);

        DB::transaction(function () use ($account) {
            ExclusiveFsaAccount::where('user_id', $account->user_id)->where('id', '!=', $account->id)->update(['is_main' => false]);
            $account->update(['is_main' => true]);
        });

        return back()->with('status', "{$account->seller_name} is now {$account->user->displayName()}'s main buddy.");
    }

    public function destroy(Request $request, ExclusiveFsaAccount $account): RedirectResponse
    {
        $this->authorizeFor($request->user(), $account->user_id);

        $account->delete();

        return back()->with('status', "{$account->seller_name} is no longer a buddy: its customers no longer go to {$account->user->displayName()}. Leads already on their list stay.");
    }

    /**
     * Managers may change any CRA's buddy accounts; everyone else only their own.
     */
    private function authorizeFor(User $actor, int $craId): void
    {
        abort_unless($actor->can('exclusive_leads.manage') || $actor->id === $craId, 403);
    }

    /**
     * Pancake seller accounts that aren't CRD accounts, A–Z.
     *
     * @return list<string>
     */
    public static function sellerNames(): array
    {
        $names = Cache::remember('exclusive-leads.fsa-seller-names', self::SELLERS_SECONDS, fn () => PancakeOrder::query()
            ->whereNotNull('seller_name')->where('seller_name', '!=', '')
            ->distinct()->orderBy('seller_name')->pluck('seller_name')->all());

        return array_values(array_diff($names, PancakeOrder::crdAccounts()));
    }
}
