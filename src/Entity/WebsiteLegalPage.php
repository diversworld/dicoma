<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
#[ORM\Table(name: 'website_legal_page')]
#[ORM\UniqueConstraint(name: 'uniq_website_legal_page_club_type', columns: ['club_id', 'page_type'])]
#[UniqueEntity(fields: ['club', 'pageType'], message: 'Diese Rechtsseite existiert für den Verein bereits.')]
class WebsiteLegalPage
{
    public const IMPRINT = 'imprint';
    public const PRIVACY = 'privacy';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Club $club;

    #[ORM\Column(length: 20), Assert\Choice(choices: [self::IMPRINT, self::PRIVACY])]
    private string $pageType = self::IMPRINT;

    #[ORM\Column(type: 'text'), Assert\Length(max: 50000)]
    private string $body = '';

    public function __construct(Club $club) { $this->club = $club; }
    public function getId(): ?int { return $this->id; }
    public function getClub(): Club { return $this->club; }
    public function getPageType(): string { return $this->pageType; }
    public function setPageType(string $value): void { $this->pageType = $value; }
    public function getBody(): string { return $this->body; }
    public function setBody(?string $value): void { $this->body = trim($value ?? ''); }
}
