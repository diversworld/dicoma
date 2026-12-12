<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class EquipmentFillCharge
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\ManyToOne(targetEntity: Club::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Club $club;
    #[ORM\OneToOne(targetEntity: CompressorFillLog::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?CompressorFillLog $log = null;
    #[ORM\OneToOne(targetEntity: CompressorFillBatch::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?CompressorFillBatch $batch = null;
    #[ORM\Column]
    private int $amountCents;

    /**
     * Rate used for calculation, in cents per bar-liter.
     * Null for legacy/manual charges where the basis wasn't stored.
     */
    #[ORM\Column(nullable: true)]
    private ?int $calculationRateCentsPerBarLiter = null;

    /**
     * Total volume used for calculation, in tenths of liters (0.1L).
     * Null for legacy/manual charges where the basis wasn't stored.
     */
    #[ORM\Column(nullable: true)]
    private ?int $calculationVolumeLitersTenths = null;
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $method = null;
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $collectedAt = null;
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $collectedBy = null;

    public function __construct(
        Club $club,
        CompressorFillLog|CompressorFillBatch $source,
        int $amountCents,
        ?int $calculationRateCentsPerBarLiter = null,
        ?int $calculationVolumeLitersTenths = null,
    )
    {
        if ($amountCents < 0 || $amountCents > 999999999) { throw new \DomainException('Ungültige Füllgebühr.'); }
        $this->club = $club;
        if ($source instanceof CompressorFillLog) { $this->log = $source; } else { $this->batch = $source; }
        $this->amountCents = $amountCents;

        if ($calculationRateCentsPerBarLiter !== null || $calculationVolumeLitersTenths !== null) {
            if ($calculationRateCentsPerBarLiter === null || $calculationVolumeLitersTenths === null) {
                throw new \DomainException('Unvollständige Berechnungsbasis für die Füllgebühr.');
            }
            if ($calculationRateCentsPerBarLiter < 0 || $calculationRateCentsPerBarLiter > 999999999) {
                throw new \DomainException('Ungültiger Preis pro Bar-Liter.');
            }
            if ($calculationVolumeLitersTenths < 0 || $calculationVolumeLitersTenths > 999999999) {
                throw new \DomainException('Ungültiges Flaschenvolumen für die Gebührenberechnung.');
            }
            $this->calculationRateCentsPerBarLiter = $calculationRateCentsPerBarLiter;
            $this->calculationVolumeLitersTenths = $calculationVolumeLitersTenths;
        }
    }
    public function collect(string $method, string $actor): void
    {
        if ($this->collectedAt !== null || $this->amountCents === 0 || !in_array($method, ['cash', 'bank'], true)) { throw new \DomainException('Füllung ist kostenlos, schon bezahlt oder Zahlungsart ungültig.'); }
        $this->method = $method;
        $this->collectedAt = new \DateTimeImmutable();
        $this->collectedBy = mb_substr($actor, 0, 180);
    }
    public function getId(): ?int { return $this->id; }
    public function getClub(): Club { return $this->club; }
    public function getLog(): ?CompressorFillLog { return $this->log; }
    public function getBatch(): ?CompressorFillBatch { return $this->batch; }
    public function getLabel(): string { return $this->log ? 'Einzelfüllung #'.$this->log->getId() : 'Viererfüllung #'.$this->batch->getId(); }
    public function getAmountCents(): int { return $this->amountCents; }
    public function getCalculationRateCentsPerBarLiter(): ?int { return $this->calculationRateCentsPerBarLiter; }
    public function getCalculationVolumeLitersTenths(): ?int { return $this->calculationVolumeLitersTenths; }
    public function getMethod(): ?string { return $this->method; }
    public function getCollectedAt(): ?\DateTimeImmutable { return $this->collectedAt; }
    public function getCollectedBy(): ?string { return $this->collectedBy; }
}
