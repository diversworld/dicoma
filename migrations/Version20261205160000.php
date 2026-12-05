<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create recycle bin for website publications, standalone events and media';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Only MySQL/MariaDB is supported.');
        $this->addSql("CREATE TABLE recycle_bin_entry (id INT AUTO_INCREMENT NOT NULL, club_id INT NOT NULL, image_id INT DEFAULT NULL, object_type VARCHAR(32) NOT NULL, object_id INT NOT NULL, title VARCHAR(180) NOT NULL, deleted_by VARCHAR(180) NOT NULL, deleted_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', expires_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', snapshot JSON NOT NULL COMMENT '(DC2Type:json)', file_hash VARCHAR(64) DEFAULT NULL, INDEX IDX_AC9B19E461190A32 (club_id), INDEX IDX_AC9B19E43DA5256D (image_id), INDEX idx_recycle_bin_expiry (expires_at), PRIMARY KEY(id), CONSTRAINT FK_RECYCLE_CLUB FOREIGN KEY (club_id) REFERENCES club (id) ON DELETE RESTRICT, CONSTRAINT FK_RECYCLE_IMAGE FOREIGN KEY (image_id) REFERENCES media_file (id) ON DELETE RESTRICT) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB");
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Papierkorbeinträge dürfen nicht durch einen automatischen Rollback gelöscht werden.');
    }
}
