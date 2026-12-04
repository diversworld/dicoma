<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\GitVersionChecker;
use App\Service\SoftwareUpdater;
use App\UpdateKernel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpKernel\KernelInterface;

#[AsCommand(name: 'app:software:update', description: 'Installiert ein Softwareupdate im extern abgesicherten Wartungsfenster.')]
final class SoftwareUpdateCommand extends Command
{
    public function __construct(
        private readonly GitVersionChecker $versions,
        private readonly SoftwareUpdater $updater,
        private readonly KernelInterface $kernel,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('maintenance-confirmed', null, InputOption::VALUE_NONE, 'Bestätigt, dass Webzugriffe und Hintergrundjobs gestoppt und laufende Anfragen beendet sind');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$input->getOption('maintenance-confirmed')) {
            $io->error('Webzugriffe und Hintergrundjobs extern stoppen, laufende Anfragen beenden und mit --maintenance-confirmed bestätigen.');
            return Command::FAILURE;
        }
        if (!$this->kernel instanceof UpdateKernel || $this->kernel->getEnvironment() !== 'prod' || $this->kernel->isDebug()) {
            $io->error('Das Update muss mit bin/console, APP_ENV=prod und APP_DEBUG=0 im separaten Update-Cache gestartet werden.');
            return Command::FAILURE;
        }
        $status = $this->versions->check(true);
        if (!$status['checked']) {
            $io->error('Versionsprüfung nicht möglich: '.$status['error']);
            return Command::FAILURE;
        }
        if (!$status['available']) {
            $io->success('Die installierte Software ist bereits aktuell.');
            return Command::SUCCESS;
        }
        if ($status['latest'] === null || $status['tag'] === null || $status['commit'] === null) {
            $io->error('Der Release-Commit konnte nicht geprüft werden.');
            return Command::FAILURE;
        }
        $result = $this->updater->install($status['latest'], $status['tag'], $status['commit']);
        $io->success(sprintf('DiCoMa wurde auf Version %s aktualisiert. Sicherheits-Backup: %s (%.1f MB).', $result['version'], basename($result['backup']), $result['backupSize'] / 1024 / 1024));
        return Command::SUCCESS;
    }
}
