<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Club;
use App\Entity\ClubFunction;
use App\Entity\ClubFunctionAssignment;
use App\Entity\ContributionClass;
use App\Entity\Member;
use App\Entity\MemberDocument;
use App\Entity\MemberQualification;
use App\Entity\MembershipApplication;
use App\Entity\MembershipApplicationApproval;
use App\Entity\MembershipCharge;
use App\Entity\MembershipMessage;
use App\Entity\MembershipEvent;
use App\Entity\MembershipPolicy;
use App\Entity\Person;
use App\Entity\Qualification;
use App\Entity\SepaMandate;
use App\Entity\User;
use App\Enum\MembershipStatus;
use App\Enum\QualificationType;
use App\Service\MembershipAutomation;
use App\Service\MembershipFinanceService;
use App\Service\MembershipService;
use App\Service\PrivateMemberDocumentStorage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class Phase3MembershipHttpTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Club $club;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) { self::markTestSkipped('pdo_sqlite required.'); }
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
        $_ENV['MAILER_DSN'] = $_SERVER['MAILER_DSN'] = 'null://null';
        $_ENV['CLUB_FUNCTION_MEMBERSHIP_ENABLED'] = $_SERVER['CLUB_FUNCTION_MEMBERSHIP_ENABLED'] =
            str_starts_with($this->name(), 'testFunctionSuccession')
            || str_starts_with($this->name(), 'testFunctionVacancy')
            || str_starts_with($this->name(), 'testFunctionBoard')
            || str_starts_with($this->name(), 'testFunctionApproval')
            || str_starts_with($this->name(), 'testLongFunctionLists') ? '1' : '0';
        putenv('DATABASE_URL=sqlite:///:memory:');
        putenv('MAILER_DSN=null://null');
        $this->client = static::createClient(['environment' => 'test']);
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertSame('pdo_sqlite', $this->em->getConnection()->getParams()['driver']);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->club = (new Club())->setName('Phase 3 Testverein');
        $this->em->persist($this->club);
        $this->em->flush();
    }

    public function testPublicApplicationCreatesNoIdentityOrMembershipBeforeManualDecision(): void
    {
        $this->policy();
        $crawler = $this->client->request('GET', '/membership/apply/' . $this->club->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-membership-area="frontend"]');
        self::assertSelectorNotExists('aside.sidebar');
        $form = $crawler->filter('form[name="membership_application"]')->form();
        $this->client->submit($form, [
            'membership_application[firstname]' => 'Public', 'membership_application[lastname]' => 'Applicant',
            'membership_application[email]' => 'applicant@example.invalid', 'membership_application[birthday]' => '2000-01-01',
            'membership_application[street]' => 'Test Street 1', 'membership_application[postalCode]' => '00123',
            'membership_application[city]' => 'Test City', 'membership_application[privacy]' => '1',
        ]);
        self::assertResponseRedirects('/membership/apply');
        self::assertSame(1, $this->em->getRepository(MembershipApplication::class)->count([]));
        self::assertSame(0, $this->em->getRepository(Person::class)->count([]));
        self::assertSame(0, $this->em->getRepository(Member::class)->count([]));
        self::assertSame(2, $this->em->getRepository(MembershipMessage::class)->count(['state' => 'pending']));
        $this->client->request('POST', '/membership/apply/' . $this->club->getId(), ['membership_application' => ['firstname' => 'Forged', '_token' => 'invalid']]);
        self::assertSame(1, $this->em->getRepository(MembershipApplication::class)->count([]));
    }

    public function testVerifiedManualApprovalReusesGuestIdentityAndAccount(): void
    {
        $this->policy();
        $reviewer = $this->memberUser('identity-reviewer', [User::ROLE_ADMIN]);
        $guest = (new User())->setUser('guest')->setEmail('guest@example.invalid')->setPassword('not-used')->setIsVerified(true);
        $person = (new Person())->setFirstname('Existing')->setLastname('Guest')->setBirthday(new \DateTime('2000-01-01'))->setEmail('guest@example.invalid');
        $guest->setPerson($person);
        $this->em->persist($guest);
        $application = $this->application();
        $service = static::getContainer()->get(MembershipService::class);
        $service->submit($application);
        self::assertTrue($service->review($application, $reviewer, 'Identität geprüft.'));
        $member = $service->approve($application, $person, 'superadmin', 'Ausweis und vorhandenes Gastkonto manuell geprüft.');
        self::assertSame($person->getId(), $member->getPerson()->getId());
        self::assertSame($member, $guest->getMember());
        self::assertSame('Existing', $person->getFirstname(), 'Unverified public data must not overwrite existing identity.');
        self::assertSame(2, $this->em->getRepository(Person::class)->count([]));
        self::assertSame('approved', $application->getStatus());
        self::assertContains('ROLE_MEMBER', $guest->getRoles());
        $this->expectException(\DomainException::class);
        $service->approve($application, $person, 'superadmin', 'Duplicate decision');
    }

    public function testContactSelfServiceRejectsAdministrativeFieldsAndPreservesAccountEmail(): void
    {
        $user = $this->memberUser('contact');
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/profile/contact');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-membership-area="frontend"]');
        self::assertSelectorNotExists('[data-membership-area="backend"]');
        $values = $crawler->filter('form[name="member_contact"]')->form()->getPhpValues();
        $values['member_contact']['membershipStatus'] = 'active';
        $values['member_contact']['clubFunctions'] = 'admin';
        $this->client->request('POST', '/profile/contact', $values);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.form-error-message, .invalid-feedback, ul');
        self::assertNull($this->em->find(Member::class, $user->getMember()->getId())->getClubFunctions());
        $crawler = $this->client->request('GET', '/profile/contact');
        $this->client->submit($crawler->filter('form[name="member_contact"]')->form(), [
            'member_contact[email]' => 'new-contact@example.invalid',
            'member_contact[postalCode]' => '00123',
            'member_contact[emergencyContactName]' => 'Emergency Contact',
            'member_contact[emergencyContactPhone]' => '+49 123456',
        ]);
        self::assertResponseRedirects('/profile/membership');
        $user = $this->em->find(User::class, $user->getId());
        self::assertSame('contact@example.invalid', $user->getEmail());
        self::assertSame('new-contact@example.invalid', $user->getPerson()->getEmail());
        self::assertSame('00123', $user->getPerson()->getPostalCode());
        self::assertSame('Emergency Contact', $user->getMember()->getEmergencyContactName());
    }

    public function testAdministrationRendersAndForeignClubObjectsAreForbidden(): void
    {
        $admin = $this->memberUser('admin', ['ROLE_ADMIN']);
        $foreignClub = (new Club())->setName('Foreign club');
        $this->em->persist($foreignClub);
        $foreign = $this->memberUser('foreign', ['ROLE_ADMIN'], $foreignClub);
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/membership/club/' . $this->club->getId());
        $this->assertBackendPage();
        $crawler = $this->client->request('GET', '/admin/settings/membership');
        $this->client->submit($crawler->filter('form[name="membership_policy"]')->form(), [
            'membership_policy[cancellationCutoff]' => '09-30', 'membership_policy[membershipYearEnd]' => '12-31',
        ]);
        self::assertResponseRedirects('/admin/settings/membership');
        $crawler = $this->client->request('GET', '/admin/membership/member/' . $admin->getMember()->getId());
        $this->assertBackendPage();
        self::assertCount(1, $crawler->filter('form[name="billing_assignment"]'));
        foreach (['/admin/membership/club/' . $foreignClub->getId(), '/admin/membership/member/' . $foreign->getMember()->getId()] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);
        }
        $charge = new MembershipCharge($this->em->find(Member::class, $foreign->getMember()->getId()), 'foreign-charge', 'Foreign', 1000, new \DateTimeImmutable());
        $this->em->persist($charge);
        $this->em->flush();
        $this->client->request('GET', '/admin/membership/charge/' . $charge->getId() . '/payment');
        self::assertResponseStatusCodeSame(403);
    }

    public function testFamilyAnnualContributionDiscountAndPartialPayments(): void
    {
        $payer = $this->memberUser('payer')->getMember();
        $child = $this->memberUser('child')->getMember();
        $class = new ContributionClass($this->club);
        $class->setName('Family');
        $class->setAnnualCents(12000);
        $class->setFamily(true);
        $this->em->persist($class);
        $this->em->flush();
        $finance = static::getContainer()->get(MembershipFinanceService::class);
        $finance->assign($payer, $class, null, 2000, 'Beschlossene Ermäßigung', 'admin');
        $finance->assign($child, null, $payer, 0, null, 'admin');
        try {
            $finance->annual($child, 2026, new \DateTimeImmutable('2026-12-01'), 'admin');
            self::fail('A family dependant must not receive a duplicate annual charge.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Familienbeitrag', $exception->getMessage());
        }
        $charge = $finance->annual($payer, 2026, new \DateTimeImmutable('2026-12-01'), 'admin');
        self::assertSame(10000, $charge->getAmountCents());
        $finance->pay($charge, 4000, 'Bank statement 1', 'admin');
        self::assertSame(6000, $charge->getOutstandingCents());
        self::assertSame(1, $this->em->getRepository(MembershipCharge::class)->count([]));
        $this->expectException(\DomainException::class);
        $finance->annual($payer, 2026, new \DateTimeImmutable('2026-12-01'), 'admin');
    }

    public function testPaymentCannotExceedOutstandingAmountAndRollsBack(): void
    {
        $member = $this->memberUser('payment')->getMember();
        $finance = static::getContainer()->get(MembershipFinanceService::class);
        $charge = $finance->special($member, 'Special', 1000, new \DateTimeImmutable(), 'admin');
        try {
            $finance->pay($charge, 1001, 'overpayment', 'admin');
            self::fail('Overpayment must fail.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('übersteigt', $exception->getMessage());
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT paid_cents FROM membership_charge WHERE id = ?', [$charge->getId()]));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM membership_payment'));
    }

    public function testTerminationRetainsAccessUntilEffectiveDateAndCanBeArchived(): void
    {
        $policy = $this->policy();
        $policy->setCancellationCutoff('09-30');
        $policy->setMembershipYearEnd('12-31');
        $this->em->flush();
        $user = $this->memberUser('termination');
        $member = $user->getMember();
        $service = static::getContainer()->get(MembershipService::class);
        $service->requestTermination($member, 'termination', new \DateTimeImmutable('2026-09-30'));
        self::assertSame('2026-12-31', $member->getTerminationDate()->format('Y-m-d'));
        self::assertContains('ROLE_MEMBER', $user->getRoles());
        $automation = static::getContainer()->get(MembershipAutomation::class);
        self::assertSame(0, $automation->run(new \DateTimeImmutable('2026-12-31')));
        self::assertSame(1, $automation->run(new \DateTimeImmutable('2027-01-01')));
        self::assertSame(MembershipStatus::FORMER, $member->getMembershipStatus());
        self::assertNotContains('ROLE_MEMBER', $user->getRoles());
        self::assertSame(0, $automation->run(new \DateTimeImmutable('2027-01-02')));
        $service->archive($member, 'admin');
        self::assertNotNull($member->getArchivedAt());
        self::assertSame(1, $this->em->getRepository(Person::class)->count([]));
    }

    public function testStatusChangeRequiresExplicitActiveSuccessorsAndPermanentlyRevokesFunctions(): void
    {
        $user = $this->memberUser('function-holder', [User::ROLE_INSTRUCTOR, User::ROLE_TREASURER, User::ROLE_SUPER_ADMIN]);
        $user->setRoleValidity([User::ROLE_INSTRUCTOR => ['startsAt' => null, 'endsAt' => '2999-12-31']]);
        $this->em->flush();
        $successor = $this->memberUser('successor', [User::ROLE_TRAINING_MANAGER, User::ROLE_TREASURER]);
        $service = static::getContainer()->get(MembershipService::class);
        try {
            $service->changeStatus($user->getMember(), MembershipStatus::SUSPENDED, 'admin');
            self::fail('An inherited role must not count as an explicit successor.');
        } catch (\DomainException $e) {
            self::assertStringContainsString(User::ROLE_INSTRUCTOR, $e->getMessage());
        }
        self::assertSame(MembershipStatus::ACTIVE, $user->getMember()->getMembershipStatus());
        $successor->addRole(User::ROLE_INSTRUCTOR);
        $successor->setRoleValidity([User::ROLE_INSTRUCTOR => ['startsAt' => '2999-01-01', 'endsAt' => null]]);
        $this->em->flush();
        try {
            $service->changeStatus($user->getMember(), MembershipStatus::SUSPENDED, 'admin');
            self::fail('A future role must not count as a successor.');
        } catch (\DomainException $e) {
            self::assertStringContainsString(User::ROLE_INSTRUCTOR, $e->getMessage());
        }
        $successor->setRoleValidity([User::ROLE_INSTRUCTOR => ['startsAt' => null, 'endsAt' => '2000-01-01']]);
        $this->em->flush();
        try {
            $service->changeStatus($user->getMember(), MembershipStatus::SUSPENDED, 'admin');
            self::fail('An expired role must not count as a successor.');
        } catch (\DomainException $e) {
            self::assertStringContainsString(User::ROLE_INSTRUCTOR, $e->getMessage());
        }
        $successor->setRoleValidity([]);
        $this->em->flush();
        $service->changeStatus($user->getMember(), MembershipStatus::SUSPENDED, 'admin');
        self::assertSame([User::ROLE_SUPER_ADMIN], $user->getStoredRoles());
        self::assertSame([], $user->getRoleValidity());
        $service->changeStatus($user->getMember(), MembershipStatus::ACTIVE, 'admin');
        self::assertSame([User::ROLE_SUPER_ADMIN], $user->getStoredRoles());
    }

    public function testForeignAndInactiveMembersDoNotSatisfySuccession(): void
    {
        $user = $this->memberUser('holder', [User::ROLE_EQUIPMENT_MANAGER]);
        $foreignClub = (new Club())->setName('Other club');
        $this->em->persist($foreignClub);
        $this->memberUser('foreign-successor', [User::ROLE_EQUIPMENT_MANAGER], $foreignClub);
        $inactive = $this->memberUser('inactive-successor', [User::ROLE_EQUIPMENT_MANAGER]);
        $inactive->getMember()->setMembershipStatus(MembershipStatus::SUSPENDED);
        $this->em->flush();
        $service = static::getContainer()->get(MembershipService::class);
        try {
            $service->changeStatus($user->getMember(), MembershipStatus::PASSIVE, 'admin');
            self::fail('Foreign and inactive accounts must not satisfy succession.');
        } catch (\DomainException $e) {
            self::assertStringContainsString(User::ROLE_EQUIPMENT_MANAGER, $e->getMessage());
        }
        self::assertSame(MembershipStatus::ACTIVE, $user->getMember()->getMembershipStatus());
        self::assertContains(User::ROLE_EQUIPMENT_MANAGER, $user->getStoredRoles());
    }

    public function testFunctionSuccessionRequiresSameFunctionAndRevocationIsPermanent(): void
    {
        $holder = $this->memberUser('function-model-holder');
        $candidate = $this->memberUser('function-model-candidate');
        $required = new ClubFunction($this->club, 'Ausbildung');
        $required->setSuccessorRequired(true);
        $required->setPermissions([User::ROLE_INSTRUCTOR]);
        $different = new ClubFunction($this->club, 'Andere Ausbildung');
        $different->setPermissions([User::ROLE_INSTRUCTOR]);
        $optional = new ClubFunction($this->club, 'Optional');
        foreach ([$required, $different, $optional,
            new ClubFunctionAssignment($required, $holder),
            new ClubFunctionAssignment($optional, $holder),
            new ClubFunctionAssignment($different, $candidate)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $service = static::getContainer()->get(MembershipService::class);
        try {
            $service->changeStatus($holder->getMember(), MembershipStatus::SUSPENDED, 'admin');
            self::fail('The same permission in another function is not a successor.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Ausbildung', $exception->getMessage());
        }
        $successor = new ClubFunctionAssignment($required, $candidate);
        $successor->setValidity(new \DateTimeImmutable('2999-01-01'), null);
        $this->em->persist($successor);
        $this->em->flush();
        try {
            $service->changeStatus($holder->getMember(), MembershipStatus::SUSPENDED, 'admin');
            self::fail('A future assignment is not a successor.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Ausbildung', $exception->getMessage());
        }
        $successor->setValidity(null, null);
        $this->em->flush();
        $service->changeStatus($holder->getMember(), MembershipStatus::SUSPENDED, 'admin');
        self::assertSame(0, $this->em->getRepository(ClubFunctionAssignment::class)->count(['user' => $holder]));
        self::assertSame(2, $this->em->getRepository(ClubFunctionAssignment::class)->count(['user' => $candidate]));
        $service->changeStatus($holder->getMember(), MembershipStatus::ACTIVE, 'admin');
        self::assertSame(0, $this->em->getRepository(ClubFunctionAssignment::class)->count(['user' => $holder]));
    }

    public function testFunctionVacancyDoesNotDelayAutomaticTermination(): void
    {
        $policy = $this->policy();
        $policy->setCancellationCutoff('09-30');
        $policy->setMembershipYearEnd('12-31');
        $board = $this->memberUser('function-model-board');
        $boardFunction = new ClubFunction($this->club, 'Vorstand');
        $boardFunction->setPermissions([User::ROLE_BOARD]);
        $this->em->persist($boardFunction);
        $this->em->persist(new ClubFunctionAssignment($boardFunction, $board));
        $holder = $this->memberUser('function-model-departing');
        $function = new ClubFunction($this->club, 'Kursleitung');
        $function->setSuccessorRequired(true);
        $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $holder));
        $this->em->flush();
        static::getContainer()->get(MembershipService::class)->requestTermination(
            $holder->getMember(), 'member', new \DateTimeImmutable('2026-09-30'),
        );
        $message = $this->em->getRepository(MembershipMessage::class)->findOneBy([
            'recipient' => 'function-model-board@example.invalid', 'subject' => 'Vereinsfunktionen: Nachfolge prüfen',
        ]);
        self::assertNotNull($message);
        self::assertStringContainsString('Kursleitung', $message->getBody());
        self::assertSame(1, static::getContainer()->get(MembershipAutomation::class)->run(new \DateTimeImmutable('2027-01-01')));
        self::assertSame(MembershipStatus::FORMER, $holder->getMember()->getMembershipStatus());
        self::assertSame(0, $this->em->getRepository(ClubFunctionAssignment::class)->count(['user' => $holder]));
        $event = $this->em->getRepository(MembershipEvent::class)->findOneBy(['kind' => 'role_vacancy']);
        self::assertStringContainsString('Kursleitung', $event->getDescription());
    }

    public function testLongFunctionListsPreserveEveryVacancyInBoundedEvents(): void
    {
        $policy = $this->policy();
        $policy->setCancellationCutoff('09-30');
        $policy->setMembershipYearEnd('12-31');
        $holder = $this->memberUser('many-functions');
        $names = [];
        for ($i = 0; $i < 4; ++$i) {
            $names[] = 'Funktion '.$i.' '.str_repeat('x', 100);
            $function = new ClubFunction($this->club, $names[$i]);
            $function->setSuccessorRequired(true);
            $this->em->persist($function);
            $this->em->persist(new ClubFunctionAssignment($function, $holder));
        }
        $this->em->flush();
        static::getContainer()->get(MembershipService::class)->requestTermination(
            $holder->getMember(), 'member', new \DateTimeImmutable('2026-09-30'),
        );
        self::assertSame(1, static::getContainer()->get(MembershipAutomation::class)->run(new \DateTimeImmutable('2027-01-01')));
        foreach (['role_continuity', 'role_vacancy'] as $kind) {
            $events = $this->em->getRepository(MembershipEvent::class)->findBy(['member' => $holder->getMember(), 'kind' => $kind]);
            $descriptions = [];
            foreach ($events as $event) {
                self::assertLessThanOrEqual(1000, mb_strlen($event->getDescription()));
                $descriptions[] = $event->getDescription();
            }
            foreach ($names as $name) {
                self::assertStringContainsString($name, implode("\n", $descriptions));
            }
        }
    }

    public function testSuperAdminEmergencyAccountNeedsNoSuccessor(): void
    {
        $user = $this->memberUser('emergency', [User::ROLE_SUPER_ADMIN]);
        $service = static::getContainer()->get(MembershipService::class);
        $service->changeStatus($user->getMember(), MembershipStatus::PASSIVE, 'admin');
        self::assertSame([User::ROLE_SUPER_ADMIN], $user->getStoredRoles());
        self::assertSame(MembershipStatus::PASSIVE, $user->getMember()->getMembershipStatus());
    }

    public function testTerminationNotifiesBoardAndRecordsVacancyWithoutDelayingDeparture(): void
    {
        $policy = $this->policy();
        $policy->setCancellationCutoff('09-30');
        $policy->setMembershipYearEnd('12-31');
        $this->em->flush();
        $board = $this->memberUser('board', [User::ROLE_BOARD]);
        $user = $this->memberUser('departing', [User::ROLE_COURSE_ADMIN]);
        $service = static::getContainer()->get(MembershipService::class);
        $service->requestTermination($user->getMember(), 'departing', new \DateTimeImmutable('2026-09-30'));
        $messages = $this->em->getRepository(MembershipMessage::class)->findBy(['recipient' => 'board@example.invalid', 'subject' => 'Vereinsfunktionen: Nachfolge prüfen']);
        self::assertCount(1, $messages);
        self::assertStringContainsString('Nachfolge offen: ROLE_COURSE_ADMIN', $messages[0]->getBody());
        $automation = static::getContainer()->get(MembershipAutomation::class);
        self::assertSame(0, $automation->run(new \DateTimeImmutable('2026-12-30')));
        self::assertSame(0, $automation->run(new \DateTimeImmutable('2026-12-30')));
        self::assertCount(2, $this->em->getRepository(MembershipMessage::class)->findBy(['recipient' => 'board@example.invalid', 'subject' => 'Vereinsfunktionen: Nachfolge prüfen']));
        self::assertSame(1, $automation->run(new \DateTimeImmutable('2027-01-01')));
        self::assertSame(MembershipStatus::FORMER, $user->getMember()->getMembershipStatus());
        self::assertNotContains(User::ROLE_COURSE_ADMIN, $user->getStoredRoles());
        self::assertSame(1, $this->em->getRepository(MembershipEvent::class)->count(['kind' => 'role_vacancy']));
        $this->client->loginUser($board);
        $crawler = $this->client->request('GET', '/admin/membership/club/'.$this->club->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Nachfolge beim Austritt', $crawler->filter('[aria-label="Nachfolgehinweise"]')->text());
        self::assertStringContainsString(User::ROLE_COURSE_ADMIN, $crawler->filter('[aria-label="Nachfolgehinweise"]')->text());
    }

    public function testMissingBoardContactIsPersistentlyReportedWithoutBlockingTermination(): void
    {
        $policy = $this->policy();
        $policy->setCancellationCutoff('09-30');
        $policy->setMembershipYearEnd('12-31');
        $this->em->flush();
        $user = $this->memberUser('no-board-contact', [User::ROLE_INSTRUCTOR]);
        $service = static::getContainer()->get(MembershipService::class);
        $service->requestTermination($user->getMember(), 'member', new \DateTimeImmutable('2026-09-30'));
        $event = $this->em->getRepository(MembershipEvent::class)->findOneBy(['kind' => 'role_continuity']);
        self::assertStringContainsString('Kein zustellbarer aktiver Vorstand', $event->getDescription());
        static::getContainer()->get(MembershipAutomation::class)->run(new \DateTimeImmutable('2027-01-01'));
        self::assertSame(MembershipStatus::FORMER, $user->getMember()->getMembershipStatus());
        $event = $this->em->getRepository(MembershipEvent::class)->findOneBy(['kind' => 'role_vacancy']);
        self::assertStringContainsString('Kein zustellbarer aktiver Vorstand', $event->getDescription());
        self::assertNotContains(User::ROLE_INSTRUCTOR, $user->getStoredRoles());
    }

    public function testInvalidSuccessorValidityDoesNotDelayAutomaticTermination(): void
    {
        $policy = $this->policy();
        $policy->setCancellationCutoff('09-30');
        $policy->setMembershipYearEnd('12-31');
        $this->em->flush();
        $this->memberUser('valid-board', [User::ROLE_BOARD]);
        $user = $this->memberUser('invalid-validity-departing', [User::ROLE_INSTRUCTOR]);
        $candidate = $this->memberUser('invalid-successor', [User::ROLE_INSTRUCTOR]);
        $this->em->getConnection()->executeStatement('UPDATE `user` SET role_validity = ? WHERE id = ?', [
            '{"ROLE_INSTRUCTOR":{"startsAt":"invalid","endsAt":null}}', $candidate->getId(),
        ]);
        static::getContainer()->get(MembershipService::class)->requestTermination($user->getMember(), 'member', new \DateTimeImmutable('2026-09-30'));
        self::assertSame(1, static::getContainer()->get(MembershipAutomation::class)->run(new \DateTimeImmutable('2027-01-01')));
        self::assertSame(MembershipStatus::FORMER, $user->getMember()->getMembershipStatus());
        self::assertNotContains(User::ROLE_INSTRUCTOR, $user->getStoredRoles());
        $event = $this->em->getRepository(MembershipEvent::class)->findOneBy(['kind' => 'role_vacancy']);
        self::assertStringContainsString(User::ROLE_INSTRUCTOR, $event->getDescription());
    }

    public function testMedicalAndMissingDocumentRemindersAreDeduplicated(): void
    {
        $member = $this->memberUser('medical')->getMember();
        $policy = $this->policy();
        $policy->setRequiredDocuments(['medical']);
        $qualification = (new Qualification())->setName('Medical fitness')->setType(QualificationType::MEDICAL_FITNESS);
        $proof = (new MemberQualification())->setMember($member)->setQualification($qualification)
            ->setVerified(true)->setValidUntil(new \DateTime('2026-11-23'));
        $this->em->persist($qualification);
        $this->em->persist($proof);
        $this->em->flush();
        $automation = static::getContainer()->get(MembershipAutomation::class);
        $automation->run(new \DateTimeImmutable('2026-10-24'));
        self::assertSame(2, $this->em->getRepository(MembershipMessage::class)->count([]));
        $automation->run(new \DateTimeImmutable('2026-10-24'));
        self::assertSame(2, $this->em->getRepository(MembershipMessage::class)->count([]));
    }

    public function testSepaEncryptsIbanAndRequiresOwnProofAndConfiguredKey(): void
    {
        $member = $this->memberUser('sepa')->getMember();
        $policy = $this->policy();
        $policy->setCreditorIdentifier('DE98ZZZ09999999999');
        $temporary = tempnam(sys_get_temp_dir(), 'dicoma-sepa-test-');
        self::assertIsString($temporary);
        self::assertNotFalse(file_put_contents($temporary, "%PDF-1.4\n%%EOF\n"));
        $storage = static::getContainer()->get(PrivateMemberDocumentStorage::class);
        [$name, $mime, $size] = $storage->store(new UploadedFile($temporary, 'mandate.pdf', 'application/pdf', null, true));
        $proof = new MemberDocument($member, $name, 'mandate.pdf', $mime, $size);
        $this->em->persist($proof);
        $this->em->flush();
        $_ENV['DICOMA_MEMBERSHIP_BANK_KEY'] = $_SERVER['DICOMA_MEMBERSHIP_BANK_KEY'] = base64_encode(random_bytes(32));
        $finance = static::getContainer()->get(MembershipFinanceService::class);
        try {
            $finance->createMandate($member, 'TEST-001', 'Account Holder', 'DE89370400440532013000', new \DateTimeImmutable('2026-01-01'), $proof, 'admin');
            $mandate = $this->em->getRepository(SepaMandate::class)->findOneBy(['member' => $member]);
            self::assertInstanceOf(SepaMandate::class, $mandate);
            self::assertStringNotContainsString('DE89370400440532013000', $mandate->getEncryptedIban());
            self::assertSame('DE89370400440532013000', $finance->decryptIban($mandate));
            self::assertSame('**** 3000', $mandate->getMaskedIban());
            $mandate->revoke(new \DateTimeImmutable('2026-10-24'));
            self::assertNotNull($mandate->getRevokedAt());
            unset($_ENV['DICOMA_MEMBERSHIP_BANK_KEY'], $_SERVER['DICOMA_MEMBERSHIP_BANK_KEY']);
            putenv('DICOMA_MEMBERSHIP_BANK_KEY');
            $this->expectException(\DomainException::class);
            $finance->createMandate($member, 'TEST-002', 'Account Holder', 'DE89370400440532013000', new \DateTimeImmutable('2026-01-01'), $proof, 'admin');
        } finally {
            self::assertTrue(unlink($storage->path($name)));
        }
    }

    public function testSepaMandateCanUploadItsProofDirectlyFromTheMandateForm(): void
    {
        $admin = $this->memberUser('sepa-admin', [User::ROLE_ADMIN]);
        $member = $this->memberUser('sepa-upload')->getMember();
        $policy = $this->policy();
        $policy->setCreditorIdentifier('DE98ZZZ09999999999');
        $this->em->flush();
        $_ENV['DICOMA_MEMBERSHIP_BANK_KEY'] = $_SERVER['DICOMA_MEMBERSHIP_BANK_KEY'] = base64_encode(random_bytes(32));

        $temporary = tempnam(sys_get_temp_dir(), 'dicoma-sepa-upload-');
        self::assertIsString($temporary);
        self::assertNotFalse(file_put_contents($temporary, "%PDF-1.4\nSynthetic signed mandate\n%%EOF\n"));
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/membership/member/'.$member->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="sepa_mandate"]')->form();
        $form['sepa_mandate[proofUpload]']->upload($temporary);
        $this->client->submit($form, [
            'sepa_mandate[reference]' => 'MANDATE-UPLOAD-1',
            'sepa_mandate[holder]' => 'SEPA Upload Member',
            'sepa_mandate[iban]' => 'DE89370400440532013000',
            'sepa_mandate[bic]' => 'COBADEFFXXX',
            'sepa_mandate[signed]' => '2026-01-01',
            'sepa_mandate[proof]' => '',
        ]);

        self::assertResponseRedirects('/admin/membership/member/'.$member->getId());
        $mandate = $this->em->getRepository(SepaMandate::class)->findOneBy(['member' => $member]);
        self::assertInstanceOf(SepaMandate::class, $mandate);
        self::assertSame('consent', $mandate->getDocument()->getKind());
        self::assertSame(basename($temporary), $mandate->getDocument()->getOriginalName());
        self::assertFileExists(static::getContainer()->get(PrivateMemberDocumentStorage::class)->path($mandate->getDocument()->getStorageName()));
    }

    public function testRealContributionAndPaymentFormsUseExactCents(): void
    {
        $admin = $this->memberUser('finance-admin', ['ROLE_ADMIN']);
        $memberId = $admin->getMember()->getId();
        $clubPath = '/admin/settings/contributions';
        $memberPath = '/admin/membership/member/' . $memberId;
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', $clubPath);
        $this->client->submit($crawler->filter('form[name="contribution_class"]')->form(), [
            'contribution_class[name]' => 'Standard', 'contribution_class[annualCents]' => '123.45',
        ]);
        self::assertResponseRedirects($clubPath);
        $class = $this->em->getRepository(ContributionClass::class)->findOneBy(['name' => 'Standard']);
        self::assertInstanceOf(ContributionClass::class, $class);
        self::assertSame(12345, $class->getAnnualCents());
        $crawler = $this->client->request('GET', $memberPath);
        $this->client->submit($crawler->filter('form[name="billing_assignment"]')->form(), [
            'billing_assignment[class]' => (string) $class->getId(), 'billing_assignment[discount]' => '3.45',
            'billing_assignment[reason]' => 'Beschluss',
        ]);
        self::assertResponseRedirects($memberPath);
        $crawler = $this->client->request('GET', $memberPath);
        $this->client->submit($crawler->filter('form[name="annual_charge"]')->form(), ['annual_charge[year]' => '2026', 'annual_charge[due]' => '2026-12-01']);
        self::assertResponseRedirects($memberPath);
        $charge = $this->em->getRepository(MembershipCharge::class)->findOneBy(['member' => $memberId]);
        self::assertInstanceOf(MembershipCharge::class, $charge);
        self::assertSame(12000, $charge->getAmountCents());
        $crawler = $this->client->request('GET', '/admin/membership/charge/' . $charge->getId() . '/payment');
        $this->assertBackendPage();
        $this->client->submit($crawler->filter('form[name="membership_payment"]')->form(), [
            'membership_payment[amount]' => '20.01', 'membership_payment[reference]' => 'Bank-Test',
        ]);
        self::assertResponseRedirects($memberPath);
        $this->em->clear();
        self::assertSame(9999, $this->em->find(MembershipCharge::class, $charge->getId())->getOutstandingCents());
    }

    public function testDailyCommandDoesNotSendWithoutExplicitOptInAndReportsMissingSender(): void
    {
        $service = static::getContainer()->get(MembershipService::class);
        $service->queue('mail-test', 'recipient@example.invalid', 'Test', 'Test body');
        $this->em->flush();
        $tester = new \Symfony\Component\Console\Tester\CommandTester(static::getContainer()->get(\App\Command\MembershipDailyCommand::class));
        self::assertSame(0, $tester->execute([]));
        self::assertSame(1, $this->em->getRepository(MembershipMessage::class)->count(['state' => 'pending']));
        unset($_ENV['MEMBERSHIP_MAIL_FROM'], $_SERVER['MEMBERSHIP_MAIL_FROM']);
        putenv('MEMBERSHIP_MAIL_FROM');
        self::assertSame(1, $tester->execute(['--send' => true]));
        self::assertStringContainsString('MEMBERSHIP_MAIL_FROM', $tester->getDisplay());
        $_ENV['MEMBERSHIP_MAIL_FROM'] = $_SERVER['MEMBERSHIP_MAIL_FROM'] = 'noreply@example.invalid';
        self::assertSame(0, $tester->execute(['--send' => true]));
        self::assertSame(1, $this->em->getRepository(MembershipMessage::class)->count(['state' => 'sent']));
        self::assertSame(0, $tester->execute(['--send' => true]));
        self::assertSame(1, $this->em->getRepository(MembershipMessage::class)->count(['state' => 'sent']));
    }

    public function testPublicApplicationApprovalUsesRealCsrfAndManualReviewForm(): void
    {
        $this->policy();
        $admin = $this->memberUser('review-admin', ['ROLE_ADMIN']);
        $application = $this->application();
        static::getContainer()->get(MembershipService::class)->submit($application);
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/membership/application/' . $application->getId());
        $this->assertBackendPage();
        self::assertCount(0, $crawler->filter('select[name="membership_decision[person]"]'), 'A club admin must not receive a global person selector.');
        $this->client->submit($crawler->filter('form[name="membership_decision"]')->form(), [
            'membership_decision[decision]' => 'approve',
            'membership_decision[note]' => 'Identität und Antrag manuell anhand der Unterlagen geprüft.',
            'membership_decision[confirmed]' => '1',
        ]);
        self::assertResponseRedirects('/admin/membership/club/' . $this->club->getId());
        $this->em->clear();
        $stored = $this->em->find(MembershipApplication::class, $application->getId());
        self::assertSame('approved', $stored->getStatus());
        self::assertSame($this->club->getId(), $stored->getMember()->getClub()->getId());
        self::assertSame('00123', $stored->getMember()->getPerson()->getPostalCode());
        self::assertSame(2, $this->em->getRepository(Member::class)->count([]));
    }

    public function testSharedContactDoesNotAutomaticallyMergeOrDuplicateIdentity(): void
    {
        $this->policy();
        $reviewer = $this->memberUser('household-reviewer', [User::ROLE_ADMIN]);
        $person = (new Person())->setFirstname('Existing')->setLastname('Household')->setEmail('guest@example.invalid');
        $this->em->persist($person);
        $application = $this->application();
        $service = static::getContainer()->get(MembershipService::class);
        $service->submit($application);
        self::assertTrue($service->review($application, $reviewer, 'Identität geprüft.'));
        try {
            $service->approve($application, null, 'admin', 'Identity reviewed');
            self::fail('A shared contact requires an explicit identity decision.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('gemeinsam', $exception->getMessage());
        }
        self::assertSame('ready', $application->getStatus());
        self::assertSame(2, $this->em->getRepository(Person::class)->count([]));
        $member = $service->approve($application, null, 'superadmin', 'Andere Person im selben Haushalt anhand Ausweis bestätigt.', true);
        self::assertNotSame($person->getId(), $member->getPerson()->getId());
        self::assertSame(3, $this->em->getRepository(Person::class)->count([]));
    }

    public function testConfiguredQuorumOnboardsMembershipContributionAndChargeWithFinalApproval(): void
    {
        $policy = $this->policy();
        $policy->setRequiredApprovalCount(2);
        $policy->setApprovalRole(User::ROLE_BOARD);
        $class = new ContributionClass($this->club);
        $class->setName('Onboarding Standard');
        $class->setAnnualCents(12000);
        $this->em->persist($class);
        $this->em->flush();
        $policy->setOnboardingContributionClass($class);
        $policy->setOnboardingIssueAnnualCharge(true);
        $policy->setOnboardingChargeDue('12-15');
        $first = $this->memberUser('reviewer-one', [User::ROLE_BOARD]);
        $second = $this->memberUser('reviewer-two', [User::ROLE_BOARD]);
        $application = $this->application();
        static::getContainer()->get(MembershipService::class)->submit($application);
        $this->em->flush();

        $this->client->loginUser($first);
        $crawler = $this->client->request('GET', '/admin/membership/application/'.$application->getId());
        $this->client->submit($crawler->filter('form[name="membership_decision"]')->form(), [
            'membership_decision[decision]' => 'approve',
            'membership_decision[note]' => 'Identität und Antrag geprüft.',
            'membership_decision[confirmed]' => '1',
        ]);
        self::assertSame(1, $this->em->getRepository(MembershipApplicationApproval::class)->count(['application' => $application]));
        self::assertSame('pending', $this->em->find(MembershipApplication::class, $application->getId())->getStatus());
        self::assertNull($this->em->find(MembershipApplication::class, $application->getId())->getMember());

        $this->client->loginUser($second);
        $crawler = $this->client->request('GET', '/admin/membership/application/'.$application->getId());
        $this->client->submit($crawler->filter('form[name="membership_decision"]')->form(), [
            'membership_decision[decision]' => 'approve',
            'membership_decision[note]' => 'Unterlagen und Quorum bestätigt.',
            'membership_decision[confirmed]' => '1',
        ]);
        $this->em->clear();
        $stored = $this->em->find(MembershipApplication::class, $application->getId());
        self::assertSame('approved', $stored->getStatus());
        self::assertSame(2, $this->em->getRepository(MembershipApplicationApproval::class)->count(['application' => $stored]));
        self::assertNotNull($stored->getMember());
        self::assertSame('Onboarding Standard', $stored->getMember()->getContributionClass()->getName());
        $charge = $this->em->getRepository(MembershipCharge::class)->findOneBy(['member' => $stored->getMember()]);
        self::assertSame(12000, $charge->getAmountCents());
        self::assertSame('12-15', $charge->getDueAt()->format('m-d'));
    }

    public function testFunctionBoardAndTreasurerCanCompleteConfiguredQuorum(): void
    {
        $policy = $this->policy();
        $policy->setApprovalRole(User::ROLE_ADMIN);
        $policy->setRequiredApprovalCount(2);
        $board = $this->memberUser('function-board');
        $treasurer = $this->memberUser('function-treasurer');
        $nonBoard = $this->memberUser('function-non-board');
        $boardFunction = new ClubFunction($this->club, 'Vorstand');
        $boardFunction->setPermissions([User::ROLE_BOARD]);
        $boardFunction->setModulePermissions(['membership:read', 'membership:edit']);
        $treasurerFunction = new ClubFunction($this->club, 'Kassenwart');
        $treasurerFunction->setPermissions([User::ROLE_TREASURER]);
        $treasurerFunction->setModulePermissions(['membership:read', 'membership:edit']);
        foreach ([$boardFunction, $treasurerFunction, new ClubFunctionAssignment($boardFunction, $board),
            new ClubFunctionAssignment($boardFunction, $treasurer), new ClubFunctionAssignment($treasurerFunction, $treasurer),
            new ClubFunctionAssignment($treasurerFunction, $nonBoard)] as $entity) {
            $this->em->persist($entity);
        }
        $application = $this->application();
        static::getContainer()->get(MembershipService::class)->submit($application);
        $this->em->flush();
        $ids = [$board->getId(), $treasurer->getId(), $nonBoard->getId(), $application->getId()];
        $this->em->clear();

        $this->client->loginUser($this->em->find(User::class, $ids[2]));
        $crawler = $this->client->request('GET', '/admin/membership/application/'.$ids[3]);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form[name="membership_decision"]'));
        $this->client->request('POST', '/admin/membership/application/'.$ids[3], [
            'membership_decision' => ['decision' => 'reject', 'note' => 'Forged', 'confirmed' => '1'],
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('pending', $this->em->find(MembershipApplication::class, $ids[3])->getStatus());

        foreach (array_slice($ids, 0, 2) as $index => $userId) {
            $this->client->loginUser($this->em->find(User::class, $userId));
            $crawler = $this->client->request('GET', '/admin/membership/application/'.$ids[3]);
            self::assertResponseIsSuccessful();
            $this->client->submit($crawler->filter('form[name="membership_decision"]')->form(), [
                'membership_decision[decision]' => 'approve',
                'membership_decision[note]' => 'Identität und Unterlagen geprüft.',
                'membership_decision[confirmed]' => '1',
            ]);
            self::assertResponseRedirects();
            $this->em->clear();
            $stored = $this->em->find(MembershipApplication::class, $ids[3]);
            self::assertSame($index === 0 ? 'pending' : 'approved', $stored->getStatus());
            self::assertSame($index + 1, $this->em->getRepository(MembershipApplicationApproval::class)->count(['application' => $stored]));
        }
    }

    public function testFunctionBoardReadOnlyAndExpiredAssignmentsCannotDecide(): void
    {
        $policy = $this->policy();
        $policy->setApprovalRole(User::ROLE_BOARD);
        $reader = $this->memberUser('function-reader');
        $expired = $this->memberUser('function-expired');
        $readFunction = new ClubFunction($this->club, 'Nur Lesen');
        $readFunction->setModulePermissions(['membership:read']);
        $boardFunction = new ClubFunction($this->club, 'Vorstand');
        $boardFunction->setPermissions([User::ROLE_BOARD]);
        $expiredAssignment = new ClubFunctionAssignment($boardFunction, $expired);
        $expiredAssignment->setValidity(null, new \DateTimeImmutable('2000-01-01'));
        foreach ([$readFunction, $boardFunction, new ClubFunctionAssignment($readFunction, $reader),
            new ClubFunctionAssignment($readFunction, $expired), $expiredAssignment] as $entity) {
            $this->em->persist($entity);
        }
        $application = $this->application();
        static::getContainer()->get(MembershipService::class)->submit($application);
        $this->em->flush();
        $ids = [$reader->getId(), $expired->getId(), $application->getId()];
        $this->em->clear();

        foreach (array_slice($ids, 0, 2) as $userId) {
            $this->client->loginUser($this->em->find(User::class, $userId));
            $crawler = $this->client->request('GET', '/admin/membership/application/'.$ids[2]);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('form[name="membership_decision"]'));
            $this->client->request('POST', '/admin/membership/application/'.$ids[2], [
                'membership_decision' => ['decision' => 'approve', 'note' => 'Forged', 'confirmed' => '1'],
            ]);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame('pending', $this->em->find(MembershipApplication::class, $ids[2])->getStatus());
        self::assertSame(0, $this->em->getRepository(MembershipApplicationApproval::class)->count([]));
    }

    public function testFunctionApprovalRequiresExplicitPermissionAndKeepsQuorum(): void
    {
        $policy = $this->policy();
        $policy->setApprovalRole(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS);
        $policy->setRequiredApprovalCount(2);
        $first = $this->memberUser('approval-first');
        $second = $this->memberUser('approval-second');
        $admin = $this->memberUser('approval-admin', [User::ROLE_ADMIN]);
        $expired = $this->memberUser('approval-expired');
        $function = new ClubFunction($this->club, 'Aufnahmeteam');
        $function->setModulePermissions(['membership:read', 'membership:edit', 'membership_approval:edit']);
        $old = new ClubFunctionAssignment($function, $expired);
        $old->setValidity(null, new \DateTimeImmutable('2000-01-01'));
        $reader = new ClubFunction($this->club, 'Mitglieder lesen');
        $reader->setModulePermissions(['membership:read']);
        foreach ([$function, $reader, new ClubFunctionAssignment($function, $first),
            new ClubFunctionAssignment($function, $second), $old, new ClubFunctionAssignment($reader, $expired)] as $entity) {
            $this->em->persist($entity);
        }
        $application = $this->application();
        static::getContainer()->get(MembershipService::class)->submit($application);
        $this->em->flush();
        $ids = [$first->getId(), $second->getId(), $admin->getId(), $expired->getId(), $application->getId()];
        $this->em->clear();

        foreach (array_slice($ids, 2, 2) as $userId) {
            $this->client->loginUser($this->em->find(User::class, $userId));
            $crawler = $this->client->request('GET', '/admin/membership/application/'.$ids[4]);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('form[name="membership_decision"]'));
            $this->client->request('POST', '/admin/membership/application/'.$ids[4], [
                'membership_decision' => ['decision' => 'reject', 'note' => 'Forged', 'confirmed' => '1'],
            ]);
            self::assertResponseStatusCodeSame(403);
        }
        foreach (array_slice($ids, 0, 2) as $index => $userId) {
            $this->client->loginUser($this->em->find(User::class, $userId));
            $crawler = $this->client->request('GET', '/admin/membership/application/'.$ids[4]);
            self::assertResponseIsSuccessful();
            $this->client->submit($crawler->filter('form[name="membership_decision"]')->form(), [
                'membership_decision[decision]' => 'approve',
                'membership_decision[note]' => 'Identität und Unterlagen geprüft.',
                'membership_decision[confirmed]' => '1',
            ]);
            self::assertResponseRedirects();
            $this->em->clear();
            $stored = $this->em->find(MembershipApplication::class, $ids[4]);
            self::assertSame($index === 0 ? 'pending' : 'approved', $stored->getStatus());
            self::assertSame($index + 1, $this->em->getRepository(MembershipApplicationApproval::class)->count(['application' => $stored]));
        }
    }

    public function testFunctionApprovalPolicyCanBeConfigured(): void
    {
        $admin = $this->memberUser('approval-policy-admin', [User::ROLE_ADMIN]);
        $policy = $this->policy();
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/settings/membership');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="membership_policy"]')->form(), [
            'membership_policy[approvalRole]' => MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS,
        ]);
        self::assertResponseRedirects('/admin/settings/membership');
        $this->em->clear();
        self::assertSame(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS, $this->em->find(MembershipPolicy::class, $policy->getId())->getApprovalRole());
    }

    public function testFunctionApprovalSettingsAndThreeMemberQuorumWithoutTechnicalRoles(): void
    {
        $policy = $this->policy();
        $policy->setApprovalRole(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS);
        $function = new ClubFunction($this->club, 'Aufnahmeteam');
        $function->setModulePermissions(['membership:read', 'membership:edit', 'membership_approval:edit']);
        $this->em->persist($function);
        $reviewers = [];
        for ($i = 1; $i <= 3; ++$i) {
            $reviewer = $this->memberUser('three-reviewer-'.$i);
            $this->em->persist(new ClubFunctionAssignment($function, $reviewer));
            $reviewers[] = $reviewer->getId();
        }
        $this->em->flush();
        $this->client->loginUser($this->em->find(User::class, $reviewers[0]));
        $crawler = $this->client->request('GET', '/admin/settings/membership');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('aside.sidebar a[href*="routeName=admin_settings_membership"]');
        self::assertStringContainsString('Anzahl erforderlicher Bestätigungen', $crawler->text());
        self::assertCount(0, $crawler->filter('select[name="membership_policy[approvalRole]"]'));
        self::assertCount(0, $crawler->filter('input[name="membership_policy[creditorIdentifier]"]'));
        $this->client->submit($crawler->filter('form[name="membership_policy"]')->form(), [
            'membership_policy[requiredApprovalCount]' => '3',
        ]);
        self::assertResponseRedirects('/admin/settings/membership');
        $this->em->clear();
        $policy = $this->em->find(MembershipPolicy::class, $policy->getId());
        self::assertSame(3, $policy->getRequiredApprovalCount());
        self::assertSame(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS, $policy->getApprovalRole());
        $this->club = $policy->getClub();
        $application = $this->application();
        static::getContainer()->get(MembershipService::class)->submit($application);
        $applicationId = $application->getId();

        foreach ($reviewers as $index => $userId) {
            $this->client->loginUser($this->em->find(User::class, $userId));
            $crawler = $this->client->request('GET', '/admin/membership/application/'.$applicationId);
            self::assertResponseIsSuccessful();
            $this->client->submit($crawler->filter('form[name="membership_decision"]')->form(), [
                'membership_decision[decision]' => 'approve',
                'membership_decision[note]' => 'Identität und Unterlagen geprüft.',
                'membership_decision[confirmed]' => '1',
            ]);
            self::assertResponseRedirects();
            $this->em->clear();
            $stored = $this->em->find(MembershipApplication::class, $applicationId);
            self::assertSame($index === 2 ? 'approved' : 'pending', $stored->getStatus());
            self::assertSame($index + 1, $this->em->getRepository(MembershipApplicationApproval::class)->count(['application' => $stored]));
        }
    }

    public function testFunctionApprovalRequiresActiveMemberAndBothPermissions(): void
    {
        $policy = $this->policy();
        $policy->setApprovalRole(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS);
        $active = $this->memberUser('eligible-member');
        $inactive = $this->memberUser('inactive-member');
        $inactive->getMember()->setMembershipStatus(MembershipStatus::FORMER);
        $approvalOnly = $this->memberUser('approval-only');
        $superMember = $this->memberUser('super-member', [User::ROLE_SUPER_ADMIN]);
        $superGuest = (new User())->setUser('super-guest')->setEmail('super-guest@example.invalid')
            ->setPassword('not-used')->setRoles([User::ROLE_SUPER_ADMIN])->setIsVerified(true);
        $both = new ClubFunction($this->club, 'Entscheidung');
        $both->setModulePermissions(['membership:edit', 'membership_approval:edit']);
        $approval = new ClubFunction($this->club, 'Nur Freigabe');
        $approval->setModulePermissions(['membership_approval:edit']);
        foreach ([$superGuest, $both, $approval, new ClubFunctionAssignment($both, $active),
            new ClubFunctionAssignment($both, $inactive), new ClubFunctionAssignment($approval, $approvalOnly)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $service = static::getContainer()->get(MembershipService::class);
        self::assertTrue($service->canReview($policy, $active));
        self::assertFalse($service->canReview($policy, $inactive));
        self::assertFalse($service->canReview($policy, $approvalOnly));
        self::assertFalse($service->canReview($policy, $superGuest));
        self::assertTrue($service->canReview($policy, $superMember));
    }

    public function testFunctionApprovalSettingsRejectUnrelatedFieldsAndLegacyGroup(): void
    {
        $policy = $this->policy();
        $policy->setApprovalRole(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS);
        $editor = $this->memberUser('quorum-editor');
        $financeEditor = $this->memberUser('quorum-finance-editor');
        $admin = $this->memberUser('quorum-admin', [User::ROLE_ADMIN]);
        $function = new ClubFunction($this->club, 'Mitglieder bearbeiten');
        $function->setModulePermissions(['membership:edit']);
        $financeFunction = new ClubFunction($this->club, 'Mitglieder und Finanzen bearbeiten');
        $financeFunction->setModulePermissions(['membership:edit', 'finance:edit']);
        $this->em->persist($function);
        $this->em->persist($financeFunction);
        $this->em->persist(new ClubFunctionAssignment($function, $editor));
        $this->em->persist(new ClubFunctionAssignment($financeFunction, $financeEditor));
        $this->em->flush();

        $this->client->loginUser($editor);
        $crawler = $this->client->request('GET', '/admin/settings/membership');
        $values = $crawler->filter('form[name="membership_policy"]')->form()->getPhpValues();
        $values['membership_policy']['creditorIdentifier'] = 'FORGED';
        $this->client->request('POST', '/admin/settings/membership', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->em->getConnection()->fetchOne('SELECT creditor_identifier FROM membership_policy WHERE id = ?', [$policy->getId()]));

        $this->client->loginUser($financeEditor);
        $crawler = $this->client->request('GET', '/admin/settings/membership');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[name="membership_policy[creditorIdentifier]"]'));

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/settings/membership');
        self::assertCount(1, $crawler->filter('select[name="membership_policy[approvalRole]"] option'));
        $values = $crawler->filter('form[name="membership_policy"]')->form()->getPhpValues();
        $values['membership_policy']['approvalRole'] = User::ROLE_BOARD;
        $this->client->request('POST', '/admin/settings/membership', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS, $this->em->getConnection()->fetchOne('SELECT approval_role FROM membership_policy WHERE id = ?', [$policy->getId()]));
    }

    public function testFunctionApprovalLoweringQuorumImmediatelyOnboardsEligibleApplications(): void
    {
        [$policy, $first, $second] = $this->loweringQuorumReviewers();
        $class = new ContributionClass($this->club);
        $class->setName('Automatische Aufnahme');
        $class->setAnnualCents(12000);
        $this->em->persist($class);
        $policy->setOnboardingContributionClass($class);
        $policy->setOnboardingIssueAnnualCharge(true);
        $policy->setOnboardingChargeDue('12-15');
        $application = $this->application();
        $service = static::getContainer()->get(MembershipService::class);
        $service->submit($application);
        self::assertFalse($service->review($application, $first, 'Identität geprüft.'));
        self::assertFalse($service->review($application, $second, 'Unterlagen geprüft.'));
        $waiting = $this->application();
        $waiting->setEmail('waiting@example.invalid');
        $service->submit($waiting);
        self::assertFalse($service->review($waiting, $first, 'Identität geprüft.'));
        $id = $application->getId();
        $waitingId = $waiting->getId();
        $policyId = $policy->getId();

        $this->client->loginUser($first);
        $crawler = $this->client->request('GET', '/admin/settings/membership');
        $this->client->submit($crawler->filter('form[name="membership_policy"]')->form(), [
            'membership_policy[requiredApprovalCount]' => '2',
        ]);
        self::assertResponseRedirects('/admin/settings/membership');
        $this->em->clear();
        $stored = $this->em->find(MembershipApplication::class, $id);
        self::assertSame(2, $this->em->find(MembershipPolicy::class, $policyId)->getRequiredApprovalCount());
        self::assertSame('approved', $stored->getStatus());
        self::assertSame(2, $this->em->getRepository(MembershipApplicationApproval::class)->count(['application' => $stored]));
        self::assertSame('Automatische Aufnahme', $stored->getMember()->getContributionClass()->getName());
        $charge = $this->em->getRepository(MembershipCharge::class)->findOneBy(['member' => $stored->getMember()]);
        self::assertSame(12000, $charge->getAmountCents());
        self::assertNotNull($this->em->getRepository(MembershipMessage::class)->findOneBy(['messageKey' => 'application-onboarded:'.$id]));
        self::assertSame('pending', $this->em->find(MembershipApplication::class, $waitingId)->getStatus());
    }

    public function testFunctionApprovalLoweringQuorumRollsBackAllApplicationsOnIdentityConflict(): void
    {
        [$policy, $first, $second] = $this->loweringQuorumReviewers();
        $existing = (new Person())->setFirstname('Existing')->setLastname('Person')->setEmail('conflict@example.invalid');
        $this->em->persist($existing);
        $service = static::getContainer()->get(MembershipService::class);
        $applications = [$this->application(), $this->application()];
        $applications[0]->setEmail('unique@example.invalid');
        $applications[1]->setEmail('conflict@example.invalid');
        foreach ($applications as $application) {
            $service->submit($application);
            self::assertFalse($service->review($application, $first, 'Identität geprüft.'));
            self::assertFalse($service->review($application, $second, 'Unterlagen geprüft.'));
        }
        $ids = array_map(static fn (MembershipApplication $application): int => $application->getId(), $applications);
        $policyId = $policy->getId();

        $this->client->loginUser($first);
        $crawler = $this->client->request('GET', '/admin/settings/membership');
        $this->client->submit($crawler->filter('form[name="membership_policy"]')->form(), [
            'membership_policy[requiredApprovalCount]' => '2',
        ]);
        self::assertResponseRedirects('/admin/settings/membership');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'Die Änderung wurde nicht gespeichert');
        $this->em->clear();
        self::assertSame(3, $this->em->find(MembershipPolicy::class, $policyId)->getRequiredApprovalCount());
        foreach ($ids as $id) {
            $stored = $this->em->find(MembershipApplication::class, $id);
            self::assertSame('pending', $stored->getStatus());
            self::assertNull($stored->getMember());
            self::assertSame(2, $this->em->getRepository(MembershipApplicationApproval::class)->count(['application' => $stored]));
            self::assertNull($this->em->getRepository(MembershipMessage::class)->findOneBy(['messageKey' => 'application-onboarded:'.$id]));
        }
        self::assertSame(2, $this->em->getRepository(Member::class)->count([]));
    }

    public function testApprovalCannotBypassStoredQuorum(): void
    {
        $this->policy();
        $reviewer = $this->memberUser('quorum-guard', [User::ROLE_ADMIN]);
        $application = $this->application();
        $service = static::getContainer()->get(MembershipService::class);
        $service->submit($application);
        foreach ([
            fn () => $service->approve($application, null, 'admin', 'Identität geprüft.'),
            fn () => $application->onboard($reviewer->getMember(), 'admin'),
            fn () => $application->decide($reviewer->getMember(), 'admin', 'Identität geprüft.'),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('Die Aufnahme ohne Quorum muss abgelehnt werden.');
            } catch (\DomainException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
        $application->markReady('admin', 'Unberechtigt freigegeben');
        $this->em->flush();
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Anzahl an Bestätigungen');
        $service->approve($application, null, 'admin', 'Identität geprüft.');
    }

    public function testApprovalPreservesLongReviewNoteWithinDecisionFieldLimit(): void
    {
        $this->policy();
        $reviewer = $this->memberUser('long-review-note', [User::ROLE_ADMIN]);
        $application = $this->application();
        $service = static::getContainer()->get(MembershipService::class);
        $service->submit($application);
        $note = str_repeat('ä', 1000);
        self::assertTrue($service->review($application, $reviewer, $note));
        $service->approve($application, null, $reviewer->getUserIdentifier(), $note);
        self::assertSame(1000, mb_strlen($application->getDecisionNote()));
        self::assertStringEndsWith('Onboarding ausgeführt.', $application->getDecisionNote());
        self::assertSame($note, $this->em->getRepository(MembershipApplicationApproval::class)->findOneBy(['application' => $application])->getNote());
    }

    public function testFunctionApprovalDoesNotCountSameMemberTwice(): void
    {
        $policy = $this->policy();
        $policy->setApprovalRole(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS);
        $policy->setRequiredApprovalCount(2);
        $reviewer = $this->memberUser('duplicate-reviewer');
        $function = new ClubFunction($this->club, 'Aufnahme');
        $function->setModulePermissions(['membership:read', 'membership:edit', 'membership_approval:edit']);
        $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $reviewer));
        $application = $this->application();
        static::getContainer()->get(MembershipService::class)->submit($application);
        $this->client->loginUser($reviewer);
        for ($i = 0; $i < 2; ++$i) {
            $crawler = $this->client->request('GET', '/admin/membership/application/'.$application->getId());
            $this->client->submit($crawler->filter('form[name="membership_decision"]')->form(), [
                'membership_decision[decision]' => 'approve',
                'membership_decision[note]' => 'Identität geprüft.',
                'membership_decision[confirmed]' => '1',
            ]);
            self::assertResponseRedirects();
        }
        $connection = $this->em->getConnection();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM membership_application_approval WHERE application_id = ?', [$application->getId()]));
        self::assertSame('pending', $connection->fetchOne('SELECT status FROM membership_application WHERE id = ?', [$application->getId()]));
    }

    public function testFunctionApprovalRechecksMembershipAfterItChanges(): void
    {
        $policy = $this->policy();
        $policy->setApprovalRole(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS);
        $reviewer = $this->memberUser('changed-reviewer');
        $function = new ClubFunction($this->club, 'Aufnahmeteam');
        $function->setModulePermissions(['membership:edit', 'membership_approval:edit']);
        $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $reviewer));
        $application = $this->application();
        $service = static::getContainer()->get(MembershipService::class);
        $service->submit($application);
        self::assertTrue($service->canReview($policy, $reviewer));
        $this->em->getConnection()->executeStatement(
            'UPDATE member SET membership_status = ? WHERE id = ?',
            [MembershipStatus::FORMER->value, $reviewer->getMember()->getId()],
        );
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Freigabegruppe');
        $service->review($application, $reviewer, 'Identität geprüft.');
    }

    public function testFunctionApprovalRechecksRevokedPermission(): void
    {
        $policy = $this->policy();
        $policy->setApprovalRole(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS);
        $reviewer = $this->memberUser('revoked-reviewer');
        $function = new ClubFunction($this->club, 'Aufnahmeteam');
        $function->setModulePermissions(['membership:edit', 'membership_approval:edit']);
        $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $reviewer));
        $application = $this->application();
        $service = static::getContainer()->get(MembershipService::class);
        $service->submit($application);
        self::assertTrue($service->canReview($policy, $reviewer));
        $this->em->getConnection()->executeStatement(
            'UPDATE club_function SET module_permissions = ? WHERE id = ?',
            [json_encode(['membership:edit'], JSON_THROW_ON_ERROR), $function->getId()],
        );
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Freigabegruppe');
        $service->review($application, $reviewer, 'Identität geprüft.');
    }

    public function testFunctionApprovalRechecksRemovedLegacyAssignment(): void
    {
        $policy = $this->policy();
        $policy->setApprovalRole(User::ROLE_BOARD);
        $reviewer = $this->memberUser('removed-reviewer');
        $function = new ClubFunction($this->club, 'Vorstand');
        $function->setPermissions([User::ROLE_BOARD]);
        $function->setModulePermissions(['membership:edit']);
        $assignment = new ClubFunctionAssignment($function, $reviewer);
        $this->em->persist($function);
        $this->em->persist($assignment);
        $application = $this->application();
        $service = static::getContainer()->get(MembershipService::class);
        $service->submit($application);
        self::assertTrue($service->canReview($policy, $reviewer));
        $this->em->getConnection()->executeStatement('DELETE FROM club_function_assignment WHERE id = ?', [$assignment->getId()]);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Freigabegruppe');
        $service->review($application, $reviewer, 'Identität geprüft.');
    }

    public function testFinanceRejectsForeignClubAssignmentsAndCircularFamilyPayers(): void
    {
        $member = $this->memberUser('boundary')->getMember();
        $foreignClub = (new Club())->setName('Foreign finance club');
        $this->em->persist($foreignClub);
        $foreignPayer = $this->memberUser('foreign-payer', [], $foreignClub)->getMember();
        $foreignClass = new ContributionClass($foreignClub);
        $foreignClass->setName('Foreign family');
        $foreignClass->setAnnualCents(10000);
        $foreignClass->setFamily(true);
        $this->em->persist($foreignClass);
        $this->em->flush();
        $finance = static::getContainer()->get(MembershipFinanceService::class);
        $finance->assign($foreignPayer, $foreignClass, null, 0, null, 'admin');
        foreach ([[$foreignClass, null], [null, $foreignPayer], [null, $member]] as [$class, $payer]) {
            try {
                $finance->assign($member, $class, $payer, 0, null, 'admin');
                self::fail('Foreign or circular assignment must fail.');
            } catch (\DomainException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
        self::assertNull($member->getContributionClass());
        self::assertNull($member->getFamilyPayer());
    }

    public function testDepartedFamilyPayerQueuesAdministrativeReassignmentWarning(): void
    {
        $this->policy();
        $payer = $this->memberUser('departed-payer')->getMember();
        $child = $this->memberUser('remaining-family')->getMember();
        $class = new ContributionClass($this->club);
        $class->setName('Family exit');
        $class->setAnnualCents(10000);
        $class->setFamily(true);
        $this->em->persist($class);
        $this->em->flush();
        $finance = static::getContainer()->get(MembershipFinanceService::class);
        $finance->assign($payer, $class, null, 0, null, 'admin');
        $finance->assign($child, null, $payer, 0, null, 'admin');
        $payer->setTerminationDate(new \DateTimeImmutable('2026-12-31'));
        $this->em->flush();
        $automation = static::getContainer()->get(MembershipAutomation::class);
        self::assertSame(1, $automation->run(new \DateTimeImmutable('2027-01-01')));
        self::assertSame(1, $this->em->getRepository(MembershipMessage::class)->count(['subject' => 'Familienbeitrag neu zuordnen']));
        $automation->run(new \DateTimeImmutable('2027-01-02'));
        self::assertSame(1, $this->em->getRepository(MembershipMessage::class)->count(['subject' => 'Familienbeitrag neu zuordnen']));
        self::assertSame(0, $this->em->getRepository(MembershipCharge::class)->count([]));
    }

    public function testContributionClassCanBeEditedAndDeactivatedWithoutRewritingCharges(): void
    {
        $admin = $this->memberUser('class-admin', ['ROLE_ADMIN']);
        $class = new ContributionClass($this->club);
        $class->setName('Initial rate');
        $class->setAnnualCents(10000);
        $this->em->persist($class);
        $this->em->flush();
        $finance = static::getContainer()->get(MembershipFinanceService::class);
        $finance->assign($admin->getMember(), $class, null, 0, null, 'admin');
        $charge = $finance->annual($admin->getMember(), 2026, new \DateTimeImmutable('2026-12-01'), 'admin');
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/settings/contributions');
        self::assertResponseIsSuccessful();
        $formName = 'contribution_class_' . $class->getId();
        $form = $crawler->filter('form[name="'.$formName.'"]')->form();
        $form[$formName.'[active]']->untick();
        $this->client->submit($form, [$formName.'[name]' => 'Archived rate', $formName.'[annualCents]' => '150.00']);
        self::assertResponseRedirects('/admin/settings/contributions');
        $this->em->clear();
        self::assertFalse($this->em->find(ContributionClass::class, $class->getId())->isActive());
        self::assertSame(10000, $this->em->find(MembershipCharge::class, $charge->getId())->getAmountCents());
    }

    public function testLegacyDeleteLeadsToArchiveWithoutRemovingMembership(): void
    {
        $user = $this->memberUser('legacy-archive', ['ROLE_SUPER_ADMIN']);
        $memberId = $user->getMember()->getId();
        $this->client->loginUser($user);
        $this->client->request('GET', '/admin/membership/member/' . $memberId);
        self::assertResponseIsSuccessful();
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $token = static::getContainer()->get('security.csrf.token_manager')->getToken('delete' . $memberId)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        $this->client->request('POST', '/member/' . $memberId, ['_token' => $token]);
        self::assertResponseRedirects('/admin/membership/member/' . $memberId);
        self::assertSame(1, $this->em->getRepository(Member::class)->count([]));
        $this->client->request('POST', '/member/' . $memberId, ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->em->getRepository(Member::class)->count([]));
    }

    public function testEasyAdminMenuAndContributionConfigurationStayInBackend(): void
    {
        $admin = $this->memberUser('backend-menu-admin', ['ROLE_ADMIN']);
        $clubId = $this->club->getId();
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $crawler = $this->client->click($crawler->selectLink('Mitgliederzentrale')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('aside.sidebar');
        $detailUrl = (clone static::getContainer()->get(\EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator::class))
            ->unsetAll()
            ->setController(\App\Controller\Admin\MemberCrudController::class)
            ->setAction('detail')
            ->setEntityId($admin->getMember()->getId())
            ->generateUrl();
        $crawler = $this->client->request('GET', $detailUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[name="membership_status"]');
        self::assertSelectorExists('form[name="annual_charge"]');
        self::assertSelectorTextContains('body', 'Mitgliedschaft und Beitrag');
        $editUrl = (clone static::getContainer()->get(\EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator::class))
            ->unsetAll()
            ->setController(\App\Controller\Admin\MemberCrudController::class)
            ->setAction('edit')
            ->setEntityId($admin->getMember()->getId())
            ->generateUrl();
        $this->client->request('GET', $editUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name$="[contributionClass]"]');
        self::assertSelectorExists('select[name$="[familyPayer]"]');
        self::assertSelectorExists('input[name$="[contributionDiscountCents]"]');
        $crawler = $this->client->request('GET', '/admin/membership');
        $this->assertBackendPage();
        $crawler = $this->client->request('GET', '/admin/settings/membership');
        $this->assertConfigurationBackend();
        self::assertCount(1, $crawler->filter('form[name="membership_policy"]'));
        $crawler = $this->client->request('GET', '/admin/settings/contributions');
        $this->client->submit($crawler->filter('form[name="contribution_class"]')->form(), [
            'contribution_class[name]' => 'Backend-Testbeitrag',
            'contribution_class[annualCents]' => '87.65',
        ]);
        self::assertResponseRedirects('/admin/settings/contributions');
        $crawler = $this->client->followRedirect();
        $this->assertConfigurationBackend();
        $class = $this->em->getRepository(ContributionClass::class)->findOneBy(['name' => 'Backend-Testbeitrag']);
        $formName = 'contribution_class_' . $class->getId();
        $this->client->submit($crawler->filter('form[name="'.$formName.'"]')->form(), [
            $formName.'[annualCents]' => '100.01',
        ]);
        self::assertResponseRedirects('/admin/settings/contributions');
        $this->client->followRedirect();
        $this->assertConfigurationBackend();
        $class = $this->em->getRepository(ContributionClass::class)->findOneBy(['name' => 'Backend-Testbeitrag']);
        self::assertInstanceOf(ContributionClass::class, $class);
        self::assertSame(10001, $class->getAnnualCents());
        $this->client->request('GET', '/membership/apply');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('nav[aria-label="Hauptnavigation"]');
        self::assertSelectorNotExists('aside.sidebar');
        $this->client->request('GET', '/profile/membership');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-membership-area="frontend"]');
        self::assertSelectorNotExists('[data-membership-area="backend"]');
    }

    private function assertConfigurationBackend(): void
    {
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('aside.sidebar');
        self::assertSelectorNotExists('nav[aria-label="Hauptnavigation"]');
    }

    private function assertBackendPage(): void
    {
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('aside.sidebar');
        self::assertSelectorExists('[data-membership-area="backend"]');
        self::assertSelectorNotExists('[data-membership-area="frontend"]');
        self::assertSelectorNotExists('nav[aria-label="Hauptnavigation"]');
    }

    /** @return array{MembershipPolicy, User, User} */
    private function loweringQuorumReviewers(): array
    {
        $policy = $this->policy();
        $policy->setApprovalRole(MembershipPolicy::APPROVAL_FUNCTION_PERMISSIONS);
        $policy->setRequiredApprovalCount(3);
        $first = $this->memberUser('lowering-first');
        $second = $this->memberUser('lowering-second');
        $function = new ClubFunction($this->club, 'Aufnahmeteam');
        $function->setModulePermissions(['membership:read', 'membership:edit', 'membership_approval:edit']);
        $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $first));
        $this->em->persist(new ClubFunctionAssignment($function, $second));
        $this->em->flush();
        return [$policy, $first, $second];
    }

    private function memberUser(string $name, array $roles = [], ?Club $club = null): User
    {
        $member = (new Member())->setFirstname('Test')->setLastname($name)
            ->setBirthday(new \DateTime('2000-01-01'))->setEmail($name . '@example.invalid')
            ->setClub($club ?? $this->club)->setMemberNumber(strtoupper($name));
        $user = (new User())->setUser($name)->setEmail($name . '@example.invalid')
            ->setPassword('not-used')->setRoles($roles)->setIsVerified(true)->setMember($member);
        $this->em->persist($member);
        $this->em->persist($user);
        $this->em->flush();
        return $user;
    }

    private function policy(): MembershipPolicy
    {
        $policy = new MembershipPolicy($this->club);
        $policy->setApplicationsEnabled(true);
        $policy->setContactEmail('membership-admin@example.invalid');
        $this->em->persist($policy);
        $this->em->flush();
        return $policy;
    }

    private function application(): MembershipApplication
    {
        $application = new MembershipApplication($this->club);
        $application->setFirstname('Public');
        $application->setLastname('Guest');
        $application->setEmail('guest@example.invalid');
        $application->setBirthday(new \DateTimeImmutable('2000-01-01'));
        $application->setStreet('Street 1');
        $application->setPostalCode('00123');
        $application->setCity('Test City');
        return $application;
    }
}
