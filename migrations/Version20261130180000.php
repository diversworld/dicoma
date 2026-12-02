<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130180000 extends AbstractMigration
{
    public function getDescription(): string { return 'Preserve the existing portal message publication'; }
    public function isTransactional(): bool { return false; }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Only MySQL/MariaDB is supported.');
        $this->addSql('CREATE TABLE frontend_publication (id INT AUTO_INCREMENT NOT NULL, club_id INT NOT NULL, feature_key VARCHAR(80) NOT NULL, portal_enabled TINYINT(1) NOT NULL, INDEX IDX_F24BEF5D61190A32 (club_id), UNIQUE INDEX uniq_frontend_publication_club_key (club_id, feature_key), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE frontend_publication ADD CONSTRAINT FK_FRONTEND_PUBLICATION_CLUB FOREIGN KEY (club_id) REFERENCES club (id) ON DELETE CASCADE');
        $this->addSql("INSERT INTO frontend_publication (club_id, feature_key, portal_enabled) SELECT id, 'messages', 1 FROM club");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Only MySQL/MariaDB is supported.');
        $this->addSql('DROP TABLE frontend_publication');
    }
}
