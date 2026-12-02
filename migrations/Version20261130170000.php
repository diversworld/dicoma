<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130170000 extends AbstractMigration
{
    public function getDescription(): string { return 'Allow a published CMS page on the club information page'; }
    public function isTransactional(): bool { return false; }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Only MySQL/MariaDB is supported.');
        $this->addSql('ALTER TABLE website_display_settings ADD club_page_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_3144C18010EC666 ON website_display_settings (club_page_id)');
        $this->addSql('ALTER TABLE website_display_settings ADD CONSTRAINT FK_WEBSITE_SETTINGS_CLUB_PAGE FOREIGN KEY (club_page_id) REFERENCES website_publication (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Only MySQL/MariaDB is supported.');
        $this->addSql('ALTER TABLE website_display_settings DROP FOREIGN KEY FK_WEBSITE_SETTINGS_CLUB_PAGE');
        $this->addSql('DROP INDEX IDX_3144C18010EC666 ON website_display_settings');
        $this->addSql('ALTER TABLE website_display_settings DROP club_page_id');
    }
}
