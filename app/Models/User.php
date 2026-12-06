<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'last_name', 'middle_name', 'email', 'phone', 'password', 'legacy_id', 'active_role', 'is_active', 'additional_phone', 'viber_is', 'district_kyiv', 'registration_address', 'residence_address', 'user_percent', 'comment', 'telegram_chat_id', 'telegram_linked_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasRoles;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'telegram_linked_at' => 'datetime',
            'viber_is' => 'boolean',
            'password' => 'hashed',
        ];
    }

    /**
     * The role name whose sidebar this user is currently viewing — used
     * to test "what does role X see" without changing actual permissions.
     * Falls back to the user's first real role if they haven't picked one
     * (or have since lost the role they'd picked) — see NavigationResolver.
     */
    /**
     * Required in production: without FilamentUser, Filament denies panel
     * access to EVERYONE when APP_ENV !== local (this bit us on first
     * deploy). Any user with at least one role may enter the panel — what
     * they can actually see/do inside is governed by Shield permissions
     * and the per-role sidebar. Synced-but-roleless accounts stay out.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->roles()->exists();
    }

    public function getActiveRoleName(): ?string
    {
        // super_admin може «переглядати» будь-яку існуючу роль (сторінка «Панелі»);
        // решта — лише власні ролі. Це лише вигляд, реальні права дає hasRole().
        if ($this->active_role && ($this->hasRole($this->active_role)
            || ($this->hasRole('super_admin') && \Spatie\Permission\Models\Role::where('name', $this->active_role)->exists()))) {
            return $this->active_role;
        }

        return $this->roles()->first()?->name;
    }

    /** Посади користувача (може бути кілька або жодної) — docs/arch/positions.md. */
    public function positions(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Position::class)->withTimestamps()->orderBy('positions.sort');
    }

    public function hasPosition(string $key): bool
    {
        return $this->positions->contains('key', $key);
    }

    /** Orders where this user is the installer (card «Монтажник»). */
    public function installerOrders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Order::class, 'installer_id');
    }

    /** Активність з ботом «АІ-помічник БТВ» (message / click). */
    public function telegramBotEvents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(TelegramBotEvent::class);
    }

    public function telegramConfirmations(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(TelegramConfirmation::class);
    }
}
