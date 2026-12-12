<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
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

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}
