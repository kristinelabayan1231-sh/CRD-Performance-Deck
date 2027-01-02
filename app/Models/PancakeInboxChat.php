<?php

namespace App\Models;

use Database\Factories\PancakeInboxChatFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A Pancake conversation shown in Pancake Chats → Inbox: the customer has a phone number in the chat and a delivered
 * order (PancakeInbox::sync). Only what the list needs is kept; the messages stay in Pancake.
 */
#[Fillable(['page_id', 'conversation_id', 'customer_name', 'phone_key', 'snippet', 'last_message_at', 'last_from_customer', 'seen', 'tags'])]
class PancakeInboxChat extends Model
{
    /** @use HasFactory<PancakeInboxChatFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'last_message_at' => 'immutable_datetime',
            'last_from_customer' => 'boolean',
            'seen' => 'boolean',
            'tags' => 'array',
        ];
    }

    /**
     * @return BelongsTo<PancakePage, $this>
     */
    public function page(): BelongsTo
    {
        return $this->belongsTo(PancakePage::class, 'page_id', 'page_id');
    }

    /**
     * Its place on Ready to Order while it waits there.
     *
     * @return HasOne<PancakeReadyOrder, $this>
     */
    public function openReady(): HasOne
    {
        return $this->hasOne(PancakeReadyOrder::class)->ofMany(['id' => 'max'], fn ($query) => $query->where('status', PancakeReadyOrder::OPEN));
    }

    /**
     * Unread as Pancake shows it: nobody has opened the chat in Pancake since its last message.
     */
    public function isUnread(): bool
    {
        return ! $this->seen;
    }
}
