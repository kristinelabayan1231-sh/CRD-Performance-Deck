<?php

namespace App\Services;

use App\Models\ExclusiveFsaAccount;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\PancakePage;
use App\Models\User;
use Closure;
use Illuminate\Support\Str;

/**
 * An exclusive CRA's FSA customers: customers no CRD account has ever sold to (current or former team accounts), whose
 * latest order was sold by one of the FSA accounts set for that CRA (Settings → Exclusive Lead Tracker, ExclusiveFsaAccount)
 * on one of the CRA pages (Settings → Pancake Pages, and the unpublished pages in exclusive_leads.page_leads.pages). A
 * buddy's sale on any other page leaves the customer out: the buddy
 * system only covers the CRA pages. Matched on the order's page ID, by name only for an order with no ID; an order with
 * no page at all (some before April 2026) can't be shown to be on a CRA page, so it doesn't count.
 * Their leads are hers alone: LeadGenerator::ownerFor() makes her their CRA when no CRA owns them, so the daily
 * assignment and the backlog fill keep them for her list, as they do her other customers. Canceled and deleted orders
 * don't count.
 */
class ExclusiveFsaCustomers
{
    private const CHUNK = 1000;

    /**
     * The exclusive CRA each of these numbers' customers belongs to by their FSA (numbers with none left out).
     *
     * @param  list<string>  $phoneKeys
     * @return array<string, int> phone key => CRA id
     */
    public function for(array $phoneKeys): array
    {
        $craOf = $this->accounts();
        $phoneKeys = array_values(array_unique(array_filter(array_map('strval', $phoneKeys))));

        if ($craOf === [] || $phoneKeys === []) {
            return [];
        }

        $crdAccounts = PancakeOrder::crdAccounts();
        $isCraPage = $this->craPageMatcher();
        $latest = [];
        $soldByCrd = [];

        foreach (array_chunk($phoneKeys, self::CHUNK) as $chunk) {
            $orders = PancakeOrder::counted()->whereIn('phone_key', $chunk)->toBase()->get(['id', 'phone_key', 'seller_name', 'ordered_on', 'page_id', 'page_name']);

            foreach ($orders as $order) {
                $phone = (string) $order->phone_key;
                if (PancakeOrder::isCrdAccount($order->seller_name, $crdAccounts)) {
                    $soldByCrd[$phone] = true;
                }
                $when = [(string) $order->ordered_on, (int) $order->id];
                if (! isset($latest[$phone]) || $when > $latest[$phone][0]) {
                    $latest[$phone] = [$when, (string) $order->seller_name, $isCraPage($order->page_id, $order->page_name)];
                }
            }
        }

        $cras = [];
        foreach ($latest as $phone => [, $seller, $onCraPage]) {
            if (! isset($soldByCrd[$phone]) && isset($craOf[$seller]) && $onCraPage) {
                $cras[(string) $phone] = $craOf[$seller];
            }
        }

        return $cras;
    }

    /**
     * The FSA accounts set for CRAs who are active and on the Exclusive Lead Tracker today (a CRA moving in later gets
     * their FSA customers from their first day there).
     *
     * @return array<string, int> seller name => CRA id
     */
    public function accounts(): array
    {
        $today = Lead::today();
        $active = LeadGenerator::cras()->filter(fn (User $cra) => $cra->isExclusiveOn($today))->pluck('id')->all();

        return ExclusiveFsaAccount::whereIn('user_id', $active)->orderBy('id')->pluck('user_id', 'seller_name')->all();
    }

    /**
     * Whether an order is on one of the CRA pages (Settings → Pancake Pages, and the unpublished pages whose customers the
     * CRAs cater): by its page ID, else by the page's name.
     *
     * @return Closure(?string, ?string): bool
     */
    private function craPageMatcher(): Closure
    {
        $pages = PancakePage::get(['name', 'page_id'])->pluck('name', 'page_id')->all() + config('exclusive_leads.page_leads.pages', []);
        $normalize = fn (?string $name) => Str::lower(Str::squish((string) $name));
        $ids = collect(array_keys($pages))->filter(fn ($id) => $id !== '')->map(fn ($id) => (string) $id)->flip()->all();
        $names = collect($pages)->map($normalize)->flip()->all();

        return fn (?string $pageId, ?string $pageName) => $pageId !== null && $pageId !== ''
            ? isset($ids[$pageId])
            : $pageName !== null && isset($names[$normalize($pageName)]);
    }
}
