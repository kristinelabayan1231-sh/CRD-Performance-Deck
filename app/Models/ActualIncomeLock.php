<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A locked Actual Income month: cards holds the copy of the month's cards saved when it was locked
 * (ActualIncome::snapshot), which the page shows from then on.
 */
#[Fillable(['month', 'cards', 'locked_by'])]
class ActualIncomeLock extends Model
{
    protected function casts(): array
    {
        return ['month' => 'immutable_date', 'cards' => 'array'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }
}
