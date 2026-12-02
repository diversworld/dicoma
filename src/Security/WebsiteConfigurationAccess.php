<?php

declare(strict_types=1);

namespace App\Security;

use App\Enum\PermissionAction;
use App\Enum\PermissionModule;
use App\Entity\User;
use App\Service\AdminClubContext;
use App\Service\PublicWebsite;
use Symfony\Bundle\SecurityBundle\Security;

final class WebsiteConfigurationAccess
{
    public function __construct(
        private readonly Security $security,
        private readonly PublicWebsite $website,
        private readonly AdminClubContext $clubContext,
        private readonly EditorialAccess $editorialAccess,
        private readonly ModuleAccess $modules,
    ) {}

    public function can(PermissionAction $action): bool
    {
        $club = $this->website->club();
        if ($club === null || $club->getId() !== $this->clubContext->getClub()?->getId()) {
            return false;
        }

        return $this->security->isGranted('ROLE_ADMIN')
            || $this->security->isGranted('ROLE_BOARD')
            || $this->editorialAccess->can($action);
    }

    public function canView(): bool
    {
        return $this->can(PermissionAction::READ) || $this->can(PermissionAction::EDIT);
    }

    public function canManagePortal(PermissionAction $action): bool
    {
        $club = $this->clubContext->getClub();
        $user = $this->security->getUser();
        if ($club === null || !$user instanceof User) {
            return false;
        }
        if ($this->security->isGranted('ROLE_ADMIN') || $this->security->isGranted('ROLE_BOARD')) {
            return true;
        }
        if ($user->getMember()?->getClub()?->getId() !== $club->getId()) {
            return false;
        }
        if ($this->editorialAccess->functionModelEnabled()) {
            return $this->modules->can($user, $club, PermissionModule::WEBSITE, $action);
        }
        return $this->security->isGranted(User::ROLE_PRESS_OFFICER);
    }
}
