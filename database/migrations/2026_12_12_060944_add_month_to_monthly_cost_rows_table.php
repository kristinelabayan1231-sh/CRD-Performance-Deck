<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The first month CRD - MC is kept for. */
    private const FIRST_MONTH = '2026-01';

    /**
     * CRD - MC per month: each row belongs to a month (Y-m). The rows as they are now become every month's from January
     * 2026 to this month, so no month's figures move. A row deleted in a month stays in that month (deleted from that day)
     * and is left out of the months after. Staff cards' typed amounts follow their month's copy of the row.
     */
    public function up(): void
    {
        Schema::table('monthly_cost_rows', function (Blueprint $table) {
            $table->string('month', 7)->nullable()->after('id')->index();
        });

        $timezone = config('segmentation.timezone');
        $current = CarbonImmutable::now($timezone)->format('Y-m');
        $months = [];
        for ($month = CarbonImmutable::parse(self::FIRST_MONTH.'-01'); $month->format('Y-m') <= $current; $month = $month->addMonth()) {
            $months[] = $month->format('Y-m');
        }

        // Row id => month => that month's copy of the row.
        $copies = [];

        DB::transaction(function () use ($months, $timezone, &$copies): void {
            foreach (DB::table('monthly_cost_rows')->orderBy('id')->get() as $row) {
                $deletedIn = $row->deleted_at === null ? null
                    : CarbonImmutable::parse($row->deleted_at, config('app.timezone'))->timezone($timezone)->format('Y-m');

                foreach ($months as $index => $month) {
                    if ($deletedIn !== null && $deletedIn < $month && $index > 0) {
                        break;
                    }
                    $deletedAt = $deletedIn !== null && $deletedIn <= $month ? $row->deleted_at : null;

                    if ($index === 0) {
                        DB::table('monthly_cost_rows')->where('id', $row->id)->update(['month' => $month, 'deleted_at' => $deletedAt]);
                        $copies[$row->id][$month] = $row->id;

                        continue;
                    }

                    $copy = collect((array) $row)->except('id')->merge(['month' => $month, 'deleted_at' => $deletedAt])->all();
                    $copies[$row->id][$month] = DB::table('monthly_cost_rows')->insertGetId($copy);
                }
            }

            foreach (DB::table('actual_income_inputs')->whereNotNull('monthly_cost_row_id')->get(['id', 'month', 'monthly_cost_row_id']) as $input) {
                $copy = $copies[$input->monthly_cost_row_id][CarbonImmutable::parse($input->month)->format('Y-m')] ?? null;
                if ($copy !== null) {
                    DB::table('actual_income_inputs')->where('id', $input->id)->update(['monthly_cost_row_id' => $copy]);
                }
            }
        });
    }

    public function down(): void
    {
        DB::table('monthly_cost_rows')->where('month', '!=', self::FIRST_MONTH)->delete();

        Schema::table('monthly_cost_rows', function (Blueprint $table) {
            $table->dropIndex(['month']);
            $table->dropColumn('month');
        });
    }
};
