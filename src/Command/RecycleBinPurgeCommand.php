<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\ORM\EntityManagerInterface;
use App\Service\RecycleBin;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:recycle-bin:purge', description: 'Bereinigt abgelaufene Papierkorbeinträge.')]
final class RecycleBinPurgeCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly RecycleBin $recycleBin) { parent::__construct(); }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Abgelaufene Einträge tatsächlich löschen');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $connection = $this->em->getConnection();
        $count = $input->getOption('apply')
            ? $this->recycleBin->purgeExpired($now)
            : $connection->fetchOne('SELECT COUNT(*) FROM recycle_bin_entry WHERE expires_at <= ?', [$now->format('Y-m-d H:i:s')]);
        $output->writeln(($input->getOption('apply') ? 'Bereinigt: ' : 'Dry-Run, abgelaufen: ').$count);
        return Command::SUCCESS;
    }
}
