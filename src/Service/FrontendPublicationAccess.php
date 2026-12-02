<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\FrontendPublication;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

final class FrontendPublicationAccess
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
    ) {}

    public function portalEnabled(string $feature): bool
    {
        if ($feature !== FrontendPublication::MESSAGES) { return false; }
        $user = $this->security->getUser();
        $club = $user instanceof User ? $user->getMember()?->getClub() : null;
        if ($club === null) { return false; }

        return $this->em->getRepository(FrontendPublication::class)
            ->findOneBy(['club' => $club, 'featureKey' => $feature])?->isPortalEnabled() ?? false;
    }
}
