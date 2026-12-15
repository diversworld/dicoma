<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Club;
use App\Entity\ClubFunctionAssignment;
use App\Entity\User;
use App\Enum\PermissionAction;
use App\Enum\PermissionModule;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

final class ModuleAccess
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RoleHierarchyInterface $hierarchy,
    ) {}

    public function can(User $user, Club $club, PermissionModule $module, PermissionAction $action, ?\DateTimeImmutable $date = null): bool
    {
        if (!$module->supports($action)) {
            return false;
        }
        if (!$this->em->contains($user)) {
            $user = $user->getId() === null ? null : $this->em->find(User::class, $user->getId());
            if ($user === null) {
                return false;
            }
        }
        $roles = array_values(array_unique([...$user->getRoles(), ...$this->validStoredRoles($user)]));
        if (in_array(User::ROLE_SUPER_ADMIN, $this->hierarchy->getReachableRoleNames($roles), true)) {
            return true;
        }
        if (self::roleCan($roles, $module, $action)) {
            return true;
        }
        $date ??= new \DateTimeImmutable('today');
        foreach ($this->em->getRepository(ClubFunctionAssignment::class)->findBy(['user' => $user]) as $assignment) {
            $function = $assignment->getClubFunction();
            $functionClub = $function->getClub();
            if (($functionClub === $club || ($functionClub->getId() !== null && $functionClub->getId() === $club->getId()))
                && $assignment->isEffectiveOn($date) && $function->hasModulePermission($module, $action)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $roles */
    public static function roleCan(array $roles, PermissionModule $module, PermissionAction $action): bool
    {
        if (!$module->supports($action) || $module === PermissionModule::MEMBERSHIP_APPROVAL) {
            return false;
        }
        if (in_array(User::ROLE_ADMIN, $roles, true)) {
            return true;
        }
        if (in_array(User::ROLE_INSTRUCTOR, $roles, true)
            || in_array(User::ROLE_TRAINING_MANAGER, $roles, true)
            || in_array(User::ROLE_COURSE_ADMIN, $roles, true)) {
            if ($module === PermissionModule::TRAINING) { return true; }
        }
        if (in_array(User::ROLE_EQUIPMENT_MANAGER, $roles, true)
            && $module === PermissionModule::EQUIPMENT) {
            return true;
        }
        if (in_array(User::ROLE_EQUIPMENT_CASH, $roles, true)
            && in_array(User::ROLE_EQUIPMENT_MANAGER, $roles, true)
            && $module === PermissionModule::EQUIPMENT_CASH) {
            return true;
        }
        if (in_array(User::ROLE_COMPRESSOR_OPERATOR, $roles, true)
            && $module === PermissionModule::EQUIPMENT
            && $action === PermissionAction::READ) {
            return true;
        }
        if (in_array(User::ROLE_BAR_MANAGER, $roles, true)
            && in_array($module, [PermissionModule::BAR_DUTY, PermissionModule::BAR_CASH], true)) {
            return true;
        }
        if (in_array(User::ROLE_PRESS_OFFICER, $roles, true)
            && in_array($module, [PermissionModule::WEBSITE, PermissionModule::FILES], true)) {
            return true;
        }
        if (in_array(User::ROLE_BOARD, $roles, true)
            && (in_array($module, [PermissionModule::MEMBERSHIP, PermissionModule::GOVERNANCE, PermissionModule::FILES, PermissionModule::WEBSITE], true)
                || ($module === PermissionModule::FINANCE && $action === PermissionAction::READ))) {
            return true;
        }
        if (in_array(User::ROLE_TREASURER, $roles, true)
            && in_array($module, [PermissionModule::FINANCE, PermissionModule::ACCOUNTING], true)) {
            return true;
        }
        if (in_array(User::ROLE_SECRETARY, $roles, true)
            && ($module === PermissionModule::GOVERNANCE
                || ($module === PermissionModule::FILES && $action !== PermissionAction::DELETE))) {
            return true;
        }
        return false;
    }

    /** @return list<string> */
    private function validStoredRoles(User $user): array
    {
        $today = new \DateTimeImmutable('today');
        $validity = $user->getRoleValidity();
        return array_values(array_filter($user->getStoredRoles(), static function (string $role) use ($today, $validity): bool {
            $window = $validity[$role] ?? null;
            if (!is_array($window)) { return true; }
            return ($window['startsAt'] === null || $window['startsAt'] <= $today->format('Y-m-d'))
                && ($window['endsAt'] === null || $window['endsAt'] >= $today->format('Y-m-d'));
        }));
    }
}
