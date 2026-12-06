<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ClubEvent;
use App\Entity\ClubFunction;
use App\Entity\EquipmentItem;
use App\Entity\MediaFile;
use App\Entity\MediaFolder;
use App\Entity\RecycleBinEntry;
use App\Entity\WebsitePublication;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class RecycleBin
{
    private const TABLES = [
        'publication' => 'website_publication',
        'event' => 'club_event',
        'media' => 'media_file',
        'media_folder' => 'media_folder',
        'club_function' => 'club_function',
        'equipment_item' => 'equipment_item',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MediaFileStorage $storage,
        private readonly ClubEventConflictService $conflicts,
        private readonly MembershipRoleContinuity $continuity,
        private readonly LoggerInterface $logger,
        private readonly ValidatorInterface $validator,
    ) {}

    public function archive(WebsitePublication|ClubEvent|MediaFile|MediaFolder|ClubFunction|EquipmentItem $object, string $actor, ?int $actorId = null): void
    {
        $connection = $this->em->getConnection();
        if (!$connection->isTransactionActive() || $object->getId() === null) {
            throw new \LogicException('Das Verschieben in den Papierkorb erfordert eine laufende Transaktion und ein gespeichertes Objekt.');
        }
        $type = match (true) {
            $object instanceof WebsitePublication => 'publication',
            $object instanceof ClubEvent => 'event',
            $object instanceof MediaFile => 'media',
            $object instanceof MediaFolder => 'media_folder',
            $object instanceof ClubFunction => 'club_function',
            default => 'equipment_item',
        };
        $table = self::TABLES[$type];
        $row = $connection->fetchAssociative('SELECT * FROM '.$connection->quoteIdentifier($table).' WHERE id = ?', [$object->getId()]);
        if ($row === false) {
            throw new \RuntimeException('Das zu löschende Objekt wurde nicht gefunden.');
        }
        if ($object instanceof MediaFolder) {
            $row['__folder_permissions'] = $connection->fetchAllAssociative(
                'SELECT p.*, f.version AS function_version FROM media_folder_permission p INNER JOIN club_function f ON f.id = p.club_function_id WHERE p.folder_id = ? ORDER BY p.id',
                [$object->getId()],
            );
        }
        if ($object instanceof ClubFunction) {
            $row['__function_permissions'] = $connection->fetchAllAssociative(
                'SELECT p.*, f.name AS folder_name, f.parent_id AS folder_parent_id, f.club_id AS folder_club_id FROM media_folder_permission p INNER JOIN media_folder f ON f.id = p.folder_id WHERE p.club_function_id = ? ORDER BY p.id',
                [$object->getId()],
            );
        }
        $fileHash = $object instanceof MediaFile ? $this->fileHash($object->getStorageName()) : null;
        $this->em->persist(new RecycleBinEntry(
            $object->getClub() ?? throw new \LogicException('Das Objekt besitzt keinen Verein.'),
            $object instanceof WebsitePublication || $object instanceof ClubEvent ? $object->getImage() : null,
            $type,
            $object->getId(),
            mb_substr(match (true) {
                $object instanceof MediaFile => $object->getOriginalName(),
                $object instanceof MediaFolder, $object instanceof ClubFunction => $object->getName(),
                $object instanceof EquipmentItem => $object->getName() ?? throw new \LogicException('Der Ausrüstungsgegenstand besitzt keinen Namen.'),
                default => $object->getTitle(),
            }, 0, 180),
            mb_substr($actor, 0, 180),
            $row,
            $fileHash,
            $actorId,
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
            $permissions = [];
            if ($table === 'media_folder') {
                $permissions = $row['__folder_permissions'] ?? null;
                unset($row['__folder_permissions']);
                if (!is_array($permissions) || !array_is_list($permissions)) {
                    throw new \DomainException('Die gespeicherten Ordnerberechtigungen sind ungültig.');
                }
            }
            if ($table === 'club_function') {
                $permissions = $row['__function_permissions'] ?? null;
                unset($row['__function_permissions']);
                if (!is_array($permissions) || !array_is_list($permissions)) {
                    throw new \DomainException('Die gespeicherten Funktionsberechtigungen sind ungültig.');
                }
            }
            $columns = array_keys($connection->createSchemaManager()->listTableColumns($table));
            $snapshotColumns = array_keys($row);
            sort($columns);
            sort($snapshotColumns);
            if ($columns !== $snapshotColumns || (int) ($row['id'] ?? 0) !== $entry->getObjectId()
                || (int) ($row['club_id'] ?? 0) !== $entry->getClub()->getId()
                || (in_array($table, ['website_publication', 'club_event'], true)
                    && ($row['image_id'] === null ? null : (int) $row['image_id']) !== $entry->getImage()?->getId())) {
                throw new \DomainException('Die gespeicherten Daten passen nicht mehr zum aktuellen Schema. Eine manuelle Prüfung ist erforderlich.');
            }
            if ($table === 'media_folder') {
                $this->validateFolderRestore($entry, $row, $permissions);
            }
            if ($table === 'club_function') {
                $this->validateFunctionRestore($entry, $permissions);
            }
            if ($table === 'media_file') {
                $this->continuity->lockClub($entry->getClub());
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
            foreach ($permissions as $permission) {
                unset($permission['function_version'], $permission['folder_name'], $permission['folder_parent_id'], $permission['folder_club_id']);
                $connection->insert('media_folder_permission', $permission);
            }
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
            if ($table === 'equipment_item') {
                $item = $this->em->find(EquipmentItem::class, $entry->getObjectId());
                if (!$item instanceof EquipmentItem) {
                    throw new \RuntimeException('Der wiederhergestellte Ausrüstungsgegenstand konnte nicht geladen werden.');
                }
                try {
                    $violations = $this->validator->validate($item);
                    if (count($violations) > 0) {
                        throw new \DomainException('Der Ausrüstungsgegenstand passt nicht mehr zu den aktuellen Stammdaten: '.$violations[0]->getMessage());
                    }
                } finally {
                    $this->em->detach($item);
                }
            }
            $this->em->remove($entry);
            $this->em->flush();
            return $entry;
        });
    }

    private function validateFolderRestore(RecycleBinEntry $entry, array $row, array $permissions): void
    {
        $this->continuity->lockClub($entry->getClub());
        $connection = $this->em->getConnection();
        $parentId = $row['parent_id'];
        if ($parentId !== null && (int) $connection->fetchOne('SELECT COUNT(*) FROM media_folder WHERE id = ? AND club_id = ?', [$parentId, $entry->getClub()->getId()]) !== 1) {
            throw new \DomainException('Der übergeordnete Ordner fehlt oder gehört zu einem anderen Verein.');
        }
        $parent = $parentId === null ? null : $this->em->getReference(MediaFolder::class, (int) $parentId);
        if ($this->em->getRepository(MediaFolder::class)->findOneBy(['club' => $entry->getClub(), 'parent' => $parent, 'name' => $row['name']]) !== null) {
            throw new \DomainException('Ein Ordner mit diesem Namen existiert hier bereits.');
        }
        if ($permissions !== [] && $parentId !== null) {
            throw new \DomainException('Ordnerberechtigungen sind nur für die erste Ordnerebene zulässig.');
        }
        $columns = array_keys($connection->createSchemaManager()->listTableColumns('media_folder_permission'));
        sort($columns);
        foreach ($permissions as $permission) {
            if (!is_array($permission) || !array_key_exists('function_version', $permission)) {
                throw new \DomainException('Die gespeicherten Ordnerberechtigungen sind ungültig.');
            }
            $functionVersion = $permission['function_version'];
            unset($permission['function_version']);
            $snapshotColumns = array_keys($permission);
            sort($snapshotColumns);
            if ($columns !== $snapshotColumns || (int) ($permission['folder_id'] ?? 0) !== $entry->getObjectId()) {
                throw new \DomainException('Die gespeicherten Ordnerberechtigungen passen nicht mehr zum aktuellen Schema.');
            }
            $version = $connection->fetchOne('SELECT version FROM club_function WHERE id = ? AND club_id = ?', [$permission['club_function_id'], $entry->getClub()->getId()]);
            if ($version === false || (int) $version !== (int) $functionVersion) {
                throw new \DomainException('Eine zugehörige Funktion fehlt oder wurde geändert. Die Ordnerrechte müssen manuell geprüft werden.');
            }
        }
    }

    private function validateFunctionRestore(RecycleBinEntry $entry, array $permissions): void
    {
        $this->continuity->lockClub($entry->getClub());
        $connection = $this->em->getConnection();
        $columns = array_keys($connection->createSchemaManager()->listTableColumns('media_folder_permission'));
        sort($columns);
        foreach ($permissions as $permission) {
            if (!is_array($permission) || !array_key_exists('folder_name', $permission)
                || !array_key_exists('folder_parent_id', $permission) || !array_key_exists('folder_club_id', $permission)) {
                throw new \DomainException('Die gespeicherten Funktionsberechtigungen sind ungültig.');
            }
            $folderName = $permission['folder_name'];
            $folderParent = $permission['folder_parent_id'];
            $folderClub = $permission['folder_club_id'];
            unset($permission['folder_name'], $permission['folder_parent_id'], $permission['folder_club_id']);
            $snapshotColumns = array_keys($permission);
            sort($snapshotColumns);
            if ($columns !== $snapshotColumns || (int) ($permission['club_function_id'] ?? 0) !== $entry->getObjectId()) {
                throw new \DomainException('Die gespeicherten Funktionsberechtigungen passen nicht mehr zum aktuellen Schema.');
            }
            $folder = $connection->fetchAssociative('SELECT name, parent_id, club_id FROM media_folder WHERE id = ?', [$permission['folder_id']]);
            if ($folder === false || $folderParent !== null || $folder['parent_id'] !== null
                || (int) $folderClub !== $entry->getClub()->getId() || (int) $folder['club_id'] !== $entry->getClub()->getId()
                || $folder['name'] !== $folderName) {
                throw new \DomainException('Ein zugehöriger Ordner fehlt oder wurde geändert. Die Funktionsrechte müssen manuell geprüft werden.');
            }
        }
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
                $this->removeEntry($entry);
                return 1;
            });
        }
        return $count;
    }

    public function deletePermanently(int $id): bool
    {
        return $this->em->getConnection()->transactional(function () use ($id): bool {
            $entry = $this->em->find(RecycleBinEntry::class, $id, LockMode::PESSIMISTIC_WRITE);
            if ($entry === null) {
                throw new \DomainException('Der Papierkorbeintrag wurde nicht gefunden.');
            }
            return $this->removeEntry($entry);
        });
    }

    public function mediaInspectionPath(RecycleBinEntry $entry): string
    {
        if ($entry->getObjectType() !== 'media') {
            throw new \DomainException('Dieser Eintrag enthält keine Mediendatei.');
        }
        $name = (string) ($entry->getSnapshot()['storage_name'] ?? '');
        try {
            $hash = $this->fileHash($name);
        } catch (\RuntimeException $exception) {
            throw new \DomainException($exception->getMessage(), previous: $exception);
        }
        if ($hash !== $entry->getFileHash()) {
            throw new \DomainException('Die gesicherte Datei wurde verändert. Eine manuelle Prüfung ist erforderlich.');
        }
        return $this->storage->pathForName($name);
    }

    private function removeEntry(RecycleBinEntry $entry): bool
    {
        $retainedFile = false;
        if ($entry->getObjectType() === 'media') {
            $this->continuity->lockClub($entry->getClub());
            $name = (string) ($entry->getSnapshot()['storage_name'] ?? '');
            $path = $this->storage->pathForName($name);
            $connection = $this->em->getConnection();
            if ((int) $connection->fetchOne('SELECT COUNT(*) FROM media_file WHERE storage_name = ?', [$name]) !== 0
                || (int) $connection->fetchOne('SELECT COUNT(*) FROM club_event_document WHERE storage_name = ?', [$name]) !== 0) {
                throw new \RuntimeException('Papierkorbdatei wird erneut verwendet; Bereinigung abgebrochen.');
            }
            $snapshotName = $connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
                ? "JSON_UNQUOTE(JSON_EXTRACT(snapshot, '$.storage_name'))"
                : "JSON_EXTRACT(snapshot, '$.storage_name')";
            $retainedFile = (int) $connection->fetchOne(
                "SELECT COUNT(*) FROM recycle_bin_entry WHERE id <> ? AND object_type = 'media' AND ".$snapshotName.' = ?',
                [$entry->getId(), $name],
            ) > 0;
            if ($retainedFile) {
                $this->logger->notice('Recycle bin file retained for another entry.', ['entry_id' => $entry->getId()]);
            } elseif (is_link($path) || (file_exists($path) && $this->fileHash($name) !== $entry->getFileHash())) {
                throw new \RuntimeException('Papierkorbdatei ist verändert oder wird erneut verwendet; Bereinigung abgebrochen.');
            } elseif (file_exists($path)) {
                if (!unlink($path)) {
                    throw new \RuntimeException('Papierkorbdatei konnte nicht gelöscht werden.');
                }
            } else {
                $this->logger->warning('Recycle bin file was already absent.', ['entry_id' => $entry->getId()]);
            }
        }
        $this->em->remove($entry);
        $this->em->flush();
        return $retainedFile;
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
