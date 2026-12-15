<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Club;
use App\Entity\ClubFunction;
use App\Entity\MembershipPolicy;
use App\Entity\User;
use App\Enum\PermissionAction;
use App\Enum\PermissionModule;
use App\Security\ModulePermission;
use App\Service\MembershipRoleContinuity;
use App\Service\SingleClubMode;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'app:functions:migrate-membership-approval', description: 'Übernimmt die bisherige Aufnahmefreigabe in Funktionsrechte.')]
final class MigrateMembershipApprovalPermissionsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SingleClubMode $singleClub,
        private readonly MembershipRoleContinuity $continuity,
        #[Autowire('%env(bool:CLUB_FUNCTION_MEMBERSHIP_ENABLED)%')] private readonly bool $enabled,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Zeigt die Übernahme ohne Änderungen.');
        $this->addOption('confirm', null, InputOption::VALUE_NONE, 'Bestätigt aktuelles Backup, Restore-Nachweis und durchgehende Schreibpause.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        if ($dryRun === (bool) $input->getOption('confirm')) {
            $output->writeln('<error>Genau eine der Optionen --dry-run oder --confirm ist erforderlich.</error>');
            return Command::FAILURE;
        }
        if (!$this->enabled) {
            $output->writeln('<error>Das Funktionsmodell muss für die Aufnahmefreigabe aktiviert sein.</error>');
            return Command::FAILURE;
        }
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive() || !$connection->isAutoCommit()) {
            throw new \LogicException('Die Übernahme benötigt eine eigene Transaktion.');
        }
        if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            foreach (['club', 'club_function', 'membership_policy'] as $table) {
                $engine = $connection->fetchOne('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
                if (!is_string($engine) || strcasecmp($engine, 'InnoDB') !== 0) {
                    throw new \RuntimeException(sprintf('Die Übernahme benötigt InnoDB für Tabelle %s.', $table));
                }
            }
        }
        $club = $this->singleClub->club();
        $clubId = $club->getId() ?? throw new \LogicException('Zielverein ist nicht gespeichert.');
        $apply = function (Club $club) use ($output, $dryRun): void {
            $policy = $this->em->getRepository(MembershipPolicy::class)->findOneBy(['club' => $club]);
            if ($policy === null) {
                $output->writeln('Kein Aufnahmeverfahren vorhanden; keine Änderung.');
                return;
            }
            $group = $policy->getApprovalRole();
            if ($group === MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS) {
                $output->writeln('Aufnahmefreigabe verwendet bereits Funktionsrechte; keine Änderung.');
                return;
            }
            if (!in_array($group, [User::ROLE_ADMIN, User::ROLE_BOARD, User::ROLE_SUPER_ADMIN], true)) {
                throw new \DomainException('Unbekannte bisherige Freigabegruppe.');
            }
            foreach ($this->em->getConnection()->fetchFirstColumn('SELECT roles FROM `user`') as $encoded) {
                $roles = json_decode((string) $encoded, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($roles) || !array_is_list($roles)) {
                    throw new \UnexpectedValueException('Eine gespeicherte Rollenliste ist ungültig.');
                }
                $seen = [];
                foreach ($roles as $role) {
                    if (!is_string($role) || !in_array($role, User::getAvailableRoles(), true) || isset($seen[$role])) {
                        throw new \UnexpectedValueException('Eine gespeicherte Rollenliste ist ungültig.');
                    }
                    $seen[$role] = true;
                }
                if (array_diff($roles, [User::ROLE_USER, User::ROLE_MEMBER, User::ROLE_SUPER_ADMIN]) !== []) {
                    throw new \DomainException('Direkte technische Kontorollen müssen vor der Aufnahmefreigabe vollständig übernommen werden.');
                }
            }
            $permission = ModulePermission::key(PermissionModule::MEMBERSHIP_APPROVAL, PermissionAction::EDIT);
            $functions = $this->em->getRepository(ClubFunction::class)->findBy(['club' => $club], ['id' => 'ASC']);
            $eligible = [];
            foreach ($functions as $function) {
                $roles = $function->getPermissions();
                $matches = in_array($group, $roles, true)
                    || ($group === User::ROLE_ADMIN && in_array(User::ROLE_BOARD, $roles, true));
                $alreadyGranted = $function->hasModulePermission(PermissionModule::MEMBERSHIP_APPROVAL, PermissionAction::EDIT);
                if ($alreadyGranted && !$matches) {
                    throw new \DomainException('Ein bereits vergebenes Freigaberecht würde die bisherige Freigabegruppe erweitern.');
                }
                if ($matches && !$alreadyGranted) {
                    $eligible[] = $function;
                }
            }
            foreach ($eligible as $function) {
                $output->writeln(sprintf('Funktion #%d (%s): %s', $function->getId(), $function->getName(), $permission));
                if (!$dryRun) {
                    $function->setModulePermissions([...$function->getModulePermissions(), $permission]);
                }
            }
            if (!$dryRun) {
                $policy->setApprovalRole(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS);
                $this->em->flush();
            }
            $output->writeln(sprintf('%d Funktionsrechte %s; Freigabegruppe %s.', count($eligible), $dryRun ? 'würden ergänzt' : 'ergänzt', $dryRun ? 'würde umgestellt' : 'umgestellt'));
        };
        if ($dryRun) {
            $apply($club);
        } else {
            $completed = false;
            try {
                $connection->transactional(function () use ($club, $clubId, $connection, $apply): void {
                    $this->continuity->lockClub($club);
                    if ($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                        $connection->fetchFirstColumn('SELECT id FROM club_function WHERE club_id = ? ORDER BY id FOR UPDATE', [$clubId]);
                        $connection->fetchFirstColumn('SELECT id FROM membership_policy WHERE club_id = ? FOR UPDATE', [$clubId]);
                    }
                    $this->em->clear();
                    $freshClub = $this->em->find(Club::class, $clubId) ?? throw new \LogicException('Zielverein nicht vorhanden.');
                    $apply($freshClub);
                });
                $completed = true;
            } finally {
                if (!$completed) {
                    $this->em->clear();
                }
            }
        }
        $output->writeln('Technische Rollen bleiben unverändert. Dies ist keine Freigabe zur Rollenentfernung.');
        return Command::SUCCESS;
    }
}
