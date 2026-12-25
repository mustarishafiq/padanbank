<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Role;
use App\Support\Tenant;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'must_change_password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $attributes = ['must_change_password' => false];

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
            'must_change_password' => 'boolean',
        ];
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /** Keahlian dalam syarikat semasa. */
    public function membership(): HasOne
    {
        return $this->hasOne(Membership::class)->where('company_id', Tenant::current());
    }

    /** Tanpa keahlian, jawapannya sentiasa yang paling terhad. */
    protected function role(): Attribute
    {
        // Jangan simpan dalam cache: peranan bertukar bersama syarikat.
        return Attribute::get(fn () => $this->membership?->role ?? Role::Staff)->withoutObjectCaching();
    }

    protected function active(): Attribute
    {
        return Attribute::get(fn () => $this->membership?->active ?? false);
    }
}
