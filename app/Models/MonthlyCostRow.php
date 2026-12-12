<?php

namespace App\Models;

use App\Support\MonthlyCost;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\MonthlyCostRowFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A position in CRD - MC and its monthly salary, typed in. A row without a name is a vacant position and costs nothing.
 * pay_type is always fixed now; Trainee, Probationary and Regular were daily rate × working days before. user_id = the
 * CRA whose own position this is (Monthly MNI gives that CRA its salary).
 *
 * A row counts from the start until the day it's deleted, and a CRA's own row until the day that CRA is disabled: the
 * day they're removed and the days after leave it out, earlier days keep it (countsOn).
 *
 * CRD - MC is kept per month: each row belongs to a month (Y-m). A month starts as a copy of the month before
 * (ensureMonth: the rows still there and that month's settings), and changing a month changes only that month. A month
 * with no rows of its own (one not started yet) reads the latest month before it (monthFor).
 */
#[Fillable(['month', 'position', 'name', 'user_id', 'pay_type', 'salary', 'sort_order', 'updated_by'])]
class MonthlyCostRow extends Model
{
    /** @use HasFactory<MonthlyCostRowFactory> */
    use HasFactory, SoftDeletes;

    public const FIXED = 'fixed';

    protected function casts(): array
    {
        return [
            'salary' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    public function cra(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * The month whose rows $month uses: its own if it has any, else the latest month before it, else the first month
     * kept. Null when CRD - MC has no rows at all.
     */
    public static function monthFor(string|CarbonInterface $month): ?string
    {
        $month = self::monthKey($month);

        if (self::withTrashed()->where('month', $month)->exists()) {
            return $month;
        }

        return self::withTrashed()->where('month', '<', $month)->max('month')
            ?? self::withTrashed()->min('month');
    }

    /**
     * $month's rows (those of monthFor), deleted ones too, with their CRA, in the page's order.
     *
     * @return Collection<int, MonthlyCostRow>
     */
    public static function ofMonth(string|CarbonInterface $month): Collection
    {
        return self::withTrashed()->with('cra')->where('month', self::monthFor($month))
            ->orderBy('sort_order')->orderBy('id')->get();
    }

    /**
     * Give $month rows of its own, when it has none, by copying the latest month before it: its rows still there and its
     * settings (MonthlyCost::forMonth). Nothing to copy from leaves it as it is.
     */
    public static function ensureMonth(string|CarbonInterface $month): void
    {
        $month = self::monthKey($month);

        if (self::withTrashed()->where('month', $month)->exists()) {
            return;
        }

        Cache::lock('monthly-cost-month:'.$month, 30)->block(10, function () use ($month): void {
            $from = self::withTrashed()->where('month', '<', $month)->max('month');
            if ($from === null || self::withTrashed()->where('month', $month)->exists()) {
                return;
            }

            DB::transaction(function () use ($from, $month): void {
                foreach (self::where('month', $from)->orderBy('sort_order')->orderBy('id')->get() as $row) {
                    $row->replicate()->fill(['month' => $month])->save();
                }
                $prefix = MonthlyCost::monthPrefix($from);
                foreach (Setting::where('key', 'like', $prefix.'%')->get() as $setting) {
                    Setting::updateOrCreate(
                        ['key' => MonthlyCost::monthPrefix($month).substr($setting->key, strlen($prefix))],
                        ['value' => $setting->value, 'updated_by' => $setting->updated_by],
                    );
                }
            });
        });
    }

    /**
     * Every month kept, oldest first.
     *
     * @return list<string>
     */
    public static function months(): array
    {
        return self::withTrashed()->whereNotNull('month')->distinct()->orderBy('month')->pluck('month')->all();
    }

    public static function monthKey(string|CarbonInterface $month): string
    {
        return is_string($month) ? substr($month, 0, 7) : $month->format('Y-m');
    }

    /**
     * The rows that count on $day (default today): its month's rows (ofMonth), deleted ones included up to the day before
     * they were deleted. Pass $rows (the month's rows, deleted ones too, with their CRA) to filter them instead of reading
     * them again.
     *
     * @param  Collection<int, MonthlyCostRow>|null  $rows
     * @return Collection<int, MonthlyCostRow>
     */
    public static function countingOn(?CarbonImmutable $day = null, ?Collection $rows = null): Collection
    {
        $day ??= CarbonImmutable::now(config('segmentation.timezone'));
        $rows ??= self::ofMonth($day);

        return $rows->filter(fn (MonthlyCostRow $row) => $row->countsOn($day))->values();
    }

    /**
     * Counted on $day: not deleted by then, and, for a CRA's own row, that CRA still active that day.
     */
    public function countsOn(CarbonImmutable $day): bool
    {
        if ($this->deleted_at !== null && $this->deleted_at->copy()->timezone(config('segmentation.timezone'))->toDateString() <= $day->toDateString()) {
            return false;
        }

        return $this->cra === null || $this->cra->wasActiveOn($day);
    }

    /**
     * Linked to a CRA who is disabled now: the row stays listed but no longer counts.
     */
    public function isForDisabledCra(): bool
    {
        return $this->cra !== null && ! $this->cra->is_active;
    }

    public function isFilled(): bool
    {
        return trim((string) $this->name) !== '';
    }

    public function monthlySalary(): float
    {
        return $this->isFilled() ? (float) $this->salary : 0.0;
    }
}
