<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ClubEvent;
use App\Entity\MediaFile;
use App\Entity\RecycleBinEntry;
use App\Entity\WebsitePublication;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final class RecycleBin
{
    private const TABLES = [
        'publication' => 'website_publication',
        'event' => 'club_event',
        'media' => 'media_file',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MediaFileStorage $storage,
        private readonly ClubEventConflictService $conflicts,
        private readonly MembershipRoleContinuity $continuity,
        private readonly LoggerInterface $logger,
    ) {}

    public function archive(WebsitePublication|ClubEvent|MediaFile $object, string $actor): void
    {
        $connection = $this->em->getConnection();
        if (!$connection->isTransactionActive() || $object->getId() === null) {
            throw new \LogicException('Das Verschieben in den Papierkorb erfordert eine laufende Transaktion und ein gespeichertes Objekt.');
        }
        $type = match (true) {
            $object instanceof WebsitePublication => 'publication',
            $object instanceof ClubEvent => 'event',
            default => 'media',
        };
        $table = self::TABLES[$type];
        $row = $connection->fetchAssociative('SELECT * FROM '.$connection->quoteIdentifier($table).' WHERE id = ?', [$object->getId()]);
        if ($row === false) {
            throw new \RuntimeException('Das zu löschende Objekt wurde nicht gefunden.');
        }
        $fileHash = $object instanceof MediaFile ? $this->fileHash($object->getStorageName()) : null;
        $this->em->persist(new RecycleBinEntry(
            $object->getClub(),
            $object instanceof MediaFile ? null : $object->getImage(),
            $type,
            $object->getId(),
            mb_substr($object instanceof MediaFile ? $object->getOriginalName() : $object->getTitle(), 0, 180),
            mb_substr($actor, 0, 180),
            $row,
            $fileHash,
        ));
    }

    public function restore(int $id): RecycleBinEntry
    {
        return $this->em->getConnection()->transactional(function () use ($id): RecycleBinEntry {
            $entry = $this->em->find(RecycleBinEntry::class, $id, LockMode::PESSIMISTIC_WRITE);
            if ($entry === null) {
                throw new \DomainException('Der Papierkorbeintrag wurde nicht gefunden.');
            }
            if ($entry->getExpiresAt() <= new \DateTimeImmutable('now', new \DateTimeZone('UTC'))) {
                throw new \DomainException('Die Aufbewahrungsfrist ist abgelaufen. Eine Wiederherstellung ist nicht mehr möglich.');
            }
            $table = self::TABLES[$entry->getObjectType()] ?? null;
            if ($table === null) {
                throw new \DomainException('Dieser Objekttyp kann nicht wiederhergestellt werden.');
            }
            $connection = $this->em->getConnection();
            $row = $entry->getSnapshot();
            $columns = array_keys($connection->createSchemaManager()->listTableColumns($table));
            $snapshotColumns = array_keys($row);
            sort($columns);
            sort($snapshotColumns);
            if ($columns !== $snapshotColumns || (int) ($row['id'] ?? 0) !== $entry->getObjectId()
                || (int) ($row['club_id'] ?? 0) !== $entry->getClub()->getId()
                || ($table !== 'media_file' && ($row['image_id'] === null ? null : (int) $row['image_id']) !== $entry->getImage()?->getId())) {
                throw new \DomainException('Die gespeicherten Daten passen nicht mehr zum aktuellen Schema. Eine manuelle Prüfung ist erforderlich.');
            }
            if ($table === 'media_file') {
                try {
                    $hash = $this->fileHash((string) $row['storage_name']);
                } catch (\RuntimeException $exception) {
                    throw new \DomainException($exception->getMessage(), previous: $exception);
                }
                if ($hash !== $entry->getFileHash()) {
                    throw new \DomainException('Die gesicherte Datei wurde verändert. Eine manuelle Prüfung ist erforderlich.');
                }
            }
            $connection->insert($table, $row);
            if ($table === 'club_event') {
                $event = $this->em->find(ClubEvent::class, $entry->getObjectId());
                if (!$event instanceof ClubEvent) {
                    throw new \RuntimeException('Die wiederhergestellte Veranstaltung konnte nicht geladen werden.');
                }
                try {
                    $conflict = $this->conflicts->firstFor($event);
                    if ($conflict !== null) {
                        throw new \DomainException($conflict);
                    }
                } finally {
                    $this->em->detach($event);
                }
            }
            $this->em->remove($entry);
            $this->em->flush();
            return $entry;
        });
    }

    public function purgeExpired(\DateTimeImmutable $now): int
    {
        $connection = $this->em->getConnection();
        $ids = $connection->fetchFirstColumn('SELECT id FROM recycle_bin_entry WHERE expires_at <= ? ORDER BY id', [$now->format('Y-m-d H:i:s')]);
        $count = 0;
        foreach ($ids as $id) {
            $count += $connection->transactional(function () use ($id, $now): int {
                $entry = $this->em->find(RecycleBinEntry::class, (int) $id, LockMode::PESSIMISTIC_WRITE);
                if ($entry === null || $entry->getExpiresAt() > $now) {
                    return 0;
                }
                if ($entry->getObjectType() === 'media') {
                    $this->continuity->lockClub($entry->getClub());
                    $name = (string) ($entry->getSnapshot()['storage_name'] ?? '');
                    $path = $this->storage->pathForName($name);
                    if ((int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM media_file WHERE storage_name = ?', [$name]) !== 0
                        || (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM club_event_document WHERE storage_name = ?', [$name]) !== 0) {
                        throw new \RuntimeException('Papierkorbdatei wird erneut verwendet; Bereinigung abgebrochen.');
                    }
                    if (is_link($path) || (file_exists($path) && $this->fileHash($name) !== $entry->getFileHash())) {
                        throw new \RuntimeException('Papierkorbdatei ist verändert oder wird erneut verwendet; Bereinigung abgebrochen.');
                    }
                    if (file_exists($path)) {
                        if (!unlink($path)) {
                            throw new \RuntimeException('Papierkorbdatei konnte nicht gelöscht werden.');
                        }
                    } else {
                        $this->logger->warning('Expired recycle bin file was already absent.', ['entry_id' => $entry->getId()]);
                    }
                }
                $this->em->remove($entry);
                $this->em->flush();
                return 1;
            });
        }
        return $count;
    }

    private function fileHash(string $name): string
    {
        $path = $this->storage->pathForName($name);
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            throw new \RuntimeException('Die zu sichernde Datei ist nicht lesbar oder fehlt.');
        }
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new \RuntimeException('Die Datei-Prüfsumme konnte nicht erstellt werden.');
        }
        return $hash;
    }
}
