<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;
use Spatie\Permission\Models\Role;

/**
 * Melihat role cukup dengan izinnya. Mengubah role hanya untuk super admin:
 * siapa pun yang boleh mengubah role bisa mencentang izin apa saja, termasuk
 * untuk role-nya sendiri. Izin Shield-nya tetap diperiksa, jadi nama role saja
 * tidak memberi akses.
 */
class RolePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Role');
    }

    public function view(User $user, Role $role): bool
    {
        return $user->can('View:Role');
    }

    public function create(User $user): bool
    {
        return $user->isSuperAdmin() && $user->can('Create:Role');
    }

    public function update(User $user, Role $role): bool
    {
        return $user->isSuperAdmin() && $user->can('Update:Role');
    }

    public function delete(User $user, Role $role): bool
    {
        return $user->isSuperAdmin() && $user->can('Delete:Role');
    }

    public function deleteAny(User $user): bool
    {
        return $user->isSuperAdmin() && $user->can('DeleteAny:Role');
    }

    public function forceDelete(User $user, Role $role): bool
    {
        return $user->isSuperAdmin() && $user->can('ForceDelete:Role');
    }

    public function forceDeleteAny(User $user): bool
    {
        return $user->isSuperAdmin() && $user->can('ForceDeleteAny:Role');
    }

    public function restore(User $user, Role $role): bool
    {
        return $user->isSuperAdmin() && $user->can('Restore:Role');
    }

    public function restoreAny(User $user): bool
    {
        return $user->isSuperAdmin() && $user->can('RestoreAny:Role');
    }
}
