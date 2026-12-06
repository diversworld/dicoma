<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Exception as DatabaseException;
use App\Service\RecycleBin;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

#[AsCommand(name: 'app:recycle-bin:purge', description: 'Bereinigt abgelaufene Papierkorbeinträge.')]
final class RecycleBinPurgeCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RecycleBin $recycleBin,
        private readonly LockFactory $locks,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(DICOMA_ADMIN_EMAIL)%')] private readonly string $adminEmail,
        #[Autowire('%env(CONTACT_MAIL_FROM)%')] private readonly string $mailFrom,
    ) { parent::__construct(); }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Abgelaufene Einträge tatsächlich löschen')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Letzten Bereinigungslauf auf Fehler und Aktualität prüfen')
            ->addOption('notify', null, InputOption::VALUE_NONE, 'Mit --check bei Fehlern eine E-Mail an die zentrale Admin-Adresse senden');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $connection = $this->em->getConnection();
        $apply = $input->getOption('apply');
        $check = $input->getOption('check');
        $notify = $input->getOption('notify');
        if (($apply && $check) || ($notify && !$check)) {
            $output->writeln('<error>--apply und --check sind nicht kombinierbar; --notify erfordert --check.</error>');
            return Command::INVALID;
        }
        if ($notify && (!filter_var($this->adminEmail, FILTER_VALIDATE_EMAIL) || !filter_var($this->mailFrom, FILTER_VALIDATE_EMAIL))) {
            $output->writeln('<error>DICOMA_ADMIN_EMAIL und CONTACT_MAIL_FROM müssen für die Alarmierung gültig konfiguriert sein.</error>');
            return Command::FAILURE;
        }
        if ($check) {
            try {
                $row = $connection->fetchAssociative('SELECT status, started_at, completed_at FROM recycle_bin_purge_status WHERE id = 1');
            } catch (DatabaseException $exception) {
                $this->logger->error('Recycle bin purge status could not be read.', ['exception' => $exception]);
                $row = false;
            }
            $healthy = $row !== false && $row['status'] === 'success' && is_string($row['completed_at'])
                && $row['completed_at'] >= $now->modify('-48 hours')->format('Y-m-d H:i:s')
                && $row['completed_at'] <= $now->format('Y-m-d H:i:s');
            $running = $row !== false && $row['status'] === 'running' && is_string($row['started_at'])
                && $row['started_at'] >= $now->modify('-1 hour')->format('Y-m-d H:i:s')
                && $row['started_at'] <= $now->format('Y-m-d H:i:s');
            if ($healthy) {
                $output->writeln('Papierkorbbereinigung: letzter Lauf erfolgreich und aktuell.');
                return Command::SUCCESS;
            }
            if ($running) {
                $output->writeln('Papierkorbbereinigung läuft.');
                return Command::SUCCESS;
            }
            $message = 'Papierkorbbereinigung fehlgeschlagen, noch nicht ausgeführt oder seit über 48 Stunden nicht erfolgreich.';
            $this->logger->error($message);
            $output->writeln('<error>'.$message.'</error>');
            if ($notify) {
                $this->mailer->send((new Email())->from($this->mailFrom)->to($this->adminEmail)
                    ->subject('DiCoMa: Papierkorbbereinigung prüfen')->text($message));
            }
            return Command::FAILURE;
        }
        if (!$apply) {
            $count = $connection->fetchOne('SELECT COUNT(*) FROM recycle_bin_entry WHERE expires_at <= ?', [$now->format('Y-m-d H:i:s')]);
            $output->writeln('Dry-Run, abgelaufen: '.$count);
            return Command::SUCCESS;
        }

        $lock = $this->locks->createLock('recycle-bin-purge', null);
        if (!$lock->acquire()) {
            $output->writeln('<error>Die Papierkorbbereinigung läuft bereits.</error>');
            return Command::FAILURE;
        }
        try {
            $started = ['started_at' => $now->format('Y-m-d H:i:s'), 'completed_at' => null, 'status' => 'running', 'purged_count' => null];
            if ($connection->fetchOne('SELECT id FROM recycle_bin_purge_status WHERE id = 1') === false) {
                $connection->insert('recycle_bin_purge_status', ['id' => 1] + $started);
            } else {
                $connection->update('recycle_bin_purge_status', $started, ['id' => 1]);
            }
            try {
                $count = $this->recycleBin->purgeExpired($now);
                $connection->update('recycle_bin_purge_status', [
                    'status' => 'success',
                    'completed_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                    'purged_count' => $count,
                ], ['id' => 1]);
            } catch (\Throwable $exception) {
                $this->logger->error('Recycle bin purge failed.', ['exception' => $exception]);
                try {
                    $connection->update('recycle_bin_purge_status', ['status' => 'failed'], ['id' => 1]);
                } catch (\Throwable $statusException) {
                    $this->logger->critical('Recycle bin purge failure status could not be recorded.', ['exception' => $statusException]);
                }
                throw $exception;
            }
        } finally {
            $lock->release();
        }
        $output->writeln('Bereinigt: '.$count);
        return Command::SUCCESS;
    }
}
