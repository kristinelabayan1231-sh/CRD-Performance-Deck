<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['name', 'display_name', 'sms_name', 'cra_order', 'pancake_name', 'sells_as_cra_from', 'exclusive_from', 'exclusive_until', 'exclusive_tag_id', 'exclusive_tag_name', 'daily_sales_goal', 'show_product_qty', 'email', 'password', 'google_id', 'avatar', 'role_id', 'is_active', 'deactivated_at', 'granted_by', 'last_login_at', 'sms_ai_enabled', 'sms_ai_on_at', 'shift_start', 'shift_end', 'alert_settings'])]
#[Hidden(['password', 'remember_token', 'recording_token', 'call_webhook_url'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'exclusive_from' => 'immutable_date',
            'sells_as_cra_from' => 'immutable_date',
            'exclusive_until' => 'immutable_date',
            'recording_token_created_at' => 'datetime',
            'call_webhook_url' => 'encrypted',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'deactivated_at' => 'datetime',
            'show_product_qty' => 'boolean',
            'sms_ai_enabled' => 'boolean',
            'alert_settings' => 'array',
            'sms_ai_on_at' => 'datetime',
            'sms_auto_send' => 'boolean',
            'sms_schedule' => 'array',
            'sms_confirmed_at' => 'datetime',
            'sms_marked_ready_by' => 'integer',
            'sms_paused_until' => 'date',
            'daily_sales_goal' => 'decimal:2',
        ];
    }

    /**
     * Keep when the user was disabled (cleared when enabled again), so earlier days still count them.
     */
    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if ($user->isDirty('is_active')) {
                $user->deactivated_at = $user->is_active ? null : ($user->deactivated_at ?? now());
            }
        });
    }

    /**
     * Active on $day: enabled now, or disabled after that day. The day they're disabled on and the days after don't
     * count them.
     */
    public function wasActiveOn(CarbonImmutable $day): bool
    {
        return $this->is_active
            || ($this->deactivated_at !== null
                && $this->deactivated_at->copy()->timezone(config('segmentation.timezone'))->toDateString() > $day->toDateString());
    }

    /**
     * Whether this is a supervisor (any role but CRA) with a "Sells as CRA from" day: their Daily I.S. card has sales and Product Cost only.
     */
    public function sellsAsCra(): bool
    {
        return $this->sells_as_cra_from !== null && $this->role?->slug !== Role::CRA;
    }

    /**
     * A supervisor (any role but CRA) who also sells, counted as a CRA in the sales figures on $day: from their
     * "Sells as CRA from" day (User Access) on, while active. They get no leads.
     */
    public function sellsAsCraOn(CarbonImmutable $day): bool
    {
        return $this->sells_as_cra_from !== null
            && $this->sells_as_cra_from->toDateString() <= $day->toDateString()
            && $this->wasActiveOn($day);
    }

    /**
     * Google-only accounts have no password; Laravel ignores the "remember me"
     * cookie unless this is a string, so those users would be signed out.
     */
    public function getAuthPassword(): string
    {
        return $this->password ?? '';
    }

    /**
     * Every CRA's earlier stints on the Exclusive Lead Tracker (a handful of rows), read at most once a minute for all of
     * them: isExclusiveOn() runs per lead in some loops.
     *
     * @var array{at: int, stints: array<int, list<array{0: string, 1: string}>>}|null
     */
    private static ?array $pastExclusiveStints = null;

    /**
     * On the Exclusive Lead Tracker on lead day $day, not the Segmentation Tracker (Settings, ExclusiveLeads): inside the
     * current or planned stint (exclusive_from, exclusive_until), or inside an earlier one (ExclusivePeriod).
     */
    public function isExclusiveOn(CarbonImmutable $day): bool
    {
        $date = $day->toDateString();

        foreach ($this->exclusiveStints() as [$from, $until]) {
            if ($from <= $date && ($until === null || $date <= $until)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every stint on the Exclusive Lead Tracker, earliest first, as lead-day strings [from, until or null].
     *
     * @return list<array{0: string, 1: ?string}>
     */
    public function exclusiveStints(): array
    {
        if (self::$pastExclusiveStints === null || self::$pastExclusiveStints['at'] < time() - 60) {
            $stints = [];
            foreach (ExclusivePeriod::orderBy('starts_on')->get(['user_id', 'starts_on', 'ends_on']) as $period) {
                $stints[$period->user_id][] = [$period->starts_on->toDateString(), $period->ends_on->toDateString()];
            }
            self::$pastExclusiveStints = ['at' => time(), 'stints' => $stints];
        }

        $current = $this->exclusive_from !== null ? [[$this->exclusive_from->toDateString(), $this->exclusive_until?->toDateString()]] : [];

        return [...(self::$pastExclusiveStints['stints'][$this->id] ?? []), ...$current];
    }

    /**
     * Every CRA who ever had a stint on the Exclusive Lead Tracker (current, planned or earlier), with their stints.
     *
     * @return array<int, list<array{0: string, 1: ?string}>> CRA id => stints
     */
    public static function exclusiveStintsByCra(): array
    {
        return self::query()->whereNotNull('exclusive_from')->orWhereIn('id', ExclusivePeriod::select('user_id'))
            ->get(['id', 'exclusive_from', 'exclusive_until'])
            ->mapWithKeys(fn (User $cra) => [$cra->id => $cra->exclusiveStints()])->all();
    }

    /**
     * Forget the earlier stints read, after a move changed them.
     */
    public static function refreshExclusiveStints(): void
    {
        self::$pastExclusiveStints = null;
    }

    /**
     * On the Exclusive Lead Tracker today or from a planned day on: their current stint hasn't ended.
     */
    public function isOnExclusiveTracker(?CarbonImmutable $today = null): bool
    {
        $today ??= Lead::today();

        return $this->exclusive_from !== null && ($this->exclusive_until === null || $this->exclusive_until->toDateString() >= $today->toDateString());
    }

    /**
     * CRAs on the Exclusive Lead Tracker on lead day $day.
     */
    public function scopeExclusiveOn(Builder $query, CarbonImmutable $day): void
    {
        $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->whereNotNull('exclusive_from')->whereDate('exclusive_from', '<=', $day)
                ->where(fn (Builder $q) => $q->whereNull('exclusive_until')->orWhereDate('exclusive_until', '>=', $day)))
            ->orWhereIn('id', ExclusivePeriod::whereDate('starts_on', '<=', $day)->whereDate('ends_on', '>=', $day)->select('user_id')));
    }

    /**
     * CRAs on the Exclusive Lead Tracker today or from a planned day on (isOnExclusiveTracker()).
     */
    public function scopeOnExclusiveTracker(Builder $query, ?CarbonImmutable $today = null): void
    {
        $today ??= Lead::today();

        $query->whereNotNull('exclusive_from')
            ->where(fn (Builder $q) => $q->whereNull('exclusive_until')->orWhereDate('exclusive_until', '>=', $today));
    }

    /**
     * The POS order tag that goes with this CRA's exclusive leads (Settings), or null when none is set.
     *
     * @return array{id: int, name: string}|null
     */
    public function exclusiveTag(): ?array
    {
        return $this->exclusive_tag_id ? ['id' => (int) $this->exclusive_tag_id, 'name' => (string) ($this->exclusive_tag_name ?: "Tag #{$this->exclusive_tag_id}")] : null;
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * Settings → Niche: the only products whose leads this CRA gets (none = every product).
     */
    public function niche(): BelongsTo
    {
        return $this->belongsTo(Niche::class);
    }

    public function callRecordings(): HasMany
    {
        return $this->hasMany(CallRecording::class);
    }

    /**
     * Their own spiels (Settings → My Spiels), in their order.
     */
    public function spiels(): HasMany
    {
        return $this->hasMany(Spiel::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The user who granted this account access.
     */
    public function grantedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'granted_by');
    }

    public function isSuperAdmin(): bool
    {
        return (bool) $this->role?->isSuperAdmin();
    }

    /**
     * Whether they may open Conversations → Simulation (a made-up chat with the AI follow-up agent): roles given
     * sms_ai.simulate (super admins have every permission).
     */
    public function canSimulateAi(): bool
    {
        return $this->hasPermission('sms_ai.simulate');
    }

    public function hasPermission(string $permission): bool
    {
        return (bool) $this->role?->allows($permission);
    }

    /**
     * The configured default super admin, which can never lose access.
     */
    public function isOwner(): bool
    {
        return strtolower($this->email) === config('access.super_admin_email');
    }

    public function roleLabel(): string
    {
        return $this->role?->name ?? 'No role';
    }

    /**
     * The name shown across the site: the display name set in User Access,
     * then the Google account name, then the email.
     */
    public function displayName(): string
    {
        return $this->display_name ?: ($this->name ?: $this->email);
    }

    /**
     * Whether the CRA's phone is paused for texts today: it sends again on sms_paused_until (Manila), by itself.
     */
    public function smsPaused(): bool
    {
        return $this->sms_paused_until !== null && $this->sms_paused_until->toDateString() > WorkingDate::realToday()->toDateString();
    }

    /**
     * CRAs whose phones aren't paused for texts today (smsPaused).
     */
    public function scopeSmsNotPaused(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('sms_paused_until')->orWhereDate('sms_paused_until', '<=', WorkingDate::realToday()->toDateString()));
    }

    /**
     * The name a CRA goes by in her SMS texts ({cra_name}): the code name she set herself, else her display name.
     */
    public function smsName(): string
    {
        return $this->sms_name ?: $this->displayName();
    }

    /**
     * The order every module lists CRAs in (users.cra_order: Regina, July Ann, Joanna Rose, Lhea, Rose-An);
     * anyone without one comes after, oldest account first.
     */
    public function scopeInCraOrder(Builder $query): void
    {
        $query->orderByRaw('cra_order is null')->orderBy('cra_order')->orderBy('id');
    }

    /**
     * The same order as scopeInCraOrder(), for sorting a collection.
     *
     * @return array{int, int}
     */
    public function craSortKey(): array
    {
        return [$this->cra_order ?? PHP_INT_MAX, $this->id];
    }

    /**
     * A new call recording upload token for this CRA's phone, replacing any earlier one. Only its hash is kept,
     * so the token is shown once.
     */
    public function issueRecordingToken(): string
    {
        $token = Str::random(48);
        $this->forceFill(['recording_token' => hash('sha256', $token), 'recording_token_created_at' => now()])->save();

        return $token;
    }

    public static function findByRecordingToken(?string $token): ?self
    {
        return $token ? static::where('recording_token', hash('sha256', $token))->where('is_active', true)->first() : null;
    }

    /**
     * The CRA who shares this CRA's phone for part of the day (Settings → Call Recordings).
     */
    public function sharedPhoneCra(): BelongsTo
    {
        return $this->belongsTo(self::class, 'shared_phone_cra_id');
    }

    /**
     * Whose call this is when this CRA's phone uploads it: the CRA sharing the phone during their hours
     * (from included, until not), else this CRA.
     */
    public function phoneCraAt(CarbonImmutable $calledAt): self
    {
        $time = $calledAt->timezone(config('segmentation.timezone'))->format('H:i');
        $sharer = $this->sharedPhoneCra;

        return $sharer && $time >= $this->shared_phone_from && $time < $this->shared_phone_until ? $sharer : $this;
    }

    public function initials(): string
    {
        $parts = preg_split('/[\s@._-]+/', $this->displayName(), -1, PREG_SPLIT_NO_EMPTY);

        return strtoupper(substr($parts[0] ?? '?', 0, 1).substr($parts[1] ?? '', 0, 1));
    }
}
