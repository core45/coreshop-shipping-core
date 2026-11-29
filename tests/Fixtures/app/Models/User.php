<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Spatie\Permission\Traits\HasRoles;

/**
 * Test fixture: the Coreshop host's user, with spatie/laravel-permission roles and the
 * staff check its admin panel uses.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string|null $preferred_locale
 * @property-read bool $is_staff
 */
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasRoles;
    use Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'email_verified_at',
        'preferred_locale',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->email_verified_at !== null && $this->is_staff;
    }

    public function getIsStaffAttribute(): bool
    {
        return $this->hasRole('super_admin') || $this->hasRole('admin') || $this->hasRole('staff');
    }

    public function preferredLocale(): ?string
    {
        $supportedLocales = (array) config('translatable.locales', []);

        return is_string($this->preferred_locale) && in_array($this->preferred_locale, $supportedLocales, true)
            ? $this->preferred_locale
            : null;
    }
}
