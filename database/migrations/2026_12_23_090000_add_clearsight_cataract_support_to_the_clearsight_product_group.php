<?php

use App\Models\PancakePage;
use App\Support\ProductGroups;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const NAME = 'ClearSight - Cataract Support';

    /** The ClearSight group; if it was renamed, the group holding Clearsight Eye Drop's page. */
    private const GROUP_NAME = 'ClearSight';

    private const GROUP_PAGE_ID = '1219523551234706';

    private const COUNTS_FROM = '2026-12-01';

    /**
     * ClearSight - Cataract Support's orders count in the Report Summary and CVR but were left out of the Daily I.S.
     * (a "Page not in the Daily I.S." conflict), because the page wasn't in a product group. It joins the ClearSight
     * group, and if the page is saved to count from a day after Dec 1, 2026, that day moves back to Dec 1.
     */
    public function up(): void
    {
        $page = PancakePage::whereRaw('lower(name) = ?', [Str::lower(self::NAME)])->first();

        if ($page !== null && $page->counts_from !== null && $page->counts_from->toDateString() > self::COUNTS_FROM) {
            $page->update(['counts_from' => self::COUNTS_FROM]);
        }

        if (! ProductGroups::isSaved()) {
            return;
        }

        $name = $page?->name ?? self::NAME;
        $groups = ProductGroups::all();
        $same = fn (string $a, string $b) => Str::lower(Str::squish($a)) === Str::lower(Str::squish($b));

        if (collect($groups)->pluck('pages')->flatten()->contains(fn (string $p) => $same($p, $name))) {
            return;
        }

        $target = collect($groups)->search(
            fn (array $group) => Str::lower(str_replace(' ', '', $group['name'])) === Str::lower(self::GROUP_NAME),
        );

        if ($target === false) {
            $groupPage = PancakePage::where('page_id', self::GROUP_PAGE_ID)->value('name');
            $target = $groupPage === null ? false : collect($groups)->search(
                fn (array $group) => collect($group['pages'])->contains(fn (string $p) => $same($p, $groupPage)),
            );
        }

        if ($target === false) {
            return;
        }

        $groups[$target]['pages'][] = $name;

        ProductGroups::save(array_map(fn (array $group) => [
            'name' => $group['name'],
            'pages' => $group['pages'],
            'added_on' => $group['added_on'],
        ], $groups));
    }

    public function down(): void
    {
        //
    }
};
