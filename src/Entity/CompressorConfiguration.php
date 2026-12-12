<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity]
#[ORM\Table(
    name: 'compressor_configuration',
    uniqueConstraints: [
        new ORM\UniqueConstraint(name: 'uniq_compressor_configuration_club_name', columns: ['club_id', 'name']),
    ],
)]
class CompressorConfiguration
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Club::class)]
    #[ORM\JoinColumn(nullable: false)]
    private Club $club;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    private string $name = '';

    #[ORM\Column(type: 'smallint')]
    #[Assert\Range(min: 1, max: 12)]
    private int $fillingStations = 4;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getClub(): Club
    {
        return $this->club;
    }

    public function setClub(Club $club): self
    {
        $this->club = $club;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = trim($name);

        return $this;
    }

    public function getFillingStations(): int
    {
        return $this->fillingStations;
    }

    public function setFillingStations(int $fillingStations): self
    {
        $this->fillingStations = max(1, min(12, $fillingStations));

        return $this;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}

