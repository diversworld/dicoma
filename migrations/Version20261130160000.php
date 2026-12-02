<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130160000 extends AbstractMigration
{
    public function getDescription(): string { return 'Create always-public editable legal pages for each existing club'; }
    public function isTransactional(): bool { return false; }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Only MySQL/MariaDB is supported.');
        $this->addSql('CREATE TABLE website_legal_page (id INT AUTO_INCREMENT NOT NULL, club_id INT NOT NULL, page_type VARCHAR(20) NOT NULL, body LONGTEXT NOT NULL, INDEX IDX_B85C96B261190A32 (club_id), UNIQUE INDEX uniq_website_legal_page_club_type (club_id, page_type), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE website_legal_page ADD CONSTRAINT FK_LEGAL_PAGE_CLUB FOREIGN KEY (club_id) REFERENCES club (id) ON DELETE CASCADE');
        $this->addSql("INSERT INTO website_legal_page (club_id, page_type, body) SELECT id, 'imprint', '' FROM club");
        $this->addSql("INSERT INTO website_legal_page (club_id, page_type, body) SELECT id, 'privacy', '' FROM club");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Only MySQL/MariaDB is supported.');
        $this->addSql('DROP TABLE website_legal_page');
    }
}
