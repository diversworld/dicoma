<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205163000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track recycle-bin actors for privacy anonymization';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Only MySQL/MariaDB is supported.');
        $this->addSql('ALTER TABLE recycle_bin_entry ADD deleted_by_user_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_recycle_bin_actor ON recycle_bin_entry (deleted_by_user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Die Zuordnung für Datenschutzbereinigungen darf nicht automatisch entfernt werden.');
    }
}
