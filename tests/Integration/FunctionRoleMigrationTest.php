<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Command\MigrateFunctionRolesCommand;
use App\Command\AuditFunctionPermissionsCommand;
use App\Command\MaterializeLegacyModulePermissionsCommand;
use App\Command\MigrateMembershipApprovalPermissionsCommand;
use App\Entity\Club;
use App\Entity\ClubFunction;
use App\Entity\ClubFunctionAssignment;
use App\Entity\FileAction;
use App\Entity\MediaFolder;
use App\Entity\MediaFolderPermission;
use App\Entity\Member;
use App\Entity\MembershipPolicy;
use App\Entity\Person;
use App\Entity\User;
use App\Security\FolderPermissions;
use App\Service\MembershipService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FunctionRoleMigrationTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Club $club;

    protected function setUp(): void
    {
        $enabled = str_starts_with($this->name(), 'testDryRun') ? '0' : '1';
        foreach (['DATABASE_URL' => 'sqlite:///:memory:', 'MAILER_DSN' => 'null://null', 'PUBLIC_SITE_CLUB_ID' => '1', 'CLUB_FUNCTION_MEMBERSHIP_ENABLED' => $enabled] as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
            putenv($name.'='.$value);
        }
        self::bootKernel(['environment' => 'test']);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->club = (new Club())->setName('Migrationsverein');
        $this->em->persist($this->club);
        $this->em->flush();
    }

    public function testRolesAndWindowsAreTransferredWithoutLosingEffectiveAccess(): void
    {
        $user = $this->account('editor', [User::ROLE_INSTRUCTOR, User::ROLE_PRESS_OFFICER]);
        $user->setRoleValidity([
            User::ROLE_INSTRUCTOR => ['startsAt' => '2020-01-01', 'endsAt' => '2999-12-31'],
            User::ROLE_PRESS_OFFICER => ['startsAt' => '2999-01-01', 'endsAt' => null],
        ]);
        $emergency = $this->account('emergency', [User::ROLE_SUPER_ADMIN]);
        $folder = new MediaFolder($this->club, 'Intern');
        $this->em->persist($folder);
        $this->em->flush();
        $userId = $user->getId();
        $emergencyId = $emergency->getId();
        self::assertNotContains(User::ROLE_INSTRUCTOR, $user->getRoles());
        $tester = new CommandTester(self::getContainer()->get(MigrateFunctionRolesCommand::class));
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame(Command::SUCCESS, $tester->execute(['--confirm' => true]), $tester->getDisplay());
        $this->em->clear();
        $user = $this->em->find(User::class, $userId);
        self::assertSame([], $user->getStoredRoles());
        self::assertEqualsCanonicalizing([User::ROLE_INSTRUCTOR, User::ROLE_MEMBER, User::ROLE_USER], $user->getRoles());
        $function = $this->em->getRepository(ClubFunction::class)->findOneBy(['name' => 'Pressewart']);
        $rule = $this->em->getRepository(MediaFolderPermission::class)->findOneBy(['clubFunction' => $function, 'folder' => $folder->getId()]);
        self::assertNotNull($rule);
        self::assertTrue($rule->permission(FileAction::READ));
        self::assertTrue($rule->permission(FileAction::DELETE));
        self::assertNull($function->rootPermission(FileAction::READ));
        self::assertSame([
            'website:read', 'website:create', 'website:edit', 'website:delete',
            'files:read', 'files:create', 'files:edit', 'files:delete',
        ], $function->getModulePermissions());
        $assignment = $this->em->getRepository(ClubFunctionAssignment::class)->findOneBy(['user' => $user, 'clubFunction' => $function]);
        self::assertSame('2999-01-01', $assignment->getStartsAt()->format('Y-m-d'));
        $emergency = $this->em->find(User::class, $emergencyId);
        self::assertSame([User::ROLE_SUPER_ADMIN], $emergency->getStoredRoles());
        $fileFunction = $this->em->getRepository(ClubFunction::class)->findOneBy(['name' => 'Dateiverwaltung (Superadministrator)']);
        self::assertNotNull($this->em->getRepository(ClubFunctionAssignment::class)->findOneBy(['user' => $emergency, 'clubFunction' => $fileFunction]));
        self::assertSame(Command::SUCCESS, $tester->execute(['--confirm' => true]));
        self::assertSame(3, $this->em->getRepository(ClubFunctionAssignment::class)->count([]));
    }

    public function testPermissionAuditReportsImplicitGrantsAndRoleIntersectionsWithoutChanges(): void
    {
        $board = new ClubFunction($this->club, 'Vorstand');
        $board->setPermissions([User::ROLE_BOARD]);
        $board->setModulePermissions(['membership:read']);
        $cash = new ClubFunction($this->club, 'Kasse');
        $cash->setPermissions([User::ROLE_EQUIPMENT_CASH]);
        $manager = new ClubFunction($this->club, 'Gerätewart');
        $manager->setPermissions([User::ROLE_EQUIPMENT_MANAGER]);
        foreach ([$board, $cash, $manager] as $function) {
            $this->em->persist($function);
        }
        $user = $this->account('audit-direct', [User::ROLE_TREASURER]);
        $this->em->flush();

        $tester = new CommandTester(self::getContainer()->get(AuditFunctionPermissionsCommand::class));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('membership:edit', $tester->getDisplay());
        self::assertStringNotContainsString('membership:read,', $tester->getDisplay());
        self::assertStringContainsString('Gerätekasse und Gerätewart liegen in getrennten Funktionen', $tester->getDisplay());
        self::assertStringContainsString('Direkte technische Rollenzuordnungen aller Konten: 1.', $tester->getDisplay());
        self::assertStringContainsString('Keine Daten geändert', $tester->getDisplay());
        self::assertSame(['membership:read'], $board->getModulePermissions());
        self::assertSame([User::ROLE_TREASURER], $user->getStoredRoles());
    }

    public function testPermissionAuditDoesNotReportAnAlreadyCoveredIntersection(): void
    {
        $cash = new ClubFunction($this->club, 'Kasse');
        $cash->setPermissions([User::ROLE_EQUIPMENT_CASH]);
        $cash->setModulePermissions(['equipment_cash:read', 'equipment_cash:create', 'equipment_cash:edit', 'equipment_cash:delete']);
        $manager = new ClubFunction($this->club, 'Gerätewart');
        $manager->setPermissions([User::ROLE_EQUIPMENT_MANAGER]);
        $this->em->persist($cash);
        $this->em->persist($manager);
        $this->em->flush();
        $tester = new CommandTester(self::getContainer()->get(AuditFunctionPermissionsCommand::class));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringNotContainsString('Gerätekasse und Gerätewart liegen in getrennten Funktionen', $tester->getDisplay());
    }

    public function testMaterializationAddsOnlyImplicitModulePermissionsAndIsRepeatable(): void
    {
        $board = new ClubFunction($this->club, 'Vorstand');
        $board->setPermissions([User::ROLE_BOARD]);
        $board->setModulePermissions(['membership:read', 'training:read']);
        $this->em->persist($board);
        $this->em->flush();
        $id = $board->getId();
        $tester = new CommandTester(self::getContainer()->get(MaterializeLegacyModulePermissionsCommand::class));
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame(Command::FAILURE, $tester->execute(['--dry-run' => true, '--confirm' => true]));
        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('16 Modulrechte würden ergänzt', $tester->getDisplay());
        self::assertSame(['membership:read', 'training:read'], $board->getModulePermissions());
        self::assertSame(Command::SUCCESS, $tester->execute(['--confirm' => true]));
        self::assertStringContainsString('16 Modulrechte ergänzt', $tester->getDisplay());
        $this->em->clear();
        $board = $this->em->find(ClubFunction::class, $id);
        self::assertCount(18, $board->getModulePermissions());
        self::assertContains('membership:edit', $board->getModulePermissions());
        self::assertContains('training:read', $board->getModulePermissions());
        self::assertSame([User::ROLE_BOARD], $board->getPermissions());
        self::assertSame(Command::SUCCESS, $tester->execute(['--confirm' => true]));
        self::assertStringContainsString('0 Modulrechte ergänzt', $tester->getDisplay());
    }

    public function testAdminRootAccessSurvivesMaterializationAndRemovalOfTheLegacyRole(): void
    {
        $user = $this->account('root-admin', []);
        $function = new ClubFunction($this->club, 'Dateiverantwortung');
        $function->setPermissions([User::ROLE_ADMIN]);
        $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $user));
        $this->em->flush();
        $userId = $user->getId();
        $functionId = $function->getId();
        $this->em->clear();
        $user = $this->em->find(User::class, $userId);
        $club = $this->em->find(Club::class, $this->club->getId());
        $access = self::getContainer()->get(FolderPermissions::class);
        foreach (FileAction::cases() as $action) {
            self::assertTrue($access->can($user, $club, null, $action));
        }
        $tester = new CommandTester(self::getContainer()->get(MaterializeLegacyModulePermissionsCommand::class));
        self::assertSame(Command::SUCCESS, $tester->execute(['--confirm' => true]));
        $function = $this->em->find(ClubFunction::class, $functionId);
        self::assertContains('files_root:read', $function->getModulePermissions());
        self::assertContains('files_root:delete', $function->getModulePermissions());
        $function->setPermissions([]);
        $this->em->flush();
        $this->em->clear();
        $user = $this->em->find(User::class, $userId);
        $club = $this->em->find(Club::class, $club->getId());
        self::assertNotContains(User::ROLE_ADMIN, $user->getRoles());
        foreach (FileAction::cases() as $action) {
            self::assertTrue($access->can($user, $club, null, $action));
        }
    }

    public function testMembershipApprovalMigrationPreservesEffectiveReviewers(): void
    {
        $policy = new MembershipPolicy($this->club);
        $policy->setApprovalRole(User::ROLE_ADMIN);
        $admin = $this->account('approval-admin', []);
        $board = $this->account('approval-board', []);
        $treasurer = $this->account('approval-treasurer', []);
        $expired = $this->account('approval-expired', []);
        $super = $this->account('approval-super', [User::ROLE_SUPER_ADMIN]);
        $adminFunction = new ClubFunction($this->club, 'Administration');
        $adminFunction->setPermissions([User::ROLE_ADMIN]);
        $adminFunction->setModulePermissions(['membership:edit']);
        $boardFunction = new ClubFunction($this->club, 'Vorstand');
        $boardFunction->setPermissions([User::ROLE_BOARD]);
        $boardFunction->setModulePermissions(['membership:edit']);
        $treasurerFunction = new ClubFunction($this->club, 'Kassenwart');
        $treasurerFunction->setPermissions([User::ROLE_TREASURER]);
        $expiredAssignment = new ClubFunctionAssignment($boardFunction, $expired);
        $expiredAssignment->setValidity(null, new \DateTimeImmutable('2000-01-01'));
        foreach ([$policy, $adminFunction, $boardFunction, $treasurerFunction,
            new ClubFunctionAssignment($adminFunction, $admin), new ClubFunctionAssignment($boardFunction, $board),
            new ClubFunctionAssignment($treasurerFunction, $treasurer), $expiredAssignment] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $policyId = $policy->getId();
        $adminFunctionId = $adminFunction->getId();
        $boardFunctionId = $boardFunction->getId();
        $ids = array_map(static fn (User $user): int => $user->getId(), [$admin, $board, $treasurer, $expired, $super]);
        $this->em->clear();
        $service = self::getContainer()->get(MembershipService::class);
        $policy = $this->em->find(MembershipPolicy::class, $policyId);
        $before = array_map(fn (int $id): bool => $service->canReview($policy, $this->em->find(User::class, $id)), $ids);
        self::assertSame([true, true, false, false, true], $before);

        $tester = new CommandTester(self::getContainer()->get(MigrateMembershipApprovalPermissionsCommand::class));
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]), $tester->getDisplay());
        self::assertSame(User::ROLE_ADMIN, $policy->getApprovalRole());
        self::assertSame(Command::SUCCESS, $tester->execute(['--confirm' => true]), $tester->getDisplay());
        $this->em->clear();
        $policy = $this->em->find(MembershipPolicy::class, $policyId);
        self::assertSame(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS, $policy->getApprovalRole());
        $after = array_map(fn (int $id): bool => $service->canReview($policy, $this->em->find(User::class, $id)), $ids);
        self::assertSame($before, $after);
        $this->em->find(ClubFunction::class, $adminFunctionId)->setPermissions([]);
        $this->em->find(ClubFunction::class, $boardFunctionId)->setPermissions([]);
        $this->em->flush();
        $this->em->clear();
        $policy = $this->em->find(MembershipPolicy::class, $policyId);
        self::assertSame($before, array_map(fn (int $id): bool => $service->canReview($policy, $this->em->find(User::class, $id)), $ids));
        self::assertSame(Command::SUCCESS, $tester->execute(['--confirm' => true]));
        self::assertStringContainsString('bereits Funktionsrechte', $tester->getDisplay());
    }

    public function testMembershipApprovalMigrationKeepsSuperOnlyPolicyRestricted(): void
    {
        $policy = new MembershipPolicy($this->club);
        $policy->setApprovalRole(User::ROLE_SUPER_ADMIN);
        $admin = $this->account('approval-admin-only', []);
        $function = new ClubFunction($this->club, 'Administration');
        $function->setPermissions([User::ROLE_ADMIN]);
        $this->em->persist($policy);
        $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $admin));
        $this->em->flush();
        $policyId = $policy->getId();
        $adminId = $admin->getId();
        $tester = new CommandTester(self::getContainer()->get(MigrateMembershipApprovalPermissionsCommand::class));
        self::assertSame(Command::SUCCESS, $tester->execute(['--confirm' => true]), $tester->getDisplay());
        $this->em->clear();
        $policy = $this->em->find(MembershipPolicy::class, $policyId);
        $admin = $this->em->find(User::class, $adminId);
        self::assertFalse(self::getContainer()->get(MembershipService::class)->canReview($policy, $admin));
        self::assertSame([], $this->em->find(ClubFunction::class, $function->getId())->getModulePermissions());
    }

    public function testDryRunMembershipApprovalMigrationRejectsDisabledFunctionModel(): void
    {
        $tester = new CommandTester(self::getContainer()->get(MigrateMembershipApprovalPermissionsCommand::class));
        self::assertSame(Command::FAILURE, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('Funktionsmodell', $tester->getDisplay());
        $policy = new MembershipPolicy($this->club);
        $policy->setApprovalRole(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS);
        $user = $this->account('disabled-reviewer', []);
        $function = new ClubFunction($this->club, 'Aufnahmeteam');
        $function->setModulePermissions(['membership_approval:edit']);
        $this->em->persist($policy);
        $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $user));
        $this->em->flush();
        self::assertFalse(self::getContainer()->get(MembershipService::class)->canReview($policy, $user));
    }

    public function testMembershipApprovalMigrationRejectsPrivilegeExpansionAndDirectRoles(): void
    {
        $policy = new MembershipPolicy($this->club);
        $policy->setApprovalRole(User::ROLE_BOARD);
        $board = new ClubFunction($this->club, 'Vorstand');
        $board->setPermissions([User::ROLE_BOARD]);
        $other = new ClubFunction($this->club, 'Andere');
        $other->setModulePermissions(['membership_approval:edit']);
        foreach ([$policy, $board, $other] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $policyId = $policy->getId();
        $boardId = $board->getId();
        $otherId = $other->getId();
        $tester = new CommandTester(self::getContainer()->get(MigrateMembershipApprovalPermissionsCommand::class));
        try {
            $tester->execute(['--confirm' => true]);
            self::fail('An existing unrelated approval grant must prevent migration.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('erweitern', $exception->getMessage());
        }
        self::assertSame(User::ROLE_BOARD, $this->em->find(MembershipPolicy::class, $policyId)->getApprovalRole());
        self::assertSame([], $this->em->find(ClubFunction::class, $boardId)->getModulePermissions());
        $other = $this->em->find(ClubFunction::class, $otherId);
        $other->setModulePermissions([]);
        $this->club = $this->em->find(Club::class, $this->club->getId());
        $this->account('approval-direct', [User::ROLE_ADMIN]);
        $this->em->flush();
        try {
            $tester->execute(['--confirm' => true]);
            self::fail('Direct technical account roles must prevent migration.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Kontorollen', $exception->getMessage());
        }
        self::assertSame(User::ROLE_BOARD, $this->em->find(MembershipPolicy::class, $policyId)->getApprovalRole());
        self::assertSame([], $this->em->find(ClubFunction::class, $boardId)->getModulePermissions());
    }

    public function testMaterializationRollsBackWhenAFunctionHasInvalidPermissions(): void
    {
        $valid = new ClubFunction($this->club, 'Erste');
        $valid->setPermissions([User::ROLE_BOARD]);
        $invalid = new ClubFunction($this->club, 'Zweite');
        $this->em->persist($valid);
        $this->em->persist($invalid);
        $this->em->flush();
        $validId = $valid->getId();
        $this->em->getConnection()->update('club_function', ['module_permissions' => '["unknown:read"]'], ['id' => $invalid->getId()]);
        $tester = new CommandTester(self::getContainer()->get(MaterializeLegacyModulePermissionsCommand::class));
        try {
            $tester->execute(['--confirm' => true]);
            self::fail('Invalid permissions must abort the complete transfer.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Modulberechtigung', $exception->getMessage());
        }
        self::assertSame([], $this->em->find(ClubFunction::class, $validId)->getModulePermissions());
        self::assertFalse($this->em->getConnection()->isTransactionActive());
    }

    public function testAmbiguousWindowsAndUnlinkedFunctionsAbortWithoutChanges(): void
    {
        $user = $this->account('bad-window', [User::ROLE_INSTRUCTOR]);
        $unlinked = (new User())->setUser('unlinked')->setEmail('unlinked@example.invalid')->setPassword('unused')->setRoles([User::ROLE_TREASURER]);
        $this->em->persist($unlinked);
        $this->em->flush();
        $id = $user->getId();
        $this->em->getConnection()->executeStatement('UPDATE `user` SET role_validity = ? WHERE id = ?', [
            '{"ROLE_INSTRUCTOR":{"startsAt":null,"startsAt":null,"endsAt":null}}', $id,
        ]);
        $tester = new CommandTester(self::getContainer()->get(MigrateFunctionRolesCommand::class));
        self::assertSame(Command::FAILURE, $tester->execute(['--confirm' => true]));
        self::assertStringContainsString('Doppelte', $tester->getDisplay());
        self::assertSame(0, $this->em->getRepository(ClubFunction::class)->count([]));
        $this->em->getConnection()->executeStatement('UPDATE `user` SET role_validity = NULL WHERE id = ?', [$id]);
        self::assertSame(Command::FAILURE, $tester->execute(['--confirm' => true]));
        self::assertStringContainsString('keine aktive Mitgliedschaft', $tester->getDisplay());
        self::assertSame(0, $this->em->getRepository(ClubFunction::class)->count([]));
        self::assertSame('["ROLE_INSTRUCTOR"]', $this->em->getConnection()->fetchOne('SELECT roles FROM `user` WHERE id = ?', [$id]));
    }

    public function testConflictingExistingFunctionRollsBackEarlierWrites(): void
    {
        $user = $this->account('collision', [User::ROLE_INSTRUCTOR, User::ROLE_PRESS_OFFICER]);
        $id = $user->getId();
        $existing = new ClubFunction($this->club, 'Pressewart');
        $this->em->persist($existing);
        $this->em->flush();
        $tester = new CommandTester(self::getContainer()->get(MigrateFunctionRolesCommand::class));
        self::assertSame(Command::FAILURE, $tester->execute(['--confirm' => true]));
        self::assertStringContainsString('widerspricht', $tester->getDisplay());
        self::assertNull($this->em->getRepository(ClubFunction::class)->findOneBy(['name' => 'Ausbilder / Trainer']));
        self::assertSame(0, $this->em->getRepository(ClubFunctionAssignment::class)->count([]));
        self::assertSame('["ROLE_INSTRUCTOR","ROLE_PRESS_OFFICER"]', $this->em->getConnection()->fetchOne('SELECT roles FROM `user` WHERE id = ?', [$id]));
    }

    public function testDryRunWithDisabledModelRollsBackRolesFunctionsAndFolderRules(): void
    {
        $user = $this->account('dry-run', [User::ROLE_INSTRUCTOR, User::ROLE_PRESS_OFFICER]);
        $user->setRoleValidity([User::ROLE_INSTRUCTOR => ['startsAt' => '2020-01-01', 'endsAt' => null]]);
        $this->em->persist(new MediaFolder($this->club, 'Ablage'));
        $this->em->flush();
        $userId = $user->getId();
        $tester = new CommandTester(self::getContainer()->get(MigrateFunctionRolesCommand::class));
        self::assertSame(Command::FAILURE, $tester->execute(['--confirm' => true]));
        self::assertSame(Command::FAILURE, $tester->execute(['--confirm' => true, '--dry-run' => true]));
        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true]), $tester->getDisplay());
        self::assertStringContainsString('2 direkte Funktionsrollenzuordnungen geprüft', $tester->getDisplay());
        $user = $this->em->find(User::class, $userId);
        self::assertSame([User::ROLE_INSTRUCTOR, User::ROLE_PRESS_OFFICER], $user->getStoredRoles());
        self::assertSame(['startsAt' => '2020-01-01', 'endsAt' => null], $user->getRoleValidity()[User::ROLE_INSTRUCTOR]);
        self::assertContains(User::ROLE_INSTRUCTOR, $user->getRoles());
        self::assertSame(0, $this->em->getRepository(ClubFunction::class)->count([]));
        self::assertSame(0, $this->em->getRepository(ClubFunctionAssignment::class)->count([]));
        self::assertSame(0, $this->em->getRepository(MediaFolderPermission::class)->count([]));
    }

    public function testDryRunConflictRollsBackAllChanges(): void
    {
        $user = $this->account('dry-run-conflict', [User::ROLE_INSTRUCTOR, User::ROLE_PRESS_OFFICER]);
        $id = $user->getId();
        $existing = new ClubFunction($this->club, 'Pressewart');
        $this->em->persist($existing);
        $this->em->flush();
        $tester = new CommandTester(self::getContainer()->get(MigrateFunctionRolesCommand::class));
        self::assertSame(Command::FAILURE, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('widerspricht', $tester->getDisplay());
        self::assertSame(1, $this->em->getRepository(ClubFunction::class)->count([]));
        self::assertNull($this->em->getRepository(ClubFunction::class)->findOneBy(['name' => 'Ausbilder / Trainer']));
        self::assertSame(0, $this->em->getRepository(ClubFunctionAssignment::class)->count([]));
        self::assertSame([User::ROLE_INSTRUCTOR, User::ROLE_PRESS_OFFICER], $this->em->find(User::class, $id)->getStoredRoles());
    }

    public function testMigrationRejectsAnExistingTransaction(): void
    {
        $user = $this->account('nested', [User::ROLE_INSTRUCTOR]);
        $id = $user->getId();
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $tester = new CommandTester(self::getContainer()->get(MigrateFunctionRolesCommand::class));
            self::assertSame(Command::FAILURE, $tester->execute(['--dry-run' => true]));
            self::assertStringContainsString('eigene, nicht bereits aktive Transaktion', $tester->getDisplay());
            self::assertSame(Command::FAILURE, $tester->execute(['--confirm' => true]));
            self::assertStringContainsString('eigene, nicht bereits aktive Transaktion', $tester->getDisplay());
            self::assertSame('["ROLE_INSTRUCTOR"]', $connection->fetchOne('SELECT roles FROM `user` WHERE id = ?', [$id]));
            self::assertSame(0, $this->em->getRepository(ClubFunction::class)->count([]));
        } finally {
            $connection->rollBack();
        }
    }

    public function testDryRunTrainingMergePreservesExistingDefinitionAndRoles(): void
    {
        $user = $this->account('training-dry-run', [User::ROLE_TRAINING_MANAGER]);
        $function = new ClubFunction($this->club, 'Ausbildungsleiter');
        $function->setModulePermissions(['training:read', 'training:create', 'training:edit', 'training:delete']);
        $this->em->persist($function);
        $this->em->flush();
        $userId = $user->getId();
        $functionId = $function->getId();
        $tester = new CommandTester(self::getContainer()->get(MigrateFunctionRolesCommand::class));

        self::assertSame(Command::FAILURE, $tester->execute(['--dry-run' => true]));
        self::assertSame(Command::SUCCESS, $tester->execute(['--dry-run' => true, '--merge-training-manager' => true]), $tester->getDisplay());
        $function = $this->em->find(ClubFunction::class, $functionId);
        self::assertSame([], $function->getPermissions());
        self::assertFalse($function->isSuccessorRequired());
        self::assertSame(0, $this->em->getRepository(ClubFunctionAssignment::class)->count([]));
        self::assertSame([User::ROLE_TRAINING_MANAGER], $this->em->find(User::class, $userId)->getStoredRoles());
    }

    public function testTrainingMergeTransfersMultipleHoldersAndPreservesModulePermissions(): void
    {
        $first = $this->account('training-one', [User::ROLE_TRAINING_MANAGER]);
        $first->setRoleValidity([User::ROLE_TRAINING_MANAGER => ['startsAt' => '2020-01-01', 'endsAt' => '2999-12-31']]);
        $second = $this->account('training-two', [User::ROLE_TRAINING_MANAGER]);
        $function = new ClubFunction($this->club, 'Ausbildungsleiter');
        $function->setModulePermissions(['training:read', 'training:create', 'training:edit', 'training:delete']);
        $this->em->persist($function);
        $this->em->flush();
        $functionId = $function->getId();
        $firstId = $first->getId();
        $secondId = $second->getId();
        $tester = new CommandTester(self::getContainer()->get(MigrateFunctionRolesCommand::class));

        self::assertSame(Command::SUCCESS, $tester->execute(['--confirm' => true, '--merge-training-manager' => true]), $tester->getDisplay());
        $this->em->clear();
        $function = $this->em->find(ClubFunction::class, $functionId);
        self::assertSame([User::ROLE_TRAINING_MANAGER], $function->getPermissions());
        self::assertSame(['training:read', 'training:create', 'training:edit', 'training:delete'], $function->getModulePermissions());
        self::assertTrue($function->isSuccessorRequired());
        self::assertSame(2, $this->em->getRepository(ClubFunctionAssignment::class)->count(['clubFunction' => $function]));
        $assignment = $this->em->getRepository(ClubFunctionAssignment::class)->findOneBy(['clubFunction' => $function, 'user' => $firstId]);
        self::assertSame('2020-01-01', $assignment->getStartsAt()->format('Y-m-d'));
        self::assertSame('2999-12-31', $assignment->getEndsAt()->format('Y-m-d'));
        self::assertSame([], $this->em->find(User::class, $firstId)->getStoredRoles());
        self::assertSame([], $this->em->find(User::class, $secondId)->getStoredRoles());
        self::assertSame(Command::SUCCESS, $tester->execute(['--confirm' => true, '--merge-training-manager' => true]));
    }

    public function testTrainingMergeRejectsExistingHoldersOrChangedPermissions(): void
    {
        $this->account('old-training', [User::ROLE_TRAINING_MANAGER]);
        $other = $this->account('existing-holder', []);
        $function = new ClubFunction($this->club, 'Ausbildungsleiter');
        $function->setModulePermissions(['training:read', 'training:create', 'training:edit', 'training:delete']);
        $assignment = new ClubFunctionAssignment($function, $other);
        $this->em->persist($function);
        $this->em->persist($assignment);
        $this->em->flush();
        $functionId = $function->getId();
        $assignmentId = $assignment->getId();
        $tester = new CommandTester(self::getContainer()->get(MigrateFunctionRolesCommand::class));
        self::assertSame(Command::FAILURE, $tester->execute(['--confirm' => true, '--merge-training-manager' => true]));
        self::assertStringContainsString('widerspricht der bestätigten Übernahme', $tester->getDisplay());
        $assignment = $this->em->find(ClubFunctionAssignment::class, $assignmentId);
        $this->em->remove($assignment);
        $function = $this->em->find(ClubFunction::class, $functionId);
        $function->setModulePermissions(['training:read']);
        $this->em->flush();
        self::assertSame(Command::FAILURE, $tester->execute(['--confirm' => true, '--merge-training-manager' => true]));
        self::assertStringContainsString('widerspricht der bestätigten Übernahme', $tester->getDisplay());
        self::assertSame([], $this->em->find(ClubFunction::class, $functionId)->getPermissions());
    }

    private function account(string $name, array $roles): User
    {
        $person = (new Person())->setFirstname($name)->setLastname('Test');
        $member = (new Member())->setClub($this->club)->setPerson($person);
        $user = (new User())->setUser($name)->setEmail($name.'@example.invalid')->setPassword('unused')->setMember($member)->setRoles($roles);
        $this->em->persist($user);
        $this->em->flush();
        return $user;
    }
}
