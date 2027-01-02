<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One day's checks of an AI trial, ticked by a supervisor. results: item key → {ok: bool, note: string|null}.
 *
 * @property array<string, array{ok: bool, note: string|null}> $results
 * @property int $complaints
 */
class PancakeAiTrialCheck extends Model
{
    /** Daily check items: key → label. A problem with a Facebook one turns the AI off. */
    public const ITEMS = [
        'page_support' => 'No warnings in the Page Support Inbox',
        'page_quality' => 'Page quality: no warnings',
        'messenger_hybrid' => 'Messenger setting is Hybrid',
        'tinytask' => 'TinyTask ran',
        'send_errors' => 'No repeating send errors',
    ];

    /** Items that are Facebook warnings: any one stops the AI. */
    public const FACEBOOK_ITEMS = ['page_support', 'page_quality'];

    protected $fillable = ['pancake_ai_trial_id', 'checked_on', 'results', 'complaints', 'checked_by'];

    protected function casts(): array
    {
        return [
            'checked_on' => 'immutable_date',
            'results' => 'array',
        ];
    }

    public function trial(): BelongsTo
    {
        return $this->belongsTo(PancakeAiTrial::class, 'pancake_ai_trial_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    public function facebookWarnings(): int
    {
        return collect(self::FACEBOOK_ITEMS)->filter(fn (string $key) => ($this->results[$key]['ok'] ?? true) === false)->count();
    }
}
