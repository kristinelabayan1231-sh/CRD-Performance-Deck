<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Why a customer said they won't order (now), as the AI follow-up agent read it, or as their CRA marked it after a YES
 * that came to nothing on the call (source CALL): a category for counting and their own words. Kept for analytics;
 * one row per answer.
 */
#[Fillable(['phone_key', 'user_id', 'product_id', 'sms_reply_id', 'category', 'reason', 'source'])]
class SmsDeclineReason extends Model
{
    /** Category => label. */
    public const CATEGORIES = [
        'has_stock' => 'Still has stock',
        'later' => 'Will order later',
        'price' => 'Price / no budget',
        'no_results' => "Didn't see results",
        'side_effect' => 'Side effect / health',
        'switched' => 'Switched product',
        'not_needed' => "Doesn't need it any more",
        'changed_mind' => 'Changed their mind',
        'bought_elsewhere' => 'Bought elsewhere',
        'already_ordered' => 'Already ordered',
        'opted_out' => 'Opted out',
        'wrong_number' => 'Wrong number',
        'no_answer' => 'Gave no reason',
        'other' => 'Other',
    ];

    /** source of a reason the CRA marked after a YES (Ready to order → Not interested). */
    public const CALL = 'call';

    public function cra(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function reply(): BelongsTo
    {
        return $this->belongsTo(SmsReply::class, 'sms_reply_id');
    }

    public function label(): string
    {
        return self::CATEGORIES[$this->category] ?? 'Other';
    }
}
