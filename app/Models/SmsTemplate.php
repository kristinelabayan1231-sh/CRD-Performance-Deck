<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A CRA's own text for a product and/or customer type (blank = any); one CRA's templates never change another's. A
 * reminder template is sent automatically for its CRA's customers: a customer gets the most specific active one of
 * their CRA's that fits (product + type, then product, then type, then any; RestockReminders::templateFor), else the
 * built-in default. A follow-up template is used the same way for their follow-up texts (sms_reminders.follow_up_body
 * when none fits), and the CRA can pick one when scheduling a follow-up. Every active template can be picked for a text
 * typed by hand (the Text button, Conversations). A first-time template goes instead of the reminder to a first-time
 * buyer or a customer who ran out 30+ days ago. {promos} lists the CRA's promos in effect for the product: the ones
 * ticked (promo_ids), or all when none are ticked.
 */
#[Fillable(['user_id', 'name', 'purpose', 'product_id', 'customer_type', 'body', 'is_active', 'updated_by', 'promo_ids'])]
class SmsTemplate extends Model
{
    public const REMINDER = 'reminder';

    public const FOLLOW_UP = 'follow_up';

    /** The first text, with promos, for first-time buyers and lapsed customers (in place of the restock reminder). */
    public const FIRST_TIME = 'first_time';

    /** The text on a reserved customer's process day, asking them to reply YES (in place of a follow-up). */
    public const RESERVE = 'reserve';

    /** Purpose => label. */
    public const PURPOSES = [
        self::REMINDER => 'Restock reminder (sent automatically)',
        self::FIRST_TIME => 'First text with promos (first-time buyers and customers who ran out 30+ days ago)',
        self::FOLLOW_UP => 'Follow-up (sent automatically on day 3, 7 and 14, and in the Text button)',
        self::RESERVE => 'Reserve (sent on the day a reserved customer\'s order is to be processed)',
    ];

    protected $attributes = [
        'purpose' => self::REMINDER,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'promo_ids' => 'array',
        ];
    }

    /** The CRA whose template this is. */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function customerTypeLabel(): string
    {
        return config('sms_reminders.customer_types')[$this->customer_type] ?? 'Any customer';
    }

    public function isFollowUp(): bool
    {
        return $this->purpose === self::FOLLOW_UP;
    }

    /** Whether the text lists promos ({promos}): it's only used while one of them is in effect. */
    public function hasPromos(): bool
    {
        return str_contains($this->body, '{promos}');
    }
}
