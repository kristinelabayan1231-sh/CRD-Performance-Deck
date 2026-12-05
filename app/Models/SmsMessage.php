<?php

namespace App\Models;

use App\Services\TextedLeads;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A follow-up text a CRA typed and sent by hand from SMS Reminders. It goes out from the customer's CRA's phone
 * (phone_user_id), so replies come back to them; sent_by is who pressed Send (the CRA or a supervisor).
 */
#[Fillable(['restock_reminder_id', 'phone_user_id', 'sent_by', 'phone_number', 'body', 'sent_at', 'is_ai'])]
class SmsMessage extends Model
{
    /**
     * Saved only once the text went out: it caters the customer's leads on the day's exclusive list (TextedLeads).
     */
    protected static function booted(): void
    {
        static::created(fn (SmsMessage $message) => app(TextedLeads::class)->markCatered((string) $message->phone_number));
    }

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'is_ai' => 'boolean',
        ];
    }

    public function reminder(): BelongsTo
    {
        return $this->belongsTo(RestockReminder::class, 'restock_reminder_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
