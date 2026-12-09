<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of the AI conversation flow (SmsAiFlowSettings): the draft has no number and isn't published; each publish
 * is numbered 1, 2, 3… and the highest is live.
 *
 * @property array<string, mixed> $settings
 */
#[Fillable(['number', 'settings', 'note', 'user_id', 'published_at'])]
class SmsAiFlowVersion extends Model
{
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'settings' => 'array',
            'published_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
