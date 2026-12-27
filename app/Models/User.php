<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Services\Users\AccountLinks;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'photo_settings', 'palette'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    protected static function booted(): void
    {
        // Whatever changes them: the page, a reset link, tidebox:user.
        static::updated(static function (User $user): void {
            if ($user->wasChanged(['password', 'email'])) {
                AccountLinks::forgetResets($user);
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'avatar_image_at' => 'datetime',
            'palette' => 'array',
            'onboarded_at' => 'datetime',
            'first_steps_dismissed_at' => 'datetime',
            'is_admin' => 'boolean',
            'storage_quota' => 'integer',
            'disabled_at' => 'datetime',
            'deleting_at' => 'datetime',
        ];
    }

    /**
     * Whether the account runs the installation (Gate "admin"): storage
     * allocation, backups, server-wide settings. Set by /setup and
     * tidebox:user, never by the account itself.
     */
    public function isAdmin(): bool
    {
        return (bool) $this->is_admin;
    }

    /**
     * Whether an admin disabled the account (Settings > Users): it cannot
     * sign in, and its sessions, device tokens, app passwords and public
     * links stop working until it is enabled again.
     */
    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /** Whether the account's queued deletion is running. */
    public function isBeingDeleted(): bool
    {
        return $this->deleting_at !== null;
    }

    public function files(): HasMany
    {
        return $this->hasMany(File::class);
    }

    /**
     * Per-device secrets for WebDAV (Settings > Connections).
     *
     * @return HasMany<AppPassword, $this>
     */
    public function appPasswords(): HasMany
    {
        return $this->hasMany(AppPassword::class);
    }
}
