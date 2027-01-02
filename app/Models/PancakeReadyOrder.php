<?php

namespace App\Models;

use Database\Factories\PancakeReadyOrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pancake Chats → Ready to Order: a chat marked ready to order (by a CRA for now; the AI agent later). It waits while
 * open, and closes when the order is created in Pancake (ordered, with its number), or the customer is taken off:
 * not interested (with the reason) or removed.
 */
#[Fillable(['pancake_inbox_chat_id', 'phone_key', 'marked_by', 'cra_id', 'status', 'reason', 'pancake_order_id', 'closed_by', 'closed_at'])]
class PancakeReadyOrder extends Model
{
    /** @use HasFactory<PancakeReadyOrderFactory> */
    use HasFactory;

    public const OPEN = 'open';

    public const ORDERED = 'ordered';

    public const NOT_INTERESTED = 'not_interested';

    public const REMOVED = 'removed';

    protected function casts(): array
    {
        return [
            'closed_at' => 'immutable_datetime',
        ];
    }

    public function scopeOpen(Builder $query): void
    {
        $query->where('status', self::OPEN);
    }

    /**
     * @return BelongsTo<PancakeInboxChat, $this>
     */
    public function chat(): BelongsTo
    {
        return $this->belongsTo(PancakeInboxChat::class, 'pancake_inbox_chat_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cra(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cra_id');
    }

    /**
     * Take it off Ready to Order.
     */
    public function close(string $status, User $by, ?string $reason = null, ?string $orderId = null): void
    {
        $this->update(['status' => $status, 'reason' => $reason, 'pancake_order_id' => $orderId, 'closed_by' => $by->id, 'closed_at' => now()]);
    }
}
