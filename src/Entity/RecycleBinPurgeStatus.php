<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
class RecycleBinPurgeStatus
{
    #[ORM\Id, ORM\Column]
    private int $id = 1;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $completedAt = null;

    #[ORM\Column(length: 16)]
    private string $status;

    #[ORM\Column(nullable: true)]
    private ?int $purgedCount = null;
}
