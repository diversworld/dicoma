<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130231000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Align existing indexes and approval timestamp metadata with Doctrine mappings';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->align(false);
    }

    public function down(Schema $schema): void
    {
        $this->align(true);
    }

    private function align(bool $reverse): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Only MySQL/MariaDB is supported.');
        $indexes = [
            ['sepa_direct_debit_item', 'fk_sepa_item_charge', 'IDX_EE77BE6355284914', 'charge_id', false],
            ['sepa_direct_debit_item', 'fk_sepa_item_mandate', 'IDX_EE77BE636C1129CD', 'mandate_id', false],
            ['sepa_direct_debit_batch', 'fk_sepa_batch_creator', 'IDX_D64E33CEB03A8386', 'created_by_id', false],
            ['sepa_direct_debit_batch', 'fk_sepa_batch_approver', 'IDX_D64E33CE2D234F6A', 'approved_by_id', false],
            ['finance_annual_close', 'fk_finance_close_actor', 'IDX_CB7F85C9E1FA7797', 'closed_by_id', false],
            ['finance_transaction', 'fk_finance_tx_debit', 'IDX_8D0AD41A204C4EAA', 'debit_account_id', false],
            ['finance_transaction', 'fk_finance_tx_credit', 'IDX_8D0AD41A6813E404', 'credit_account_id', false],
            ['finance_transaction', 'uniq_finance_reverse', 'UNIQ_8D0AD41A6EEF78AB', 'reversed_by_id', true],
            ['board_meeting', 'fk_board_meeting_creator', 'IDX_BD0BC936B03A8386', 'created_by_id', false],
            ['board_meeting_participant', 'fk_board_participant_user', 'IDX_E91984C3A76ED395', 'user_id', false],
            ['privacy_policy', 'uniq_privacy_club', 'UNIQ_3EE6A81B61190A32', 'club_id', true],
            ['club_document_version', 'fk_club_document_version_uploader', 'IDX_7A079CFEA2B28FE8', 'uploaded_by_id', false],
            ['club_document_version', 'fk_club_document_version_approver', 'IDX_7A079CFE2D234F6A', 'approved_by_id', false],
            ['club_document', 'fk_club_document_creator', 'IDX_DBD220DFB03A8386', 'created_by_id', false],
            ['membership_policy', 'idx_policy_onboarding_contribution', 'IDX_8EC0B48F3E76C660', 'onboarding_contribution_class_id', false],
            ['membership_application_approval', 'idx_application_approval_application', 'IDX_DEDC56B43E030ACD', 'application_id', false],
            ['membership_application_approval', 'idx_application_approval_reviewer', 'IDX_DEDC56B470574616', 'reviewer_id', false],
            ['board_resolution', 'fk_board_resolution_meeting', 'IDX_51DDDB3667433D9C', 'meeting_id', false],
            ['board_resolution', 'fk_board_resolution_responsible', 'IDX_51DDDB36602AD315', 'responsible_id', false],
            ['board_task', 'fk_board_task_assignee', 'IDX_88E8820659EC7D60', 'assignee_id', false],
            ['board_task', 'fk_board_task_creator', 'IDX_88E88206B03A8386', 'created_by_id', false],
            ['board_task', 'fk_board_task_resolution', 'IDX_88E8820612A1C43A', 'resolution_id', false],
        ];
        $manager = $this->connection->createSchemaManager();
        $tableNames = array_map('strtolower', $manager->listTableNames());
        $tables = [];
        $statements = [];
        foreach ($indexes as [$tableName, $old, $new, $column, $unique]) {
            $source = $reverse ? $new : $old;
            $target = $reverse ? $old : $new;
            $this->abortIf(!in_array(strtolower($tableName), $tableNames, true), 'Missing table: ' . $tableName);
            $table = $tables[$tableName] ??= $manager->introspectTable($tableName);
            $hasSource = $table->hasIndex($source);
            $hasTarget = $table->hasIndex($target);
            $this->abortIf($hasSource === $hasTarget, 'Expected exactly one index on ' . $tableName . ': ' . $source . ' or ' . $target);
            $index = $table->getIndex($hasSource ? $source : $target);
            $prefixLengths = $index->hasOption('lengths') ? array_filter($index->getOption('lengths'), static fn ($length): bool => $length !== null) : [];
            $this->abortIf($index->isPrimary() || $index->isUnique() !== $unique || $index->getColumns() !== [$column] || $prefixLengths !== [] || $index->getFlags() !== [], 'Unexpected index definition: ' . $tableName . '.' . $index->getName());
            if ($hasSource) {
                $statements[] = sprintf('ALTER TABLE %s RENAME INDEX %s TO %s', $this->connection->quoteIdentifier($tableName), $this->connection->quoteIdentifier($source), $this->connection->quoteIdentifier($target));
            }
        }

        $column = $this->connection->fetchAssociative(
            "SELECT DATA_TYPE, DATETIME_PRECISION, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'membership_application_approval' AND COLUMN_NAME = 'approved_at'"
        );
        $this->abortIf($column === false || $column['DATA_TYPE'] !== 'datetime' || (int) $column['DATETIME_PRECISION'] !== 0 || $column['IS_NULLABLE'] !== 'NO' || $column['COLUMN_DEFAULT'] !== null || $column['EXTRA'] !== '' || !in_array($column['COLUMN_COMMENT'], ['', '(DC2Type:datetime_immutable)'], true), 'Unexpected membership_application_approval.approved_at definition.');
        $comment = $reverse ? '' : '(DC2Type:datetime_immutable)';
        if ($column['COLUMN_COMMENT'] !== $comment) {
            $statements[] = "ALTER TABLE membership_application_approval MODIFY approved_at DATETIME NOT NULL COMMENT '" . $comment . "'";
        }

        foreach ($statements as $statement) {
            $this->addSql($statement);
        }
    }
}
