<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\ClubFunction;
use App\Entity\User;
use App\Enum\PermissionAction;
use App\Enum\PermissionModule;
use App\Security\ModuleAccess;
use App\Security\LegacyModulePermissions;
use App\Service\SingleClubMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:functions:audit-legacy-permissions', description: 'Prüft die Übernahme technischer Rollen in explizite Modulrechte ohne Änderungen.')]
final class AuditFunctionPermissionsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SingleClubMode $singleClub,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $club = $this->singleClub->club();
        $functions = $this->em->getRepository(ClubFunction::class)->findBy(['club' => $club], ['name' => 'ASC']);
        $missingTotal = 0;
        $cashOnly = [];
        $managerOnly = [];
        foreach ($functions as $function) {
            $roles = $function->getPermissions();
            $missing = LegacyModulePermissions::missing($function);
            if ($missing !== []) {
                $output->writeln(sprintf('Funktion #%d (%s): %s', $function->getId(), $function->getName(), implode(', ', $missing)));
                $missingTotal += count($missing);
            }
            $hasCash = in_array(User::ROLE_EQUIPMENT_CASH, $roles, true);
            $hasManager = in_array(User::ROLE_EQUIPMENT_MANAGER, $roles, true);
            if ($hasCash && !$hasManager) { $cashOnly[] = $function; }
            if ($hasManager && !$hasCash) { $managerOnly[] = $function; }
        }

        $directAssignments = 0;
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
            $directAssignments += count(array_diff($roles, [User::ROLE_USER, User::ROLE_MEMBER, User::ROLE_SUPER_ADMIN]));
        }
        $output->writeln(sprintf('Nicht ausdrücklich gespeicherte, einzeln abbildbare Modulrechte: %d.', $missingTotal));
        $output->writeln(sprintf('Direkte technische Rollenzuordnungen aller Konten: %d.', $directAssignments));
        $hasIntersection = false;
        foreach ($cashOnly as $cash) {
            foreach ($managerOnly as $manager) {
                foreach (PermissionAction::cases() as $action) {
                    if (!$cash->hasModulePermission(PermissionModule::EQUIPMENT_CASH, $action)
                        && !$manager->hasModulePermission(PermissionModule::EQUIPMENT_CASH, $action)
                        && !ModuleAccess::roleCan($cash->getPermissions(), PermissionModule::EQUIPMENT_CASH, $action)
                        && !ModuleAccess::roleCan($manager->getPermissions(), PermissionModule::EQUIPMENT_CASH, $action)) {
                        $hasIntersection = true;
                    }
                }
            }
        }
        if ($hasIntersection) {
            $output->writeln('<comment>Gerätekasse und Gerätewart liegen in getrennten Funktionen. Ihre kombinierte Altberechtigung kann nicht verlustfrei durch bloße Addition je Funktion übernommen werden.</comment>');
        }
        $output->writeln('Nur Modulrechte aus einzelnen Funktionen geprüft; direkte Rollenprüfungen, Gültigkeitszeiträume, Ordnerrechte und Kombinationen sind gesondert zu übernehmen.');
        $output->writeln('Keine Daten geändert. Dieser Bericht ist keine Freigabe zur Entfernung technischer Rollen.');

        return Command::SUCCESS;
    }
}
