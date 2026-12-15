<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ClubFunction;
use App\Enum\PermissionAction;
use App\Enum\PermissionModule;

final class LegacyModulePermissions
{
    /** @return list<string> */
    public static function missing(ClubFunction $function): array
    {
        $roles = $function->getPermissions();
        $explicit = $function->getModulePermissions();
        $missing = [];
        foreach (PermissionModule::cases() as $module) {
            foreach (PermissionAction::cases() as $action) {
                $permission = ModulePermission::key($module, $action);
                if (ModuleAccess::roleCan($roles, $module, $action) && !in_array($permission, $explicit, true)) {
                    $missing[] = $permission;
                }
            }
        }
        return $missing;
    }
}
