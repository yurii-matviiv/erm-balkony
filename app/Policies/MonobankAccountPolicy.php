<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Foundation\Auth\User as AuthUser;
use App\Models\MonobankAccount;
use Illuminate\Auth\Access\HandlesAuthorization;

class MonobankAccountPolicy
{
    use HandlesAuthorization;
    
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:MonobankAccount');
    }

    public function view(AuthUser $authUser, MonobankAccount $monobankAccount): bool
    {
        return $authUser->can('View:MonobankAccount');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:MonobankAccount');
    }

    public function update(AuthUser $authUser, MonobankAccount $monobankAccount): bool
    {
        return $authUser->can('Update:MonobankAccount');
    }

    public function delete(AuthUser $authUser, MonobankAccount $monobankAccount): bool
    {
        return $authUser->can('Delete:MonobankAccount');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:MonobankAccount');
    }

    public function restore(AuthUser $authUser, MonobankAccount $monobankAccount): bool
    {
        return $authUser->can('Restore:MonobankAccount');
    }

    public function forceDelete(AuthUser $authUser, MonobankAccount $monobankAccount): bool
    {
        return $authUser->can('ForceDelete:MonobankAccount');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:MonobankAccount');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:MonobankAccount');
    }

    public function replicate(AuthUser $authUser, MonobankAccount $monobankAccount): bool
    {
        return $authUser->can('Replicate:MonobankAccount');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:MonobankAccount');
    }

}