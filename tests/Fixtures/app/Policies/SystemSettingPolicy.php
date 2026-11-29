<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SystemSetting;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Test fixture: the Coreshop host's Shield-generated SystemSetting policy (`Ability:SystemSetting` permissions).
 */
class SystemSettingPolicy
{
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:SystemSetting');
    }

    public function view(AuthUser $authUser, SystemSetting $systemSetting): bool
    {
        return $authUser->can('View:SystemSetting');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:SystemSetting');
    }

    public function update(AuthUser $authUser, SystemSetting $systemSetting): bool
    {
        return $authUser->can('Update:SystemSetting');
    }

    public function delete(AuthUser $authUser, SystemSetting $systemSetting): bool
    {
        return $authUser->can('Delete:SystemSetting');
    }
}
