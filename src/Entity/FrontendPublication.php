<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uniq_frontend_publication_club_key', columns: ['club_id', 'feature_key'])]
#[UniqueEntity(fields: ['club', 'featureKey'], message: 'Für diese Funktion existiert bereits eine Freigabe.')]
class FrontendPublication
{
    public const MESSAGES = 'messages';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Club $club;

    #[ORM\Column(length: 80), Assert\Choice(choices: [self::MESSAGES])]
    private string $featureKey = self::MESSAGES;

    #[ORM\Column]
    private bool $portalEnabled = false;

    public function __construct(Club $club) { $this->club = $club; }
    public function getId(): ?int { return $this->id; }
    public function getClub(): Club { return $this->club; }
    public function getFeatureKey(): string { return $this->featureKey; }
    public function setFeatureKey(string $key): void { $this->featureKey = $key; }
    public function isPortalEnabled(): bool { return $this->portalEnabled; }
    public function setPortalEnabled(bool $enabled): void { $this->portalEnabled = $enabled; }
}
