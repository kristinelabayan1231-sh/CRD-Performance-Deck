<?php

use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Each CRA's POS tag (ids from Pancake's tag list), as the supervisor named them.
     *
     * @var array<string, array{0: int, 1: string}>
     */
    private const TAGS = [
        'Regina' => [768, 'CRD - REGINA (EXCLUSIVE LEADS)'],
        'July Ann' => [769, 'CRD - JULY ANN (EXCLUSIVE LEADS)'],
        'Lhea' => [770, 'CRD - LHEA (EXCLUSIVE LEADS)'],
    ];

    /**
     * Each CRA's FSD accounts (Pancake seller names), from the supervisor's list of Dec 1, 2026, matched to the sellers on
     * the POS orders. SHEI is left out for now. Old accounts of the same people are included.
     *
     * @var array<string, list<string>>
     */
    private const FSD_ACCOUNTS = [
        'Joanna Rose' => ['FRANCIS GONZALES', 'RAMILEEN PUEBLAS', 'RAMILEEN GRACE PUEBLAS', 'JENNY AGCAOILE', 'JILLIAN DEMERIN', 'E JAY FACUN',
            'MHAVIE YARI', 'OMBROSA MHAVIE', 'KIM GAN', 'SH PIO'],
        'July Ann' => ['JOANA MONTECILLO', 'JON JON NG', 'RONATO RUSSELL', 'RONATO RUSSELL 2', 'RUSSELL RONATO 2', 'ARNECILLA MARSHA ANGELA JOY',
            'DEXTER LLOYD GENIZA', 'JHON CALIXTRO', 'QUEENCESS RECTO', 'HUSSE LUZ', 'ALMER BALACA'],
        'Regina' => ['ALDEN DIMAYUGA2', 'ANGEL MIRADOR', 'ABAD SH ALY', 'ALIAH MAE DARANG', 'DIANNA ARSENAL', 'BRIE DLPRD', 'BRIE DEL PRADO',
            'APRIL MILAN', 'JOHN MICHAEL BORRICO', 'MIKE KEVIN'],
        'Lhea' => ['CLARICE DALONDONAN', 'MARILOU VARGAS', 'MARI POSA', 'CHRISTIAN BRICIA', 'SIGREST JAMES CHRISTIAN', 'JAMES CHRISTIAN',
            'BRYAN INSIGNE', 'MANLAPAZ BRYAN', 'MEI TIROL', 'KIMBERLY RAMOS', 'JERICHO PATALINGHUG BALACANO', 'JERICHO BALACANO',
            'JUNELYN ESTOLANO', 'CHERRY ANN OLITHAO', 'MONIQUE CUISON'],
    ];

    /** Real day July Ann, Regina and Lhea start on the Exclusive Lead Tracker (or the deploy day, if later). */
    private const MOVE_FROM = '2026-12-01';

    /**
     * Every active CRA works from the Exclusive Lead Tracker from Dec 1, 2026 (supervisor's request): each CRA's POS tag
     * and FSD accounts, and July Ann, Regina and Lhea moved in. A CRA is matched by display name, and only when exactly
     * one active CRA has it; anyone else is left for a supervisor to set in Settings. Earlier days are never changed: the
     * move starts on Dec 1 or on the day this runs, whichever is later.
     */
    public function up(): void
    {
        $craRole = DB::table('roles')->where('slug', 'cra')->value('id');
        $cras = DB::table('users')->where('role_id', $craRole)->where('is_active', true)->get(['id', 'display_name', 'exclusive_from', 'exclusive_until', 'exclusive_tag_id']);
        $idOf = function (string $name) use ($cras): ?int {
            $matches = $cras->filter(fn (object $cra) => mb_strtolower(trim((string) $cra->display_name)) === mb_strtolower($name));
            if ($matches->count() !== 1) {
                Log::warning('Exclusive Lead Tracker set-up: CRA not matched', ['name' => $name, 'matches' => $matches->count()]);

                return null;
            }

            return (int) $matches->first()->id;
        };
        $now = now();

        foreach (self::TAGS as $name => [$tagId, $tagName]) {
            $id = $idOf($name);
            if ($id === null || DB::table('users')->where('exclusive_tag_id', $tagId)->where('id', '!=', $id)->exists()) {
                continue;
            }
            DB::table('users')->where('id', $id)->whereNull('exclusive_tag_id')->update(['exclusive_tag_id' => $tagId, 'exclusive_tag_name' => $tagName]);
            // Orders already carrying the tag never pull a lead (none should yet: the tags are new).
            DB::table('pancake_orders')->whereJsonContains('tags', $tagId)->select(['id', 'pancake_order_id'])->orderBy('id')
                ->chunk(1000, fn ($orders) => DB::table('exclusive_old_tags')->insertOrIgnore($orders->map(fn (object $order) => [
                    'pancake_order_id' => $order->pancake_order_id, 'created_at' => $now, 'updated_at' => $now,
                ])->all()));
        }

        // SHEI is left out for now.
        DB::table('exclusive_fsa_accounts')->where('seller_name', 'SHEI')->delete();
        $taken = DB::table('exclusive_fsa_accounts')->pluck('user_id', 'seller_name')->all();
        foreach (self::FSD_ACCOUNTS as $name => $accounts) {
            $id = $idOf($name);
            if ($id === null) {
                continue;
            }
            // One account, one CRA: an account already another CRA's stays there.
            $rows = collect($accounts)->reject(fn (string $seller) => isset($taken[$seller]) && $taken[$seller] !== $id)
                ->map(fn (string $seller) => ['user_id' => $id, 'seller_name' => $seller, 'set_by' => null, 'created_at' => $now, 'updated_at' => $now])
                ->values()->all();
            DB::table('exclusive_fsa_accounts')->insertOrIgnore($rows);
        }

        // The real day the move starts, as its lead day (the tracker's columns hold lead days).
        $realStart = CarbonImmutable::parse(self::MOVE_FROM)->max(WorkingDate::realToday());
        $leadStart = WorkingDate::leadDayFor($realStart)->toDateString();
        foreach (['July Ann', 'Regina', 'Lhea'] as $name) {
            $id = $idOf($name);
            $cra = $id ? $cras->firstWhere('id', $id) : null;
            if ($cra === null || ($cra->exclusive_from !== null && $cra->exclusive_until === null)) {
                continue;
            }
            if ($cra->exclusive_from !== null) {
                // An ended stint is kept as it was.
                DB::table('exclusive_periods')->insert(['user_id' => $id, 'starts_on' => $cra->exclusive_from, 'ends_on' => $cra->exclusive_until, 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('users')->where('id', $id)->update(['exclusive_from' => $leadStart, 'exclusive_until' => null]);
        }
    }

    /**
     * Left in place: undo the moves in Settings, so the days worked since stay as they were.
     */
    public function down(): void {}
};
