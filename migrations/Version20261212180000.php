<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add compressor configuration (filling stations) and store filling stations on fill sessions';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Only MySQL/MariaDB is supported.');

        $this->addSql('CREATE TABLE compressor_configuration (id INT AUTO_INCREMENT NOT NULL, club_id INT NOT NULL, name VARCHAR(100) NOT NULL, filling_stations SMALLINT NOT NULL, UNIQUE INDEX uniq_compressor_configuration_club_name (club_id, name), INDEX IDX_17C1D7D0B1239F5A (club_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE compressor_configuration ADD CONSTRAINT FK_17C1D7D0B1239F5A FOREIGN KEY (club_id) REFERENCES club (id)');

        $this->addSql('ALTER TABLE compressor_fill_session ADD filling_stations SMALLINT NOT NULL DEFAULT 4');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Kompressor-Konfigurationen sollen historisch nachvollziehbar bleiben.');
    }
}

