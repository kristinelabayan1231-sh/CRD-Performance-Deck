<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A Facebook page connected to Pancake, read for chat engagements.
 */
#[Fillable(['name', 'page_id', 'counts_from', 'access_token', 'is_active', 'checked_at', 'check_ok', 'check_message'])]
#[Hidden(['access_token'])]
class PancakePage extends Model
{
    /** Pancake Chats AI agent mode per page: off, drafts (writes replies for review, sends nothing) or live. */
    public const AI_OFF = 'off';

    public const AI_DRAFTS = 'drafts';

    public const AI_LIVE = 'live';

    public const AI_MODES = [self::AI_OFF => 'Off', self::AI_DRAFTS => 'Drafts only', self::AI_LIVE => 'Live'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'is_active' => 'boolean',
            'checked_at' => 'datetime',
            'check_ok' => 'boolean',
            'counts_from' => 'immutable_date',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * The token's last four characters, for showing which token is saved.
     */
    public function maskedToken(): string
    {
        if (blank($this->access_token)) {
            return 'No token';
        }

        return '••••'.substr((string) $this->access_token, -4);
    }
}
