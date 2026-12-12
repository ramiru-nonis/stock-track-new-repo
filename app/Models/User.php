<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** Days a staff invitation link stays valid. */
    public const INVITATION_VALID_DAYS = 7;

    use HasApiTokens;
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory;
    use HasProfilePhoto;
    use Notifiable;
    use TwoFactorAuthenticatable;
    use SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'is_active',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'invitation_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'profile_photo_url',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'invitation_expires_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    /**
     * API tokens must not outlive the reason they were trusted: when an account is
     * deactivated, deleted, changes role, or its password changes (e.g. after a reset
     * because the password leaked), every token it holds is revoked. Done here, in one place, so the
     * staff screen, the API and password reset all behave the same.
     */
    protected static function booted(): void
    {
        static::saved(function (User $user) {
            if ($user->wasChanged(['password', 'role']) || ($user->wasChanged('is_active') && ! $user->is_active)) {
                $user->tokens()->delete();
            }
        });

        static::deleted(fn (User $user) => $user->tokens()->delete());
    }

    public function isOwner(): bool
    {
        return $this->role === 'owner';
    }

    /**
     * Generate a fresh single-use activation token, store only its hash, and
     * return the plain token (to be put in the invitation e-mail).
     */
    public function issueInvitationToken(): string
    {
        $plain = $this->fillInvitationToken();
        $this->save();

        return $plain;
    }

    /**
     * Same as issueInvitationToken() but does not save, so a brand-new user can
     * be inserted together with its token in one atomic write.
     */
    public function fillInvitationToken(): string
    {
        $plain = Str::random(64);

        $this->forceFill([
            'invitation_token' => hash('sha256', $plain),
            'invitation_expires_at' => now()->addDays(self::INVITATION_VALID_DAYS),
        ]);

        return $plain;
    }

    public function hasPendingInvitation(): bool
    {
        return $this->invitation_token !== null;
    }

    public static function findByInvitationToken(string $plain): ?self
    {
        return static::where('invitation_token', hash('sha256', $plain))
            ->where('invitation_expires_at', '>', now())
            ->where('is_active', true)
            ->first();
    }

    public function isStaff(): bool
    {
        return $this->role === 'staff';
    }

    // --- Relationships ----------------------------------------------------------------

    /** One-to-Many: the stock movements this person recorded. */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /** "Has one of many": the most recent movement this person recorded. */
    public function latestMovement(): HasOne
    {
        return $this->hasOne(StockMovement::class)->latestOfMany();
    }

    /**
     * Many-to-Many through the ledger: every product this person has ever moved.
     * `stock_movements` is the pivot table, so no extra table is needed. A product appears
     * once however many times it was moved.
     */
    public function handledProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'stock_movements')->distinct();
    }

    // --- Accessors & mutators -----------------------------------------------------------

    protected function name(): Attribute
    {
        return Attribute::set(fn (string $value) => trim($value));
    }

    /** E-mails are stored lower-case and trimmed, so "Ann@Shop.com " and "ann@shop.com" are one account. */
    protected function email(): Attribute
    {
        return Attribute::set(fn (string $value) => strtolower(trim($value)));
    }

    /** "Store Assistant" -> "SA" */
    protected function initials(): Attribute
    {
        return Attribute::get(fn () => Str::of($this->name)
            ->explode(' ')
            ->filter()
            ->take(2)
            ->map(fn (string $part) => Str::upper(Str::substr($part, 0, 1)))
            ->implode(''));
    }

    protected function roleLabel(): Attribute
    {
        return Attribute::get(fn () => ucfirst((string) $this->role));
    }

    // --- Scopes -------------------------------------------------------------------------

    public function scopeOwners(Builder $query): Builder
    {
        return $query->where('role', 'owner');
    }

    public function scopeStaff(Builder $query): Builder
    {
        return $query->where('role', 'staff');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** Invited but has not set a password yet. */
    public function scopePendingInvitation(Builder $query): Builder
    {
        return $query->whereNotNull('invitation_token');
    }

    public function scopeAlphabetical(Builder $query): Builder
    {
        return $query->orderBy('name');
    }

    public function scopeSearch(Builder $query, mixed $term): Builder
    {
        if (Search::clean($term) === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($term) {
            Search::whereLike($q, 'name', $term);
            Search::orWhereLike($q, 'email', $term);
        });
    }
}
