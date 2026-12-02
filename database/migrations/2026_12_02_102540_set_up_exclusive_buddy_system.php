<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each CRA's main buddy (Pancake seller name), from the supervisor's list of Dec 2, 2026.
     *
     * @var array<string, string>
     */
    private const MAIN_BUDDIES = [
        'Joanna Rose' => 'KIM GAN',
        'Regina' => 'ALDEN DIMAYUGA2',
        'July Ann' => 'RONATO RUSSELL',
        'Lhea' => 'CLARICE DALONDONAN',
    ];

    /**
     * Buddy accounts with no leads, taken off every CRA (supervisor's list of Dec 2, 2026): Queencess, Dexter, Husse,
     * Jhon Calixtro, Marsha, Ejay, Mhavie Yari, Ombrosa Mhavie, SH Pio, Jericho Balacano, James Christian, Bryan Insigne,
     * Kimberly Ramos, Aly Abad, Alliah, Borrico, April Milan and Brie del Prado (each with their old accounts). Tura has
     * no Pancake account.
     *
     * @var list<string>
     */
    private const NO_LEADS = [
        'QUEENCESS RECTO', 'DEXTER LLOYD GENIZA', 'HUSSE LUZ', 'JHON CALIXTRO', 'ARNECILLA MARSHA ANGELA JOY',
        'E JAY FACUN', 'MHAVIE YARI', 'OMBROSA MHAVIE', 'SH PIO',
        'JERICHO BALACANO', 'JERICHO PATALINGHUG BALACANO', 'JAMES CHRISTIAN', 'SIGREST JAMES CHRISTIAN', 'BRYAN INSIGNE', 'KIMBERLY RAMOS',
        'ABAD SH ALY', 'ALIAH MAE DARANG', 'JOHN MICHAEL BORRICO', 'APRIL MILAN', 'BRIE DLPRD', 'BRIE DEL PRADO',
    ];

    /**
     * The buddy system: new and never-handled leads come from each CRA's buddy accounts (the FSD accounts in Settings),
     * one of them marked as the CRA's main buddy. Accounts with no leads are taken off. A CRA is matched by display name,
     * and only when exactly one active CRA has it.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('exclusive_fsa_accounts', 'is_main')) {
            Schema::table('exclusive_fsa_accounts', function (Blueprint $table) {
                $table->boolean('is_main')->default(false)->after('seller_name');
            });
        }

        DB::table('exclusive_fsa_accounts')->whereIn('seller_name', self::NO_LEADS)->delete();

        $craRole = DB::table('roles')->where('slug', 'cra')->value('id');
        $cras = DB::table('users')->where('role_id', $craRole)->where('is_active', true)->get(['id', 'display_name']);
        $now = now();

        foreach (self::MAIN_BUDDIES as $name => $seller) {
            $matches = $cras->filter(fn (object $cra) => mb_strtolower(trim((string) $cra->display_name)) === mb_strtolower($name));
            if ($matches->count() !== 1) {
                Log::warning('Buddy system set-up: CRA not matched', ['name' => $name, 'matches' => $matches->count()]);

                continue;
            }
            $id = (int) $matches->first()->id;

            // One account, one CRA: an account already another CRA's stays there.
            if (DB::table('exclusive_fsa_accounts')->where('seller_name', $seller)->where('user_id', '!=', $id)->exists()) {
                Log::warning('Buddy system set-up: main buddy is another CRA\'s', ['name' => $name, 'seller' => $seller]);

                continue;
            }

            DB::table('exclusive_fsa_accounts')->insertOrIgnore(['user_id' => $id, 'seller_name' => $seller, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('exclusive_fsa_accounts')->where('user_id', $id)->update(['is_main' => false]);
            DB::table('exclusive_fsa_accounts')->where('user_id', $id)->where('seller_name', $seller)->update(['is_main' => true, 'updated_at' => $now]);
        }
    }

    /**
     * Drops the main-buddy mark; removed accounts can be added back in Settings.
     */
    public function down(): void
    {
        if (Schema::hasColumn('exclusive_fsa_accounts', 'is_main')) {
            Schema::table('exclusive_fsa_accounts', function (Blueprint $table) {
                $table->dropColumn('is_main');
            });
        }
    }
};
