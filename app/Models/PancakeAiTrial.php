<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\PancakeAiTrialFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A page's AI trial in Pancake Chats: day 1 is starts_on, it runs `days` days. Turning the AI off (by hand, a
 * Facebook warning in the daily checks, or complaints reaching the limit) stops the trial and sets the page's AI
 * mode to off.
 *
 * @property int $id
 * @property string $page_id
 * @property CarbonImmutable $starts_on
 * @property int $days
 * @property int $complaint_limit
 * @property Carbon|null $stopped_at
 * @property string|null $stop_reason
 */
class PancakeAiTrial extends Model
{
    /** @use HasFactory<PancakeAiTrialFactory> */
    use HasFactory;

    protected $fillable = ['page_id', 'starts_on', 'days', 'complaint_limit', 'started_by', 'stopped_at', 'stopped_by', 'stop_reason'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'stopped_at' => 'datetime',
        ];
    }

    public function page(): BelongsTo
    {
        return $this->belongsTo(PancakePage::class, 'page_id', 'page_id');
    }

    public function stopper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stopped_by');
    }

    public function checks(): HasMany
    {
        return $this->hasMany(PancakeAiTrialCheck::class);
    }

    public function endsOn(): CarbonImmutable
    {
        return $this->starts_on->addDays($this->days - 1);
    }

    /** 1 on the start day; 0 before it. */
    public function dayOn(CarbonImmutable $day): int
    {
        return $day->lt($this->starts_on) ? 0 : (int) $this->starts_on->diffInDays($day->startOfDay()) + 1;
    }

    /** running, not_started, ended or stopped. */
    public function statusOn(CarbonImmutable $day): string
    {
        return match (true) {
            $this->stopped_at !== null => 'stopped',
            $day->lt($this->starts_on) => 'not_started',
            $day->gt($this->endsOn()) => 'ended',
            default => 'running',
        };
    }

    /** Stops the trial and turns the page's AI off. */
    public function turnOff(?User $by, string $reason): void
    {
        if ($this->stopped_at !== null) {
            return;
        }

        $this->update(['stopped_at' => now(), 'stopped_by' => $by?->id, 'stop_reason' => $reason]);
        PancakePage::where('page_id', $this->page_id)->update(['ai_mode' => PancakePage::AI_OFF]);
    }
}
