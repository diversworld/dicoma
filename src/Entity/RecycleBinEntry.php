<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_recycle_bin_expiry', columns: ['expires_at'])]
#[ORM\Index(name: 'idx_recycle_bin_actor', columns: ['deleted_by_user_id'])]
class RecycleBinEntry
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Club $club;
    #[ORM\ManyToOne, ORM\JoinColumn(nullable: true, onDelete: 'RESTRICT')]
    private ?MediaFile $image;
    #[ORM\Column(length: 32)]
    private string $objectType;
    #[ORM\Column]
    private int $objectId;
    #[ORM\Column(length: 180)]
    private string $title;
    #[ORM\Column(length: 180)]
    private string $deletedBy;
    #[ORM\Column(nullable: true)]
    private ?int $deletedByUserId;
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $deletedAt;
    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $expiresAt;
    #[ORM\Column(type: 'json')]
    private array $snapshot;
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $fileHash;

    public function __construct(Club $club, ?MediaFile $image, string $objectType, int $objectId, string $title, string $deletedBy, array $snapshot, ?string $fileHash = null, ?int $deletedByUserId = null)
    {
        $this->club = $club;
        $this->image = $image;
        $this->objectType = $objectType;
        $this->objectId = $objectId;
        $this->title = $title;
        $this->deletedBy = $deletedBy;
        $this->deletedByUserId = $deletedByUserId;
        $this->deletedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->expiresAt = $this->deletedAt->modify('+30 days');
        $this->snapshot = $snapshot;
        $this->fileHash = $fileHash;
    }

    public function getId(): ?int { return $this->id; }
    public function getClub(): Club { return $this->club; }
    public function getImage(): ?MediaFile { return $this->image; }
    public function getObjectType(): string { return $this->objectType; }
    public function getObjectId(): int { return $this->objectId; }
    public function getTitle(): string { return $this->title; }
    public function getDeletedBy(): string { return $this->deletedBy; }
    public function getDeletedAt(): \DateTimeImmutable { return $this->deletedAt; }
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
    public function getSnapshot(): array { return $this->snapshot; }
    public function getFileHash(): ?string { return $this->fileHash; }
}
