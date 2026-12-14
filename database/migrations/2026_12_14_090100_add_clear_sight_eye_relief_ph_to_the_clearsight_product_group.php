<?php

use App\Models\PancakePage;
use App\Support\ProductGroups;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const NAME = 'Clear Sight Eye Relief PH';

    private const PAGE_ID = '686749144520441';

    /** Clearsight Eye Drop: its product group is the one the unpublished page joins. */
    private const GROUP_PAGE_ID = '1219523551234706';

    private const COUNTS_FROM = '2026-12-01';

    /**
     * Clear Sight Eye Relief PH is unpublished, so there is no access token for it, and its orders were left out of the
     * Daily I.S. (a "Page not in the Daily I.S." conflict). It is added off, without a token, counting from Dec 1, 2026,
     * and joins Clearsight Eye Drop's product group. A page already saved under its ID or name is reused.
     */
    public function up(): void
    {
        $page = PancakePage::where('page_id', self::PAGE_ID)->first()
            ?? PancakePage::whereRaw('lower(name) = ?', [Str::lower(self::NAME)])->first();

        if ($page === null) {
            $page = PancakePage::create([
                'name' => self::NAME,
                'page_id' => self::PAGE_ID,
                'access_token' => null,
                'is_active' => false,
                'counts_from' => self::COUNTS_FROM,
            ]);
        } elseif ($page->counts_from === null || $page->counts_from->toDateString() > self::COUNTS_FROM) {
            $page->update(['counts_from' => self::COUNTS_FROM]);
        }

        if (! ProductGroups::isSaved()) {
            return;
        }

        $groups = ProductGroups::all();
        $inGroup = collect($groups)->pluck('pages')->flatten()->contains(fn (string $name) => Str::lower($name) === Str::lower($page->name));
        $groupPage = PancakePage::where('page_id', self::GROUP_PAGE_ID)->value('name');
        $target = $groupPage === null ? null : collect($groups)->search(
            fn (array $group) => collect($group['pages'])->contains(fn (string $name) => Str::lower($name) === Str::lower($groupPage)),
        );

        if ($inGroup || $target === false || $target === null) {
            return;
        }

        $groups[$target]['pages'][] = $page->name;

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
