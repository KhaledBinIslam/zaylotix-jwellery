<?php

namespace App\Models;

use App\Models\Concerns\StampsTenantOnCreate;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, StampsTenantOnCreate;

    protected $fillable = [
        'shop_id',
        'name',
        'email',
        'phone',
        'password',
        'role',
        'position',
        'permissions',
        'lang',
        'is_active',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    // Mirrors the DB-level defaults at the PHP layer: a User created in this request (provisioning,
    // tests) must behave like one loaded from the database — in particular it must be ACTIVE, or
    // hasPermission() would refuse even the owner until the model is reloaded.
    protected $attributes = [
        'is_active' => true,
        'role' => 'owner',
        'position' => 'custom',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'permissions' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function shop()
    {
        return $this->belongsTo(Shop::class);
    }

    public function isOwner(): bool
    {
        return $this->role === 'owner';
    }

    /**
     * The owner always has every permission. For staff, ONLY a keyed grant counts — and a deactivated
     * account holds none, so a still-open session of a removed staff member is useless.
     */
    public function hasPermission(string $key): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->isOwner()) {
            return true;
        }

        return in_array($key, $this->permissions ?? [], true);
    }

    public function permissionKeys(): array
    {
        if (! $this->is_active) {
            return [];
        }

        return $this->isOwner()
            ? array_keys(config('staff_permissions'))
            : array_values(array_intersect($this->permissions ?? [], array_keys(config('staff_permissions'))));
    }
}
