<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ORM\Entity]
class WebsiteDisplaySettings
{
    #[ORM\Id, ORM\OneToOne(targetEntity: Club::class)]
    #[ORM\JoinColumn(name: 'club_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Club $club;

    #[ORM\Column, Assert\Range(min: 1, max: 100)]
    private int $articlesPerPage = 6;

    #[ORM\Column, Assert\Range(min: 1, max: 100)]
    private int $eventsPerPage = 6;

    #[ORM\ManyToOne(targetEntity: WebsitePublication::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?WebsitePublication $clubPage = null;

    public function __construct(Club $club) { $this->club = $club; }
    public function getClub(): Club { return $this->club; }
    public function getArticlesPerPage(): int { return $this->articlesPerPage; }
    public function setArticlesPerPage(int $value): void { $this->articlesPerPage = $value; }
    public function getEventsPerPage(): int { return $this->eventsPerPage; }
    public function setEventsPerPage(int $value): void { $this->eventsPerPage = $value; }
    public function getClubPage(): ?WebsitePublication { return $this->clubPage; }
    public function setClubPage(?WebsitePublication $page): void { $this->clubPage = $page; }

    #[Assert\Callback]
    public function validate(ExecutionContextInterface $context): void
    {
        if ($this->clubPage !== null && ($this->clubPage->getKind() !== 'page'
            || ($this->clubPage->getClub() !== $this->club
                && ($this->club->getId() === null || $this->clubPage->getClub()->getId() !== $this->club->getId())))) {
            $context->buildViolation('Nur Seiten des eigenen Vereins können ausgewählt werden.')->atPath('clubPage')->addViolation();
        }
    }
}
