<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add optional tank manufacturer and BAZ number without altering existing values';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Only MySQL/MariaDB is supported.');
        $manager = $this->connection->createSchemaManager();
        $table = $manager->introspectTable('tank');
        $columns = $table->getColumns();
        $lengths = ['baz_number' => [20, 50], 'manufacturer' => [120, 255]];
        foreach ($lengths as $name => $allowedLengths) {
            $column = $columns[$name] ?? null;
            $this->abortIf($column !== null && ($column->getType()->getName() !== Types::STRING || $column->getFixed()
                || !in_array($column->getLength(), $allowedLengths, true) || $column->getNotnull()),
                'Unerwartetes Schema für tank.'.$name.'; vor der Migration manuell prüfen.');
        }
        $target = clone $table;
        foreach ($lengths as $name => $allowedLengths) {
            $length = $allowedLengths[1];
            if (!isset($columns[$name])) {
                $target->addColumn($name, Types::STRING, ['length' => $length, 'notnull' => false]);
            } elseif ($columns[$name]->getLength() !== $length) {
                $target->getColumn($name)->setLength($length);
            }
        }
        $diff = $manager->createComparator()->compareTables($table, $target);
        foreach ($this->connection->getDatabasePlatform()->getAlterTableSQL($diff) as $sql) {
            $this->addSql($sql);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Die Tankangaben dürfen beim Rollback nicht automatisch gelöscht werden.');
    }
}
