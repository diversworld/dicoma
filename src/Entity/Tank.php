<?php

namespace App\Entity;

use App\Repository\TankRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: TankRepository::class)]
class Tank
{
    #[ORM\ManyToOne(targetEntity: Club::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?Club $club = null;

    public function getInspectionDueStatus(): string
    {
        return \App\Service\TankInspectionDueStatus::label($this->nextCheckDate);
    }

    public function getClub(): ?Club { return $this->club; }
    public function setClub(?Club $club): static { $this->club = $club; return $this; }

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20)]
    private ?string $inventory = null;

    #[ORM\Column]
    private ?int $size = null;

    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $buyDate = null;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private ?\DateTimeInterface $lastCheckDate = null;

    #[ORM\Column(type: Types::DATE_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $nextCheckDate = null;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, options: ['default' => '0.00'])]
    private string $rentalFee = '0.00';

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $baz_number = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $manufacturer  = null;

    #[ORM\Column(length: 20, options: ['default' => 'ready'])]
    private string $conditionStatus = 'ready';

    #[ORM\Column(options: ['default' => true])]
    private bool $lendable = true;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $notes = null;

    #[ORM\Column(length: 20)]
    private ?string $serialnumber = null;

    #[ORM\Column(nullable: true)]
    private ?bool $oxigenClean = null;

    /**
     * @var Collection<int, TankCheck>
     */
    #[ORM\ManyToMany(targetEntity: TankCheck::class, mappedBy: 'tanks')]
    private Collection $tankChecks;

    /**
     * @var Collection<int, TankCheckDetail>
     */
    #[ORM\OneToMany(
        mappedBy: 'tank',
        targetEntity: TankCheckDetail::class
    )]
    private Collection $checkDetails;
    
    public function getConditionStatus(): string { return $this->conditionStatus; }
    public function setConditionStatus(string $status): static
    {
        if (!in_array($status, ['ready', 'maintenance', 'damaged'], true)) {
            throw new \InvalidArgumentException('Ungueltiger Flaschenzustand.');
        }
        $this->conditionStatus = $status;
        if ($status !== 'ready') { $this->lendable = false; }
        return $this;
    }
    public function isLendable(): bool { return $this->lendable; }
    public function setLendable(bool $lendable): static
    {
        if ($lendable && $this->conditionStatus !== 'ready') {
            throw new \DomainException('Gesperrte Flasche kann nicht freigegeben werden.');
        }
        $this->lendable = $lendable;
        return $this;
    }

    public function getBazNumber(): ?string { return $this->baz_number; }
    public function setBazNumber(?string $value): static { $this->baz_number = $value; return $this; }
    
    public function getManufacturer(): ?string { return $this->manufacturer; }
    public function setManufacturer(?string $value): static { $this->manufacturer = $value; return $this; }

    public function getRentalFee(): string { return $this->rentalFee; }
    public function setRentalFee(string $value): static { $this->rentalFee = $value; return $this; }


    public function __construct()
    {
        $this->tankChecks = new ArrayCollection();
        $this->checkDetails = new ArrayCollection();
    }

    public function __toString(): string
    {
        return $this->inventory ?? '';
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getInventory(): ?string
    {
        return $this->inventory;
    }

    public function setInventory(string $inventory): static
    {
        $this->inventory = $inventory;

        return $this;
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function setSize(int $size): static
    {
        $this->size = $size;

        return $this;
    }

    public function getBuyDate(): ?\DateTimeInterface
    {
        return $this->buyDate;
    }

    public function setBuyDate(?\DateTimeInterface $buyDate): static
    {
        $this->buyDate = $buyDate;

        return $this;
    }

    public function getLastCheckDate(): ?\DateTimeInterface
    {
        return $this->lastCheckDate;
    }

    public function setLastCheckDate(\DateTimeInterface $lastCheckDate): static
    {
        $this->lastCheckDate = $lastCheckDate;

        return $this;
    }

    public function getNextCheckDate(): ?\DateTimeInterface
    {
        return $this->nextCheckDate;
    }

    public function setNextCheckDate(?\DateTimeInterface $nextCheckDate): static
    {
        $this->nextCheckDate = $nextCheckDate;

        return $this;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(?string $notes): static
    {
        $this->notes = $notes;

        return $this;
    }

    public function getSerialnumber(): ?string
    {
        return $this->serialnumber;
    }

    public function setSerialnumber(string $serialnumber): static
    {
        $this->serialnumber = $serialnumber;

        return $this;
    }

    public function isOxigenClean(): ?bool
    {
        return $this->oxigenClean;
    }

    public function setOxigenClean(?bool $oxigenClean): static
    {
        $this->oxigenClean = $oxigenClean;

        return $this;
    }

    /**
     * @return Collection<int, TankCheck>
     */
    public function getTankChecks(): Collection
    {
        return $this->tankChecks;
    }

    public function addTankCheck(TankCheck $tankCheck): static
    {
        if (!$this->tankChecks->contains($tankCheck)) {
            $this->tankChecks->add($tankCheck);
            $tankCheck->addTank($this);
        }

        return $this;
    }

    public function removeTankCheck(TankCheck $tankCheck): static
    {
        if ($this->tankChecks->removeElement($tankCheck)) {
            $tankCheck->removeTank($this);
        }

        return $this;
    }

    /**
     * @return Collection<int, TankCheckDetail>
     */
    public function getCheckDetails(): Collection
    {
        return $this->checkDetails;
    }

    public function addCheckDetail(TankCheckDetail $checkDetail): static
    {
        if (!$this->checkDetails->contains($checkDetail)) {
            $this->checkDetails->add($checkDetail);
            $checkDetail->setTank($this);
        }

        return $this;
    }

    public function removeCheckDetail(TankCheckDetail $checkDetail): static
    {
        if ($this->checkDetails->removeElement($checkDetail)) {
            if ($checkDetail->getTank() === $this) {
                $checkDetail->setTank(null);
            }
        }

        return $this;
    }
}