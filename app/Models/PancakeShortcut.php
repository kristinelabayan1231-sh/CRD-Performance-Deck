<?php

namespace App\Models;

use Database\Factories\PancakeShortcutFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Pancake Chats "/" shortcut: typing /keyword in a reply box puts in its text. user_id null = Team (supervisors
 * edit), otherwise the person's own; their own wins over a Team one with the same keyword.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $keyword
 * @property string $text
 */
class PancakeShortcut extends Model
{
    /** @use HasFactory<PancakeShortcutFactory> */
    use HasFactory;

    /** Keywords are lower case letters, numbers, - and _, up to 40. */
    public const KEYWORD_PATTERN = '/^[a-z0-9_-]{1,40}$/';

    protected $fillable = ['user_id', 'keyword', 'text', 'updated_by', 'ai_allowed', 'ai_when'];

    protected function casts(): array
    {
        return ['ai_allowed' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function isTeam(): bool
    {
        return $this->user_id === null;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeTeam(Builder $query): Builder
    {
        return $query->whereNull('user_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOwnedBy(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id);
    }

    /** Lower case, no leading "/", no spaces: "/AAA " → "aaa". */
    public static function normalizeKeyword(string $keyword): string
    {
        return mb_strtolower(ltrim(trim($keyword), '/'));
    }

    /**
     * The shortcuts one person can use, by keyword: their own plus the Team's, their own winning.
     *
     * @return list<array{keyword: string, text: string, mine: bool}>
     */
    public static function usableBy(User $user): array
    {
        return self::query()
            ->where(fn (Builder $query) => $query->whereNull('user_id')->orWhere('user_id', $user->id))
            ->orderBy('keyword')
            ->get(['user_id', 'keyword', 'text'])
            ->sortBy(fn (self $shortcut) => $shortcut->user_id === null ? 1 : 0)
            ->unique('keyword')
            ->sortBy('keyword')
            ->map(fn (self $shortcut) => ['keyword' => $shortcut->keyword, 'text' => $shortcut->text, 'mine' => $shortcut->user_id !== null])
            ->values()
            ->all();
    }
}
