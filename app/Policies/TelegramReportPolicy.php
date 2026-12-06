<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Foundation\Auth\User as AuthUser;
use App\Models\TelegramReport;
use Illuminate\Auth\Access\HandlesAuthorization;

class TelegramReportPolicy
{
    use HandlesAuthorization;
    
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:TelegramReport');
    }

    public function view(AuthUser $authUser, TelegramReport $telegramReport): bool
    {
        return $authUser->can('View:TelegramReport');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:TelegramReport');
    }

    public function update(AuthUser $authUser, TelegramReport $telegramReport): bool
    {
        return $authUser->can('Update:TelegramReport');
    }

    public function delete(AuthUser $authUser, TelegramReport $telegramReport): bool
    {
        return $authUser->can('Delete:TelegramReport');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:TelegramReport');
    }

    public function restore(AuthUser $authUser, TelegramReport $telegramReport): bool
    {
        return $authUser->can('Restore:TelegramReport');
    }

    public function forceDelete(AuthUser $authUser, TelegramReport $telegramReport): bool
    {
        return $authUser->can('ForceDelete:TelegramReport');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:TelegramReport');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:TelegramReport');
    }

    public function replicate(AuthUser $authUser, TelegramReport $telegramReport): bool
    {
        return $authUser->can('Replicate:TelegramReport');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:TelegramReport');
    }

}