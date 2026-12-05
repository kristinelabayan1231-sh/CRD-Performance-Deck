<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer a CRA took over from the AI agent (Conversations → Take over): the AI no longer answers their replies.
 */
#[Fillable(['phone_key', 'user_id'])]
class SmsAiTakeover extends Model
{
    public static function has(string $phoneKey): bool
    {
        return static::where('phone_key', $phoneKey)->exists();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
