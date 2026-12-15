<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Club;
use App\Entity\ClubFunction;
use App\Security\LegacyModulePermissions;
use App\Service\MembershipRoleContinuity;
use App\Service\SingleClubMode;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:functions:materialize-legacy-modules', description: 'Bereitet einzeln abbildbare Modulrechte für die Ablösung technischer Rollen vor.')]
final class MaterializeLegacyModulePermissionsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SingleClubMode $singleClub,
        private readonly MembershipRoleContinuity $continuity,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Zeigt die Ergänzungen ohne Änderungen.');
        $this->addOption('confirm', null, InputOption::VALUE_NONE, 'Bestätigt aktuelles Backup, Restore-Nachweis und durchgehende Schreibpause.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        if ($dryRun === (bool) $input->getOption('confirm')) {
            $output->writeln('<error>Genau eine der Optionen --dry-run oder --confirm ist erforderlich.</error>');
            return Command::FAILURE;
        }
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive() || !$connection->isAutoCommit()) {
            throw new \LogicException('Die Rechteübernahme benötigt eine eigene Transaktion.');
        }
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            foreach (['club', 'club_function'] as $table) {
                $engine = $connection->fetchOne('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
                if (!is_string($engine) || strcasecmp($engine, 'InnoDB') !== 0) {
                    throw new \RuntimeException(sprintf('Die Rechteübernahme benötigt InnoDB für Tabelle %s.', $table));
                }
            }
        }
        $club = $this->singleClub->club();
        $clubId = $club->getId() ?? throw new \LogicException('Zielverein ist nicht gespeichert.');
        $apply = function (Club $club) use ($output, $dryRun): int {
            $count = 0;
            $functions = $this->em->getRepository(ClubFunction::class)->findBy(['club' => $club], ['id' => 'ASC']);
            foreach ($functions as $function) {
                $missing = LegacyModulePermissions::missing($function);
                if ($missing === []) { continue; }
                $output->writeln(sprintf('Funktion #%d (%s): %s', $function->getId(), $function->getName(), implode(', ', $missing)));
                $count += count($missing);
                if (!$dryRun) {
                    $function->setModulePermissions([...$function->getModulePermissions(), ...$missing]);
                }
            }
            if (!$dryRun) { $this->em->flush(); }
            return $count;
        };
        if ($dryRun) {
            $count = $apply($club);
        } else {
            $completed = false;
            try {
                $count = $connection->transactional(function () use ($club, $clubId, $connection, $apply): int {
                    $this->continuity->lockClub($club);
                    if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                        $connection->fetchFirstColumn('SELECT id FROM club_function WHERE club_id = ? ORDER BY id FOR UPDATE', [$clubId]);
                    }
                    $this->em->clear();
                    $freshClub = $this->em->find(Club::class, $clubId) ?? throw new \LogicException('Zielverein nicht vorhanden.');
                    return $apply($freshClub);
                });
                $completed = true;
            } finally {
                if (!$completed) {
                    $this->em->clear();
                }
            }
        }
        $output->writeln(sprintf('%d Modulrechte %s.', $count, $dryRun ? 'würden ergänzt' : 'ergänzt'));
        $output->writeln('Technische Rollen, direkte Rollenprüfungen, kombinierte Berechtigungen und Ordnerrechte bleiben unverändert. Keine Freigabe zur Rollenentfernung.');
        return Command::SUCCESS;
    }
}
