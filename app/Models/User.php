<?php

namespace App\Models;

use App\Application\StaffRoles;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements FilamentUser
{
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'permissions', 'active', 'external_id', 'role'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'permissions' => 'array', 'active' => 'boolean', 'email_verified_at' => 'datetime'];
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->active && (config('feedback.staff_auth') === 'local' && app()->environment(['local', 'testing']));
    }

    public function staffRole(): ?string
    {
        return $this->role ?? (StaffRoles::isLegacySuperAdmin($this->permissions ?? []) ? 'super_admin' : null);
    }

    /** @return list<string> */
    public function staffPermissions(): array
    {
        $role = $this->staffRole();
        if ($role !== null) {
            return StaffRoles::permissions($role);
        }

        return array_values(array_diff($this->permissions ?? [], ['users.manage', 'audit.read']));
    }
}
