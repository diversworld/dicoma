<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MigrationChainTest extends TestCase
{
    private ?Connection $server = null;
    private ?Connection $connection = null;
    private ?string $database = null;

    protected function setUp(): void
    {
        $url = $_ENV['MIGRATION_TEST_DATABASE_URL'] ?? $_SERVER['MIGRATION_TEST_DATABASE_URL'] ?? getenv('MIGRATION_TEST_DATABASE_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('Set MIGRATION_TEST_DATABASE_URL to a MySQL/MariaDB server with CREATE DATABASE permission.');
        }

        $this->server = DriverManager::getConnection(['url' => $url]);
        self::assertInstanceOf(AbstractMySQLPlatform::class, $this->server->getDatabasePlatform());
        $database = 'dicoma_migration_test_' . bin2hex(random_bytes(8));
        $this->server->executeStatement('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->database = $database;
        $params = $this->server->getParams();
        unset($params['url']);
        $params['dbname'] = $database;
        $this->connection = DriverManager::getConnection($params);
        self::assertSame($database, $this->connection->fetchOne('SELECT DATABASE()'));
    }

    protected function tearDown(): void
    {
        $this->connection?->close();
        if ($this->database !== null) {
            $this->server?->executeStatement('DROP DATABASE `' . $this->database . '`');
        }
        $this->server?->close();
        parent::tearDown();
    }

    public function testFreshInstallationMatchesMappingAndHasNoPendingMigrations(): void
    {
        $this->migrate('latest');

        $this->assertSchemaMatchesMapping();

        $factory = $this->factory();
        $latest = $factory->getVersionAliasResolver()->resolveVersionAlias('latest');
        self::assertCount(0, $factory->getMigrationPlanCalculator()->getPlanUntilVersion($latest));

        $this->expectException(IrreversibleMigration::class);
        $this->migrate('20261016194500');
    }

    public function testRecycleBinMigrationMatchesItsMappingAndProtectsReferences(): void
    {
        $this->connection->executeStatement('CREATE TABLE club (id INT NOT NULL PRIMARY KEY) ENGINE = InnoDB');
        $this->connection->executeStatement('CREATE TABLE media_file (id INT NOT NULL PRIMARY KEY) ENGINE = InnoDB');
        require_once dirname(__DIR__, 2).'/migrations/Version20261205160000.php';
        $migration = new \DoctrineMigrations\Version20261205160000($this->connection, new \Psr\Log\NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        require_once dirname(__DIR__, 2).'/migrations/Version20261205163000.php';
        $actorMigration = new \DoctrineMigrations\Version20261205163000($this->connection, new \Psr\Log\NullLogger());
        $actorMigration->up(new Schema());
        foreach ($actorMigration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $validator = new SchemaValidator(EntityManager::create($this->connection, $config));
        self::assertSame([], array_values(array_filter(
            $validator->getUpdateSchemaList(),
            static fn (string $sql): bool => preg_match('/\brecycle_bin_entry\b/i', $sql) === 1,
        )));
        $this->connection->insert('club', ['id' => 1]);
        $this->connection->insert('media_file', ['id' => 1]);
        $this->connection->insert('recycle_bin_entry', [
            'club_id' => 1, 'image_id' => 1, 'object_type' => 'publication', 'object_id' => 1,
            'title' => 'Synthetic', 'deleted_by' => 'test', 'deleted_at' => '2026-01-01 00:00:00',
            'expires_at' => '2026-01-31 00:00:00', 'snapshot' => '{}',
        ]);
        try {
            $this->connection->delete('media_file', ['id' => 1]);
            self::fail('A recycled publication must protect its image.');
        } catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException) {
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_file'));
        }
    }

    public function testTankMetadataMigrationPreservesRecordsAndExistingColumns(): void
    {
        $this->connection->executeStatement('CREATE TABLE tank (id INT NOT NULL PRIMARY KEY, manufacturer VARCHAR(255) DEFAULT NULL) ENGINE = InnoDB');
        $this->connection->insert('tank', ['id' => 1, 'manufacturer' => 'Existing manufacturer']);
        require_once dirname(__DIR__, 2).'/migrations/Version20261205170000.php';
        $migration = new \DoctrineMigrations\Version20261205170000($this->connection, new \Psr\Log\NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        self::assertSame(['id' => 1, 'manufacturer' => 'Existing manufacturer', 'baz_number' => null],
            $this->connection->fetchAssociative('SELECT id, manufacturer, baz_number FROM tank WHERE id = 1'));
        $again = new \DoctrineMigrations\Version20261205170000($this->connection, new \Psr\Log\NullLogger());
        $again->up(new Schema());
        self::assertSame([], $again->getSql());
    }

    public function testTankMetadataMigrationPreservesExistingWideColumns(): void
    {
        $this->connection->executeStatement('CREATE TABLE tank (id INT NOT NULL PRIMARY KEY, baz_number VARCHAR(50) DEFAULT NULL, manufacturer VARCHAR(255) DEFAULT NULL) ENGINE = InnoDB');
        $baz = str_repeat('B', 50); $manufacturer = str_repeat('M', 255);
        $this->connection->insert('tank', ['id' => 1, 'baz_number' => $baz, 'manufacturer' => $manufacturer]);
        require_once dirname(__DIR__, 2).'/migrations/Version20261205170000.php';
        $migration = new \DoctrineMigrations\Version20261205170000($this->connection, new \Psr\Log\NullLogger());
        $migration->up(new Schema());
        self::assertSame([], $migration->getSql());
        self::assertSame(['baz_number' => $baz, 'manufacturer' => $manufacturer],
            $this->connection->fetchAssociative('SELECT baz_number, manufacturer FROM tank WHERE id = 1'));
    }

    public function testTankMetadataMigrationWidensLegacyColumnsWithoutLosingValues(): void
    {
        $this->connection->executeStatement("CREATE TABLE tank (id INT NOT NULL PRIMARY KEY, baz_number VARCHAR(20) COLLATE utf8mb4_bin DEFAULT 'legacy' COMMENT 'test', manufacturer VARCHAR(120) DEFAULT NULL) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB");
        $this->connection->insert('tank', ['id' => 1, 'baz_number' => 'Original', 'manufacturer' => 'Existing manufacturer']);
        require_once dirname(__DIR__, 2).'/migrations/Version20261205170000.php';
        $migration = new \DoctrineMigrations\Version20261205170000($this->connection, new \Psr\Log\NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        self::assertSame(['baz_number' => 'Original', 'manufacturer' => 'Existing manufacturer'],
            $this->connection->fetchAssociative('SELECT baz_number, manufacturer FROM tank WHERE id = 1'));
        $columns = $this->connection->createSchemaManager()->listTableColumns('tank');
        self::assertSame(50, $columns['baz_number']->getLength());
        self::assertSame(255, $columns['manufacturer']->getLength());
        self::assertSame('legacy', $columns['baz_number']->getDefault());
        self::assertSame('test', $columns['baz_number']->getComment());
        self::assertSame('utf8mb4_bin', $columns['baz_number']->getPlatformOption('collation'));
    }

    public function testTankMetadataMigrationRejectsUnexpectedColumnsBeforeChanges(): void
    {
        $this->connection->executeStatement('CREATE TABLE tank (id INT NOT NULL PRIMARY KEY, manufacturer VARCHAR(5) DEFAULT NULL) ENGINE = InnoDB');
        require_once dirname(__DIR__, 2).'/migrations/Version20261205170000.php';
        $migration = new \DoctrineMigrations\Version20261205170000($this->connection, new \Psr\Log\NullLogger());
        try {
            $migration->up(new Schema());
            self::fail('Unexpected columns must abort the migration.');
        } catch (AbortMigration $exception) {
            self::assertStringContainsString('tank.manufacturer', $exception->getMessage());
            self::assertFalse($this->connection->createSchemaManager()->introspectTable('tank')->hasColumn('baz_number'));
            self::assertSame([], $migration->getSql());
        }
    }

    public function testMediaRecycleAndSharedFilePurgeOnMariaDb(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $em = EntityManager::create($this->connection, $config);
        $tool = new \Doctrine\ORM\Tools\SchemaTool($em);
        $tool->createSchema(array_map($em->getClassMetadata(...), [
            \App\Entity\Club::class, \App\Entity\MediaFolder::class,
            \App\Entity\MediaFile::class, \App\Entity\RecycleBinEntry::class,
        ]));
        $this->connection->executeStatement('CREATE TABLE club_event_document (id INT NOT NULL PRIMARY KEY, storage_name VARCHAR(80) NOT NULL) ENGINE = InnoDB');
        $root = sys_get_temp_dir().'/dicoma-recycle-mariadb-'.bin2hex(random_bytes(8));
        mkdir($root, 0700);
        $name = str_repeat('a', 40).'.pdf';
        $path = $root.'/files/website_media/'.$name;
        try {
            $club = (new \App\Entity\Club())->setName('Recycle migration test');
            $em->persist($club); $em->flush();
            $storage = new \App\Service\MediaFileStorage($root);
            $logger = new \Psr\Log\NullLogger();
            $bin = new \App\Service\RecycleBin(
                $em, $storage, new \App\Service\ClubEventConflictService($em),
                new \App\Service\MembershipRoleContinuity($em, $logger), $logger,
                \Symfony\Component\Validator\Validation::createValidator(),
            );
            $first = new \App\Entity\MediaFile($club, $name, 'first.pdf', 'application/pdf', 4, '');
            file_put_contents($storage->path($first), 'test');
            $em->persist($first); $em->flush();
            $this->connection->transactional(function () use ($bin, $em, $first): void {
                $bin->archive($first, 'test');
                $em->remove($first); $em->flush();
            });
            $firstEntry = $em->getRepository(\App\Entity\RecycleBinEntry::class)->findOneBy([]);
            $firstId = $firstEntry->getId();
            $second = new \App\Entity\MediaFile($club, $name, 'second.pdf', 'application/pdf', 4, '');
            $em->persist($second); $em->flush();
            $secondId = $second->getId();
            $this->connection->transactional(function () use ($bin, $em, $second): void {
                $bin->archive($second, 'test');
                $em->remove($second); $em->flush();
            });
            $this->connection->update('recycle_bin_entry', ['expires_at' => '2000-01-01 00:00:00'], ['id' => $firstId]);
            $em->clear();
            self::assertSame(1, $bin->purgeExpired(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))));
            self::assertSame('test', file_get_contents($path));
            $remaining = $em->getRepository(\App\Entity\RecycleBinEntry::class)->findOneBy([]);
            self::assertNotNull($remaining);
            $bin->restore($remaining->getId());
            $em->clear();
            self::assertNotNull($em->find(\App\Entity\MediaFile::class, $secondId));
            self::assertSame('test', file_get_contents($path));
        } finally {
            if (is_file($path)) { unlink($path); }
            if (is_file($root.'/files/.website-media-active')) { unlink($root.'/files/.website-media-active'); }
            foreach ([$root.'/files/website_media', $root.'/files', $root] as $directory) {
                if (is_dir($directory)) { rmdir($directory); }
            }
        }
    }

    public function testIndexAndApprovalMetadataAlignmentPreservesExistingRecords(): void
    {
        $previous = '0';
        foreach ($this->factory()->getMigrationPlanCalculator()->getMigrations()->getItems() as $migration) {
            $version = (string) $migration->getVersion();
            if ($version === 'DoctrineMigrations\\Version20261130231000') {
                break;
            }
            $previous = $version;
        }
        self::assertNotSame('0', $previous);
        $this->migrate($previous);

        $club = $this->createClub();
        $this->connection->insert('user', ['user' => 'schema-test', 'email' => 'schema@example.invalid', 'roles' => '[]', 'password' => 'unused', 'is_verified' => 1]);
        $user = (int) $this->connection->lastInsertId();
        $this->connection->insert('membership_application', [
            'club_id' => $club, 'firstname' => 'Test', 'lastname' => 'Person', 'email' => 'member@example.invalid',
            'birthday' => '1990-01-01', 'street' => 'Test street', 'postal_code' => '12345', 'city' => 'Test city',
            'status' => 'submitted', 'submitted_at' => '2026-11-20 10:00:00',
        ]);
        $application = (int) $this->connection->lastInsertId();
        $this->connection->insert('membership_application_approval', [
            'application_id' => $application, 'reviewer_id' => $user, 'reviewer_name' => 'Reviewer',
            'note' => 'Keep approval', 'approved_at' => '2026-11-21 11:12:13',
        ]);
        $this->connection->insert('club_document', [
            'club_id' => $club, 'created_by_id' => $user, 'title' => 'Document', 'category' => 'other',
            'status' => 'draft', 'member_visible' => 0, 'created_at' => '2026-11-20 10:00:00',
        ]);
        $document = (int) $this->connection->lastInsertId();
        $documentVersion = [
            'document_id' => $document, 'uploaded_by_id' => $user, 'approved_by_id' => $user,
            'version' => 1, 'storage_name' => 'synthetic', 'original_name' => 'test.pdf',
            'mime_type' => 'application/pdf', 'size' => 123, 'uploaded_at' => '2026-11-20 10:00:00',
            'approved_at' => '2026-11-21 11:12:13',
        ];
        $this->connection->insert('club_document_version', $documentVersion);
        $this->connection->insert('board_meeting', [
            'club_id' => $club, 'created_by_id' => $user, 'title' => 'Meeting',
            'starts_at' => '2026-11-20 10:00:00', 'status' => 'planned', 'created_at' => '2026-11-19 10:00:00',
        ]);
        $meeting = (int) $this->connection->lastInsertId();
        $this->connection->insert('board_meeting_participant', ['meeting_id' => $meeting, 'user_id' => $user]);
        $this->connection->insert('finance_account', [
            'club_id' => $club, 'code' => 'A', 'name' => 'Cash', 'type' => 'asset', 'active' => 1,
            'created_at' => '2026-11-20 10:00:00',
        ]);
        $debit = (int) $this->connection->lastInsertId();
        $this->connection->insert('finance_account', [
            'club_id' => $club, 'code' => 'B', 'name' => 'Income', 'type' => 'income', 'active' => 1,
            'created_at' => '2026-11-20 10:00:00',
        ]);
        $credit = (int) $this->connection->lastInsertId();
        $transaction = [
            'club_id' => $club, 'debit_account_id' => $debit, 'credit_account_id' => $credit,
            'effective_at' => '2026-11-20', 'amount_cents' => 1234, 'description' => 'Keep transaction',
            'source_key' => 'synthetic-1', 'actor' => 'Reviewer', 'created_at' => '2026-11-20 10:00:00',
        ];
        $this->connection->insert('finance_transaction', $transaction);
        $firstTransaction = (int) $this->connection->lastInsertId();
        $transaction['source_key'] = 'synthetic-2';
        $this->connection->insert('finance_transaction', $transaction);
        $this->connection->update('finance_transaction', ['reversed_by_id' => (int) $this->connection->lastInsertId()], ['id' => $firstTransaction]);
        $this->connection->insert('privacy_policy', ['club_id' => $club]);

        $tables = ['club', 'user', 'membership_application', 'membership_application_approval', 'club_document', 'club_document_version', 'board_meeting', 'board_meeting_participant', 'finance_account', 'finance_transaction', 'privacy_policy'];
        $records = [];
        foreach ($tables as $table) {
            $records[$table] = $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->connection->quoteIdentifier($table));
        }
        $before = $this->connection->createSchemaManager()->introspectSchema();
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $validator = new SchemaValidator(EntityManager::create($this->connection, $config));
        $beforeDiff = $validator->getUpdateSchemaList();
        self::assertNotEmpty(array_filter($beforeDiff, static fn (string $sql): bool => str_contains($sql, 'membership_application_approval')));
        self::assertNotEmpty(array_filter($beforeDiff, static fn (string $sql): bool => str_contains($sql, 'sepa_direct_debit_item')));
        self::assertEmpty(array_filter($beforeDiff, static fn (string $sql): bool => str_contains($sql, 'DROP INDEX UNIQ_CLUB_DOCUMENT_VERSION')));

        $this->connection->executeStatement('ALTER TABLE board_task RENAME INDEX fk_board_task_resolution TO idx_unexpected_resolution');
        try {
            $this->migrate('20261130231000');
            self::fail('An unexpected index must abort before any DDL.');
        } catch (AbortMigration $exception) {
            self::assertStringContainsString('board_task', $exception->getMessage());
        }
        self::assertTrue($this->connection->createSchemaManager()->introspectTable('sepa_direct_debit_item')->hasIndex('fk_sepa_item_charge'));
        $this->connection->executeStatement('ALTER TABLE board_task RENAME INDEX idx_unexpected_resolution TO fk_board_task_resolution');
        $this->connection->executeStatement("ALTER TABLE membership_application_approval MODIFY approved_at DATETIME(6) NOT NULL");
        try {
            $this->migrate('20261130231000');
            self::fail('Unexpected timestamp precision must abort before any DDL.');
        } catch (AbortMigration $exception) {
            self::assertStringContainsString('approved_at', $exception->getMessage());
        }
        self::assertTrue($this->connection->createSchemaManager()->introspectTable('sepa_direct_debit_item')->hasIndex('fk_sepa_item_charge'));
        $this->connection->executeStatement("ALTER TABLE membership_application_approval MODIFY approved_at DATETIME NOT NULL");
        $this->connection->executeStatement('ALTER TABLE sepa_direct_debit_item RENAME INDEX fk_sepa_item_charge TO IDX_EE77BE6355284914');

        $this->migrate('20261130231000');
        $after = $this->connection->createSchemaManager()->introspectSchema();
        $affected = ['sepa_direct_debit_item', 'sepa_direct_debit_batch', 'finance_annual_close', 'finance_transaction', 'board_meeting', 'board_meeting_participant', 'privacy_policy', 'club_document_version', 'club_document', 'membership_policy', 'membership_application_approval', 'board_resolution', 'board_task'];
        $afterDiff = $validator->getUpdateSchemaList();
        foreach ($affected as $table) {
            self::assertEmpty(array_filter($afterDiff, static fn (string $sql): bool => preg_match('/\b' . preg_quote($table, '/') . '\b/i', $sql) === 1), $table);
        }
        foreach ($tables as $table) {
            self::assertSame($records[$table], $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->connection->quoteIdentifier($table)));
        }
        try {
            $this->connection->insert('club_document_version', $documentVersion);
            self::fail('Duplicate document versions must remain forbidden.');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM club_document_version'));
        }
        try {
            $this->connection->delete('user', ['id' => $user]);
            self::fail('Referenced users must remain protected by foreign keys.');
        } catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException) {
            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `user` WHERE id = ?', [$user]));
        }

        $this->migrate($previous);
        self::assertSame([], $this->schemaChangesTo($before));
        $this->migrate('20261130231000');
        self::assertSame([], $this->schemaChangesTo($after));
        foreach ($tables as $table) {
            self::assertSame($records[$table], $this->connection->fetchAllAssociative('SELECT * FROM ' . $this->connection->quoteIdentifier($table)));
        }
    }

    public function testIndexAlignmentDoesNotAlterAnExistingJsonCommentedTextColumn(): void
    {
        $this->migrate('20261130180000');
        $this->connection->executeStatement("ALTER TABLE finance_annual_close MODIFY balances LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT '(DC2Type:json)'");
        $club = $this->createClub();
        $this->connection->insert('user', ['user' => 'json-test', 'email' => 'json@example.invalid', 'roles' => '[]', 'password' => 'unused', 'is_verified' => 1]);
        $this->connection->insert('finance_annual_close', [
            'club_id' => $club, 'closed_by_id' => (int) $this->connection->lastInsertId(), 'year' => 2026,
            'income_cents' => 42, 'expense_cents' => 10, 'balances' => '{"account":32}',
            'sha256' => str_repeat('a', 64), 'closed_at' => '2026-11-30 12:00:00',
        ]);
        $before = $this->connection->fetchAllAssociative('SELECT * FROM finance_annual_close');
        $metadataSql = "SELECT DATA_TYPE, COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME, COLUMN_COMMENT, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_annual_close' AND COLUMN_NAME = 'balances'";
        $metadata = $this->connection->fetchAssociative($metadataSql);

        $this->migrate('20261130231000');
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM finance_annual_close'));
        self::assertSame($metadata, $this->connection->fetchAssociative($metadataSql));
        $this->migrate('20261130180000');
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM finance_annual_close'));
        self::assertSame($metadata, $this->connection->fetchAssociative($metadataSql));
        $this->migrate('20261130231000');
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM finance_annual_close'));
        self::assertSame($metadata, $this->connection->fetchAssociative($metadataSql));
    }

    public function testWebsiteSettingsAndPortalPublicationMigrationsPreserveExistingClubs(): void
    {
        $this->migrate('20261130160000');
        $first = $this->createClub();
        $second = $this->createClub();
        $this->connection->insert('website_display_settings', ['club_id' => $first, 'articles_per_page' => 17, 'events_per_page' => 23]);
        $this->connection->insert('website_publication', [
            'club_id' => $first, 'kind' => 'page', 'title' => 'Existing page', 'summary' => 'Summary',
            'body' => 'Keep content', 'published' => 1, 'publish_at' => '2026-11-20 12:00:00',
            'location' => '', 'history' => '[]',
        ]);
        $clubs = $this->connection->fetchAllAssociative('SELECT * FROM club ORDER BY id');
        $settings = $this->connection->fetchAllAssociative('SELECT * FROM website_display_settings ORDER BY club_id');
        $publications = $this->connection->fetchAllAssociative('SELECT * FROM website_publication ORDER BY id');

        $this->migrate('20261130170000');
        $upgradedSettings = $this->connection->fetchAllAssociative('SELECT * FROM website_display_settings ORDER BY club_id');
        self::assertNull($upgradedSettings[0]['club_page_id']);
        unset($upgradedSettings[0]['club_page_id']);
        self::assertSame($settings, $upgradedSettings);
        self::assertSame($clubs, $this->connection->fetchAllAssociative('SELECT * FROM club ORDER BY id'));
        self::assertSame($publications, $this->connection->fetchAllAssociative('SELECT * FROM website_publication ORDER BY id'));

        $table = $this->connection->createSchemaManager()->introspectTable('website_display_settings');
        self::assertSame(['club_page_id'], $table->getIndex('IDX_3144C18010EC666')->getColumns());
        $clubPageForeignKeys = array_values(array_filter($table->getForeignKeys(), static fn ($fk): bool => $fk->getLocalColumns() === ['club_page_id']));
        self::assertCount(1, $clubPageForeignKeys);
        self::assertSame('website_publication', $clubPageForeignKeys[0]->getForeignTableName());
        self::assertSame(['id'], $clubPageForeignKeys[0]->getForeignColumns());
        self::assertSame('SET NULL', strtoupper($clubPageForeignKeys[0]->onDelete()));

        $this->migrate('20261130180000');
        self::assertSame(
            [['club_id' => $first, 'feature_key' => 'messages', 'portal_enabled' => 1], ['club_id' => $second, 'feature_key' => 'messages', 'portal_enabled' => 1]],
            $this->connection->fetchAllAssociative('SELECT club_id, feature_key, portal_enabled FROM frontend_publication ORDER BY club_id')
        );
        self::assertSame($clubs, $this->connection->fetchAllAssociative('SELECT * FROM club ORDER BY id'));
        self::assertSame($publications, $this->connection->fetchAllAssociative('SELECT * FROM website_publication ORDER BY id'));
        self::assertNull($this->connection->fetchOne('SELECT club_page_id FROM website_display_settings WHERE club_id = ?', [$first]));
        $later = $this->createClub();
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM frontend_publication WHERE club_id = ?', [$later]));
        self::assertFalse((new \App\Entity\FrontendPublication(new \App\Entity\Club()))->isPortalEnabled());

        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $validator = new SchemaValidator(EntityManager::create($this->connection, $config));
        foreach (['website_display_settings', 'frontend_publication'] as $name) {
            self::assertEmpty(array_filter($validator->getUpdateSchemaList(), static fn (string $sql): bool => preg_match('/\b' . preg_quote($name, '/') . '\b/i', $sql) === 1), $name);
        }
    }

    public function testLegalPageUpgradeSeedsExistingClubsAndCanBeReapplied(): void
    {
        $this->migrate('20261127130000');
        $first = $this->createClub();
        $second = $this->createClub();
        $before = $this->connection->fetchAllAssociative('SELECT * FROM club ORDER BY id');
        $this->migrate('latest');
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM club ORDER BY id'));
        foreach ([$first, $second] as $clubId) {
            $pages = $this->connection->fetchAllAssociative('SELECT page_type, body FROM website_legal_page WHERE club_id = ? ORDER BY page_type', [$clubId]);
            self::assertSame([['page_type' => 'imprint', 'body' => ''], ['page_type' => 'privacy', 'body' => '']], $pages);
        }
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $validator = new SchemaValidator(EntityManager::create($this->connection, $config));
        self::assertSame([], $validator->validateMapping());
        self::assertSame([], array_values(array_filter($validator->getUpdateSchemaList(), static fn (string $sql): bool => str_contains($sql, 'website_legal_page'))));
        $this->migrate('20261127130000');
        self::assertFalse($this->connection->createSchemaManager()->tablesExist(['website_legal_page']));
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM club ORDER BY id'));
        $this->migrate('latest');
        self::assertSame(4, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM website_legal_page'));
    }

    public function testDivisionModuleUpgradePreservesExistingAssignmentsAndLeavesTournamentUnassigned(): void
    {
        $this->migrate('20261030110000');
        $club = $this->createClub();
        $this->connection->insert('sport', ['club_id' => $club, 'name' => 'Diving', 'short_name' => 'dive', 'active' => 1, 'sort_order' => 0]);
        $sport = (int) $this->connection->lastInsertId();
        $this->connection->insert('person', ['firstname' => 'Existing', 'lastname' => 'Member']);
        $person = (int) $this->connection->lastInsertId();
        $this->connection->insert('member', ['club_id' => $club, 'person_id' => $person, 'membership_status' => 'active']);
        $member = (int) $this->connection->lastInsertId();
        $this->connection->insert('member_sport', ['member_id' => $member, 'sport_id' => $sport, 'status' => 'active']);
        $this->connection->insert('team', ['sport_id' => $sport, 'name' => 'Existing team', 'type' => 'team', 'active' => 1, 'sort_order' => 0]);
        $this->connection->insert('tournament', [
            'club_id' => $club, 'version' => 1, 'name' => 'Existing tournament', 'sport_code' => 'dive',
            'organizer' => 'Club', 'location' => 'Pool', 'starts_at' => '2027-01-01 09:00:00',
            'ends_at' => '2027-01-01 18:00:00', 'status' => 'open', 'fee_cents' => 0,
            'max_teams' => 8, 'min_players' => 0, 'max_players' => 12, 'win_points' => 3, 'draw_points' => 1, 'loss_points' => 0,
        ]);
        $tables = ['sport', 'member', 'member_sport', 'team', 'tournament'];
        $before = [];
        foreach ($tables as $table) { $before[$table] = $this->connection->fetchAllAssociative('SELECT * FROM '.$table); }

        $this->migrate('latest');

        foreach ($tables as $table) {
            $after = $this->connection->fetchAllAssociative('SELECT * FROM '.$table);
            if ($table === 'sport') {
                self::assertSame(1, (int) $after[0]['training_enabled']);
                self::assertSame(1, (int) $after[0]['competition_enabled']);
                unset($after[0]['training_enabled'], $after[0]['competition_enabled']);
            }
            if ($table === 'tournament') {
                self::assertNull($after[0]['division_id']);
                unset($after[0]['division_id']);
            }
            self::assertSame($before[$table], $after);
        }
        $this->assertSchemaMatchesMapping();
    }

    public function testRoleValidityUpgradePreservesExistingUnrestrictedRoles(): void
    {
        $this->migrate('20261108140000');
        $this->connection->insert('user', [
            'user' => 'role-migration', 'email' => 'role-migration@example.invalid',
            'roles' => '["ROLE_ADMIN","ROLE_INSTRUCTOR"]', 'password' => 'test', 'is_verified' => 1,
        ]);
        $before = $this->connection->fetchAssociative('SELECT * FROM `user` WHERE user = ?', ['role-migration']);
        $this->migrate('latest');
        $after = $this->connection->fetchAssociative('SELECT * FROM `user` WHERE user = ?', ['role-migration']);
        self::assertNull($after['role_validity']);
        unset($after['role_validity']);
        self::assertSame($before, $after);
        $this->assertSchemaMatchesMapping();
    }

    public function testFirstClubCreationIsSerializedAndRejectsAnotherClub(): void
    {
        $this->migrate('latest');
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $firstConnection = DriverManager::getConnection($this->connection->getParams());
        $secondConnection = DriverManager::getConnection($this->connection->getParams());
        $firstEm = EntityManager::create($firstConnection, $config);
        $secondEm = EntityManager::create($secondConnection, $config);
        $security = $this->createStub(\Symfony\Bundle\SecurityBundle\Security::class);
        $firstMode = new \App\Service\SingleClubMode(new \App\Service\PublicWebsite($firstEm, $security, 0), $firstEm);
        $secondMode = new \App\Service\SingleClubMode(new \App\Service\PublicWebsite($secondEm, $security, 0), $secondEm);
        $firstController = new \App\Controller\Admin\ClubCrudController($firstMode, $firstEm);
        $secondController = new \App\Controller\Admin\ClubCrudController($secondMode, $secondEm);
        $lockName = 'dicoma_club_'.substr(hash('sha256', (string) $firstConnection->getDatabase()), 0, 40);
        self::assertSame(1, (int) $firstConnection->fetchOne('SELECT GET_LOCK(?, 0)', [$lockName]));
        try {
            $secondController->persistEntity($secondEm, (new \App\Entity\Club())->setName('Concurrent'));
            self::fail('Concurrent first club creation must wait for the lock.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Vereinsanlage ist gesperrt', $exception->getMessage());
        } finally {
            self::assertSame(1, (int) $firstConnection->fetchOne('SELECT RELEASE_LOCK(?)', [$lockName]));
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM club'));
        $firstController->persistEntity($firstEm, (new \App\Entity\Club())->setName('First club'));
        try {
            $secondController->persistEntity($secondEm, (new \App\Entity\Club())->setName('Second club'));
            self::fail('A second club must not be created.');
        } catch (\Symfony\Component\Security\Core\Exception\AccessDeniedException $exception) {
            self::assertStringContainsString('keine weiteren Vereine', $exception->getMessage());
        }
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM club'));
        $firstConnection->close();
        $secondConnection->close();
    }

    public function testMembershipRoleSuccessionSerializesConcurrentStatusChanges(): void
    {
        $this->migrate('latest');
        $clubId = $this->createClub();
        $memberIds = [];
        foreach (['first', 'second'] as $name) {
            $this->connection->insert('person', ['firstname' => $name, 'lastname' => 'Synthetic', 'email' => $name.'@example.invalid']);
            $personId = (int) $this->connection->lastInsertId();
            $this->connection->insert('user', ['user' => $name, 'email' => $name.'@example.invalid', 'roles' => '["ROLE_INSTRUCTOR"]', 'password' => 'unused', 'is_verified' => 1, 'person_id' => $personId]);
            $userId = (int) $this->connection->lastInsertId();
            $this->connection->insert('member', ['club_id' => $clubId, 'person_id' => $personId, 'user_id' => $userId, 'membership_status' => 'active']);
            $memberIds[] = (int) $this->connection->lastInsertId();
        }
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $firstConnection = DriverManager::getConnection($this->connection->getParams());
        $secondConnection = DriverManager::getConnection($this->connection->getParams());
        $secondConnection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $firstEm = EntityManager::create($firstConnection, $config);
        $secondEm = EntityManager::create($secondConnection, $config);
        $logger = new \Psr\Log\NullLogger();
        $firstService = new \App\Service\MembershipService($firstEm, $logger, new \App\Service\MembershipRoleContinuity($firstEm, $logger), new \App\Service\FunctionSuccession($firstEm, false));
        $secondService = new \App\Service\MembershipService($secondEm, $logger, new \App\Service\MembershipRoleContinuity($secondEm, $logger), new \App\Service\FunctionSuccession($secondEm, false));
        $first = $firstEm->find(\App\Entity\Member::class, $memberIds[0]);
        $second = $secondEm->find(\App\Entity\Member::class, $memberIds[1]);
        $firstConnection->beginTransaction();
        try {
            $firstConnection->fetchOne('SELECT id FROM club WHERE id = ? FOR UPDATE', [$clubId]);
            try {
                $secondService->changeStatus($second, \App\Enum\MembershipStatus::SUSPENDED, 'second');
                self::fail('A concurrent status change must wait for the club lock.');
            } catch (\Doctrine\DBAL\Exception\LockWaitTimeoutException) {
                self::assertSame('active', $this->connection->fetchOne('SELECT membership_status FROM member WHERE id = ?', [$memberIds[1]]));
            }
            $firstService->changeStatus($first, \App\Enum\MembershipStatus::SUSPENDED, 'first');
            $firstConnection->commit();
            try {
                $secondService->changeStatus($second, \App\Enum\MembershipStatus::SUSPENDED, 'second');
                self::fail('The second status change must recheck the committed successor.');
            } catch (\DomainException $e) {
                self::assertStringContainsString('ROLE_INSTRUCTOR', $e->getMessage());
            }
            self::assertSame(['suspended', 'active'], $this->connection->fetchFirstColumn('SELECT membership_status FROM member WHERE id IN (?, ?) ORDER BY id', $memberIds));
        } finally {
            if ($firstConnection->isTransactionActive()) { $firstConnection->rollBack(); }
            $firstConnection->close();
            $secondConnection->close();
        }
    }

    public function testFunctionSuccessionSerializesAndRefreshesConcurrentStatusChanges(): void
    {
        $this->migrate('latest');
        $clubId = $this->createClub();
        $memberIds = [];
        $userIds = [];
        foreach (['first', 'second'] as $name) {
            $this->connection->insert('person', ['firstname' => $name, 'lastname' => 'Synthetic', 'email' => $name.'@example.invalid']);
            $personId = (int) $this->connection->lastInsertId();
            $this->connection->insert('user', ['user' => $name, 'email' => $name.'@example.invalid', 'roles' => '[]', 'password' => 'unused', 'is_verified' => 1, 'person_id' => $personId]);
            $userIds[] = (int) $this->connection->lastInsertId();
            $this->connection->insert('member', ['club_id' => $clubId, 'person_id' => $personId, 'user_id' => end($userIds), 'membership_status' => 'active']);
            $memberIds[] = (int) $this->connection->lastInsertId();
        }
        $this->connection->insert('club_function', ['club_id' => $clubId, 'name' => 'Ausbildung', 'permissions' => '["ROLE_INSTRUCTOR"]', 'successor_required' => 1]);
        $functionId = (int) $this->connection->lastInsertId();
        foreach ($userIds as $userId) {
            $this->connection->insert('club_function_assignment', ['club_function_id' => $functionId, 'user_id' => $userId]);
        }
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $firstConnection = DriverManager::getConnection($this->connection->getParams());
        $secondConnection = DriverManager::getConnection($this->connection->getParams());
        $secondConnection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $firstEm = EntityManager::create($firstConnection, $config);
        $secondEm = EntityManager::create($secondConnection, $config);
        $logger = new \Psr\Log\NullLogger();
        $firstService = new \App\Service\MembershipService($firstEm, $logger, new \App\Service\MembershipRoleContinuity($firstEm, $logger), new \App\Service\FunctionSuccession($firstEm, true));
        $secondService = new \App\Service\MembershipService($secondEm, $logger, new \App\Service\MembershipRoleContinuity($secondEm, $logger), new \App\Service\FunctionSuccession($secondEm, true));
        $first = $firstEm->find(\App\Entity\Member::class, $memberIds[0]);
        $second = $secondEm->find(\App\Entity\Member::class, $memberIds[1]);
        $secondEm->find(\App\Entity\Member::class, $memberIds[0]);
        $secondEm->getRepository(\App\Entity\ClubFunctionAssignment::class)->findBy(['clubFunction' => $functionId]);
        $firstConnection->beginTransaction();
        try {
            $firstConnection->fetchOne('SELECT id FROM club WHERE id = ? FOR UPDATE', [$clubId]);
            try {
                $secondService->changeStatus($second, \App\Enum\MembershipStatus::SUSPENDED, 'second');
                self::fail('A concurrent status change must wait for the club lock.');
            } catch (\Doctrine\DBAL\Exception\LockWaitTimeoutException) {
                self::assertSame('active', $this->connection->fetchOne('SELECT membership_status FROM member WHERE id = ?', [$memberIds[1]]));
            }
            $firstService->changeStatus($first, \App\Enum\MembershipStatus::SUSPENDED, 'first');
            $firstConnection->commit();
            try {
                $secondService->changeStatus($second, \App\Enum\MembershipStatus::SUSPENDED, 'second');
                self::fail('The second status change must recheck the committed function assignments.');
            } catch (\DomainException $exception) {
                self::assertStringContainsString('Ausbildung', $exception->getMessage());
            }
            self::assertSame(['suspended', 'active'], $this->connection->fetchFirstColumn('SELECT membership_status FROM member WHERE id IN (?, ?) ORDER BY id', $memberIds));
            self::assertSame([$userIds[1]], array_map('intval', $this->connection->fetchFirstColumn('SELECT user_id FROM club_function_assignment WHERE club_function_id = ?', [$functionId])));
        } finally {
            if ($firstConnection->isTransactionActive()) { $firstConnection->rollBack(); }
            $firstConnection->close();
            $secondConnection->close();
        }
    }

    public function testFunctionRoleImportRunsOnMigratedMariaDbSchema(): void
    {
        $this->migrate('latest');
        // DDL migrations can leave DBAL's nesting counter out of sync with MariaDB.
        $params = $this->connection->getParams();
        $this->connection->close();
        $this->connection = DriverManager::getConnection($params);
        $clubId = $this->createClub();
        $this->connection->insert('media_folder', ['club_id' => $clubId, 'name' => 'First level']);
        $folderId = (int) $this->connection->lastInsertId();
        $this->connection->insert('person', ['firstname' => 'Import', 'lastname' => 'Synthetic']);
        $personId = (int) $this->connection->lastInsertId();
        $this->connection->insert('user', [
            'user' => 'role-import', 'email' => 'role-import@example.invalid', 'roles' => '["ROLE_INSTRUCTOR","ROLE_PRESS_OFFICER"]',
            'role_validity' => '{"ROLE_INSTRUCTOR":{"startsAt":"2020-01-01","endsAt":"2999-12-31"}}',
            'password' => 'unused', 'is_verified' => 1, 'person_id' => $personId,
        ]);
        $userId = (int) $this->connection->lastInsertId();
        $this->connection->insert('member', ['club_id' => $clubId, 'person_id' => $personId, 'user_id' => $userId, 'membership_status' => 'active']);
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $em = EntityManager::create($this->connection, $config);
        $security = $this->createStub(\Symfony\Bundle\SecurityBundle\Security::class);
        $singleClub = new \App\Service\SingleClubMode(new \App\Service\PublicWebsite($em, $security, $clubId), $em);
        $continuity = new \App\Service\MembershipRoleContinuity($em, new \Psr\Log\NullLogger());
        $command = new \App\Command\MigrateFunctionRolesCommand(
            $em, $singleClub, $continuity, new \Symfony\Component\Security\Core\Role\RoleHierarchy([]),
            new \App\Command\CheckFunctionMigrationCommand($this->connection), true,
        );
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        self::assertSame('InnoDB', $this->connection->fetchOne("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user'"));
        self::assertSame(0, $this->connection->getTransactionNestingLevel(), 'Unexpected transaction left by schema migration.');
        $rolesBefore = $this->connection->fetchAssociative('SELECT roles, role_validity FROM `user` WHERE id = ?', [$userId]);
        self::assertSame(0, $tester->execute(['--dry-run' => true]), $tester->getDisplay());
        self::assertSame($rolesBefore, $this->connection->fetchAssociative('SELECT roles, role_validity FROM `user` WHERE id = ?', [$userId]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM club_function'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM club_function_assignment'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_folder_permission'));
        self::assertFalse($this->connection->isTransactionActive());
        $this->connection->insert('club_function', ['club_id' => $clubId, 'name' => 'Pressewart', 'permissions' => '[]', 'successor_required' => 0]);
        $conflictId = (int) $this->connection->lastInsertId();
        self::assertSame(1, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('widerspricht', $tester->getDisplay());
        self::assertSame($rolesBefore, $this->connection->fetchAssociative('SELECT roles, role_validity FROM `user` WHERE id = ?', [$userId]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM club_function'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM club_function_assignment'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_folder_permission'));
        self::assertFalse($this->connection->isTransactionActive());
        $this->connection->delete('club_function', ['id' => $conflictId]);
        self::assertSame(0, $tester->execute(['--confirm' => true]), $tester->getDisplay());
        self::assertSame('[]', $this->connection->fetchOne('SELECT roles FROM `user` WHERE id = ?', [$userId]));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM club_function_assignment WHERE user_id = ?', [$userId]));
        self::assertSame('2020-01-01', $this->connection->fetchOne(
            "SELECT a.starts_at FROM club_function_assignment a JOIN club_function f ON f.id = a.club_function_id WHERE a.user_id = ? AND f.name = 'Ausbilder / Trainer'",
            [$userId],
        ));
        self::assertSame(1, (int) $this->connection->fetchOne(
            "SELECT p.can_read FROM media_folder_permission p JOIN club_function f ON f.id = p.club_function_id WHERE f.name = 'Pressewart' AND p.folder_id = ?",
            [$folderId],
        ));
        self::assertNull($this->connection->fetchOne("SELECT root_read FROM club_function WHERE name = 'Pressewart'"));
        $this->connection->executeStatement('ALTER TABLE media_folder_permission DROP FOREIGN KEY FK_5DFEDFD0B9F6D08A');
        $this->connection->executeStatement('ALTER TABLE media_folder_permission DROP FOREIGN KEY FK_5DFEDFD0162CB942');
        $this->connection->executeStatement('ALTER TABLE media_folder_permission ENGINE = MyISAM');
        self::assertSame(1, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('InnoDB für Tabelle media_folder_permission', $tester->getDisplay());
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM club_function_assignment WHERE user_id = ?', [$userId]));
        self::assertFalse($this->connection->isTransactionActive());
    }

    public function testFolderPermissionMigrationRejectsNestedOverridesAndPreservesFirstLevelDecisions(): void
    {
        $this->migrate('20261114120000');
        $club = $this->createClub();
        $this->connection->insert('club_function', [
            'club_id' => $club, 'name' => 'Archiv', 'permissions' => '[]', 'successor_required' => 0,
            'root_read' => 1, 'root_upload' => 1, 'root_delete' => 1,
        ]);
        $function = (int) $this->connection->lastInsertId();
        $this->connection->insert('media_folder', ['club_id' => $club, 'name' => 'A']);
        $first = (int) $this->connection->lastInsertId();
        $this->connection->insert('media_folder', ['club_id' => $club, 'name' => 'B']);
        $second = (int) $this->connection->lastInsertId();
        $this->connection->insert('media_folder', ['club_id' => $club, 'parent_id' => $first, 'name' => 'Unterordner']);
        $child = (int) $this->connection->lastInsertId();
        $this->connection->insert('media_folder_permission', ['club_function_id' => $function, 'folder_id' => $first, 'can_read' => 0]);
        $this->connection->insert('media_folder_permission', ['club_function_id' => $function, 'folder_id' => $child, 'can_read' => 1]);
        try {
            $this->migrate('latest');
            self::fail('Nested exceptions must block the migration.');
        } catch (AbortMigration $exception) {
            self::assertStringContainsString('Unterordner enthalten eigene Berechtigungen', $exception->getMessage());
        }
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT root_read FROM club_function WHERE id = ?', [$function]));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_folder_permission'));
        $this->connection->delete('media_folder_permission', ['club_function_id' => $function, 'folder_id' => $child]);
        $this->migrate('latest');
        $firstRule = $this->connection->fetchAssociative('SELECT can_read, can_upload, can_edit, can_delete, version FROM media_folder_permission WHERE folder_id = ?', [$first]);
        self::assertSame(0, (int) $firstRule['can_read']);
        self::assertSame(1, (int) $firstRule['can_upload']);
        self::assertNull($firstRule['can_edit']);
        self::assertSame(1, (int) $firstRule['can_delete']);
        self::assertSame(2, (int) $firstRule['version']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT can_read FROM media_folder_permission WHERE folder_id = ?', [$second]));
        self::assertNull($this->connection->fetchOne('SELECT root_read FROM club_function WHERE id = ?', [$function]));
    }

    public function testModulePermissionUpgradeKeepsExistingRolesAndAssignments(): void
    {
        $this->migrate('20261115130000');
        $club = $this->createClub();
        $this->connection->insert('club_function', [
            'club_id' => $club, 'name' => 'Bestehend', 'permissions' => '["ROLE_INSTRUCTOR"]', 'successor_required' => 1,
        ]);
        $id = (int) $this->connection->lastInsertId();
        $before = $this->connection->fetchAssociative('SELECT * FROM club_function WHERE id = ?', [$id]);
        $this->migrate('latest');
        $after = $this->connection->fetchAssociative('SELECT * FROM club_function WHERE id = ?', [$id]);
        self::assertSame([], json_decode($after['module_permissions'], true, 512, JSON_THROW_ON_ERROR));
        unset($after['module_permissions']);
        self::assertSame($before, $after);
        $this->assertSchemaMatchesMapping();
    }

    public function testFileModuleMigrationKeepsExistingFolderAndAdministratorAccess(): void
    {
        $this->migrate('20261115140000');
        $club = $this->createClub();
        $this->connection->insert('media_folder', ['club_id' => $club, 'name' => 'Ablage']);
        $folder = (int) $this->connection->lastInsertId();
        $this->connection->insert('club_function', [
            'club_id' => $club, 'name' => 'Ablage', 'permissions' => '[]', 'successor_required' => 0,
        ]);
        $function = (int) $this->connection->lastInsertId();
        $this->connection->insert('media_folder_permission', [
            'club_function_id' => $function, 'folder_id' => $folder, 'can_read' => 1, 'can_edit' => 1, 'can_delete' => 0,
        ]);
        $this->connection->insert('club_function', [
            'club_id' => $club, 'name' => 'Vorstand', 'permissions' => '["ROLE_BOARD"]', 'successor_required' => 0,
        ]);
        $board = (int) $this->connection->lastInsertId();
        $this->connection->insert('club_function', [
            'club_id' => $club, 'name' => 'Ausdrücklich', 'permissions' => '[]', 'successor_required' => 0,
            'module_permissions' => '["finance:read"]',
        ]);
        $explicit = (int) $this->connection->lastInsertId();
        $this->migrate('latest');
        self::assertSame(['files:read', 'files:create', 'files:edit'], json_decode(
            $this->connection->fetchOne('SELECT module_permissions FROM club_function WHERE id = ?', [$function]), true, 512, JSON_THROW_ON_ERROR,
        ));
        self::assertSame(['files:read', 'files:create', 'files:edit', 'files:delete'], json_decode(
            $this->connection->fetchOne('SELECT module_permissions FROM club_function WHERE id = ?', [$board]), true, 512, JSON_THROW_ON_ERROR,
        ));
        self::assertSame(['finance:read'], json_decode(
            $this->connection->fetchOne('SELECT module_permissions FROM club_function WHERE id = ?', [$explicit]), true, 512, JSON_THROW_ON_ERROR,
        ));
    }

    public function testEventBookingUpgradePreservesExistingPublicationsAndMembers(): void
    {
        $this->migrate('20261025190000');
        $club = $this->createClub();
        $this->connection->insert('person', ['firstname' => 'Existing', 'lastname' => 'Member']);
        $this->connection->insert('member', ['club_id' => $club, 'person_id' => (int) $this->connection->lastInsertId(), 'membership_status' => 'active']);
        $members = $this->connection->fetchAllAssociative('SELECT * FROM member');
        $this->connection->insert('website_publication', ['club_id' => $club, 'version' => 1, 'kind' => 'event', 'title' => 'Existing announcement',
            'summary' => 'Existing', 'body' => 'Keep unchanged', 'published' => 1, 'publish_at' => '2026-01-01 10:00:00',
            'starts_at' => '2027-01-01 10:00:00', 'ends_at' => '2027-01-01 11:00:00', 'location' => 'Clubhouse', 'history' => '[]']);
        $publications = $this->connection->fetchAllAssociative('SELECT * FROM website_publication');
        $this->migrate('latest');
        self::assertSame($members, $this->connection->fetchAllAssociative('SELECT * FROM member'));
        $after = $this->connection->fetchAllAssociative('SELECT * FROM website_publication');
        self::assertNull($after[0]['image_id']);
        unset($after[0]['image_id']);
        self::assertSame($publications, $after);
        foreach (['club_event', 'club_event_registration', 'club_event_payment'] as $table) {
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table));
        }
        $this->assertSchemaMatchesMapping();
    }

    public function testWebsiteDisplaySettingsUpgradePreservesExistingData(): void
    {
        $this->migrate('20261028181000');
        $club = $this->createClub();
        $this->connection->insert('website_publication', ['club_id' => $club, 'version' => 1, 'kind' => 'article',
            'title' => 'Existing article', 'summary' => 'Existing', 'body' => 'Keep unchanged', 'published' => 1,
            'publish_at' => '2026-01-01 10:00:00', 'location' => '', 'history' => '[]']);
        $before = $this->connection->fetchAllAssociative('SELECT * FROM website_publication');
        $this->migrate('latest');
        $after = $this->connection->fetchAllAssociative('SELECT * FROM website_publication');
        self::assertNull($after[0]['image_id']);
        unset($after[0]['image_id']);
        self::assertSame($before, $after);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM website_display_settings'));
        $this->assertSchemaMatchesMapping();
    }

    public function testMediaUpgradePreservesExistingEventsAndPublications(): void
    {
        $this->migrate('20261029120000');
        $club = $this->createClub();
        $this->connection->insert('website_publication', ['club_id' => $club, 'version' => 1, 'kind' => 'article',
            'title' => 'Existing article', 'summary' => 'Existing', 'body' => 'Keep', 'published' => 1,
            'publish_at' => '2026-01-01 10:00:00', 'location' => '', 'history' => '[]']);
        $this->connection->insert('club_event', ['club_id' => $club, 'title' => 'Existing event', 'description' => 'Keep',
            'pricing' => 'paid', 'member_fee_cents' => 1000, 'guest_fee_cents' => 2000, 'starts_at' => '2027-01-01 10:00:00',
            'ends_at' => '2027-01-01 11:00:00', 'location' => 'Club', 'published' => 1, 'cancelled' => 0]);
        $publication = $this->connection->fetchAssociative('SELECT * FROM website_publication');
        $event = $this->connection->fetchAssociative('SELECT * FROM club_event');
        $this->migrate('latest');
        $afterPublication = $this->connection->fetchAssociative('SELECT * FROM website_publication');
        $afterEvent = $this->connection->fetchAssociative('SELECT * FROM club_event');
        self::assertNull($afterPublication['image_id']);
        self::assertNull($afterEvent['image_id']);
        unset($afterPublication['image_id'], $afterEvent['image_id']);
        self::assertSame($publication, $afterPublication);
        self::assertSame($event, $afterEvent);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_file'));
        $this->assertSchemaMatchesMapping();
    }

    public function testEventDocumentUpgradePreservesExistingRecords(): void
    {
        $this->migrate('20261029130000');
        $club = $this->createClub();
        $this->connection->insert('person', ['firstname' => 'Guest', 'lastname' => 'Example']);
        $person = (int) $this->connection->lastInsertId();
        $this->connection->insert('media_file', ['club_id' => $club, 'storage_name' => str_repeat('a', 40).'.pdf',
            'original_name' => 'public.pdf', 'mime_type' => 'application/pdf', 'size' => 100, 'alt_text' => '', 'created_at' => '2026-01-01 10:00:00']);
        $this->connection->insert('website_publication', ['club_id' => $club, 'version' => 1, 'kind' => 'article',
            'title' => 'Article', 'summary' => 'Summary', 'body' => 'Body', 'published' => 1,
            'publish_at' => '2026-01-01 10:00:00', 'location' => '', 'history' => '[]']);
        $this->connection->insert('club_event', ['club_id' => $club, 'title' => 'Event', 'description' => 'Body',
            'pricing' => 'paid', 'member_fee_cents' => 1000, 'guest_fee_cents' => 2000, 'starts_at' => '2027-01-01 10:00:00',
            'ends_at' => '2027-01-01 11:00:00', 'location' => 'Club', 'published' => 1, 'cancelled' => 0]);
        $event = (int) $this->connection->lastInsertId();
        $this->connection->insert('club_event_registration', ['event_id' => $event, 'person_id' => $person,
            'status' => 'registered', 'fee_cents' => 2000, 'tariff' => 'guest', 'registered_at' => '2026-01-01 10:00:00']);
        $registration = (int) $this->connection->lastInsertId();
        $this->connection->insert('club_event_payment', ['registration_id' => $registration, 'amount_cents' => 1000,
            'method' => 'cash', 'reference' => 'receipt', 'recorded_by' => 'admin', 'recorded_at' => '2026-01-01 10:00:00']);
        $tables = ['media_file', 'website_publication', 'club_event', 'club_event_registration', 'club_event_payment'];
        $before = [];
        foreach ($tables as $table) { $before[$table] = $this->connection->fetchAllAssociative('SELECT * FROM '.$table); }
        $this->migrate('latest');
        foreach ($tables as $table) {
            $after = $this->connection->fetchAllAssociative('SELECT * FROM '.$table);
            if ($table === 'media_file') {
                self::assertNull($after[0]['folder_id']);
                unset($after[0]['folder_id']);
            }
            self::assertSame($before[$table], $after);
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM club_event_document'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM media_folder'));
        $this->assertSchemaMatchesMapping();
    }

    public function testDivisionRoleUpgradePreservesExistingSportAssignments(): void
    {
        $this->migrate('20261029150000');
        $club = $this->createClub();
        $this->connection->insert('person', ['firstname' => 'Existing', 'lastname' => 'Member']);
        $person = (int) $this->connection->lastInsertId();
        $this->connection->insert('member', ['club_id' => $club, 'person_id' => $person, 'membership_status' => 'active']);
        $member = (int) $this->connection->lastInsertId();
        $this->connection->insert('sport', ['club_id' => $club, 'name' => 'Diving', 'active' => 1, 'sort_order' => 0]);
        $sport = (int) $this->connection->lastInsertId();
        $this->connection->insert('member_sport', ['member_id' => $member, 'sport_id' => $sport, 'status' => 'active']);
        $this->connection->insert('team', ['sport_id' => $sport, 'name' => 'Team', 'type' => 'team', 'active' => 1, 'sort_order' => 0]);
        $tables = ['sport', 'member', 'member_sport', 'team'];
        $before = [];
        foreach ($tables as $table) { $before[$table] = $this->connection->fetchAllAssociative('SELECT * FROM '.$table); }
        $this->migrate('latest');
        foreach ($tables as $table) {
            $after = $this->connection->fetchAllAssociative('SELECT * FROM '.$table);
            if ($table === 'sport') {
                self::assertSame(1, (int) $after[0]['training_enabled']);
                self::assertSame(1, (int) $after[0]['competition_enabled']);
                unset($after[0]['training_enabled'], $after[0]['competition_enabled']);
            }
            self::assertSame($before[$table], $after);
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM division_role_assignment'));
        $this->assertSchemaMatchesMapping();
    }

    public function testCourseDivisionUpgradeKeepsExistingCoursesUnreviewed(): void
    {
        $this->migrate('20261030100000');
        $club = $this->createClub();
        $this->connection->insert('courses', ['club_id' => $club, 'title' => 'Existing course', 'category' => 'beginner']);
        $course = (int) $this->connection->lastInsertId();
        $this->connection->insert('sport', ['club_id' => $club, 'name' => 'Diving', 'active' => 1, 'sort_order' => 0]);
        $before = $this->connection->fetchAssociative('SELECT * FROM courses WHERE id = ?', [$course]);
        $this->migrate('latest');
        $after = $this->connection->fetchAssociative('SELECT * FROM courses WHERE id = ?', [$course]);
        self::assertSame(0, (int) $after['division_reviewed']);
        unset($after['division_reviewed']);
        self::assertSame($before, $after);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM course_division'));
        $this->assertSchemaMatchesMapping();
    }

    #[DataProvider('barDutySnapshotModes')]
    public function testEventCapacityUsesCurrentReadAfterEarlierSnapshot(bool $snapshotIsolation): void
    {
        $mariaDb = str_contains($this->connection->fetchOne('SELECT VERSION()'), 'MariaDB');
        if ($snapshotIsolation && !$mariaDb) { self::markTestSkipped('MariaDB-specific snapshot isolation.'); }
        $this->migrate('latest');
        $clubId = $this->createClub();
        $ids = [];
        foreach (['Reader', 'Writer'] as $name) {
            $this->connection->insert('person', ['firstname' => $name, 'lastname' => 'Synthetic']);
            $ids[] = (int) $this->connection->lastInsertId();
        }
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $reader = DriverManager::getConnection($this->connection->getParams());
        $writer = DriverManager::getConnection($this->connection->getParams());
        $em = EntityManager::create($reader, $config);
        $event = new \App\Entity\ClubEvent($em->find(\App\Entity\Club::class, $clubId));
        $event->setTitle('Last place'); $event->setDescription('Synthetic'); $event->setLocation('Club');
        $event->setPricing('paid'); $event->setMemberFeeCents(1000); $event->setGuestFeeCents(2000);
        $event->setStartsAt(new \DateTimeImmutable('+3 days')); $event->setEndsAt(new \DateTimeImmutable('+4 days'));
        $event->setCapacity(1); $event->setPublished(true);
        $em->persist($event); $em->flush();
        $user = (new \App\Entity\User())->setUser('event-reader')->setIsVerified(true)->setPerson($em->find(\App\Entity\Person::class, $ids[0]));
        $workflow = new \App\Service\ClubEventBooking($em);
        if ($mariaDb) { $reader->executeStatement('SET SESSION innodb_snapshot_isolation = '.($snapshotIsolation ? '1' : '0')); }
        $reader->setTransactionIsolation(\Doctrine\DBAL\TransactionIsolationLevel::REPEATABLE_READ);
        $reader->beginTransaction();
        try {
            self::assertSame(0, (int) $reader->fetchOne('SELECT COUNT(*) FROM club_event_registration'));
            $writer->insert('club_event_registration', ['event_id' => $event->getId(), 'person_id' => $ids[1],
                'status' => 'registered', 'fee_cents' => 2000, 'tariff' => 'guest', 'registered_at' => '2026-01-01 10:00:00']);
            self::assertSame(0, (int) $reader->fetchOne('SELECT COUNT(*) FROM club_event_registration'));
            try {
                $registration = $workflow->register($event->getId(), $user);
                self::assertFalse($snapshotIsolation, 'Snapshot conflict must be rejected, not overbooked.');
                self::assertSame('waitlisted', $registration->getStatus());
            } catch (\DomainException $e) {
                self::assertTrue($snapshotIsolation);
                self::assertStringContainsString('Gleichzeitige Änderung', $e->getMessage());
            }
            self::assertSame(1, (int) $writer->fetchOne("SELECT COUNT(*) FROM club_event_registration WHERE status = 'registered'"));
        } finally {
            if ($reader->isTransactionActive()) { $reader->rollBack(); }
            $reader->close(); $writer->close();
        }
    }

    public function testEventIndexCorrectionPreservesExistingRegistrations(): void
    {
        $this->migrate('20261028180000');
        $club = $this->createClub();
        $this->connection->insert('person', ['firstname' => 'Event', 'lastname' => 'Participant']);
        $person = (int) $this->connection->lastInsertId();
        $this->connection->insert('club_event', ['club_id' => $club, 'title' => 'Keep event', 'description' => 'Keep details',
            'pricing' => 'paid', 'member_fee_cents' => 1000, 'guest_fee_cents' => 2000, 'starts_at' => '2027-01-01 10:00:00',
            'ends_at' => '2027-01-01 12:00:00', 'location' => 'Club', 'published' => 1, 'cancelled' => 0]);
        $event = (int) $this->connection->lastInsertId();
        $this->connection->insert('club_event_registration', ['event_id' => $event, 'person_id' => $person, 'status' => 'registered',
            'fee_cents' => 2000, 'tariff' => 'guest', 'registered_at' => '2026-01-01 10:00:00']);
        $before = $this->connection->fetchAllAssociative('SELECT * FROM club_event_registration');
        $this->connection->executeStatement('ALTER TABLE club_event RENAME INDEX IDX_9BC0201561190A32 TO idx_event_club');
        $this->connection->executeStatement('ALTER TABLE club_event_registration RENAME INDEX IDX_11085451217BBB47 TO idx_event_reg_person');
        $this->migrate('latest');
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM club_event_registration'));
        self::assertSame('Keep event', $this->connection->fetchOne('SELECT title FROM club_event WHERE id = ?', [$event]));
        $this->assertSchemaMatchesMapping();
    }

    public function testCompetitionUpgradePreservesExistingTeamsAndMemberships(): void
    {
        $this->migrate('20261024130000');
        $club = $this->createClub();
        $this->connection->insert('sport', ['club_id' => $club, 'name' => 'Underwater rugby', 'short_name' => 'uwr', 'active' => 1, 'sort_order' => 0]);
        $sport = (int) $this->connection->lastInsertId();
        $this->connection->insert('team', ['sport_id' => $sport, 'name' => 'Existing squad', 'type' => 'team', 'active' => 1, 'sort_order' => 0]);
        $team = (int) $this->connection->lastInsertId();
        $this->connection->insert('person', ['firstname' => 'Existing', 'lastname' => 'Player']);
        $person = (int) $this->connection->lastInsertId();
        $this->connection->insert('member', ['club_id' => $club, 'person_id' => $person, 'membership_status' => 'active']);
        $member = (int) $this->connection->lastInsertId();
        $this->connection->insert('team_member', ['team_id' => $team, 'member_id' => $member, 'role' => 'player', 'notes' => 'Keep roster evidence']);
        $assignment = (int) $this->connection->lastInsertId();
        $before = $this->connection->fetchAssociative('SELECT * FROM team_member WHERE id = ?', [$assignment]);
        $this->connection->executeStatement('CREATE TABLE competition_unmapped_legacy (id INT PRIMARY KEY, evidence VARCHAR(80))');
        $this->connection->insert('competition_unmapped_legacy', ['id' => 1, 'evidence' => 'Never drop unknown tables']);
        $this->migrate('latest');
        $after = $this->connection->fetchAssociative('SELECT * FROM team_member WHERE id = ?', [$assignment]);
        self::assertSame($before, array_intersect_key($after, $before));
        self::assertSame(0, (int) $after['competition_eligible']);
        self::assertNull($after['position']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM member'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM person'));
        self::assertSame('Never drop unknown tables', $this->connection->fetchOne('SELECT evidence FROM competition_unmapped_legacy'));
        self::assertTrue($this->connection->createSchemaManager()->tablesExist(['team_training', 'tournament', 'tournament_entry', 'tournament_player', 'tournament_match', 'tournament_payment', 'tournament_document']));
    }

    public function testBarDutyUpgradePreservesMembersAndEquipmentCashWithoutInventedObligations(): void
    {
        $this->migrate('20261025140000');
        $club = $this->createClub();
        $this->connection->insert('person', ['firstname' => 'Existing', 'lastname' => 'Member']);
        $this->connection->insert('member', ['club_id' => $club, 'person_id' => (int) $this->connection->lastInsertId(), 'membership_status' => 'active']);
        $before = $this->connection->fetchAllAssociative('SELECT * FROM member');
        $this->connection->executeStatement('CREATE TABLE bar_unmapped_legacy (id INT PRIMARY KEY, evidence VARCHAR(80))');
        $this->connection->insert('bar_unmapped_legacy', ['id' => 1, 'evidence' => 'Keep existing club cash records']);
        $cashBefore = $this->connection->fetchAllAssociative('SELECT * FROM equipment_cash_payout');
        $this->migrate('latest');
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM member'));
        self::assertSame($cashBefore, $this->connection->fetchAllAssociative('SELECT * FROM equipment_cash_payout'));
        self::assertSame('Keep existing club cash records', $this->connection->fetchOne('SELECT evidence FROM bar_unmapped_legacy'));
        foreach (['bar_duty_policy', 'bar_duty_requirement', 'bar_shift_definition', 'bar_shift', 'bar_duty_assignment', 'bar_duty_exchange', 'bar_duty_notification', 'bar_cash_session', 'bar_cash_entry'] as $table) {
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table));
        }
        $this->expectException(IrreversibleMigration::class);
        $this->migrate('20261025140000');
    }

    public function testPublishingUpgradeDoesNotExposeOrChangeExistingClubData(): void
    {
        $this->migrate('20261025170000');
        $club = $this->createClub();
        $this->connection->insert('person', ['firstname' => 'Existing', 'lastname' => 'Editor']);
        $this->connection->insert('member', ['club_id' => $club, 'person_id' => (int) $this->connection->lastInsertId(), 'membership_status' => 'active']);
        $members = $this->connection->fetchAllAssociative('SELECT * FROM member');
        $this->connection->executeStatement('CREATE TABLE publishing_unknown_legacy (id INT PRIMARY KEY, evidence VARCHAR(80))');
        $this->connection->insert('publishing_unknown_legacy', ['id' => 1, 'evidence' => 'Keep private existing records']);
        $this->migrate('latest');
        self::assertSame($members, $this->connection->fetchAllAssociative('SELECT * FROM member'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM website_publication'));
        self::assertSame('Keep private existing records', $this->connection->fetchOne('SELECT evidence FROM publishing_unknown_legacy'));
        $this->assertSchemaMatchesMapping();
        $this->expectException(IrreversibleMigration::class);
        $this->migrate('20261025170000');
    }

    #[DataProvider('barDutySnapshotModes')]
    public function testBarDutyCapacityUsesCurrentReadAfterAnEarlierSnapshot(bool $snapshotIsolation): void
    {
        $mariaDb = str_contains($this->connection->fetchOne('SELECT VERSION()'), 'MariaDB');
        if ($snapshotIsolation && !$mariaDb) { self::markTestSkipped('MariaDB-specific snapshot isolation.'); }
        $this->migrate('latest');
        $clubId = $this->createClub();
        $memberIds = [];
        foreach (['Reader', 'Writer'] as $name) {
            $this->connection->insert('person', ['firstname' => $name, 'lastname' => 'Synthetic']);
            $this->connection->insert('member', ['club_id' => $clubId, 'person_id' => (int) $this->connection->lastInsertId(), 'membership_status' => 'active']);
            $memberIds[] = (int) $this->connection->lastInsertId();
        }
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $reader = DriverManager::getConnection($this->connection->getParams());
        $writer = DriverManager::getConnection($this->connection->getParams());
        $em = EntityManager::create($reader, $config);
        $club = $em->find(\App\Entity\Club::class, $clubId);
        $member = $em->find(\App\Entity\Member::class, $memberIds[0]);
        $definition = new \App\Entity\BarShiftDefinition($club, 'Snapshot service', 'Clubhouse', '18:00', 120, 1);
        $shift = new \App\Entity\BarShift($definition, new \DateTimeImmutable('+3 days'));
        $em->persist($definition); $em->persist($shift); $em->flush();
        $user = (new \App\Entity\User())->setUser('snapshot-reader')->setMember($member);
        $security = $this->createStub(\Symfony\Bundle\SecurityBundle\Security::class);
        $security->method('getUser')->willReturn($user); $security->method('isGranted')->willReturn(true);
        $clubContext = new \App\Service\AdminClubContext(
            $security,
            new \Symfony\Component\HttpFoundation\RequestStack(),
            $em,
            $this->createStub(\Symfony\Component\Form\FormFactoryInterface::class),
            $this->createStub(\Symfony\Component\Routing\Generator\UrlGeneratorInterface::class),
            new \App\Service\SingleClubMode(new \App\Service\PublicWebsite($em, $security, $clubId), false),
        );
        $workflow = new \App\Service\BarDutyWorkflow($em, new \App\Service\BarDutyAccess($security, $clubContext));
        if ($mariaDb) { $reader->executeStatement('SET SESSION innodb_snapshot_isolation = '.($snapshotIsolation ? '1' : '0')); }
        $reader->setTransactionIsolation(\Doctrine\DBAL\TransactionIsolationLevel::REPEATABLE_READ);
        $reader->beginTransaction();
        try {
            self::assertSame(0, (int) $reader->fetchOne('SELECT COUNT(*) FROM bar_duty_assignment'));
            $writer->insert('bar_duty_assignment', ['shift_id' => $shift->getId(), 'member_id' => $memberIds[1], 'status' => 'active', 'attendance' => 'pending', 'credited_minutes' => 0, 'history' => '[]']);
            self::assertSame(0, (int) $reader->fetchOne('SELECT COUNT(*) FROM bar_duty_assignment'), 'The earlier reader snapshot must not see the concurrent assignment.');
            try {
                $workflow->assign($shift->getId(), $memberIds[0]);
                self::fail('A stale repeatable-read snapshot must not permit overbooking.');
            } catch (\DomainException $e) {
                self::assertStringContainsString($snapshotIsolation ? 'Gleichzeitige Änderung' : 'vollständig besetzt', $e->getMessage());
            }
            self::assertSame(1, (int) $writer->fetchOne('SELECT COUNT(*) FROM bar_duty_assignment'));
            self::assertSame(0, (int) $writer->fetchOne('SELECT COUNT(*) FROM bar_duty_notification'));
        } finally {
            if ($reader->isTransactionActive()) { $reader->rollBack(); }
            $reader->close(); $writer->close();
        }
    }

    public static function barDutySnapshotModes(): iterable
    {
        yield 'current read' => [false]; yield 'snapshot conflict' => [true];
    }

    public function testEquipmentUpgradePreservesLoansMaintenanceAndUnknownTables(): void
    {
        $this->migrate('20261024150454');
        $club = $this->createClub();
        $this->connection->insert('person', ['firstname' => 'Existing', 'lastname' => 'Borrower']);
        $person = (int) $this->connection->lastInsertId();
        $this->connection->insert('member', ['club_id' => $club, 'person_id' => $person, 'membership_status' => 'active']);
        $member = (int) $this->connection->lastInsertId();
        $this->connection->insert('equipment_booking', [
            'member_id' => $member, 'starts_at' => '2026-10-24 08:00:00', 'ends_at' => '2026-10-24 18:00:00',
            'created_at' => '2026-10-23 12:00:00', 'status' => 'returned', 'notes' => 'Retain loan evidence', 'agreed_rental_fee_cents' => 500,
        ]);
        $booking = $this->connection->fetchAssociative('SELECT * FROM equipment_booking');
        $this->connection->insert('tank', ['inventory' => 'KEEP-TANK', 'size' => 12, 'last_check_date' => '2026-01-01', 'serialnumber' => 'KEEP-SERIAL', 'club_id' => $club]);
        $tank = (int) $this->connection->lastInsertId();
        $this->connection->insert('tank_maintenance_order', [
            'tank_id' => $tank, 'status' => 'open', 'description' => 'Keep original maintenance evidence', 'created_at' => '2026-10-24 12:00:00',
        ]);
        $order = $this->connection->fetchAssociative('SELECT * FROM tank_maintenance_order');
        $this->connection->executeStatement('CREATE TABLE equipment_unmapped_legacy (id INT PRIMARY KEY, evidence VARCHAR(80))');
        $this->connection->insert('equipment_unmapped_legacy', ['id' => 1, 'evidence' => 'Preserve unknown inventory data']);
        $this->migrate('latest');
        $afterBooking = $this->connection->fetchAssociative('SELECT * FROM equipment_booking');
        $afterOrder = $this->connection->fetchAssociative('SELECT * FROM tank_maintenance_order');
        self::assertSame($booking, array_intersect_key($afterBooking, $booking));
        self::assertSame($order, array_intersect_key($afterOrder, $order));
        self::assertSame(0, (int) $afterBooking['approval_required']);
        self::assertNull($afterBooking['closed_at']);
        self::assertSame('maintenance', $afterOrder['kind']);
        self::assertNull($afterOrder['equipment_item_id']);
        self::assertSame('Preserve unknown inventory data', $this->connection->fetchOne('SELECT evidence FROM equipment_unmapped_legacy'));
        self::assertTrue($this->connection->createSchemaManager()->tablesExist(['equipment_asset_record', 'equipment_document', 'equipment_fill_charge']));
    }

    #[DataProvider('equipmentBookingKinds')]
    public function testEquipmentAvailabilityUsesCurrentReadAfterAnEarlierSnapshot(string $kind, bool $snapshotIsolation): void
    {
        $mariaDb = str_contains($this->connection->fetchOne('SELECT VERSION()'), 'MariaDB');
        if ($snapshotIsolation && !$mariaDb) { self::markTestSkipped('MariaDB-specific snapshot isolation mode.'); }
        $this->migrate('latest');
        $clubId = $this->createClub();
        $this->connection->insert('person', ['firstname' => 'Concurrent', 'lastname' => 'Borrower']);
        $this->connection->insert('member', ['club_id' => $clubId, 'person_id' => (int) $this->connection->lastInsertId(), 'membership_status' => 'active']);
        $memberId = (int) $this->connection->lastInsertId();
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2).'/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $reader = DriverManager::getConnection($this->connection->getParams());
        $em = EntityManager::create($reader, $config);
        $club = $em->find(\App\Entity\Club::class, $clubId);
        $category = (new \App\Entity\EquipmentCategory())->setClub($club)->setCode('concurrent')->setName('Concurrent stock');
        $item = (new \App\Entity\EquipmentItem())->setClub($club)->setCategory($category)->setName('Concurrent mask')->setInventoryNumber('LOCK-001');
        $em->persist($category); $em->persist($item); $em->flush();
        $inventory = new \App\Service\EquipmentInventory($em);
        $maintenance = new \App\Service\EquipmentMaintenanceService($em, $inventory);
        $availability = new \App\Service\EquipmentAssetAvailability($em, $inventory, $maintenance, new \App\Service\EquipmentRentalEligibility());
        $writer = DriverManager::getConnection($this->connection->getParams());
        self::assertSame(0, $reader->getTransactionNestingLevel());
        if ($mariaDb) { $reader->executeStatement('SET SESSION innodb_snapshot_isolation = '.($snapshotIsolation ? '1' : '0')); }
        $reader->setTransactionIsolation(\Doctrine\DBAL\TransactionIsolationLevel::REPEATABLE_READ);
        self::assertSame('REPEATABLE-READ', $reader->fetchOne($mariaDb ? 'SELECT @@session.tx_isolation' : 'SELECT @@session.transaction_isolation'));
        $reader->beginTransaction();
        try {
            self::assertSame('Migration test', $reader->fetchOne('SELECT name FROM club WHERE id = ?', [$clubId]));
            self::assertSame(0, (int) $reader->fetchOne('SELECT COUNT(*) FROM equipment_booking_item'));
            self::assertSame(0, (int) $reader->fetchOne('SELECT COUNT(*) FROM equipment_reservation'));
            $period = ['starts_at' => '2026-11-01 08:00:00', 'ends_at' => '2026-11-01 18:00:00'];
            if ($kind === 'modern') {
                $writer->insert('equipment_booking', $period + ['member_id' => $memberId, 'created_at' => '2026-10-25 12:00:00', 'status' => 'reserved', 'approval_required' => 0]);
                $writer->insert('equipment_booking_item', ['booking_id' => (int) $writer->lastInsertId(), 'equipment_item_id' => $item->getId(), 'quantity' => 1, 'loan_status' => 'reserved']);
            } else {
                $writer->insert('equipment_reservation', $period + ['member_id' => $memberId, 'equipment_item_id' => $item->getId(), 'quantity' => 1, 'status' => 'reserved']);
            }
            self::assertSame(0, (int) $reader->fetchOne('SELECT COUNT(*) FROM '.($kind === 'modern' ? 'equipment_booking_item' : 'equipment_reservation')), 'The reader must still hold its earlier repeatable-read snapshot.');
            $this->expectExceptionMessage($snapshotIsolation ? 'Verfügbarkeit wurde gleichzeitig verändert.' : 'Gegenstand ist bereits reserviert oder noch ausgegeben.');
            $availability->assertAvailable($item, $clubId, new \DateTimeImmutable($period['starts_at']), new \DateTimeImmutable($period['ends_at']));
        } finally {
            $reader->rollBack();
            $writer->close();
            $reader->close();
        }
    }

    public static function equipmentBookingKinds(): iterable
    {
        yield 'modern booking current read' => ['modern', false];
        yield 'legacy reservation current read' => ['legacy', false];
        yield 'modern booking snapshot conflict' => ['modern', true];
        yield 'legacy reservation snapshot conflict' => ['legacy', true];
    }

    public function testPersonNormalizationPreservesAllFieldsIdsAndAccountLinks(): void
    {
        $this->migrate('20261022130000');
        $club = $this->createClub();
        $this->connection->insert('user', [
            'user' => 'person-migration', 'email' => 'account@example.invalid',
            'roles' => '["ROLE_MEMBER"]', 'password' => 'test', 'is_verified' => 1,
        ]);
        $user = (int) $this->connection->lastInsertId();
        $fields = [
            'firstname' => 'Jörg ', 'lastname' => ' D\'Ávila', 'birthday' => '1980-02-29',
            'email' => 'contact@example.invalid', 'mobile' => '+49 123', 'phone' => null,
            'street' => 'Straße 1', 'postal_code' => '00123', 'city' => 'Köln',
        ];
        $this->connection->insert('member', $fields + [
            'club_id' => $club, 'user_id' => $user, 'member_number' => 'KEEP-001', 'membership_status' => 'active',
        ]);
        $member = (int) $this->connection->lastInsertId();
        // Equal names do not establish equal identity.
        $this->connection->insert('member', $fields + [
            'club_id' => $club, 'member_number' => 'KEEP-002', 'membership_status' => 'prospect',
        ]);

        $this->migrate('latest');

        self::assertSame($fields, $this->connection->fetchAssociative(
            'SELECT firstname, lastname, birthday, email, mobile, phone, street, postal_code, city FROM person WHERE id = ?',
            [$member]
        ));
        $row = $this->connection->fetchAssociative('SELECT * FROM member WHERE id = ?', [$member]);
        self::assertSame($member, (int) $row['person_id']);
        self::assertSame('KEEP-001', $row['member_number']);
        self::assertSame($club, (int) $row['club_id']);
        self::assertSame($user, (int) $row['user_id']);
        self::assertSame($member, (int) $this->connection->fetchOne('SELECT person_id FROM user WHERE id = ?', [$user]));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM person'));
        self::assertFalse($this->connection->createSchemaManager()->introspectTable('member')->hasColumn('firstname'));
        $this->assertSchemaMatchesMapping();
    }

    public function testPersonContractAbortsBeforeDroppingAnyUnverifiedData(): void
    {
        $this->migrate('20261022130000');
        $this->connection->insert('member', [
            'firstname' => 'Original', 'lastname' => 'Diver', 'birthday' => '2000-01-01',
            'membership_status' => 'active',
        ]);
        $member = (int) $this->connection->lastInsertId();
        $this->migrate('20261023100000');
        $this->connection->update('person', ['firstname' => 'original'], ['id' => $member]);
        try {
            $this->migrate('latest');
            self::fail('Case-insensitive collation must not hide changed identity data.');
        } catch (AbortMigration $exception) {
            self::assertStringContainsString('No legacy columns were removed', $exception->getMessage());
        }
        self::assertSame('Original', $this->connection->fetchOne('SELECT firstname FROM member WHERE id = ?', [$member]));
        $this->connection->update('person', ['firstname' => 'Original'], ['id' => $member]);
        $this->migrate('latest');
        $this->assertSchemaMatchesMapping();
    }

    public function testMissingPersonClubUniqueIndexIsRepairedWithoutChangingMemberships(): void
    {
        $this->migrate('20261023110000');
        $club = $this->createClub();
        $this->connection->insert('person', ['firstname' => 'Index', 'lastname' => 'Repair']);
        $person = (int) $this->connection->lastInsertId();
        $this->connection->insert('member', ['person_id' => $person, 'club_id' => $club, 'member_number' => 'KEEP-INDEX']);
        $before = $this->connection->fetchAllAssociative('SELECT * FROM member ORDER BY id');
        $this->connection->executeStatement('DROP INDEX uniq_member_person_club ON member');

        $this->migrate('20261024100000');

        $index = $this->connection->createSchemaManager()->introspectTable('member')->getIndex('uniq_member_person_club');
        self::assertTrue($index->isUnique());
        self::assertSame(['person_id', 'club_id'], $index->getColumns());
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM member ORDER BY id'));
        $this->migrate('latest');
        $this->assertSchemaMatchesMapping();
        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
        $this->connection->insert('member', ['person_id' => $person, 'club_id' => $club]);
    }

    public function testPersonClubIndexRepairRejectsDuplicatesWithoutChangingData(): void
    {
        $this->migrate('20261023110000');
        $club = $this->createClub();
        $this->connection->insert('person', ['firstname' => 'Duplicate', 'lastname' => 'Membership']);
        $person = (int) $this->connection->lastInsertId();
        $this->connection->executeStatement('DROP INDEX uniq_member_person_club ON member');
        $this->connection->insert('member', ['person_id' => $person, 'club_id' => $club]);
        $this->connection->insert('member', ['person_id' => $person, 'club_id' => $club]);
        $before = $this->connection->fetchAllAssociative('SELECT * FROM member ORDER BY id');

        try {
            $this->migrate('latest');
            self::fail('Duplicate memberships must require explicit resolution.');
        } catch (AbortMigration $exception) {
            self::assertStringContainsString('Duplicate person/club memberships', $exception->getMessage());
        }

        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM member ORDER BY id'));
        self::assertFalse($this->connection->createSchemaManager()->introspectTable('member')->hasIndex('uniq_member_person_club'));
    }

    public function testUpgradeFromReportedFailurePreservesInventoryAndIndexes(): void
    {
        $this->migrate('20261014100000');
        $club = $this->createClub();
        $this->connection->insert('equipment_category', ['club_id' => $club, 'code' => 'suit', 'name' => 'Suit', 'active' => 1]);
        $category = (int) $this->connection->lastInsertId();
        $this->connection->insert('equipment_manufacturer', ['club_id' => $club, 'name' => 'Manufacturer', 'active' => 1]);
        $manufacturer = (int) $this->connection->lastInsertId();
        $this->connection->insert('equipment_size', [
            'club_id' => $club, 'category_id' => $category, 'manufacturer_id' => $manufacturer, 'name' => 'M', 'active' => 1,
        ]);
        $size = (int) $this->connection->lastInsertId();
        $this->connection->insert('equipment_item', [
            'club_id' => $club, 'category_id' => $category, 'manufacturer_id' => $manufacturer, 'size_id' => $size,
            'inventory_number' => 'TEST-001', 'name' => 'Existing suit', 'stock_type' => 'single',
            'total_quantity' => 1, 'condition_status' => 'ready', 'lendable' => 1, 'attribute_values' => '{}',
        ]);
        $before = $this->connection->fetchAllAssociative('SELECT * FROM equipment_item');

        $this->migrate('20261014130000');
        $schema = $this->connection->createSchemaManager()->introspectSchema();

        foreach ([
            'IDX_EQ_MODEL_CLUB',
            'IDX_EQ_MODEL_CATEGORY',
            'IDX_EQ_MODEL_MANUFACTURER',
        ] as $index) {
            self::assertTrue(
                $schema->getTable('equipment_model')->hasIndex($index),
                sprintf('Historischer Index fehlt: %s', $index)
            );
        }

        self::assertTrue(
            $schema->getTable('equipment_item')->hasIndex('IDX_EQ_ITEM_MODEL_REFERENCE'),
            'Historischer Index für equipment_item.model_reference_id fehlt'
        );

        self::assertTrue(
            $schema->getTable('equipment_size')->hasIndex('IDX_EQ_SIZE_MANUFACTURER'),
            'Historischer Index für equipment_size.manufacturer_id fehlt'
        );

        $this->migrate('20261014100000');
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM equipment_item'));
        $this->migrate('latest');
        $after = $this->connection->fetchAllAssociative('SELECT * FROM equipment_item');
        self::assertNull($after[0]['model_reference_id']);
        unset($after[0]['model_reference_id']);
        self::assertSame($before, $after);
        self::assertSame((string) $manufacturer, (string) $this->connection->fetchOne('SELECT manufacturer_id FROM equipment_size WHERE id = ?', [$size]));
    }

    public function testDuplicateConstraintsAbortBeforeDdlAndCanBeRetried(): void
    {
        $this->migrate('20261016194500');
        $club = $this->createClub();
        foreach (['First', 'Second'] as $name) {
            $this->connection->insert('training_unit_type', ['club_id' => $club, 'code' => 'duplicate', 'name' => $name]);
        }
        $second = (int) $this->connection->lastInsertId();

        try {
            $this->migrate('latest');
            self::fail('Duplicate training units must not be silently deleted or merged.');
        } catch (AbortMigration $exception) {
            self::assertStringContainsString('uniq_training_unit_type_club_code', $exception->getMessage());
            self::assertStringContainsString('duplicate', $exception->getMessage());
        }
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM training_unit_type'));
        $schema = $this->connection->createSchemaManager()->introspectSchema();
        self::assertFalse($schema->getTable('tank')->hasColumn('condition_status'));
        self::assertFalse($schema->getTable('qualification_training_unit')->hasIndex('uniq_qualification_training_unit'));

        $this->connection->update('training_unit_type', ['code' => 'resolved'], ['id' => $second]);
        foreach (['Global first', 'Global second'] as $name) {
            $this->connection->insert('training_unit_type', ['club_id' => null, 'code' => 'global', 'name' => $name]);
        }
        $this->connection->executeStatement('CREATE UNIQUE INDEX uniq_qualification_training_unit ON qualification_training_unit (qualification_id, training_unit_type_id)');
        $this->connection->executeStatement("ALTER TABLE equipment_reservation ADD issued_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)'");
        $this->migrate('latest');
        self::assertSame(4, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM training_unit_type'));
        self::assertTrue($this->connection->createSchemaManager()->introspectTable('training_unit_type')->hasIndex('uniq_training_unit_type_club_code'));
    }

    public function testEquipmentIndexAlignmentAcceptsAlreadyCanonicalTargetIndexes(): void
    {
        $this->migrate('20261022110000');
        foreach ([
            ['equipment_model', 'idx_eq_model_club', 'IDX_3ECC533D61190A32'],
            ['equipment_model', 'idx_eq_model_category', 'IDX_3ECC533D12469DE2'],
            ['equipment_model', 'idx_eq_model_manufacturer', 'IDX_3ECC533DA23B42D'],
            ['equipment_size', 'idx_eq_size_manufacturer', 'IDX_CD44F56CA23B42D'],
            ['equipment_item', 'idx_eq_item_model_reference', 'IDX_259FF418BF9772C3'],
        ] as [$table, $old, $new]) {
            $this->connection->executeStatement('ALTER TABLE ' . $table . ' RENAME INDEX ' . $old . ' TO ' . $new);
        }

        $this->migrate('latest');
        $this->assertSchemaMatchesMapping();
    }

    public function testEquipmentIndexAlignmentRejectsAmbiguousIndexesBeforeRenamingAny(): void
    {
        $this->migrate('20261022110000');
        $this->connection->executeStatement('CREATE INDEX IDX_259FF418BF9772C3 ON equipment_item (model_reference_id)');
        try {
            $this->migrate('20261022110559');
            self::fail('Ambiguous index definitions must require explicit inspection.');
        } catch (AbortMigration $exception) {
            self::assertStringContainsString('Expected exactly one equipment index name', $exception->getMessage());
        }
        $table = $this->connection->createSchemaManager()->introspectTable('equipment_model');
        self::assertTrue($table->hasIndex('idx_eq_model_club'));
        self::assertFalse($table->hasIndex('IDX_3ECC533D61190A32'));
    }

    public function testMembershipUpgradePreservesExistingMembersDocumentsAndCashCorrections(): void
    {
        $this->migrate('20261024100000');
        $club = $this->createClub();
        $this->connection->insert('person', ['firstname' => 'Keep', 'lastname' => 'Member']);
        $person = (int) $this->connection->lastInsertId();
        $this->connection->insert('member', ['person_id' => $person, 'club_id' => $club, 'member_number' => 'KEEP-P3']);
        $member = (int) $this->connection->lastInsertId();
        $this->connection->insert('member_document', [
            'member_id' => $member, 'storage_name' => str_repeat('a', 40) . '.pdf', 'original_name' => 'Keep.pdf',
            'mime_type' => 'application/pdf', 'file_size' => 1, 'created_at' => '2026-10-24 12:00:00',
        ]);
        $this->connection->insert('equipment_cash_correction', [
            'club_id' => $club, 'source_type' => 'rental', 'source_id' => 42, 'direction' => 'in',
            'amount_cents' => 100, 'reason' => 'Keep original correction', 'created_by' => 'test', 'created_at' => '2026-10-24 12:00:00',
        ]);
        $corrections = $this->connection->fetchAllAssociative('SELECT * FROM equipment_cash_correction');
        $this->migrate('latest');
        self::assertSame($corrections, $this->connection->fetchAllAssociative('SELECT * FROM equipment_cash_correction'));
        self::assertSame('KEEP-P3', $this->connection->fetchOne('SELECT member_number FROM member WHERE id = ?', [$member]));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT contribution_discount_cents FROM member WHERE id = ?', [$member]));
        self::assertSame('other', $this->connection->fetchOne('SELECT kind FROM member_document WHERE member_id = ?', [$member]));
        $this->assertSchemaMatchesMapping();
    }

    public function testTrainingUpgradePreservesEnrollmentAndBackfillsPersonFeeAndBooking(): void
    {
        $this->migrate('20261024102048');
        $club = $this->createClub();
        $this->connection->insert('person', ['firstname' => 'Existing', 'lastname' => 'Student']);
        $person = (int) $this->connection->lastInsertId();
        $this->connection->insert('member', ['person_id' => $person, 'club_id' => $club]);
        $member = (int) $this->connection->lastInsertId();
        $this->connection->insert('courses', ['title' => 'Existing course', 'category' => 'beginner', 'club_id' => $club, 'status' => 'open', 'course_fee' => '125.50']);
        $course = (int) $this->connection->lastInsertId();
        $this->connection->insert('course_participant', ['course_id' => $course, 'member_id' => $member, 'registered_at' => '2026-10-24 12:00:00', 'status' => 'active', 'notes' => 'Keep training notes']);
        $participant = (int) $this->connection->lastInsertId();
        $this->connection->insert('schedule', ['title' => 'Keep session', 'courses_id' => $course]);
        $schedule = (int) $this->connection->lastInsertId();
        $this->connection->insert('booking', ['schedule_id' => $schedule, 'students_id' => $member, 'bookingdate' => '2026-10-24', 'attendance_status' => 'present']);
        $booking = (int) $this->connection->lastInsertId();
        $this->migrate('latest');
        $row = $this->connection->fetchAssociative('SELECT * FROM course_participant WHERE id = ?', [$participant]);
        self::assertSame($person, (int) $row['person_id']);
        self::assertSame($member, (int) $row['member_id']);
        self::assertSame(12550, (int) $row['fee_cents']);
        self::assertSame('Keep training notes', $row['notes']);
        self::assertSame('active', $row['status']);
        self::assertSame($participant, (int) $this->connection->fetchOne('SELECT course_participant_id FROM booking WHERE id = ?', [$booking]));
        self::assertSame('present', $this->connection->fetchOne('SELECT attendance_status FROM booking WHERE id = ?', [$booking]));
        $this->assertSchemaMatchesMapping();
    }

    public function testMembershipUpgradeAbortsBeforeChangesForDuplicateMemberNumbers(): void
    {
        $this->migrate('20261024100000');
        $club = $this->createClub();
        foreach (['First', 'Second'] as $name) {
            $this->connection->insert('person', ['firstname' => $name, 'lastname' => 'Duplicate number']);
            $this->connection->insert('member', ['person_id' => (int) $this->connection->lastInsertId(), 'club_id' => $club, 'member_number' => 'DUPLICATE']);
        }
        try {
            $this->migrate('latest');
            self::fail('Duplicate numbers must require explicit resolution.');
        } catch (AbortMigration $exception) {
            self::assertStringContainsString('Duplicate club membership numbers', $exception->getMessage());
        }
        self::assertFalse($this->connection->createSchemaManager()->tablesExist(['contribution_class']));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM member'));
    }

    public function testHistoricalReversibleMigrationsCanBeRolledBackAndReapplied(): void
    {
        $previous = '0';
        $this->factory()->getMetadataStorage()->ensureInitialized();
        $schemaDifferences = [];

        $irreversible = [
            '20240210143454',
            '20261013220000',
            '20261016120000',
            '20261016200000',
            '20261017180000',
            '20261017181500',
            '20261023100000',
            '20261023110000',
            '20261024100000',
            '20261024102048',
            '20261024130000',
            '20261024150454',
            '20261025140000',
            '20261025170000',
            '20261025190000',
            '20261028180000',
            '20261028181000',
            '20261029120000',
            '20261029130000',
            '20261029140000',
            '20261029150000',
            '20261030100000',
            '20261030110000',
            '20261108140000',
            '20261109130000',
        ];

        $migrations = $this->factory()
            ->getMigrationPlanCalculator()
            ->getMigrations()
            ->getItems();

        foreach ($migrations as $migration) {
            $version = (string) $migration->getVersion();
            $before = $this->connection->createSchemaManager()->introspectSchema();
            $this->migrate($version);

            if (!in_array(substr($version, -14), $irreversible, true)) {
                $after = $this->connection->createSchemaManager()->introspectSchema();
                $this->migrate($previous);
                $rollbackDiff = $this->schemaChangesTo($before);
                $this->migrate($version);
                $reapplyDiff = $this->schemaChangesTo($after);
                if ($rollbackDiff !== [] || $reapplyDiff !== []) {
                    $schemaDifferences[$version] = ['rollback' => $rollbackDiff, 'reapply' => $reapplyDiff];
                }
            }

            $previous = $version;
        }

        self::assertSame([], $schemaDifferences, 'Rollback and reapply must restore each historical schema.');
        self::assertSame(
            count($migrations),
            (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM doctrine_migration_versions'
            )
        );
        $this->assertSchemaMatchesMapping();
    }

    /** @return iterable<string, array{?string}> */
    public static function inspectionSchemas(): iterable
    {
        yield 'missing inspection table' => [null];
        yield 'existing legacy index' => ['IDX_TANK_INSPECTION_TANK'];
        yield 'existing canonical index' => ['IDX_9EC2776B15C652B5'];
    }

    #[DataProvider('inspectionSchemas')]
    public function testInspectionUpgradePreservesResultsAndResumesPartialIndexAlignment(?string $indexName): void
    {
        $this->migrate('20261017180000');
        self::assertFalse($this->connection->createSchemaManager()->tablesExist(['tank_inspection_result']));
        $this->connection->insert('tank', [
            'inventory' => 'TEST-INSPECTION', 'size' => 12, 'last_check_date' => '2026-01-01', 'serialnumber' => 'TEST-SERIAL',
        ]);
        $tank = (int) $this->connection->lastInsertId();
        $this->connection->insert('tank_check', ['check_date' => '2026-10-17']);
        $check = (int) $this->connection->lastInsertId();
        $this->connection->insert('member_tank_check_booking', [
            'club_tank_id' => $tank, 'tank_check_id' => $check, 'created_at' => '2026-10-17 12:00:00',
        ]);
        $booking = (int) $this->connection->lastInsertId();
        $this->connection->insert('member_tank_check_result', [
            'booking_id' => $booking, 'result' => 'passed', 'inspected_at' => '2026-10-17',
            'updated_by' => 'Migration test', 'updated_at' => '2026-10-17 12:00:00', 'notes' => 'Keep inspection result',
        ]);
        $before = $this->connection->fetchAllAssociative('SELECT * FROM member_tank_check_result');
        $history = [];

        if ($indexName !== null) {
            $this->migrate('20261017181500');
            $this->connection->insert('tank_inspection_result', [
                'tank_id' => $tank, 'result' => 'passed', 'inspected_at' => '2026-10-17',
                'updated_by' => 'Migration test', 'created_at' => '2026-10-17 12:00:00', 'notes' => 'Keep club history',
            ]);
            $history = $this->connection->fetchAllAssociative('SELECT * FROM tank_inspection_result');
            if ($indexName !== 'IDX_9EC2776B15C652B5') {
                $this->connection->executeStatement('ALTER TABLE tank_inspection_result RENAME INDEX IDX_9EC2776B15C652B5 TO ' . $indexName);
            }
            $this->connection->delete('doctrine_migration_versions', ['version' => 'DoctrineMigrations\\Version20261017181500']);
        }

        $this->migrate('20261017220000');
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM member_tank_check_result'));
        self::assertSame($history, $this->connection->fetchAllAssociative('SELECT * FROM tank_inspection_result'));
        $table = $this->connection->createSchemaManager()->introspectTable('tank_inspection_result');
        self::assertSame(['tank_id'], $table->getIndex('IDX_9EC2776B15C652B5')->getColumns());
        self::assertCount(1, $table->getForeignKeys());

        $this->connection->executeStatement('ALTER TABLE tuv_document RENAME INDEX IDX_TUV_DOCUMENT_BOOKING TO IDX_381BAC323301C60');
        $this->migrate('latest');
        $this->assertSchemaMatchesMapping();
        self::assertSame($history, $this->connection->fetchAllAssociative('SELECT * FROM tank_inspection_result'));
        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM member_tank_check_result'));
    }

    public function testClubBookingRollbackAbortsBeforeRemovingReferences(): void
    {
        $this->migrate('20261017173000');
        $this->connection->insert('tank_check', ['check_date' => '2026-10-17']);
        $this->connection->insert('member_tank_check_booking', [
            'tank_check_id' => (int) $this->connection->lastInsertId(), 'created_at' => '2026-10-17 12:00:00',
        ]);
        try {
            $this->migrate('20261017140000');
            self::fail('Rollback must reject bookings without member references before executing DDL.');
        } catch (AbortMigration $exception) {
            //self::assertStringContainsString('explicit data migration', $exception->getMessage());
            self::assertStringContainsString(
                'Rollback nicht möglich',
                $exception->getMessage()
            );
        }
        $table = $this->connection->createSchemaManager()->introspectTable('member_tank_check_booking');
        self::assertTrue($table->hasColumn('club_tank_id'));
        self::assertTrue($table->hasForeignKey('FK_TUV_BOOKING_CLUB_TANK'));
        self::assertTrue($table->hasIndex('UNIQ_TUV_CLUB_TANK_CHECK'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM member_tank_check_booking'));
    }

    private function assertSchemaMatchesMapping(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $em = EntityManager::create($this->connection, $config);
        $validator = new SchemaValidator($em);
        self::assertSame([], $validator->validateMapping());
        self::assertSame([], $validator->getUpdateSchemaList());
    }

    /** @return list<string> */
    private function schemaChangesTo(Schema $expected): array
    {
        $manager = $this->connection->createSchemaManager();
        $actual = $manager->introspectSchema();
        $expected = clone $expected;
        foreach ($expected->getTables() as $table) {
            if (!$actual->hasTable($table->getName())) {
                continue;
            }
            foreach ($table->getColumns() as $column) {
                $actualTable = $actual->getTable($table->getName());
                if (!$actualTable->hasColumn($column->getName())) {
                    continue;
                }
                $actualColumn = $actualTable->getColumn($column->getName());
                // DBAL otherwise reports unchanged legacy LONGTEXT/JSON columns as differences.
                if ($column->hasPlatformOption('declarationMismatch')
                    && $actualColumn->hasPlatformOption('declarationMismatch')
                    && $column->getPlatformOption('declarationMismatch') === $actualColumn->getPlatformOption('declarationMismatch')) {
                    $column->setPlatformOptions(array_diff_key($column->getPlatformOptions(), ['declarationMismatch' => true]));
                    $actualColumn->setPlatformOptions(array_diff_key($actualColumn->getPlatformOptions(), ['declarationMismatch' => true]));
                }
            }
        }
        $diff = $manager->createComparator()->compareSchemas($actual, $expected);

        return $this->connection->getDatabasePlatform()->getAlterSchemaSQL($diff);
    }

    private function createClub(): int
    {
        $this->connection->insert('club', [
            'name' => 'Migration test', 'country' => 'DE', 'active' => 1,
            'created_at' => '2026-10-16 12:00:00', 'updated_at' => '2026-10-16 12:00:00',
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function factory(): DependencyFactory
    {
        return DependencyFactory::fromConnection(
            new ConfigurationArray(['migrations_paths' => ['DoctrineMigrations' => dirname(__DIR__, 2) . '/migrations']]),
            new ExistingConnection($this->connection)
        );
    }

    private function migrate(string $target): void
    {
        $factory = $this->factory();
        $factory->getMetadataStorage()->ensureInitialized();
        if (ctype_digit($target) && $target !== '0') {
            $target = 'DoctrineMigrations\\Version' . $target;
        }
        $version = $factory->getVersionAliasResolver()->resolveVersionAlias($target);
        $plan = $factory->getMigrationPlanCalculator()->getPlanUntilVersion($version);
        $factory->getMigrator()->migrate($plan, new MigratorConfiguration());
    }
}
