<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store fill fee calculation basis (rate + volume) on equipment fill charges';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Only MySQL/MariaDB is supported.');

        $this->addSql('ALTER TABLE equipment_fill_charge ADD calculation_rate_cents_per_bar_liter INT DEFAULT NULL');
        $this->addSql('ALTER TABLE equipment_fill_charge ADD calculation_volume_liters_tenths INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Berechnungsbasis soll historisch nachvollziehbar bleiben.');
    }
}

