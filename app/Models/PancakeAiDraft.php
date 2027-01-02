<?php

namespace App\Models;

use Database\Factories\PancakeAiDraftFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the Pancake Chats AI would do (or did) with a customer message, reviewed Right or Wrong in Trial → Review
 * drafts. Nothing creates these until the AI agent is connected.
 *
 * @property string $action
 * @property string|null $mark
 */
class PancakeAiDraft extends Model
{
    /** @use HasFactory<PancakeAiDraftFactory> */
    use HasFactory;

    public const REPLY = 'reply';

    public const HAND_OVER = 'hand_over';

    public const NO_REPLY = 'no_reply';

    public const ORDER = 'order';

    public const RIGHT = 'right';

    public const WRONG = 'wrong';

    /** Why a draft was wrong. */
    public const WRONG_REASONS = ['Wrong shortcut', 'Wrong blanks filled in', 'Should hand to the CRA', 'Should not reply at all', 'Wrong price or product', 'Other'];

    protected $fillable = ['page_id', 'pancake_inbox_chat_id', 'customer_name', 'customer_message', 'action', 'shortcut', 'draft', 'sent',
        'mark', 'reason', 'should_have', 'note', 'marked_by', 'marked_at'];

    protected function casts(): array
    {
        return [
            'sent' => 'boolean',
            'marked_at' => 'datetime',
        ];
    }

    public function marker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marked_by');
    }

    /** What the AI would do, in words, when it sends no text. */
    public function actionLabel(): ?string
    {
        return match ($this->action) {
            self::HAND_OVER => 'No text. Hands the chat to the CRA.',
            self::NO_REPLY => 'No text. Leaves the chat for the CRA.',
            default => null,
        };
    }
}
