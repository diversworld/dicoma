<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Admin\DashboardController;
use App\Controller\Admin\MemberCrudController;
use App\Controller\Admin\MemberQualificationCrudController;
use App\Controller\Admin\MemberSportCrudController;
use App\Controller\Admin\ScheduleCrudController;
use App\Controller\Admin\EquipmentItemCrudController;
use App\Controller\Admin\EquipmentCategoryCrudController;
use App\Controller\Admin\EquipmentManufacturerCrudController;
use App\Controller\Admin\EquipmentSubTypeCrudController;
use App\Controller\Admin\EquipmentSizeCrudController;
use App\Controller\Admin\EquipmentModelCrudController;
use App\Controller\Admin\EquipmentAttributeCrudController;
use App\Controller\Admin\EquipmentBookingCrudController;
use App\Controller\Admin\EquipmentReservationCrudController;
use App\Controller\Admin\EquipmentRegulatorDetailsCrudController;
use App\Controller\Admin\TrainingUnitResultCrudController;
use App\Controller\Admin\TeamCrudController;
use App\Controller\Admin\TeamMemberCrudController;
use App\Controller\Admin\CoursesCrudController;
use App\Controller\Admin\CourseParticipantCrudController;
use App\Controller\Admin\PersonCrudController;
use App\Entity\Club;
use App\Entity\Courses;
use App\Entity\CourseParticipant;
use App\Entity\MembershipApplication;
use App\Entity\Schedule;
use App\Entity\Member;
use App\Entity\MemberQualification;
use App\Entity\MemberSport;
use App\Entity\Sport;
use App\Entity\EquipmentItem;
use App\Entity\EquipmentCategory;
use App\Entity\EquipmentManufacturer;
use App\Entity\EquipmentAttribute;
use App\Entity\EquipmentSubType;
use App\Entity\EquipmentSize;
use App\Entity\EquipmentModel;
use App\Entity\EquipmentBooking;
use App\Entity\EquipmentBookingItem;
use App\Entity\EquipmentReservation;
use App\Entity\EquipmentRegulatorDetails;
use App\Entity\Tank;
use App\Entity\TrainingUnitResult;
use App\Entity\ClubEvent;
use App\Entity\Team;
use App\Entity\TeamMember;
use App\Entity\Person;
use App\Entity\Qualification;
use App\Entity\User;
use App\Enum\MembershipStatus;
use App\Enum\CourseStatus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class Phase2FoundationHttpTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required for isolated HTTP tests.');
        }
        $withoutClub = in_array($this->name(), [
            'testGuestRegistrationVerificationAndLoginDoNotGrantMembership',
            'testRegistrationWithoutValidCsrfCannotCreateIdentity',
            'testGuestPasswordResetIsPersistentAndTokenCannotBeReused',
        ], true);
        foreach ([
            'DATABASE_URL' => 'sqlite:///:memory:',
            'MAILER_DSN' => 'null://null',
            'PUBLIC_SITE_CLUB_ID' => $withoutClub ? '0' : '1',
            'CLUB_FUNCTION_MEMBERSHIP_ENABLED' => '0',
        ] as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value;
            putenv($name.'='.$value);
        }
        $this->client = static::createClient(['environment' => 'test']);
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertSame('pdo_sqlite', $this->em->getConnection()->getParams()['driver']);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    public function testGuestRegistrationVerificationAndLoginDoNotGrantMembership(): void
    {
        $crawler = $this->client->request('GET', '/register');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="registration_form"]')->form(), [
            'registration_form[user]' => 'guest-registration',
            'registration_form[email]' => 'guest@example.invalid',
            'registration_form[plainPassword]' => 'Test-Password-Only-2026!',
            'registration_form[firstname]' => 'Guest',
            'registration_form[lastname]' => 'Diver',
            'registration_form[birthday]' => '2000-01-01',
            'registration_form[mobile]' => '0123456',
            'registration_form[phone]' => '0654321',
            'registration_form[street]' => 'Test Street 1',
            'registration_form[postal]' => '00123',
            'registration_form[city]' => 'Test City',
            'registration_form[agreeTerms]' => '1',
        ]);
        self::assertResponseRedirects('/login');
        $user = $this->em->getRepository(User::class)->findOneBy(['user' => 'guest-registration']);
        self::assertInstanceOf(User::class, $user);
        self::assertSame('00123', $user->getPerson()?->getPostalCode());
        self::assertNull($user->getMember());
        self::assertFalse($user->isVerified());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM member'));

        $signature = static::getContainer()->get(VerifyEmailHelperInterface::class)
            ->generateSignature('app_verify_email', (string) $user->getId(), $user->getEmail(), ['id' => $user->getId()]);
        $this->client->request('GET', $signature->getSignedUrl());
        self::assertResponseRedirects('/register');
        $this->em->clear();
        $user = $this->em->find(User::class, $user->getId());
        self::assertTrue($user->isVerified());

        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('form')->form(), [
            '_username' => 'guest-registration',
            '_password' => 'Test-Password-Only-2026!',
        ]);
        self::assertResponseRedirects('/training');
        $this->client->request('GET', '/login');
        self::assertResponseRedirects('/training');
        $this->client->request('GET', '/my');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/de');
        self::assertResponseStatusCodeSame(403);
    }

    public function testRegistrationWithoutValidCsrfCannotCreateIdentity(): void
    {
        $this->client->request('POST', '/register', [
            'registration_form' => ['user' => 'forged', 'email' => 'forged@example.invalid', '_token' => 'invalid'],
        ]);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM person'));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM user'));
    }

    public function testClubAdminListsAndSearchRemainScopedAfterPersonExtraction(): void
    {
        $a = $this->admin('club-a', 'OwnIdentity', User::ROLE_ADMIN);
        $b = $this->admin('club-b', 'ForeignIdentity', User::ROLE_ADMIN);
        $this->client->loginUser($a);
        $url = $this->adminUrl(MemberCrudController::class);
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'OwnIdentity');
        self::assertSelectorTextNotContains('body', 'ForeignIdentity');
        $this->client->request('GET', $this->adminUrl(MemberCrudController::class, Crud::PAGE_INDEX, null, 'ForeignIdentity'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('body', 'ForeignIdentity Diver');
        $this->client->request('GET', $this->adminUrl(MemberCrudController::class, Crud::PAGE_EDIT, $b->getMember()->getId()));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->adminUrl(PersonCrudController::class));
        self::assertResponseStatusCodeSame(403);
    }

    public function testSuperAdminCanManageGuestPersonAndActiveMemberRetainsPortalAccess(): void
    {
        $super = $this->admin('super', 'SuperIdentity', User::ROLE_SUPER_ADMIN);
        $member = $this->admin('member', 'ActiveIdentity', User::ROLE_MEMBER);
        $member->getMember()->setClub($super->getMember()->getClub());
        $guest = (new Person())->setFirstname('GuestIdentity')->setLastname('WithoutMembership');
        $this->em->persist($guest);
        $this->em->flush();
        $this->client->loginUser($member);
        $this->client->request('GET', '/my');
        self::assertResponseIsSuccessful();
        $this->client->loginUser($super);
        $this->client->request('GET', $this->adminUrl(PersonCrudController::class));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.datagrid', 'GuestIdentity');
        self::assertSelectorTextNotContains('table.datagrid', 'SuperIdentity');
        $this->client->request('GET', $this->adminUrl(PersonCrudController::class, Crud::PAGE_EDIT, $guest->getId()));
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $this->adminUrl(PersonCrudController::class, Crud::PAGE_EDIT, $super->getMember()->getPerson()->getId()));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->adminUrl(PersonCrudController::class, Crud::PAGE_DETAIL, $super->getMember()->getPerson()->getId()));
        self::assertResponseStatusCodeSame(404);
    }

    public function testGuestMembershipCreationAndEditingReuseTheOriginalIdentityAndAccount(): void
    {
        $super = $this->admin('super', 'SuperIdentity', User::ROLE_SUPER_ADMIN);
        $person = (new Person())->setFirstname('Guest')->setLastname('Diver')->setBirthday(new \DateTime('2000-01-01'));
        $guest = (new User())->setUser('joining-guest')->setEmail('joining@example.invalid')
            ->setPassword('unused')->setPerson($person);
        $this->em->persist($guest);
        $this->em->flush();
        $personId = $person->getId();
        $guestId = $guest->getId();
        $this->client->loginUser($super);
        $url = $this->adminUrl(MemberCrudController::class, Crud::PAGE_NEW, personId: $personId);
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM member'));
        $this->client->submit($crawler->filter('form[name="Member"]')->form(), [
            'Member[club]' => (string) $super->getMember()->getClub()->getId(),
        ]);
        self::assertResponseRedirects();
        $this->em->clear();
        $loaded = $this->em->find(User::class, $guestId);
        self::assertNotNull($loaded->getMember());
        self::assertSame($personId, $loaded->getMember()->getPerson()->getId());
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM person'));

        $crawler = $this->client->request('GET', $this->adminUrl(MemberCrudController::class, Crud::PAGE_EDIT, $loaded->getMember()->getId()));
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="Member"]')->form(), ['Member[firstname]' => 'Joined']);
        self::assertResponseRedirects();
        $this->em->clear();
        self::assertSame('Joined', $this->em->find(Person::class, $personId)->getFirstname());

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter('form[name="Member"]')->form(), [
            'Member[club]' => (string) $super->getMember()->getClub()->getId(),
        ]);
        self::assertSelectorTextContains('body', 'Diese Person hat bereits eine Mitgliedschaft in diesem Verein.');
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM member'));
    }

    public function testMemberAndCourseCrudUseSelectedClub(): void
    {
        $super = $this->admin('scope-super', 'OwnScopedMember', User::ROLE_SUPER_ADMIN);
        $foreign = $this->admin('scope-other', 'OtherScopedMember', User::ROLE_ADMIN);
        $ownClubId = $super->getMember()->getClub()->getId();
        $otherClubId = $foreign->getMember()->getClub()->getId();
        $ownMemberId = $super->getMember()->getId();
        $otherMemberId = $foreign->getMember()->getId();
        $own = (new Courses())->setClub($super->getMember()->getClub())->setTitle('Own scoped course')->setCategory('beginner');
        $other = (new Courses())->setClub($foreign->getMember()->getClub())->setTitle('Other scoped course')->setCategory('beginner');
        $unassigned = (new Courses())->setTitle('Unassigned scoped course')->setCategory('beginner');
        foreach ([$own, $other, $unassigned] as $course) { $this->em->persist($course); }
        $ownParticipant = (new CourseParticipant())->setCourse($own)->setMember($super->getMember());
        $otherParticipant = (new CourseParticipant())->setCourse($other)->setMember($foreign->getMember());
        $guest = (new Person())->setFirstname('Stale')->setLastname('Guest')->setBirthday(new \DateTime('2000-01-01'));
        $this->em->persist($ownParticipant);
        $this->em->persist($otherParticipant);
        $this->em->persist($guest);
        $this->em->flush();
        $ownId = $own->getId();
        $otherId = $other->getId();
        $unassignedId = $unassigned->getId();
        $ownParticipantId = $ownParticipant->getId();
        $otherParticipantId = $otherParticipant->getId();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', $this->adminUrl(MemberCrudController::class));
        self::assertSelectorTextContains('table.datagrid', 'OwnScopedMember');
        self::assertSelectorTextNotContains('table.datagrid', 'OtherScopedMember');
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        $this->client->request('GET', $this->adminUrl(CoursesCrudController::class));
        self::assertSelectorTextContains('table.datagrid', 'Own scoped course');
        self::assertSelectorTextNotContains('table.datagrid', 'Other scoped course');
        $this->client->request('GET', $this->adminUrl(MemberCrudController::class, Crud::PAGE_EDIT, $otherMemberId));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->adminUrl(CoursesCrudController::class, Crud::PAGE_EDIT, $otherId));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->adminUrl(CoursesCrudController::class, Crud::PAGE_EDIT, $unassignedId));
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $this->adminUrl(CourseParticipantCrudController::class));
        self::assertSelectorTextContains('table.datagrid', 'Own scoped course');
        self::assertSelectorTextNotContains('table.datagrid', 'Other scoped course');
        $crawler = $this->client->request('GET', $this->adminUrl(MemberCrudController::class, Crud::PAGE_NEW, personId: $guest->getId()));
        $staleMember = $crawler->filter('form[name="Member"]')->form();
        $crawler = $this->client->request('GET', $this->adminUrl(CoursesCrudController::class, Crud::PAGE_NEW));
        $staleCourse = $crawler->filter('form[name="Courses"]')->form();
        $this->client->submit($selection, ['admin_club[club]' => (string) $otherClubId]);
        self::assertResponseRedirects();
        $this->client->submit($staleMember);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'CSRF-Token');
        $this->client->submit($staleCourse);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'CSRF-Token');
        $this->client->request('GET', $this->adminUrl(MemberCrudController::class));
        self::assertSelectorTextContains('table.datagrid', 'OtherScopedMember');
        self::assertSelectorTextNotContains('table.datagrid', 'OwnScopedMember');
        $this->client->request('GET', $this->adminUrl(CoursesCrudController::class));
        self::assertSelectorTextContains('table.datagrid', 'Other scoped course');
        self::assertSelectorTextNotContains('table.datagrid', 'Own scoped course');
        $this->client->request('GET', $this->adminUrl(MemberCrudController::class, Crud::PAGE_EDIT, $ownMemberId));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->adminUrl(CoursesCrudController::class, Crud::PAGE_EDIT, $ownId));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->adminUrl(MemberCrudController::class, Crud::PAGE_EDIT, $otherMemberId));
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $this->adminUrl(CourseParticipantCrudController::class, Crud::PAGE_EDIT, $ownParticipantId));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->adminUrl(CourseParticipantCrudController::class, Crud::PAGE_EDIT, $otherParticipantId));
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/admin/membership/club/'.$ownClubId);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/membership/club/'.$otherClubId);
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/admin/settings');
        $this->client->click($crawler->selectLink('Kurse ohne Vereinszuordnung prüfen')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.datagrid', 'Unassigned scoped course');
        self::assertSelectorTextNotContains('table.datagrid', 'Other scoped course');
        self::assertSame($ownClubId, $this->em->find(Member::class, $ownMemberId)->getClub()->getId());
    }

    public function testLegacyManagementRoutesAndUnassignedRecordsRespectSelectedClub(): void
    {
        $super = $this->admin('legacy-super', 'LegacyOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('legacy-other', 'LegacyOther', User::ROLE_ADMIN);
        $clubId = $super->getMember()->getClub()->getId();
        $unassignedMember = (new Member())->setFirstname('Unassigned')->setLastname('Member')->setBirthday(new \DateTime('2000-01-01'));
        $unassignedCourse = (new Courses())->setTitle('Unassigned course')->setCategory('beginner');
        $foreignCourse = (new Courses())->setClub($other->getMember()->getClub())->setTitle('Foreign course')->setCategory('beginner');
        foreach ([$unassignedMember, $unassignedCourse, $foreignCourse] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $memberId = $unassignedMember->getId();
        $courseId = $unassignedCourse->getId();
        $foreignCourseId = $foreignCourse->getId();
        $foreignMemberId = $other->getMember()->getId();
        $this->client->loginUser($super);

        $this->client->request('GET', '/member/');
        self::assertResponseRedirects();
        foreach (['/member/'.$foreignMemberId, '/member/'.$foreignMemberId.'/edit', '/courses/'.$foreignCourseId.'/edit'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects();
            $this->client->followRedirect();
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('POST', '/member/'.$foreignMemberId.'/edit');
        self::assertResponseStatusCodeSame(410);
        $this->client->request('POST', '/courses/'.$foreignCourseId.'/edit');
        self::assertResponseStatusCodeSame(410);
        $this->client->request('POST', '/courses/'.$foreignCourseId);
        self::assertResponseStatusCodeSame(410);
        $this->client->request('POST', '/member/new');
        self::assertResponseStatusCodeSame(410);

        $crawler = $this->client->request('GET', $this->adminUrl(MemberCrudController::class, Crud::PAGE_EDIT, $memberId));
        $this->client->submit($crawler->filter('form[name="Member"]')->form(), ['Member[club]' => (string) $clubId]);
        self::assertResponseRedirects();
        self::assertSame($clubId, (int) $this->em->getConnection()->fetchOne('SELECT club_id FROM member WHERE id = ?', [$memberId]));

        $crawler = $this->client->request('GET', $this->adminUrl(CoursesCrudController::class, Crud::PAGE_EDIT, $courseId));
        $this->client->submit($crawler->filter('form[name="Courses"]')->form(), [
            'Courses[club]' => (string) $clubId,
            'Courses[courseFee]' => '0.00',
        ]);
        self::assertResponseRedirects();
        self::assertSame($clubId, (int) $this->em->getConnection()->fetchOne('SELECT club_id FROM courses WHERE id = ?', [$courseId]));

    }

    public function testCourseAndParticipantBatchDeletionIsClubScopedAndAtomic(): void
    {
        $super = $this->admin('batch-super', 'BatchOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('batch-other', 'BatchOther', User::ROLE_ADMIN);
        $ownCourse = (new Courses())->setClub($super->getMember()->getClub())->setTitle('Batch own')->setCategory('beginner');
        $otherCourse = (new Courses())->setClub($other->getMember()->getClub())->setTitle('Batch foreign')->setCategory('beginner');
        $ownParticipant = (new CourseParticipant())->setCourse($ownCourse)->setMember($super->getMember());
        $otherParticipant = (new CourseParticipant())->setCourse($otherCourse)->setMember($other->getMember());
        foreach ([$ownCourse, $otherCourse, $ownParticipant, $otherParticipant] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $ownCourseId = $ownCourse->getId();
        $otherCourseId = $otherCourse->getId();
        $ownParticipantId = $ownParticipant->getId();
        $otherParticipantId = $otherParticipant->getId();
        $this->client->loginUser($super);
        $this->client->request('GET', $this->adminUrl(CoursesCrudController::class));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $tokens = static::getContainer()->get('security.csrf.token_manager');
            $courseToken = $tokens->getToken('ea-batch-action-batchDelete-'.Courses::class)->getValue();
            $participantToken = $tokens->getToken('ea-batch-action-batchDelete-'.CourseParticipant::class)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        foreach ([
            [CoursesCrudController::class, Courses::class, $courseToken, $ownCourseId, $otherCourseId, 'courses'],
            [CourseParticipantCrudController::class, CourseParticipant::class, $participantToken, $ownParticipantId, $otherParticipantId, 'course_participant'],
        ] as [$controller, $entity, $token, $ownId, $foreignId, $table]) {
            $url = $this->adminUrl($controller, 'batchDelete');
            $payload = ['batchActionName' => 'batchDelete', 'entityFqcn' => $entity, 'batchActionCsrfToken' => $token, 'batchActionEntityIds' => [(string) $ownId, (string) $foreignId]];
            $this->client->request('POST', $url, $payload);
            self::assertResponseStatusCodeSame(403);
            self::assertSame(2, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM $table WHERE id IN (?, ?)", [$ownId, $foreignId]));
        }
        $this->client->request('POST', $this->adminUrl(CourseParticipantCrudController::class, 'batchDelete'), [
            'batchActionName' => 'batchDelete', 'entityFqcn' => CourseParticipant::class, 'batchActionCsrfToken' => $participantToken, 'batchActionEntityIds' => [(string) $ownParticipantId],
        ]);
        self::assertResponseRedirects();
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM course_participant WHERE id = ?', [$ownParticipantId]));
        $this->client->request('POST', $this->adminUrl(CoursesCrudController::class, 'batchDelete'), [
            'batchActionName' => 'batchDelete', 'entityFqcn' => Courses::class, 'batchActionCsrfToken' => $courseToken, 'batchActionEntityIds' => [(string) $ownCourseId],
        ]);
        self::assertResponseRedirects();
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM courses WHERE id = ?', [$ownCourseId]));
    }

    public function testMemberQualificationsRespectSelectedClubAndFormSwitches(): void
    {
        $super = $this->admin('qualification-super', 'QualificationOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('qualification-other', 'QualificationForeign', User::ROLE_ADMIN);
        $ownId = $super->getMember()->getId();
        $otherId = $other->getMember()->getId();
        $otherClubId = $other->getMember()->getClub()->getId();
        $qualification = (new Qualification())->setName('Scoped qualification');
        $newQualification = (new Qualification())->setName('New scoped qualification');
        $unassignedMember = (new Member())->setFirstname('QualificationUnassigned')->setLastname('Diver')->setBirthday(new \DateTime('2000-01-01'));
        $unassignedRecord = (new MemberQualification())->setMember($unassignedMember)->setQualification($qualification)
            ->setCertificateNumber('UNASSIGNED-CERT');
        $ownRecord = (new MemberQualification())->setMember($super->getMember())->setQualification($qualification)
            ->setCertificateNumber('OWN-CERT')->setValidUntil(new \DateTime('yesterday'));
        $foreignRecord = (new MemberQualification())->setMember($other->getMember())->setQualification($qualification)
            ->setCertificateNumber('FOREIGN-CERT')->setValidUntil(new \DateTime('yesterday'));
        foreach ([$qualification, $newQualification, $unassignedMember, $unassignedRecord, $ownRecord, $foreignRecord] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $ownRecordId = $ownRecord->getId();
        $foreignRecordId = $foreignRecord->getId();
        $newQualificationId = $newQualification->getId();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', $this->adminUrl(MemberQualificationCrudController::class));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.datagrid', 'OWN-CERT');
        self::assertSelectorTextNotContains('table.datagrid', 'FOREIGN-CERT');
        self::assertSelectorTextNotContains('table.datagrid', 'UNASSIGNED-CERT');
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        $filterUrl = $crawler->filter('.action-filters-button')->attr('data-href');
        $this->client->request('GET', $filterUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'QualificationOwn');
        self::assertSelectorTextNotContains('body', 'QualificationForeign');
        $this->client->request('GET', $this->adminUrl(MemberQualificationCrudController::class).'?validity=expired');
        self::assertSelectorTextContains('table.datagrid', 'OWN-CERT');
        self::assertSelectorTextNotContains('table.datagrid', 'FOREIGN-CERT');
        foreach ([Crud::PAGE_EDIT, Crud::PAGE_DETAIL] as $action) {
            $this->client->request('GET', $this->adminUrl(MemberQualificationCrudController::class, $action, $foreignRecordId));
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('GET', $this->adminUrl(MemberQualificationCrudController::class, Crud::PAGE_EDIT, $unassignedRecord->getId()));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->adminUrl(MemberQualificationCrudController::class, Crud::PAGE_NEW).'?memberId='.$otherId);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', $this->adminUrl(MemberQualificationCrudController::class));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $tokens = static::getContainer()->get('security.csrf.token_manager');
            $deleteToken = $tokens->getToken('ea-delete')->getValue();
            $toggleToken = $tokens->getToken('ea-toggle')->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        $this->client->request('POST', $this->adminUrl(MemberQualificationCrudController::class, 'delete', $foreignRecordId), ['token' => $deleteToken]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('PATCH', $this->adminUrl(MemberQualificationCrudController::class, Crud::PAGE_EDIT, $foreignRecordId).'?'.http_build_query([
            'fieldName' => 'verified', 'newValue' => 'true', 'csrfToken' => $toggleToken,
        ]), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT verified FROM member_qualification WHERE id = ?', [$foreignRecordId]));

        $crawler = $this->client->request('GET', $this->adminUrl(MemberQualificationCrudController::class, Crud::PAGE_NEW));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="MemberQualification[member]"] option[value="'.$ownId.'"]');
        self::assertSelectorNotExists('select[name="MemberQualification[member]"] option[value="'.$otherId.'"]');
        $staleForm = $crawler->filter('form[name="MemberQualification"]')->form();
        $form = $crawler->filter('form[name="MemberQualification"]')->form();
        $forged = $form->getPhpValues();
        $forged['MemberQualification']['member'] = (string) $otherId;
        $forged['MemberQualification']['qualification'] = (string) $newQualificationId;
        $forged['MemberQualification']['certificateNumber'] = 'FORGED-CERT';
        $this->client->request('POST', $form->getUri(), $forged);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM member_qualification WHERE certificate_number = 'FORGED-CERT'"));
        $this->client->submit($form, [
            'MemberQualification[member]' => (string) $ownId,
            'MemberQualification[qualification]' => (string) $newQualificationId,
            'MemberQualification[certificateNumber]' => 'CREATED-CERT',
        ]);
        self::assertResponseRedirects();
        self::assertSame($ownId, (int) $this->em->getConnection()->fetchOne("SELECT member_id FROM member_qualification WHERE certificate_number = 'CREATED-CERT'"));

        $crawler = $this->client->request('GET', $this->adminUrl(MemberQualificationCrudController::class, Crud::PAGE_EDIT, $ownRecordId));
        $this->client->submit($crawler->filter('form[name="MemberQualification"]')->form(), ['MemberQualification[certificateNumber]' => 'UPDATED-CERT']);
        self::assertResponseRedirects();
        self::assertSame('UPDATED-CERT', $this->em->getConnection()->fetchOne('SELECT certificate_number FROM member_qualification WHERE id = ?', [$ownRecordId]));
        $crawler = $this->client->request('GET', $this->adminUrl(MemberCrudController::class, Crud::PAGE_EDIT, $unassignedMember->getId()));
        $this->client->submit($crawler->filter('form[name="Member"]')->form(), [
            'Member[club]' => (string) $super->getMember()->getClub()->getId(),
        ]);
        self::assertResponseRedirects();
        $this->client->request('GET', $this->adminUrl(MemberQualificationCrudController::class));
        self::assertSelectorTextContains('table.datagrid', 'UNASSIGNED-CERT');
        $this->client->submit($selection, ['admin_club[club]' => (string) $otherClubId]);
        self::assertResponseRedirects();
        $this->client->submit($staleForm);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'CSRF-Token');
        $this->client->request('GET', $this->adminUrl(MemberQualificationCrudController::class));
        self::assertSelectorTextContains('table.datagrid', 'FOREIGN-CERT');
        self::assertSelectorTextNotContains('table.datagrid', 'UPDATED-CERT');
        $this->client->request('GET', $this->adminUrl(MemberQualificationCrudController::class, Crud::PAGE_EDIT, $ownRecordId));
        self::assertResponseStatusCodeSame(403);
    }

    public function testMemberQualificationBatchDeleteIsAtomic(): void
    {
        $super = $this->admin('qual-batch-super', 'QualBatchOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('qual-batch-other', 'QualBatchForeign', User::ROLE_ADMIN);
        $qualification = (new Qualification())->setName('Batch qualification');
        $own = (new MemberQualification())->setMember($super->getMember())->setQualification($qualification);
        $foreign = (new MemberQualification())->setMember($other->getMember())->setQualification($qualification);
        foreach ([$qualification, $own, $foreign] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $ownId = $own->getId();
        $foreignId = $foreign->getId();
        $this->client->loginUser($super);
        $this->client->request('GET', $this->adminUrl(MemberQualificationCrudController::class));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $token = static::getContainer()->get('security.csrf.token_manager')
                ->getToken('ea-batch-action-batchDelete-'.MemberQualification::class)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        $url = $this->adminUrl(MemberQualificationCrudController::class, 'batchDelete');
        $payload = ['batchActionName' => 'batchDelete', 'entityFqcn' => MemberQualification::class, 'batchActionCsrfToken' => $token, 'batchActionEntityIds' => [(string) $ownId, (string) $foreignId]];
        $this->client->request('POST', $url, $payload);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM member_qualification WHERE id IN (?, ?)', [$ownId, $foreignId]));
        $payload['batchActionEntityIds'] = [(string) $ownId];
        $this->client->request('POST', $url, $payload);
        self::assertResponseRedirects();
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM member_qualification WHERE id = ?', [$ownId]));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM member_qualification WHERE id = ?', [$foreignId]));
    }

    public function testMemberSportAssignmentsRespectSelectedClub(): void
    {
        $super = $this->admin('sport-scope-super', 'SportOwnMember', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('sport-scope-other', 'SportOtherMember', User::ROLE_ADMIN);
        $ownClub = $super->getMember()->getClub();
        $otherClub = $other->getMember()->getClub();
        $ownSport = (new Sport())->setClub($ownClub)->setName('Own sport scope');
        $otherSport = (new Sport())->setClub($otherClub)->setName('Foreign sport scope');
        $inactive = (new Sport())->setClub($ownClub)->setName('Inactive sport scope')->setActive(false);
        $own = (new MemberSport())->setSport($inactive);
        $foreign = (new MemberSport())->setSport($otherSport);
        $super->getMember()->addSport($own);
        $other->getMember()->addSport($foreign);
        foreach ([$ownSport, $otherSport, $inactive, $own, $foreign] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $ownId = $own->getId();
        $foreignId = $foreign->getId();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', $this->adminUrl(MemberSportCrudController::class));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.datagrid', 'Inactive sport scope');
        self::assertSelectorTextNotContains('table.datagrid', 'Foreign sport scope');
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        $this->client->request('GET', $this->adminUrl(MemberSportCrudController::class, Crud::PAGE_EDIT, $foreignId));
        self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request('GET', $this->adminUrl(MemberSportCrudController::class, Crud::PAGE_EDIT, $ownId));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="MemberSport[sport]"] option[value="'.$inactive->getId().'"]');
        self::assertSelectorNotExists('select[name="MemberSport[sport]"] option[value="'.$otherSport->getId().'"]');
        $this->client->submit($crawler->filter('form[name="MemberSport"]')->form(), ['MemberSport[notes]' => 'edited']);
        self::assertResponseRedirects();
        self::assertSame('edited', $this->em->getConnection()->fetchOne('SELECT notes FROM member_sport WHERE id = ?', [$ownId]));

        $crawler = $this->client->request('GET', $this->adminUrl(MemberCrudController::class, Crud::PAGE_EDIT, $super->getMember()->getId()));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name^="Member[sports]"] option[value="'.$inactive->getId().'"]');
        self::assertSelectorNotExists('select[name^="Member[sports]"] option[value="'.$otherSport->getId().'"]');
        $crawler = $this->client->request('GET', $this->adminUrl(MemberSportCrudController::class, Crud::PAGE_NEW));
        $staleForm = $crawler->filter('form[name="MemberSport"]')->form();
        self::assertSelectorNotExists('select[name="MemberSport[member]"] option[value="'.$other->getMember()->getId().'"]');
        self::assertSelectorNotExists('select[name="MemberSport[sport]"] option[value="'.$otherSport->getId().'"]');
        $values = $staleForm->getPhpValues();
        $values['MemberSport']['member'] = (string) $super->getMember()->getId();
        $values['MemberSport']['sport'] = (string) $otherSport->getId();
        $this->client->request('POST', $staleForm->getUri(), $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM member_sport'));
        $this->client->submit($staleForm, [
            'MemberSport[member]' => (string) $super->getMember()->getId(),
            'MemberSport[sport]' => (string) $ownSport->getId(),
        ]);
        self::assertResponseRedirects();
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM member_sport WHERE member_id = ? AND sport_id = ?', [$super->getMember()->getId(), $ownSport->getId()]));

        $this->client->request('GET', $this->adminUrl(MemberSportCrudController::class));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $token = static::getContainer()->get('security.csrf.token_manager')->getToken('ea-batch-action-batchDelete-'.MemberSport::class)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        $payload = ['batchActionName' => 'batchDelete', 'entityFqcn' => MemberSport::class, 'batchActionCsrfToken' => $token, 'batchActionEntityIds' => [(string) $ownId, (string) $foreignId]];
        $url = $this->adminUrl(MemberSportCrudController::class, 'batchDelete');
        $this->client->request('POST', $url, $payload);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(3, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM member_sport'));
        $this->client->submit($selection, ['admin_club[club]' => (string) $otherClub->getId()]);
        self::assertResponseRedirects();
        $this->client->submit($staleForm);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'CSRF-Token');
        $this->client->request('GET', $this->adminUrl(MemberSportCrudController::class));
        self::assertSelectorTextContains('table.datagrid', 'Foreign sport scope');
        self::assertSelectorTextNotContains('table.datagrid', 'Inactive sport scope');
        $payload['batchActionEntityIds'] = [(string) $foreignId];
        $this->client->request('POST', $url, $payload);
        self::assertResponseRedirects();
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM member_sport'));
    }

    public function testCalendarAndScheduleCrudRespectSelectedClub(): void
    {
        $super = $this->admin('calendar-super', 'CalendarOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('calendar-other', 'CalendarOther', User::ROLE_ADMIN);
        $ownCourse = (new Courses())->setClub($super->getMember()->getClub())->setTitle('Calendar own course')->setCategory('beginner');
        $otherCourse = (new Courses())->setClub($other->getMember()->getClub())->setTitle('Calendar foreign course')->setCategory('beginner');
        $unassignedCourse = (new Courses())->setTitle('Calendar unassigned course')->setCategory('beginner');
        $own = (new Schedule())->setCourses($ownCourse)->setTitle('Calendar own appointment')->setStartDate(new \DateTime('2026-11-10'));
        $foreign = (new Schedule())->setCourses($otherCourse)->setTitle('Calendar foreign appointment')->setStartDate(new \DateTime('2026-11-10'));
        $unassigned = (new Schedule())->setCourses($unassignedCourse)->setTitle('Calendar unassigned appointment')->setStartDate(new \DateTime('2026-11-10'));
        $inconsistent = (new Schedule())->setCourses($ownCourse)->setInstructor($other->getMember())->setTitle('Calendar inconsistent instructor')->setStartDate(new \DateTime('2026-11-10'));
        foreach ([$ownCourse, $otherCourse, $unassignedCourse, $own, $foreign, $unassigned, $inconsistent] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $ownId = $own->getId();
        $foreignId = $foreign->getId();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/course-calendar?month=2026-11');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-course-calendar-month]'));
        self::assertCount(7, $crawler->filter('[data-course-calendar-month] thead th'));
        self::assertSame(0, $crawler->filter('.course-calendar .card, .course-calendar .btn, .course-calendar .nav')->count());
        self::assertCount(1, $crawler->filter('[data-course-calendar-month] [data-event-detail]'));
        foreach (['week=2026-11-10&view=week', 'day=2026-11-10&view=day'] as $query) {
            $view = $this->client->request('GET', '/admin/course-calendar?'.$query);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $view->filter('.course-calendar .week-grid'));
            self::assertCount(1, $view->filter('.course-calendar [data-event-detail]'));
            self::assertSame(0, $view->filter('.course-calendar .card, .course-calendar .btn, .course-calendar .nav')->count());
        }
        foreach ([
            'de' => ['Monat', 'Mo', 'Woche ab 09.11.2026', 'Planung unvollständig'],
            'en' => ['Month', 'Mon', 'Week starting 09.11.2026', 'Planning incomplete'],
            'fr' => ['Mois', 'lun.', 'Semaine du 09.11.2026', 'Planification incomplète'],
            'es' => ['Mes', 'lun.', 'Semana a partir del 09.11.2026', 'Planificación incompleta'],
        ] as $locale => [$monthLabel, $weekday, $weekLabel, $incomplete]) {
            $this->client->request('GET', '/admin/'.$locale);
            self::assertResponseIsSuccessful();
            $calendar = $this->client->request('GET', '/admin/course-calendar?month=2026-11&view=month');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.calendar-nav', $monthLabel);
            self::assertSame($weekday, trim($calendar->filter('[data-course-calendar-month] th')->first()->text()));
            self::assertSelectorTextContains('[data-course-calendar-month]', $incomplete);
            $this->client->request('GET', '/admin/course-calendar?week=2026-11-10&view=week');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.calendar-nav', $weekLabel);
            self::assertSelectorTextContains('.week-grid', $incomplete);
        }
        $this->client->request('GET', '/admin/de');
        $this->client->request('GET', '/admin/course-calendar?day=2026-11-10&view=day');
        self::assertSelectorTextContains('body', 'Calendar own appointment');
        self::assertSelectorTextNotContains('body', 'Calendar foreign appointment');
        self::assertSelectorTextNotContains('body', 'Calendar unassigned appointment');
        self::assertSelectorTextNotContains('body', 'Calendar inconsistent instructor');
        self::assertSelectorNotExists('select[name="instructor"] option[value="'.$other->getMember()->getId().'"]');
        $this->client->request('GET', '/admin/course-training-matrix/'.$ownCourse->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('body', 'Calendar inconsistent instructor');
        $this->client->request('GET', '/admin/training-results/batch/'.$inconsistent->getId());
        self::assertResponseStatusCodeSame(403);
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        $this->client->request('GET', '/admin/course-calendar?month=2026-11&club='.$other->getMember()->getClub()->getId());
        self::assertSelectorTextNotContains('body', 'Calendar foreign appointment');
        $crawler = $this->client->request('GET', $this->adminUrl(ScheduleCrudController::class));
        self::assertSelectorTextContains('table.datagrid', 'Calendar own appointment');
        self::assertSelectorTextNotContains('table.datagrid', 'Calendar foreign appointment');
        self::assertSelectorTextNotContains('table.datagrid', 'Calendar unassigned appointment');
        self::assertSelectorTextNotContains('table.datagrid', 'Calendar inconsistent instructor');
        foreach ([$foreignId, $unassigned->getId(), $inconsistent->getId()] as $id) {
            foreach ([Crud::PAGE_EDIT, Crud::PAGE_DETAIL] as $action) {
                $this->client->request('GET', $this->adminUrl(ScheduleCrudController::class, $action, $id));
                self::assertResponseStatusCodeSame(403);
            }
            $this->client->request('GET', '/admin/schedule/'.$id.'/sync-participants');
            self::assertResponseStatusCodeSame(403);
        }
        $crawler = $this->client->request('GET', $this->adminUrl(ScheduleCrudController::class, Crud::PAGE_NEW));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('select[name="Schedule[courses]"] option[value="'.$otherCourse->getId().'"]');
        self::assertSelectorNotExists('select[name="Schedule[instructor]"] option[value="'.$other->getMember()->getId().'"]');
        $staleForm = $crawler->filter('form[name="Schedule"]')->form();
        $this->client->submit($staleForm, [
            'Schedule[title]' => 'New calendar appointment',
            'Schedule[courses]' => (string) $ownCourse->getId(),
        ]);
        self::assertResponseRedirects();
        self::assertSame($ownCourse->getId(), (int) $this->em->getConnection()->fetchOne("SELECT courses_id FROM schedule WHERE title = 'New calendar appointment'"));
        $this->client->request('GET', $this->adminUrl(ScheduleCrudController::class, Crud::PAGE_EDIT, $ownId));
        self::assertResponseIsSuccessful();
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $tokens = static::getContainer()->get('security.csrf.token_manager');
            $duplicateToken = $tokens->getToken('calendar_duplicate_'.$foreignId)->getValue();
            $inconsistentToken = $tokens->getToken('calendar_duplicate_'.$inconsistent->getId())->getValue();
            $batchToken = $tokens->getToken('ea-batch-action-batchDelete-'.Schedule::class)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        $this->client->request('POST', '/admin/course-calendar/duplicate/'.$foreignId, ['_token' => $duplicateToken]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/course-calendar/duplicate/'.$inconsistent->getId(), ['_token' => $inconsistentToken]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $this->adminUrl(ScheduleCrudController::class, 'batchDelete'), [
            'batchActionName' => 'batchDelete', 'entityFqcn' => Schedule::class, 'batchActionCsrfToken' => $batchToken,
            'batchActionEntityIds' => [(string) $ownId, (string) $foreignId],
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM schedule WHERE id IN (?, ?)', [$ownId, $foreignId]));
        $this->client->submit($selection, ['admin_club[club]' => (string) $other->getMember()->getClub()->getId()]);
        self::assertResponseRedirects();
        $this->client->submit($staleForm);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'CSRF-Token');
        $this->client->request('GET', '/admin/course-calendar?month=2026-11');
        self::assertSelectorTextContains('body', 'Calendar foreign appointment');
        self::assertSelectorTextNotContains('body', 'Calendar own appointment');
    }

    public function testSharedCalendarUsesSelectedClubOnlyInBackend(): void
    {
        $super = $this->admin('shared-calendar-super', 'CalendarOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('shared-calendar-other', 'CalendarOther', User::ROLE_ADMIN);
        $start = new \DateTimeImmutable('2026-11-10 10:00:00');
        foreach ([
            [$super->getMember()->getClub(), 'Own calendar event', 'paid'],
            [$other->getMember()->getClub(), 'Foreign calendar event', 'members_free'],
        ] as [$club, $title, $pricing]) {
            $event = new ClubEvent($club);
            $event->setTitle($title);
            $event->setDescription('Calendar event');
            $event->setLocation('Club');
            $event->setPricing($pricing);
            $event->setStartsAt($start);
            $event->setEndsAt($start->modify('+1 hour'));
            $event->setPublished(true);
            $this->em->persist($event);
        }
        foreach ([
            [$super->getMember()->getClub(), 'Own shared course'],
            [$other->getMember()->getClub(), 'Foreign shared course'],
            [null, 'Unassigned shared course'],
        ] as [$club, $title]) {
            $course = (new Courses())->setClub($club)->setTitle($title)->setCategory('training')->setStatus(CourseStatus::OPEN);
            $schedule = (new Schedule())->setCourses($course)->setTitle($title.' appointment')->setStartDate($start);
            $this->em->persist($course);
            $this->em->persist($schedule);
        }
        $this->em->flush();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', $this->adminUrl(TeamCrudController::class));
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        $this->client->request('GET', '/admin/calendar?month=2026-11');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-club-calendar]', 'Own calendar event');
        self::assertSelectorTextContains('[data-club-calendar]', 'Own shared course');
        self::assertSelectorTextNotContains('[data-club-calendar]', 'Foreign calendar event');
        self::assertSelectorTextNotContains('[data-club-calendar]', 'Unassigned shared course');
        $this->client->submit($selection, ['admin_club[club]' => (string) $other->getMember()->getClub()->getId()]);
        self::assertResponseRedirects();
        $this->client->request('GET', '/admin/calendar?month=2026-11');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-club-calendar]', 'Foreign calendar event');
        self::assertSelectorTextContains('[data-club-calendar]', 'Foreign shared course');
        self::assertSelectorTextNotContains('[data-club-calendar]', 'Own calendar event');
        self::assertSelectorTextNotContains('[data-club-calendar]', 'Unassigned shared course');
        $this->client->request('GET', '/calendar?month=2026-11');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-club-calendar]', 'Own calendar event');
        self::assertSelectorTextNotContains('[data-club-calendar]', 'Foreign calendar event');
    }

    public function testSettingsSectionsRenderTranslatedText(): void
    {
        $super = $this->admin('settings-language-super', 'SettingsLanguage', User::ROLE_SUPER_ADMIN);
        $this->client->loginUser($super);
        foreach ([
            'de' => 'Anzeige speichern',
            'en' => 'Save display settings',
            'fr' => 'Enregistrer l’affichage',
            'es' => 'Guardar visualización',
        ] as $locale => $label) {
            $this->client->request('GET', '/admin/'.$locale.'?routeName=admin_settings_website');
            self::assertResponseRedirects('/admin/settings/website', 307);
            $this->client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', $label);
        }
    }

    public function testTrainingResultsAndAssessmentRespectSelectedClub(): void
    {
        $super = $this->admin('assessment-super', 'AssessOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('assessment-other', 'AssessOther', User::ROLE_ADMIN);
        $ownClub = $super->getMember()->getClub();
        $otherClub = $other->getMember()->getClub();
        $ownCourse = (new Courses())->setClub($ownClub)->setTitle('Own assessment course')->setCategory('training')->setStatus(CourseStatus::OPEN);
        $otherCourse = (new Courses())->setClub($otherClub)->setTitle('Foreign assessment course')->setCategory('training')->setStatus(CourseStatus::OPEN);
        $unassignedCourse = (new Courses())->setTitle('Unassigned assessment course')->setCategory('training')->setStatus(CourseStatus::OPEN);
        $type = (new \App\Entity\TrainingUnitType())->setClub($ownClub)->setCode('ASSESS')->setName('Assessment unit');
        $requirement = (new \App\Entity\CourseTrainingUnit())->setTrainingUnitType($type);
        $ownCourse->addTrainingUnit($requirement);
        $ownParticipant = (new CourseParticipant())->setCourse($ownCourse)->setMember($super->getMember());
        $otherParticipant = (new CourseParticipant())->setCourse($otherCourse)->setMember($other->getMember());
        $unassignedParticipant = (new CourseParticipant())->setCourse($unassignedCourse)->setMember($super->getMember());
        $ownSchedule = (new Schedule())->setCourses($ownCourse)->setTrainingUnitType($type)->setTitle('Own assessment session')->setStartDate(new \DateTime('2026-11-10'));
        $otherSchedule = (new Schedule())->setCourses($otherCourse)->setTitle('Foreign assessment session')->setStartDate(new \DateTime('2026-11-10'));
        $inconsistentSchedule = (new Schedule())->setCourses($ownCourse)->setTrainingUnitType($type)->setInstructor($other->getMember())->setTitle('Inconsistent assessment session')->setStartDate(new \DateTime('2026-11-11'));
        $foreignAssessorSchedule = (new Schedule())->setCourses($ownCourse)->setTrainingUnitType($type)->setTitle('Foreign assessor session')->setStartDate(new \DateTime('2026-11-12'));
        $ownResult = (new TrainingUnitResult())->setCourseParticipant($ownParticipant)->setSchedule($ownSchedule);
        $otherResult = (new TrainingUnitResult())->setCourseParticipant($otherParticipant)->setSchedule($otherSchedule);
        $inconsistentResult = (new TrainingUnitResult())->setCourseParticipant($ownParticipant)->setSchedule($inconsistentSchedule)->setStatus(\App\Enum\TrainingUnitResultStatus::PASSED);
        $foreignAssessorResult = (new TrainingUnitResult())->setCourseParticipant($ownParticipant)->setSchedule($foreignAssessorSchedule)->setAssessor($other->getMember())->setStatus(\App\Enum\TrainingUnitResultStatus::PASSED);
        foreach ([$type, $requirement, $ownCourse, $otherCourse, $unassignedCourse, $ownParticipant, $otherParticipant, $unassignedParticipant, $ownSchedule, $otherSchedule, $inconsistentSchedule, $foreignAssessorSchedule, $ownResult, $otherResult, $inconsistentResult, $foreignAssessorResult] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', $this->adminUrl(TrainingUnitResultCrudController::class));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.datagrid', 'Own assessment session');
        self::assertSelectorTextNotContains('table.datagrid', 'Foreign assessment session');
        self::assertSelectorTextNotContains('table.datagrid', 'Inconsistent assessment session');
        self::assertSelectorTextNotContains('table.datagrid', 'Foreign assessor session');
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        foreach ([Crud::PAGE_EDIT, Crud::PAGE_DETAIL] as $action) {
            $this->client->request('GET', $this->adminUrl(TrainingUnitResultCrudController::class, $action, $otherResult->getId()));
            self::assertResponseStatusCodeSame(403);
            $this->client->request('GET', $this->adminUrl(TrainingUnitResultCrudController::class, $action, $inconsistentResult->getId()));
            self::assertResponseStatusCodeSame(403);
            $this->client->request('GET', $this->adminUrl(TrainingUnitResultCrudController::class, $action, $foreignAssessorResult->getId()));
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('GET', '/admin/training-unit-result/schedules?participant='.$ownParticipant->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Own assessment session', $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('Inconsistent assessment session', $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('Foreign assessor session', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/admin/training-unit-result/schedules?participant='.$ownParticipant->getId().'&edit='.$foreignAssessorResult->getId());
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Foreign assessor session', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/admin/training-unit-result/schedules?participant='.$otherParticipant->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/training-results/batch/'.$otherSchedule->getId());
        self::assertResponseStatusCodeSame(403);
        foreach (['/admin/course-training-matrix/'.$otherCourse->getId(), '/admin/course-training-matrix/'.$unassignedCourse->getId(),
            '/admin/training-progress/'.$otherParticipant->getId(), '/admin/training-progress/'.$unassignedParticipant->getId()] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403);
        }
        foreach (['/admin/course-training-matrix/'.$ownCourse->getId(), '/admin/training-progress/'.$ownParticipant->getId()] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextNotContains('body', 'Inconsistent assessment session');
        }
        self::assertSelectorTextContains('body', 'Own assessment session');
        self::assertSelectorTextNotContains('body', 'Foreign assessor session');
        self::assertSelectorTextContains('body', 'Pflichtfortschritt: 0 / 1');
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $progress = static::getContainer()->get(\App\Service\TrainingProgressService::class);
        $stack->push(\Symfony\Component\HttpFoundation\Request::create('/admin/course/'.$ownCourse->getId().'/completion-wizard'));
        try {
            self::assertFalse($progress->calculate($ownParticipant)['complete']);
        } finally {
            $stack->pop();
        }
        $stack->push(\Symfony\Component\HttpFoundation\Request::create('/student/'));
        try {
            $frontendProgress = $progress->calculate($ownParticipant);
            self::assertSame(2, $frontendProgress['requirements'][0]['passed']);
            self::assertTrue($frontendProgress['complete']);
        } finally {
            $stack->pop();
        }
        $crawler = $this->client->request('GET', $this->adminUrl(TrainingUnitResultCrudController::class, Crud::PAGE_NEW));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('select[name="TrainingUnitResult[courseParticipant]"] option[value="'.$otherParticipant->getId().'"]');
        self::assertSelectorNotExists('select[name="TrainingUnitResult[schedule]"] option[value="'.$otherSchedule->getId().'"]');
        self::assertSelectorNotExists('select[name="TrainingUnitResult[schedule]"] option[value="'.$inconsistentSchedule->getId().'"]');
        self::assertSelectorNotExists('select[name="TrainingUnitResult[assessor]"] option[value="'.$other->getMember()->getId().'"]');
        $form = $crawler->filter('form[name="TrainingUnitResult"]')->form();
        $forged = $form->getPhpValues();
        $forged['TrainingUnitResult']['courseParticipant'] = (string) $otherParticipant->getId();
        $forged['TrainingUnitResult']['schedule'] = (string) $otherSchedule->getId();
        $this->client->request('POST', $form->getUri(), $forged);
        self::assertResponseStatusCodeSame(422);
        $forged['TrainingUnitResult']['courseParticipant'] = (string) $ownParticipant->getId();
        $forged['TrainingUnitResult']['schedule'] = (string) $inconsistentSchedule->getId();
        $this->client->request('POST', $form->getUri(), $forged);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('GET', $this->adminUrl(TrainingUnitResultCrudController::class));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $token = static::getContainer()->get('security.csrf.token_manager')->getToken('ea-batch-action-batchDelete-'.TrainingUnitResult::class)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        $this->client->request('POST', $this->adminUrl(TrainingUnitResultCrudController::class, 'batchDelete'), [
            'batchActionName' => 'batchDelete', 'entityFqcn' => TrainingUnitResult::class, 'batchActionCsrfToken' => $token,
            'batchActionEntityIds' => [(string) $ownResult->getId(), (string) $otherResult->getId()],
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(4, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM training_unit_result'));
        $this->client->submit($selection, ['admin_club[club]' => (string) $otherClub->getId()]);
        self::assertResponseRedirects();
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('GET', '/admin/training-results/batch/'.$ownSchedule->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/training-results/batch/'.$otherSchedule->getId());
        self::assertResponseIsSuccessful();
    }

    public function testEquipmentInventoryAndOptionsRespectSelectedClub(): void
    {
        $super = $this->admin('equipment-super', 'EquipmentOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('equipment-other', 'EquipmentOther', User::ROLE_ADMIN);
        $ownClub = $super->getMember()->getClub();
        $otherClub = $other->getMember()->getClub();
        $ownCategory = (new EquipmentCategory())->setClub($ownClub)->setName('Own category')->setCode('own');
        $otherCategory = (new EquipmentCategory())->setClub($otherClub)->setName('Other category')->setCode('other');
        $maker = (new EquipmentManufacturer())->setClub($otherClub)->setName('Foreign maker');
        $own = (new EquipmentItem())->setClub($ownClub)->setCategory($ownCategory)->setName('Own equipment')->setInventoryNumber('O-1');
        $foreign = (new EquipmentItem())->setClub($otherClub)->setCategory($otherCategory)->setName('Foreign equipment')->setInventoryNumber('F-1');
        foreach ([$ownCategory, $otherCategory, $maker, $own, $foreign] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $ownId = $own->getId();
        $foreignId = $foreign->getId();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', $this->adminUrl(EquipmentItemCrudController::class));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.datagrid', 'Own equipment');
        self::assertSelectorTextNotContains('table.datagrid', 'Foreign equipment');
        self::assertSelectorNotExists('form[name="admin_club"]');
        foreach ([Crud::PAGE_EDIT, Crud::PAGE_DETAIL] as $action) {
            $this->client->request('GET', $this->adminUrl(EquipmentItemCrudController::class, $action, $foreignId));
            self::assertResponseStatusCodeSame(403);
        }
        $crawler = $this->client->request('GET', $this->adminUrl(EquipmentItemCrudController::class, Crud::PAGE_NEW));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="EquipmentItem[club]"][disabled]');
        self::assertSelectorExists('select[name="EquipmentItem[category]"] option[value="'.$ownCategory->getId().'"]');
        self::assertSelectorNotExists('select[name="EquipmentItem[category]"] option[value="'.$otherCategory->getId().'"]');
        self::assertSelectorNotExists('select[name="EquipmentItem[manufacturer]"] option[value="'.$maker->getId().'"]');
        $staleForm = $crawler->filter('form[name="EquipmentItem"]')->form();
        $forged = $staleForm->getPhpValues();
        $forged['EquipmentItem']['category'] = (string) $otherCategory->getId();
        $forged['EquipmentItem']['name'] = 'Forged equipment';
        $forged['EquipmentItem']['inventoryNumber'] = 'X-1';
        $this->client->request('POST', $staleForm->getUri(), $forged);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM equipment_item WHERE inventory_number = 'X-1'"));
        $this->client->submit($staleForm, [
            'EquipmentItem[category]' => (string) $ownCategory->getId(),
            'EquipmentItem[inventoryNumber]' => 'O-2',
            'EquipmentItem[name]' => 'New own equipment',
        ]);
        self::assertResponseRedirects();
        self::assertSame($ownClub->getId(), (int) $this->em->getConnection()->fetchOne("SELECT club_id FROM equipment_item WHERE inventory_number = 'O-2'"));
        $crawler = $this->client->request('GET', $this->adminUrl(EquipmentItemCrudController::class, Crud::PAGE_EDIT, $ownId));
        $this->client->submit($crawler->filter('form[name="EquipmentItem"]')->form(), ['EquipmentItem[name]' => 'Updated own equipment']);
        self::assertResponseRedirects();
        self::assertSame('Updated own equipment', $this->em->getConnection()->fetchOne('SELECT name FROM equipment_item WHERE id = ?', [$ownId]));
        foreach ([
            '/admin/equipment-attribute-schema?categoryId='.$otherCategory->getId(),
            '/admin/equipment/inventory-options?club='.$otherClub->getId().'&category='.$otherCategory->getId(),
            '/admin/api/equipment-manufacturers?club='.$otherClub->getId(),
        ] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('GET', '/admin/equipment-attribute-schema?categoryId='.$ownCategory->getId());
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $this->adminUrl(EquipmentItemCrudController::class));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $token = static::getContainer()->get('security.csrf.token_manager')->getToken('ea-batch-action-batchDelete-'.EquipmentItem::class)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        $payload = ['batchActionName' => 'batchDelete', 'entityFqcn' => EquipmentItem::class, 'batchActionCsrfToken' => $token, 'batchActionEntityIds' => [(string) $ownId, (string) $foreignId]];
        $this->client->request('POST', $this->adminUrl(EquipmentItemCrudController::class, 'batchDelete'), $payload);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(3, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM equipment_item'));
        $this->client->request('POST', '/admin/settings/club', ['admin_club' => ['club' => (string) $otherClub->getId()]]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->adminUrl(EquipmentItemCrudController::class));
        self::assertSelectorTextContains('table.datagrid', 'Updated own equipment');
        self::assertSelectorTextNotContains('table.datagrid', 'Foreign equipment');
    }

    public function testEquipmentBatchDeleteCanBeRestoredOnlyWhenCurrentAttributesAllowIt(): void
    {
        $this->em->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        $super = $this->admin('recycle-equipment-super', 'Recycle Equipment', User::ROLE_SUPER_ADMIN);
        $club = $super->getMember()->getClub();
        $category = (new EquipmentCategory())->setClub($club)->setName('Equipment')->setCode('rec');
        $first = (new EquipmentItem())->setClub($club)->setCategory($category)->setName('First item')->setInventoryNumber('REC-1');
        $second = (new EquipmentItem())->setClub($club)->setCategory($category)->setName('Second item')->setInventoryNumber('REC-2');
        foreach ([$category, $first, $second] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $firstId = $first->getId(); $secondId = $second->getId(); $categoryId = $category->getId();
        $this->client->loginUser($super);
        $this->client->request('GET', $this->adminUrl(EquipmentItemCrudController::class));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $token = static::getContainer()->get('security.csrf.token_manager')->getToken('ea-batch-action-batchDelete-'.EquipmentItem::class)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally { $stack->pop(); }
        $this->client->request('POST', $this->adminUrl(EquipmentItemCrudController::class, 'batchDelete'), [
            'batchActionName' => 'batchDelete', 'entityFqcn' => EquipmentItem::class, 'batchActionCsrfToken' => $token,
            'batchActionEntityIds' => [(string) $firstId, (string) $secondId],
        ]);
        self::assertResponseRedirects();
        $this->em->clear();
        self::assertNull($this->em->find(EquipmentItem::class, $firstId));
        self::assertNull($this->em->find(EquipmentItem::class, $secondId));
        self::assertSame(2, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
        $attribute = (new EquipmentAttribute())->setCategory($this->em->find(EquipmentCategory::class, $categoryId))
            ->setCode('required')->setLabel('Required attribute')->setRequired(true);
        $this->em->persist($attribute); $this->em->flush();
        $crawler = $this->client->request('GET', '/admin/recycle-bin');
        $this->client->submit($crawler->selectButton('Wiederherstellen')->first()->form());
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'passt nicht mehr zu den aktuellen Stammdaten');
        self::assertSame(2, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
        $attributeId = $attribute->getId();
        $this->em->remove($this->em->find(EquipmentAttribute::class, $attributeId)); $this->em->flush();
        foreach ([$firstId, $secondId] as $ignored) {
            $crawler = $this->client->request('GET', '/admin/recycle-bin');
            $this->client->submit($crawler->selectButton('Wiederherstellen')->first()->form());
            self::assertResponseRedirects('/admin/recycle-bin', 303);
        }
        $this->em->clear();
        self::assertNotNull($this->em->find(EquipmentItem::class, $firstId));
        self::assertNotNull($this->em->find(EquipmentItem::class, $secondId));
        self::assertSame(0, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
    }

    public function testSingleEquipmentDeleteCanBeRestored(): void
    {
        $this->em->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        $super = $this->admin('recycle-single-super', 'Single Equipment', User::ROLE_SUPER_ADMIN);
        $club = $super->getMember()->getClub();
        $category = (new EquipmentCategory())->setClub($club)->setName('Equipment')->setCode('single');
        $item = (new EquipmentItem())->setClub($club)->setCategory($category)->setName('Single item')->setInventoryNumber('REC-SINGLE');
        $this->em->persist($category); $this->em->persist($item); $this->em->flush();
        $itemId = $item->getId();
        $this->client->loginUser($super);
        $this->client->request('GET', $this->adminUrl(EquipmentItemCrudController::class));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $token = static::getContainer()->get('security.csrf.token_manager')->getToken('ea-delete')->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally { $stack->pop(); }
        $this->client->request('POST', $this->adminUrl(EquipmentItemCrudController::class, 'delete', $itemId), ['token' => $token]);
        self::assertResponseRedirects();
        $this->em->clear();
        self::assertNull($this->em->find(EquipmentItem::class, $itemId));
        self::assertSame(1, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
        $crawler = $this->client->request('GET', '/admin/recycle-bin');
        $this->client->submit($crawler->selectButton('Wiederherstellen')->form());
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->em->clear();
        self::assertNotNull($this->em->find(EquipmentItem::class, $itemId));
    }

    public function testEquipmentDeleteRollsBackRecycleEntryWhenLinkedRecordsBlockIt(): void
    {
        $this->em->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        $super = $this->admin('recycle-blocked-super', 'Blocked Equipment', User::ROLE_SUPER_ADMIN);
        $club = $super->getMember()->getClub();
        $category = (new EquipmentCategory())->setClub($club)->setName('Equipment')->setCode('blocked');
        $unlinked = (new EquipmentItem())->setClub($club)->setCategory($category)->setName('Unlinked item')->setInventoryNumber('REC-FREE');
        $item = (new EquipmentItem())->setClub($club)->setCategory($category)->setName('Linked item')->setInventoryNumber('REC-LINK');
        $record = new \App\Entity\EquipmentAssetRecord($item);
        foreach ([$category, $unlinked, $item, $record] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $unlinkedId = $unlinked->getId(); $itemId = $item->getId();
        $this->client->loginUser($super);
        $this->client->request('GET', $this->adminUrl(EquipmentItemCrudController::class));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $token = static::getContainer()->get('security.csrf.token_manager')->getToken('ea-batch-action-batchDelete-'.EquipmentItem::class)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally { $stack->pop(); }
        $this->client->request('POST', $this->adminUrl(EquipmentItemCrudController::class, 'batchDelete'), [
            'batchActionName' => 'batchDelete', 'entityFqcn' => EquipmentItem::class, 'batchActionCsrfToken' => $token,
            'batchActionEntityIds' => [(string) $unlinkedId, (string) $itemId],
        ]);
        self::assertResponseRedirects();
        self::assertStringContainsString('verknüpfter Datensätze', implode(' ', $this->client->getRequest()->getSession()->getFlashBag()->peek('warning')));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM equipment_item WHERE id = ?', [$itemId]));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM equipment_item WHERE id = ?', [$unlinkedId]));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM recycle_bin_entry WHERE object_type = ? AND object_id = ?', ['equipment_item', $unlinkedId]));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM recycle_bin_entry WHERE object_type = ? AND object_id = ?', ['equipment_item', $itemId]));
    }

    public function testEquipmentMasterDataRespectSelectedClub(): void
    {
        $super = $this->admin('master-super', 'MasterOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('master-other', 'MasterOther', User::ROLE_ADMIN);
        $ownClub = $super->getMember()->getClub();
        $otherClub = $other->getMember()->getClub();
        $ownCategory = (new EquipmentCategory())->setClub($ownClub)->setName('Own category')->setCode('own-master');
        $foreignCategory = (new EquipmentCategory())->setClub($otherClub)->setName('Foreign category')->setCode('foreign-master');
        $ownMaker = (new EquipmentManufacturer())->setClub($ownClub)->setName('Own maker');
        $foreignMaker = (new EquipmentManufacturer())->setClub($otherClub)->setName('Foreign maker');
        $pairs = [
            [EquipmentCategoryCrudController::class, $ownCategory, $foreignCategory],
            [EquipmentManufacturerCrudController::class, $ownMaker, $foreignMaker],
            [EquipmentSubTypeCrudController::class, (new EquipmentSubType())->setClub($ownClub)->setCategory($ownCategory)->setName('Own subtype'), (new EquipmentSubType())->setClub($otherClub)->setCategory($foreignCategory)->setName('Foreign subtype')],
            [EquipmentSizeCrudController::class, (new EquipmentSize())->setClub($ownClub)->setCategory($ownCategory)->setManufacturer($ownMaker)->setName('Own size'), (new EquipmentSize())->setClub($otherClub)->setCategory($foreignCategory)->setManufacturer($foreignMaker)->setName('Foreign size')],
            [EquipmentModelCrudController::class, (new EquipmentModel())->setClub($ownClub)->setCategory($ownCategory)->setManufacturer($ownMaker)->setName('Own model'), (new EquipmentModel())->setClub($otherClub)->setCategory($foreignCategory)->setManufacturer($foreignMaker)->setName('Foreign model')],
            [EquipmentAttributeCrudController::class, (new EquipmentAttribute())->setCategory($ownCategory)->setCode('own-attr')->setLabel('Own attribute'), (new EquipmentAttribute())->setCategory($foreignCategory)->setCode('foreign-attr')->setLabel('Foreign attribute')],
        ];
        foreach ($pairs as [, $own, $foreign]) {
            $this->em->persist($own);
            $this->em->persist($foreign);
        }
        $this->em->flush();
        $this->client->loginUser($super);
        foreach ($pairs as [$controller, $own, $foreign]) {
            $crawler = $this->client->request('GET', $this->adminUrl($controller));
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('table.datagrid', 'Own');
            self::assertSelectorTextNotContains('table.datagrid', 'Foreign');
            foreach ([Crud::PAGE_EDIT, Crud::PAGE_DETAIL] as $action) {
                $this->client->request('GET', $this->adminUrl($controller, $action, $foreign->getId()));
                self::assertResponseStatusCodeSame(403);
            }
        }
        $crawler = $this->client->request('GET', $this->adminUrl(EquipmentModelCrudController::class, Crud::PAGE_NEW));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="EquipmentModel[club]"][disabled]');
        self::assertSelectorExists('select[name="EquipmentModel[category]"] option[value="'.$ownCategory->getId().'"]');
        self::assertSelectorNotExists('select[name="EquipmentModel[category]"] option[value="'.$foreignCategory->getId().'"]');
        self::assertSelectorNotExists('select[name="EquipmentModel[manufacturer]"] option[value="'.$foreignMaker->getId().'"]');
        $form = $crawler->filter('form[name="EquipmentModel"]')->form();
        $forged = $form->getPhpValues();
        $forged['EquipmentModel']['category'] = (string) $foreignCategory->getId();
        $forged['EquipmentModel']['manufacturer'] = (string) $ownMaker->getId();
        $forged['EquipmentModel']['name'] = 'Forged model';
        $this->client->request('POST', $form->getUri(), $forged);
        self::assertResponseStatusCodeSame(422);
        $this->client->submit($form, [
            'EquipmentModel[category]' => (string) $ownCategory->getId(),
            'EquipmentModel[manufacturer]' => (string) $ownMaker->getId(),
            'EquipmentModel[name]' => 'New own model',
        ]);
        self::assertResponseRedirects();
        self::assertSame($ownClub->getId(), (int) $this->em->getConnection()->fetchOne("SELECT club_id FROM equipment_model WHERE name = 'New own model'"));
        $this->client->request('GET', $this->adminUrl(EquipmentModelCrudController::class));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $token = static::getContainer()->get('security.csrf.token_manager')->getToken('ea-batch-action-batchDelete-'.EquipmentModel::class)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        $ownModel = $pairs[4][1];
        $foreignModel = $pairs[4][2];
        $this->client->request('POST', $this->adminUrl(EquipmentModelCrudController::class, 'batchDelete'), [
            'batchActionName' => 'batchDelete', 'entityFqcn' => EquipmentModel::class, 'batchActionCsrfToken' => $token,
            'batchActionEntityIds' => [(string) $ownModel->getId(), (string) $foreignModel->getId()],
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM equipment_model WHERE id IN (?, ?)', [$ownModel->getId(), $foreignModel->getId()]));
        $crawler = $this->client->request('GET', $this->adminUrl(EquipmentModelCrudController::class, Crud::PAGE_NEW));
        $staleForm = $crawler->filter('form[name="EquipmentModel"]')->form();
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        $this->client->submit($selection, ['admin_club[club]' => (string) $otherClub->getId()]);
        self::assertResponseRedirects();
        $this->client->submit($staleForm);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'CSRF-Token');
    }

    public function testEquipmentBookingsRespectSelectedClub(): void
    {
        $super = $this->admin('booking-super', 'BookingOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('booking-other', 'BookingOther', User::ROLE_ADMIN);
        $ownClub = $super->getMember()->getClub();
        $otherClub = $other->getMember()->getClub();
        $ownCategory = (new EquipmentCategory())->setClub($ownClub)->setName('Own loan category')->setCode('loan-own');
        $foreignCategory = (new EquipmentCategory())->setClub($otherClub)->setName('Foreign loan category')->setCode('loan-foreign');
        $ownItem = (new EquipmentItem())->setClub($ownClub)->setCategory($ownCategory)->setName('Own loan item')->setInventoryNumber('LOAN-OWN');
        $foreignItem = (new EquipmentItem())->setClub($otherClub)->setCategory($foreignCategory)->setName('Foreign loan item')->setInventoryNumber('LOAN-FOREIGN');
        $start = new \DateTimeImmutable('+10 days');
        $end = new \DateTimeImmutable('+11 days');
        $ownBooking = (new EquipmentBooking())->setMember($super->getMember())->setStartsAt($start)->setEndsAt($end);
        $ownBooking->addItem((new EquipmentBookingItem())->setEquipmentItem($ownItem));
        $foreignBooking = (new EquipmentBooking())->setMember($other->getMember())->setStartsAt($start)->setEndsAt($end);
        $foreignBooking->addItem((new EquipmentBookingItem())->setEquipmentItem($foreignItem));
        $ownReservation = (new EquipmentReservation())->setMember($super->getMember())->setEquipmentItem($ownItem)->setStartsAt($start)->setEndsAt($end);
        $foreignReservation = (new EquipmentReservation())->setMember($other->getMember())->setEquipmentItem($foreignItem)->setStartsAt($start)->setEndsAt($end);
        foreach ([$ownCategory, $foreignCategory, $ownItem, $foreignItem, $ownBooking, $foreignBooking, $ownReservation, $foreignReservation] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->client->loginUser($super);
        $this->client->request('GET', $this->adminUrl(EquipmentBookingCrudController::class));
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $this->adminUrl(EquipmentBookingCrudController::class, Crud::PAGE_DETAIL, $foreignBooking->getId()));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->adminUrl(EquipmentReservationCrudController::class));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.datagrid', 'LOAN-OWN');
        self::assertSelectorTextNotContains('table.datagrid', 'LOAN-FOREIGN');
        $this->client->request('GET', $this->adminUrl(EquipmentReservationCrudController::class, Crud::PAGE_DETAIL, $foreignReservation->getId()));
        self::assertResponseStatusCodeSame(403);

        $crawler = $this->client->request('GET', '/admin/de/equipment-booking-basket');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[value="equipment:'.$ownItem->getId().'"]');
        self::assertSelectorNotExists('input[value="equipment:'.$foreignItem->getId().'"]');
        self::assertSelectorNotExists('select[name="member_id"] option[value="'.$other->getMember()->getId().'"]');
        $basket = $crawler->filter('#equipment-basket-form')->form();
        $params = $basket->getPhpValues();
        $params['member_id'] = (string) $other->getMember()->getId();
        $params['starts_at'] = '2030-01-01T10:00';
        $params['ends_at'] = '2030-01-02T10:00';
        $params['asset_ids'] = ['equipment:'.$foreignItem->getId()];
        $this->client->request('POST', $basket->getUri(), $params);
        self::assertResponseStatusCodeSame(403);
        $params['member_id'] = (string) $super->getMember()->getId();
        $this->client->request('POST', $basket->getUri(), $params);
        self::assertResponseStatusCodeSame(403);
        $params['asset_ids'] = ['equipment:'.$ownItem->getId()];
        $this->client->request('POST', $basket->getUri(), $params);
        self::assertResponseRedirects();
        self::assertSame(3, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM equipment_booking'));

        $crawler = $this->client->request('GET', $this->adminUrl(EquipmentReservationCrudController::class, Crud::PAGE_DETAIL, $ownReservation->getId()));
        self::assertResponseIsSuccessful();
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $tokens = static::getContainer()->get('security.csrf.token_manager');
            $token = $tokens->getToken('equipment_loan_issue_'.$foreignReservation->getId().'_'.$ownClub->getId())->getValue();
            $positionToken = $tokens->getToken('equipment_booking_add_'.$foreignBooking->getId().'_'.$ownClub->getId())->getValue();
            $actionToken = $tokens->getToken('equipment_booking_item_action_'.$ownClub->getId())->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        $this->client->request('POST', '/admin/equipment-loan/'.$foreignReservation->getId().'/issue', ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/equipment-booking/add-position', [
            '_token' => $positionToken, 'booking_id' => $foreignBooking->getId(), 'equipment_item_id' => $ownItem->getId(),
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/de/equipment-booking/equipment-booking-item-action', [
            '_token' => $actionToken, 'booking_id' => $foreignBooking->getId(),
            'line_id' => $foreignBooking->getItems()->first()->getId(), 'operation' => 'issue',
        ]);
        self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request('GET', '/admin/de/equipment-booking-basket');
        $staleBasket = $crawler->filter('#equipment-basket-form')->form();
        $crawler = $this->client->request('GET', $this->adminUrl(EquipmentBookingCrudController::class));
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        $this->client->submit($selection, ['admin_club[club]' => (string) $otherClub->getId()]);
        self::assertResponseRedirects();
        $this->client->submit($staleBasket);
        self::assertResponseStatusCodeSame(403);
    }

    public function testEquipmentManagerPortalUsesSelectedClub(): void
    {
        $this->em->getConnection()->executeStatement('CREATE TABLE equipment_cash_correction (id INTEGER PRIMARY KEY AUTOINCREMENT, club_id INT NOT NULL, source_type VARCHAR(20), source_id INT, direction VARCHAR(10), amount_cents INT, reason VARCHAR(500), created_by VARCHAR(180), created_at DATETIME)');
        $super = $this->admin('equipment-portal-super', 'PortalOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('equipment-portal-other', 'PortalOther', User::ROLE_ADMIN);
        $ownClub = $super->getMember()->getClub();
        $otherClub = $other->getMember()->getClub();
        $ownCategory = (new EquipmentCategory())->setClub($ownClub)->setName('Portal own category')->setCode('portal-own');
        $otherCategory = (new EquipmentCategory())->setClub($otherClub)->setName('Portal foreign category')->setCode('portal-other');
        $ownItem = (new EquipmentItem())->setClub($ownClub)->setCategory($ownCategory)->setName('Portal own asset')->setInventoryNumber('PORTAL-OWN');
        $otherItem = (new EquipmentItem())->setClub($otherClub)->setCategory($otherCategory)->setName('Portal foreign asset')->setInventoryNumber('PORTAL-FOREIGN');
        foreach ([$ownCategory, $otherCategory, $ownItem, $otherItem] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/equipment-manager/loans/direct');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', $ownClub->getName());
        self::assertSelectorTextContains('body', 'PORTAL-OWN');
        self::assertSelectorTextNotContains('body', 'PORTAL-FOREIGN');
        $staleForm = $crawler->filter('#reservation-form')->form();
        $crawler = $this->client->request('GET', '/equipment-manager/compressor-log');
        $staleLog = $crawler->filter('main form[method="post"]')->first()->form();
        $crawler = $this->client->request('GET', $this->adminUrl(TeamCrudController::class));
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        $this->client->submit($selection, ['admin_club[club]' => (string) $otherClub->getId()]);
        self::assertResponseRedirects();
        $this->client->submit($staleForm);
        self::assertResponseStatusCodeSame(403);
        $this->client->submit($staleLog);
        self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request('GET', '/equipment-manager/loans/direct');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', $otherClub->getName());
        self::assertSelectorTextContains('body', 'PORTAL-FOREIGN');
        self::assertSelectorTextNotContains('body', 'PORTAL-OWN');
        $form = $crawler->filter('#reservation-form')->form();
        $params = $form->getPhpValues();
        $params['member_id'] = (string) $other->getMember()->getId();
        $params['items'] = ['item:'.$otherItem->getId()];
        $params['end'] = (new \DateTimeImmutable('tomorrow'))->format('Y-m-d');
        $this->client->request('POST', $form->getUri(), $params);
        self::assertResponseRedirects();
        self::assertSame($other->getMember()->getId(), (int) $this->em->getConnection()->fetchOne('SELECT member_id FROM equipment_booking'));
        $this->client->request('GET', '/equipment-manager/inventory/equipment/'.$ownItem->getId());
        self::assertResponseStatusCodeSame(404);
        foreach (['/equipment-manager', '/equipment-manager/inventory', '/equipment-manager/tuv',
            '/equipment-manager/cashbook', '/equipment-manager/cashbook/payouts', '/equipment-manager/cashbook/closing',
            '/equipment-manager/compressor-log', '/equipment-manager/compressor-evenings'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', $otherClub->getName());
        }
    }

    public function testEquipmentManagerUsesSelectedLanguage(): void
    {
        $super = $this->admin('equipment-language-super', 'LanguageClub', User::ROLE_SUPER_ADMIN);
        $tank = (new Tank())->setClub($super->getMember()->getClub())->setInventory('LANG-TANK')
            ->setSerialnumber('LANG-SERIAL')->setSize(12)->setLastCheckDate(new \DateTime('2025-01-01'));
        $fill = new \App\Entity\CompressorFillLog($super->getMember()->getClub(), $super, 'LANG-TANK', 'COMPRESSOR', 40, 200);
        $charge = new \App\Entity\EquipmentFillCharge($super->getMember()->getClub(), $fill, 350);
        $this->em->persist($tank);
        $this->em->persist($fill);
        $this->em->persist($charge);
        $this->em->flush();
        $this->client->loginUser($super);
        foreach ([
            'de' => ['Gerätewart – Übersicht', 'Direktausleihe am Schalter', 'Jetzt Direktausleihe anlegen?', 'Bitte 1 bis 30 verschiedene Gegenstände auswählen.', 'TÜV-Termin planen', 'Gerätewart – Tauchflaschen', 'Inventar und Gerätewart', 'Einsatzbereit', 'Kontrollierte Wiederfreigabe', 'Eine Begründung mit 10 bis 2000 Zeichen ist erforderlich.', 'Abrechnung der Füllungen', 'Einzelfüllung', 'Füllung ist kostenlos, schon bezahlt oder Zahlungsart ungültig.'],
            'en' => ['Equipment manager – overview', 'Walk-in loan at the counter', 'Create this loan now?', 'Select between 1 and 30 different items.', 'Plan an inspection', 'Equipment manager – diving cylinders', 'Inventory and equipment management', 'Ready for use', 'Controlled release', 'A reason of 10 to 2000 characters is required.', 'Filling charges', 'Single fill', 'The fill is free, already paid, or the payment method is invalid.'],
            'fr' => ['Responsable du matériel – aperçu', 'Prêt au guichet', 'Créer ce prêt maintenant ?', 'Choisissez entre 1 et 30 articles différents.', 'Planifier une inspection', 'Responsable du matériel – bouteilles de plongée', 'Inventaire et gestion du matériel', 'Prêt à l’emploi', 'Remise en service contrôlée', 'Un motif de 10 à 2000 caractères est requis.', 'Facturation des gonflages', 'Gonflage individuel', 'Le gonflage est gratuit, déjà payé ou le mode de paiement est invalide.'],
            'es' => ['Responsable de equipo – resumen', 'Préstamo en el mostrador', '¿Crear el préstamo ahora?', 'Seleccione entre 1 y 30 artículos diferentes.', 'Planificar una inspección', 'Responsable de equipo – botellas de buceo', 'Inventario y gestión de equipo', 'Listo para usar', 'Habilitación controlada', 'Se requiere un motivo de 10 a 2000 caracteres.', 'Cobro de cargas', 'Carga individual', 'La carga es gratuita, ya está pagada o la forma de pago no es válida.'],
        ] as $locale => [$dashboard, $direct, $confirmation, $error, $plan, $tanks, $inventory, $ready, $release, $reasonError, $billing, $fillLabel, $fillError]) {
            $url = str_replace('/admin/de/', '/admin/'.$locale.'/', $this->adminUrl(TeamCrudController::class));
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $this->client->request('GET', '/equipment-manager');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $dashboard);
            $crawler = $this->client->request('GET', '/equipment-manager/loans/direct');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $direct);
            self::assertSame(1, preg_match('/confirm: ("(?:\\\\.|[^"\\\\])*")/', $this->client->getResponse()->getContent(), $match));
            self::assertStringContainsString($confirmation, json_decode($match[1], true, flags: JSON_THROW_ON_ERROR));
            $form = $crawler->filter('#reservation-form')->form();
            $params = $form->getPhpValues();
            $params['member_id'] = (string) $super->getMember()->getId();
            $this->client->request('POST', $form->getUri(), $params);
            self::assertResponseRedirects();
            $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-danger', $error);
            $this->client->request('GET', '/equipment-manager/tuv/plan');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $plan);
            $this->client->request('GET', '/equipment-manager/tanks');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $tanks);
            self::assertSelectorTextContains('table', $ready);
            $this->client->request('GET', '/equipment-manager/inventory?type=tank');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $inventory);
            self::assertSelectorTextContains('table', $ready);
            $crawler = $this->client->request('GET', '/equipment-manager/tanks/'.$tank->getId());
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', $release);
            $form = $crawler->filter('form[action$="/block"]')->form();
            $params = $form->getPhpValues();
            $params['reason'] = 'short';
            $this->client->request('POST', $form->getUri(), $params);
            self::assertResponseRedirects();
            $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-danger', $reasonError);
            $crawler = $this->client->request('GET', '/equipment-manager/fill-billing');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $billing);
            self::assertSelectorTextContains('table', $fillLabel);
            $form = $crawler->filter('form[action$="/collect"]')->form();
            $params = $form->getPhpValues();
            $params['method'] = 'invalid';
            $this->client->request('POST', $form->getUri(), $params);
            self::assertResponseRedirects();
            $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-danger', $fillError);
        }
    }

    public function testEquipmentCashPagesAndErrorsUseSelectedLanguage(): void
    {
        $super = $this->admin('cash-language-super', 'CashLanguageClub', User::ROLE_SUPER_ADMIN);
        $club = $super->getMember()->getClub();
        $this->em->getConnection()->executeStatement('CREATE TABLE equipment_cash_correction (id INTEGER PRIMARY KEY AUTOINCREMENT, club_id INT NOT NULL, source_type VARCHAR(20), source_id INT, direction VARCHAR(10), amount_cents INT, reason VARCHAR(500), created_by VARCHAR(180), created_at DATETIME)');
        $fill = new \App\Entity\CompressorFillLog($club, $super, 'TEST', 'TEST', 40, 200);
        $charge = new \App\Entity\EquipmentFillCharge($club, $fill, 350);
        $charge->collect('cash', 'tester');
        $payout = new \App\Entity\EquipmentCashPayout($club, 'certification', 'Synthetic recipient', 100, 'tester', 'Synthetic payout', null);
        $this->em->persist($fill);
        $this->em->persist($charge);
        $this->em->persist($payout);
        $this->em->flush();
        $this->em->getConnection()->insert('equipment_cash_correction', [
            'club_id' => $club->getId(), 'source_type' => 'fill', 'source_id' => $charge->getId(),
            'direction' => 'out', 'amount_cents' => 350, 'reason' => 'Test correction',
            'created_by' => 'tester', 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $this->client->loginUser($super);
        foreach ([
            'de' => ['Gerätewart-Kasse', 'Tagesauswertung der Kassenbewegungen', 'Kassenkorrekturen', 'Barauszahlungen', 'Kassensturz und Tagesabschluss', 'Füllgebühr', 'Art, Beleg-ID und Begründung (10–500 Zeichen) prüfen.', 'Ungültiger Betrag.', 'Abschluss nicht möglich. Datum, Beträge oder bereits bestehende Abschlüsse prüfen.', 'Betrag EUR'],
            'en' => ['Equipment cashbook', 'Daily cash movements report', 'Cash corrections', 'Cash payouts', 'Cash count and daily closing', 'Filling fee', 'Check the type, receipt ID and reason (10–500 characters).', 'Invalid amount.', 'Cannot close. Check the date, amounts and existing closings.', 'Amount EUR'],
            'fr' => ['Caisse du matériel', 'Rapport journalier des mouvements de caisse', 'Corrections de caisse', 'Décaissements', 'Comptage et clôture journalière', 'Frais de gonflage', 'Vérifiez le type, l’ID du justificatif et le motif (10 à 500 caractères).', 'Montant invalide.', 'Clôture impossible. Vérifiez la date, les montants et les clôtures existantes.', 'Montant EUR'],
            'es' => ['Caja de equipo', 'Informe diario de movimientos de caja', 'Correcciones de caja', 'Pagos en efectivo', 'Recuento y cierre diario', 'Tarifa de carga', 'Compruebe el tipo, el ID del justificante y el motivo (10–500 caracteres).', 'Importe no válido.', 'No se puede cerrar. Compruebe la fecha, los importes y los cierres existentes.', 'Importe EUR'],
        ] as $locale => [$journal, $day, $corrections, $payouts, $closing, $fillLabel, $correctionError, $payoutError, $closingError, $csvAmount]) {
            $url = str_replace('/admin/de/', '/admin/'.$locale.'/', $this->adminUrl(TeamCrudController::class));
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $this->client->request('GET', '/equipment-manager/cashbook');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $journal);
            self::assertSelectorTextContains('body', $fillLabel);
            $this->client->request('GET', '/equipment-manager/cashbook/day');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $day);
            self::assertSelectorTextContains('table', $fillLabel);
            self::assertCount(7, $this->client->getCrawler()->filter('tbody tr')->first()->filter('td'));
            $this->client->request('GET', '/equipment-manager/cashbook/day.csv');
            self::assertResponseIsSuccessful();
            $csv = $this->client->getInternalResponse()->getContent();
            self::assertStringContainsString($csvAmount, $csv);
            self::assertStringContainsString($fillLabel, $csv);
            self::assertStringContainsString('payout-'.$payout->getId(), $csv);
            self::assertStringContainsString('correction-1', $csv);

            $crawler = $this->client->request('GET', '/equipment-manager/cashbook/corrections');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $corrections);
            self::assertSelectorTextContains('table', $fillLabel);
            $confirmation = $crawler->filter('main form[method="post"]')->attr('onsubmit');
            self::assertStringStartsWith('return confirm(', $confirmation);
            self::assertIsString(json_decode(substr($confirmation, strlen('return confirm('), -1), true, 512, JSON_THROW_ON_ERROR));
            $form = $crawler->filter('main form[method="post"]')->form();
            self::assertSame('http://localhost/equipment-manager/cashbook/corrections', $form->getUri());
            $params = $form->getPhpValues();
            $params['reference_id'] = '0';
            $params['reason'] = 'bad';
            $this->client->request('POST', $form->getUri(), $params);
            self::assertResponseRedirects('/equipment-manager/cashbook/corrections');
            $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-danger', $correctionError);

            $crawler = $this->client->request('GET', '/equipment-manager/cashbook/payouts');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $payouts);
            $form = $crawler->filter('main form[method="post"]')->form();
            $params = $form->getPhpValues();
            $params['amount'] = 'invalid';
            $this->client->request('POST', $form->getUri(), $params);
            self::assertResponseRedirects();
            $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-danger', $payoutError);

            $crawler = $this->client->request('GET', '/equipment-manager/cashbook/closing');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $closing);
            $form = $crawler->filter('main form[method="post"]')->form();
            $params = $form->getPhpValues();
            $params['opening'] = 'invalid';
            $params['counted'] = '0';
            $this->client->request('POST', $form->getUri(), $params);
            self::assertResponseRedirects();
            $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-danger', $closingError);
        }
        $club = $this->em->getReference(Club::class, $club->getId());
        $this->em->persist(new \App\Entity\EquipmentCashClosing($club, new \DateTimeImmutable('today'), 0, 350, 450, -100, str_repeat('0', 64), 'tester', null, null));
        $this->em->flush();
        foreach ([
            'de' => ['Abgeschlossen am', 'Keine Übergabe dokumentiert'],
            'en' => ['Closed on', 'No handover recorded'],
            'fr' => ['Clôturé le', 'Aucune remise enregistrée'],
            'es' => ['Cerrado el', 'No se registró ninguna entrega'],
        ] as $locale => [$closed, $handover]) {
            $url = str_replace('/admin/de/', '/admin/'.$locale.'/', $this->adminUrl(TeamCrudController::class));
            $this->client->request('GET', $url);
            $this->client->request('GET', '/equipment-manager/cashbook/closing');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', $closed);
            self::assertSelectorTextContains('body', $handover);
        }
    }

    public function testCompressorLogUsesSelectedLanguageForFormsMessagesAndCsv(): void
    {
        $super = $this->admin('compressor-language-super', 'CompressorLanguageClub', User::ROLE_SUPER_ADMIN);
        $this->client->loginUser($super);
        foreach ([
            'de' => ['Kompressor-Fülllogbuch', 'Füllung dokumentieren', 'Alle drei Sicherheitsbestätigungen sind erforderlich.', 'Füllung #', 'Flasche geprüft', 'ja'],
            'en' => ['Compressor filling log', 'Record fill', 'All three safety confirmations are required.', 'Fill #', 'Cylinder checked', 'yes'],
            'fr' => ['Journal de gonflage du compresseur', 'Documenter le gonflage', 'Les trois confirmations de sécurité sont requises.', 'Gonflage n°', 'Bouteille vérifiée', 'oui'],
            'es' => ['Registro de cargas del compresor', 'Documentar carga', 'Se requieren las tres confirmaciones de seguridad.', 'Carga n.º', 'Botella comprobada', 'sí'],
        ] as $locale => [$heading, $button, $error, $success, $csvHeading, $yes]) {
            $url = str_replace('/admin/de/', '/admin/'.$locale.'/', $this->adminUrl(TeamCrudController::class));
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $crawler = $this->client->request('GET', '/equipment-manager/compressor-log');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $heading);
            self::assertSelectorTextContains('main h2', $button);
            $form = $crawler->filter('main form')->form();
            $params = $form->getPhpValues();
            $params['cylinder'] = 'TEST';
            $params['compressor'] = 'TEST';
            $params['start_bar'] = '40';
            $params['end_bar'] = '200';
            $params['fee'] = '0';
            unset($params['cylinder_check'], $params['air_quality_check'], $params['filter_check']);
            $this->client->request('POST', '/equipment-manager/compressor-log', $params);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.alert-danger', $error);
            $params['cylinder_check'] = $params['air_quality_check'] = $params['filter_check'] = '1';
            $this->client->request('POST', '/equipment-manager/compressor-log', $params);
            self::assertResponseRedirects('/equipment-manager/compressor-log');
            $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-success', $success);
            $this->client->request('GET', '/equipment-manager/compressor-log/export.csv');
            self::assertResponseIsSuccessful();
            $csv = $this->client->getInternalResponse()->getContent();
            self::assertStringContainsString($csvHeading, $csv);
            self::assertStringContainsString(';'.$yes.';'.$yes.';'.$yes.';', $csv);
        }
    }

    public function testLoanWorkflowUsesSelectedLanguageForBookingAndMessages(): void
    {
        $super = $this->admin('loan-language-super', 'LoanLanguageClub', User::ROLE_SUPER_ADMIN);
        $club = $super->getMember()->getClub();
        $category = (new EquipmentCategory())->setClub($club)->setCode('loan-test')->setName('Test category');
        $item = (new EquipmentItem())->setClub($club)->setCategory($category)->setInventoryNumber('LOAN-TEST')->setName('Test item')->setRentalFee('5.00');
        $this->em->persist($category);
        $this->em->persist($item);
        $this->em->persist((new \App\Entity\EquipmentAssetRecord($item))->setApprovalRequired(true));
        $this->em->flush();
        $booking = (new EquipmentBooking())->setMember($super->getMember())->setStartsAt(new \DateTimeImmutable('-1 hour'))->setEndsAt(new \DateTimeImmutable('+2 days'));
        $booking->addItem((new EquipmentBookingItem())->setEquipmentItem($item));
        static::getContainer()->get(\App\Service\EquipmentBookingService::class)->saveNew($booking);
        $this->client->loginUser($super);
        foreach ([
            'de' => ['Reservierung genehmigen', 'Voraussichtliche Leihgebühr', 'Alle 1 Gegenstände ausgeben', 'Bitte einen Stornogrund mit 5 bis 500 Zeichen eingeben.', 'Diese Buchung muss zuerst vom Gerätewart genehmigt werden.', 'Es wurde kein weiterer Gegenstand ausgegeben.'],
            'en' => ['Approve reservation', 'Estimated rental fee', 'Issue all 1 items', 'Enter a cancellation reason of 5 to 500 characters.', 'This booking must first be approved by the equipment manager.', 'No additional items were issued.'],
            'fr' => ['Approuver la réservation', 'Frais de location estimés', 'Remettre les 1 articles', 'Saisissez un motif d’annulation de 5 à 500 caractères.', 'Cette réservation doit d’abord être approuvée par le responsable.', 'Aucun article supplémentaire n’a été remis.'],
            'es' => ['Aprobar reserva', 'Tarifa de alquiler estimada', 'Entregar los 1 artículos', 'Introduzca un motivo de cancelación de 5 a 500 caracteres.', 'Esta reserva debe ser aprobada primero por el responsable.', 'No se entregó ningún artículo adicional.'],
        ] as $locale => [$approve, $fee, $issue, $cancelError, $approvalError, $noneIssued]) {
            $url = str_replace('/admin/de/', '/admin/'.$locale.'/', $this->adminUrl(TeamCrudController::class));
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $crawler = $this->client->request('GET', '/equipment-manager/loans');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', $approve);
            self::assertSelectorTextContains('body', $fee);
            self::assertSelectorTextContains('body', $issue);
            $form = $crawler->filter('form[action$="/cancel"]')->form();
            $params = $form->getPhpValues();
            $params['reason'] = 'bad';
            $this->client->request('POST', $form->getUri(), $params);
            self::assertResponseRedirects();
            $crawler = $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-danger', $cancelError);
            $form = $crawler->filter('form[action$="/issue-all"]')->form();
            $confirmation = $crawler->filter('form[action$="/issue-all"]')->attr('onsubmit');
            self::assertStringStartsWith('return confirm(', $confirmation);
            self::assertStringContainsString('1', json_decode(substr($confirmation, strlen('return confirm('), -1), true, 512, JSON_THROW_ON_ERROR));
            $this->client->request('POST', $form->getUri(), $form->getPhpValues());
            self::assertResponseRedirects();
            $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-danger', $approvalError);
            self::assertSelectorTextContains('.alert-danger', $noneIssued);
            $detailUrl = str_replace('/admin/de/', '/admin/'.$locale.'/', $this->adminUrl(EquipmentBookingCrudController::class, Crud::PAGE_DETAIL, $booking->getId()));
            $this->client->request('GET', $detailUrl);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', match ($locale) {
                'de' => 'Reservierte Ausrüstungsgegenstände',
                'en' => 'Reserved equipment items',
                'fr' => 'Articles de matériel réservés',
                'es' => 'Artículos de equipo reservados',
            });
        }
    }

    public function testEquipmentEveningInventoryAndBookingBasketUseSelectedLanguage(): void
    {
        $super = $this->admin('evening-language-super', 'EveningLanguageClub', User::ROLE_SUPER_ADMIN);
        $club = $super->getMember()->getClub();
        $category = (new EquipmentCategory())->setClub($club)->setCode('language')->setName('Language category');
        $item = (new EquipmentItem())->setClub($club)->setCategory($category)->setInventoryNumber('LANG-INV')->setName('Language item')->setRentalFee('5.00');
        $record = new \App\Entity\EquipmentAssetRecord($item);
        $record->record('inventory_updated', 'tester', 'Stammdaten, Lagerort oder Prüfplanung aktualisiert.');
        $session = new \App\Entity\CompressorFillSession($club, $super, 'LANG-COMP', 100, null);
        foreach ([$category, $item, $record, $session] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->client->loginUser($super);
        foreach ([
            'de' => ['Kompressor – Füllabende und Viererfüllungen', 'Nächste Viererfüllung dokumentieren', 'Flaschenvolumen je Flasche erforderlich', 'Füllvorgang dokumentiert: Anzahl Flaschen 1, gemeinsamer Enddruck 200 bar.', 'Fuellabend', 'Inventarakte', 'Inventar aktualisiert', 'Verantwortliche Person erforderlich', 'Neue Ausrüstungsreservierung', 'Mitglied und gueltigen Zeitraum auswaehlen.'],
            'en' => ['Compressor – filling evenings and groups of four', 'Record next group fill', 'Cylinder volume required for each cylinder', 'Fill recorded: number of cylinders 1, common final pressure 200 bar.', 'Filling evening', 'Inventory record', 'Inventory updated', 'Responsible person required', 'New equipment reservation', 'Select a member and a valid period.'],
            'fr' => ['Compresseur – soirées et gonflages par groupes de quatre', 'Documenter le prochain gonflage groupé', 'Volume requis pour chaque bouteille', 'Gonflage documenté : nombre de bouteilles 1, pression finale commune 200 bar.', 'Soirée de gonflage', 'Fiche d’inventaire', 'Inventaire mis à jour', 'Responsable requis', 'Nouvelle réservation de matériel', 'Choisissez un membre et une période valide.'],
            'es' => ['Compresor – jornadas y cargas en grupos de cuatro', 'Documentar la siguiente carga grupal', 'Se requiere el volumen de cada botella', 'Carga documentada: número de botellas 1, presión final común 200 bar.', 'Jornada de carga', 'Ficha de inventario', 'Inventario actualizado', 'Se requiere una persona responsable', 'Nueva reserva de equipo', 'Seleccione un socio y un período válido.'],
        ] as $locale => [$heading, $batchHeading, $volumeError, $batchSuccess, $csvHeading, $inventoryHeading, $history, $maintenanceError, $basket, $basketError]) {
            $crawler = $this->client->request('GET', '/admin/'.$locale.'/equipment-booking-basket');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', $basket);
            $form = $crawler->filter('#equipment-basket-form')->form();
            $this->client->request('POST', $form->getUri(), $form->getPhpValues());
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.alert-danger', $basketError);

            $crawler = $this->client->request('GET', '/equipment-manager/compressor-evenings?session='.$session->getId());
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $heading);
            self::assertSelectorTextContains('body', $batchHeading);
            $batch = $crawler->filter('main form')->reduce(static fn ($node): bool => $node->filter('input[name="action"][value="batch"]')->count() > 0);
            self::assertCount(4, $batch->filter('input[name^="volume_"]'));
            $confirmation = $batch->attr('onsubmit');
            self::assertIsString(json_decode(substr($confirmation, strlen('return confirm('), -1), true, 512, JSON_THROW_ON_ERROR));
            $form = $batch->form();
            $params = $form->getPhpValues();
            $params['cylinder_1'] = 'SYNTHETIC';
            $params['volume_1'] = '';
            $this->client->request('POST', $form->getUri(), $params);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.alert-danger', $volumeError);
            $params['cylinder_1'] = '';
            $params['volume_1'] = '12';
            $this->client->request('POST', $form->getUri(), $params);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('.alert-danger');
            $params['cylinder_1'] = 'SYNTHETIC-'.$locale;
            $params['pressure'] = '200';
            $params['fee'] = '0';
            $params['cylinder_check'] = '1';
            $this->client->request('POST', $form->getUri(), $params);
            self::assertResponseRedirects();
            $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-success', $batchSuccess);
            $this->client->request('GET', '/equipment-manager/compressor-evenings/export.csv');
            self::assertResponseIsSuccessful();
            $csv = $this->client->getInternalResponse()->getContent();
            self::assertStringContainsString($csvHeading, $csv);
            self::assertStringContainsString('SYNTHETIC-'.$locale, $csv);

            $crawler = $this->client->request('GET', '/equipment-manager/inventory/equipment/'.$item->getId());
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $inventoryHeading);
            self::assertSelectorTextContains('body', $history);
            self::assertSelectorTextContains('body', match ($locale) {
                'de' => 'Eigentumsverhältnis',
                'en' => 'Ownership',
                'fr' => 'Propriété',
                'es' => 'Propiedad',
            });
            $form = $crawler->filter('form[action$="/maintenance"]')->eq(1)->form();
            $params = $form->getPhpValues();
            $params['responsible'] = '';
            $params['description'] = 'Synthetic maintenance description';
            $this->client->request('POST', $form->getUri(), $params);
            self::assertResponseRedirects();
            $this->client->followRedirect();
            self::assertSelectorTextContains('.alert-danger', $maintenanceError);
        }
    }

    public function testEquipmentManagerCylinderFormsSubmitToCorrectRoutes(): void
    {
        $super = $this->admin('equipment-forms-super', 'FormsClub', User::ROLE_SUPER_ADMIN);
        $tank = (new \App\Entity\Tank())->setClub($super->getMember()->getClub())
            ->setInventory('FORMS-TANK')->setSerialnumber('FORMS')->setSize(12)->setLastCheckDate(new \DateTime('2025-01-01'));
        $this->em->persist($tank);
        $this->em->flush();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/equipment-manager/tanks/'.$tank->getId().'/inspection');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action$="/inspection"]')->form();
        $this->client->submit($form, [
            'performed_at' => '2026-01-01',
            'next_at' => '2028-07-01',
            'reference' => 'Inspected and recorded by test provider',
        ]);
        self::assertResponseRedirects();
        self::assertSame('2026-01-01', $this->em->getConnection()->fetchOne('SELECT last_check_date FROM tank WHERE id = ?', [$tank->getId()]));
        $crawler = $this->client->request('GET', '/equipment-manager/tanks/'.$tank->getId().'/maintenance');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action$="/maintenance"]')->form();
        $this->client->submit($form, ['description' => 'Valve repair required for this cylinder']);
        self::assertResponseRedirects();
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM tank_maintenance_order'));
    }

    public function testTuvOperationsAreTranslatedInAllLocales(): void
    {
        $super = $this->admin('tuv-translation-super', 'TuvTranslation', User::ROLE_SUPER_ADMIN);
        $check = new \App\Entity\TankCheck();
        $booking = (new \App\Entity\MemberTankCheckBooking())->setMember($super->getMember())->setTankCheck($check);
        $handover = new \App\Entity\TuvHandover($booking, 'sent', 'fixture', null);
        $notification = new \App\Entity\TuvNotification($booking, 'translation-test', 'test@example.invalid', 'Fixture', 'Fixture');
        foreach ([$check, $booking, $handover, $notification] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $this->client->loginUser($super);
        foreach ([
            'de' => ['TÜV-Abwicklung', 'An Prüfstelle übergeben', 'Vorgemerkt', 'Zustand / Bemerkung'],
            'en' => ['Inspection processing', 'Hand over to inspection provider', 'Queued', 'Condition / note'],
            'fr' => ['Gestion des inspections', 'Remettre à l’organisme d’inspection', 'En attente', 'État / remarque'],
            'es' => ['Gestión de inspecciones', 'Entregar a la entidad inspectora', 'En cola', 'Estado / observación'],
        ] as $locale => [$heading, $event, $state, $placeholder]) {
            $this->client->request('GET', '/admin/'.$locale);
            $url = (clone static::getContainer()->get(AdminUrlGenerator::class))->unsetAll()
                ->setDashboard(DashboardController::class)
                ->setController(\App\Controller\Admin\MemberTankCheckBookingCrudController::class)
                ->setAction('operations')->setEntityId($booking->getId())->set('_locale', $locale)->generateUrl();
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', $heading);
            self::assertSelectorTextContains('table', $event);
            self::assertSelectorTextContains('body', $state);
            self::assertSame($placeholder, $crawler->filter('textarea[name="notes"]')->attr('placeholder'));
            $handler = $crawler->filter('form[action^="/admin/tuv/invoice/issue/"]')->attr('onsubmit');
            self::assertMatchesRegularExpression('/^return confirm\((.*)\)$/', $handler);
            preg_match('/^return confirm\((.*)\)$/', $handler, $match);
            self::assertSame(
                static::getContainer()->get('translator')->trans('Rechnungsdatensatz unwiderruflich erstellen?', [], 'messages', $locale),
                json_decode($match[1], true, 512, JSON_THROW_ON_ERROR)
            );
        }
    }

    public function testEquipmentManagerTuvRejectsInconsistentBookings(): void
    {
        $super = $this->admin('tuv-scope-super', 'TuvOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('tuv-scope-other', 'TuvOther', User::ROLE_ADMIN);
        $clubTank = (new \App\Entity\Tank())->setClub($super->getMember()->getClub())
            ->setInventory('TUV-OWN')->setSerialnumber('OWN')->setSize(12)->setLastCheckDate(new \DateTime());
        $ownMemberTank = (new \App\Entity\MemberTank())->setMember($super->getMember())->setLabel('TUV-MEMBER-OWN')->setSerialNumber('OWN-MEMBER');
        $foreignMemberTank = (new \App\Entity\MemberTank())->setMember($other->getMember())->setLabel('TUV-MEMBER-FOREIGN')->setSerialNumber('FOREIGN');
        $check = new \App\Entity\TankCheck();
        $clubBooking = (new \App\Entity\MemberTankCheckBooking())->setClubTank($clubTank)->setTankCheck($check)->setStatus('completed');
        $result = new \App\Entity\MemberTankCheckResult($clubBooking);
        $memberBooking = (new \App\Entity\MemberTankCheckBooking())->setMember($super->getMember())->setMemberTank($ownMemberTank)->setTankCheck($check);
        $invalid = (new \App\Entity\MemberTankCheckBooking())->setMember($super->getMember())->setMemberTank($foreignMemberTank)->setTankCheck($check)->setStatus('returned');
        foreach ([$clubTank, $ownMemberTank, $foreignMemberTank, $check, $clubBooking, $memberBooking, $invalid, $result] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->client->loginUser($super);
        $this->client->request('GET', '/equipment-manager/tuv');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'TUV-OWN');
        self::assertSelectorTextContains('body', 'TUV-MEMBER-OWN');
        self::assertSelectorTextNotContains('body', 'TUV-MEMBER-FOREIGN');
        $this->client->request('GET', '/equipment-manager/tuv/booking/'.$invalid->getId().'/result');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/equipment-manager/tuv/booking/'.$clubBooking->getId().'/result');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Prüfergebnis bereits erfasst');
    }

    public function testRegulatorModelOptionsRespectSelectedClub(): void
    {
        $super = $this->admin('regulator-options-super', 'ModelsOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('regulator-options-other', 'ModelsOther', User::ROLE_ADMIN);
        $ownClub = $super->getMember()->getClub();
        $otherClub = $other->getMember()->getClub();
        $ownManufacturer = (new \App\Entity\EquipmentManufacturer())->setClub($ownClub)->setName('Own manufacturer');
        $otherManufacturer = (new \App\Entity\EquipmentManufacturer())->setClub($otherClub)->setName('Other manufacturer');
        $model = (new \App\Entity\RegulatorModel())->setClub($ownClub)->setManufacturer($ownManufacturer)->setName('Own model');
        $otherModel = (new \App\Entity\RegulatorModel())->setClub($otherClub)->setManufacturer($otherManufacturer)->setName('Other model');
        $invalid = (new \App\Entity\RegulatorModel())->setClub($ownClub)->setManufacturer($otherManufacturer)->setName('Inconsistent model');
        foreach ([$ownManufacturer, $otherManufacturer, $model, $otherModel, $invalid] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->client->loginUser($super);
        $this->client->request('GET', '/admin/api/regulator-model-options', ['club' => $ownClub->getId(), 'manufacturer' => $ownManufacturer->getId()]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Own model', $this->client->getResponse()->getContent());
        $this->client->request('GET', '/admin/api/regulator-model-options', ['club' => $otherClub->getId(), 'manufacturer' => $otherManufacturer->getId()]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/api/regulator-model-options', ['club' => $ownClub->getId(), 'manufacturer' => $otherManufacturer->getId()]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Inconsistent model', $this->client->getResponse()->getContent());
    }

    public function testLegacyScheduleEditingRespectsSelectedClub(): void
    {
        $super = $this->admin('legacy-schedule-super', 'ScheduleOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('legacy-schedule-other', 'ScheduleOther', User::ROLE_ADMIN);
        $ownCourse = (new Courses())->setClub($super->getMember()->getClub())->setTitle('Legacy own course')->setCategory('beginner');
        $foreignCourse = (new Courses())->setClub($other->getMember()->getClub())->setTitle('Legacy foreign course')->setCategory('beginner');
        $own = (new Schedule())->setCourses($ownCourse)->setTitle('Own schedule')->setStartDate(new \DateTime('2026-11-10'));
        $foreign = (new Schedule())->setCourses($foreignCourse)->setTitle('Foreign schedule')->setStartDate(new \DateTime('2026-11-10'));
        foreach ([$ownCourse, $foreignCourse, $own, $foreign] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->client->loginUser($super);
        $this->client->request('GET', '/schedule/new');
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="Schedule[courses]"] option[value="'.$ownCourse->getId().'"]');
        self::assertSelectorNotExists('select[name="Schedule[courses]"] option[value="'.$foreignCourse->getId().'"]');
        $this->client->request('GET', '/schedule/'.$foreign->getId().'/edit');
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/schedule/'.$foreign->getId());
        self::assertResponseStatusCodeSame(410);
        $this->client->request('GET', '/schedule/'.$own->getId().'/edit');
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testTankAndRegulatorCrudsRespectSelectedClub(): void
    {
        $super = $this->admin('assets-crud-super', 'AssetsOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('assets-crud-other', 'AssetsOther', User::ROLE_ADMIN);
        $ownClub = $super->getMember()->getClub();
        $otherClub = $other->getMember()->getClub();
        $ownManufacturer = (new EquipmentManufacturer())->setClub($ownClub)->setName('Own asset manufacturer');
        $otherManufacturer = (new EquipmentManufacturer())->setClub($otherClub)->setName('Foreign asset manufacturer');
        $ownFirst = (new \App\Entity\RegulatorModel())->setClub($ownClub)->setManufacturer($ownManufacturer)->setName('Own first');
        $ownSecond = (new \App\Entity\RegulatorModel())->setClub($ownClub)->setManufacturer($ownManufacturer)->setStage('second')->setName('Own second');
        $otherFirst = (new \App\Entity\RegulatorModel())->setClub($otherClub)->setManufacturer($otherManufacturer)->setName('Foreign first');
        $otherSecond = (new \App\Entity\RegulatorModel())->setClub($otherClub)->setManufacturer($otherManufacturer)->setStage('second')->setName('Foreign second');
        $own = (new \App\Entity\Regulator())->setClub($ownClub)->setManufacturer($ownManufacturer)->setFirstStageModel($ownFirst)->setPrimarySecondStageModel($ownSecond)->setInventoryNumber('REG-OWN')->setFirstStageSerial('OWN');
        $foreign = (new \App\Entity\Regulator())->setClub($otherClub)->setManufacturer($otherManufacturer)->setFirstStageModel($otherFirst)->setPrimarySecondStageModel($otherSecond)->setInventoryNumber('REG-FOREIGN')->setFirstStageSerial('FOREIGN');
        $ownTank = (new \App\Entity\Tank())->setClub($ownClub)->setInventory('TANK-OWN')->setSerialnumber('OWN')->setSize(12)->setLastCheckDate(new \DateTime());
        $foreignTank = (new \App\Entity\Tank())->setClub($otherClub)->setInventory('TANK-FOREIGN')->setSerialnumber('FOREIGN')->setSize(12)->setLastCheckDate(new \DateTime());
        foreach ([$ownManufacturer, $otherManufacturer, $ownFirst, $ownSecond, $otherFirst, $otherSecond, $own, $foreign, $ownTank, $foreignTank] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->client->loginUser($super);
        foreach ([
            [\App\Controller\Admin\TankCrudController::class, $ownTank, $foreignTank, 'TANK-OWN', 'TANK-FOREIGN'],
            [\App\Controller\Admin\RegulatorCrudController::class, $own, $foreign, 'REG-OWN', 'REG-FOREIGN'],
            [\App\Controller\Admin\RegulatorModelCrudController::class, $ownFirst, $otherFirst, 'Own first', 'Foreign first'],
        ] as [$controller, $ownEntity, $foreignEntity, $ownText, $foreignText]) {
            $this->client->request('GET', $this->adminUrl($controller));
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('table.datagrid', $ownText);
            self::assertSelectorTextNotContains('table.datagrid', $foreignText);
            foreach ([Crud::PAGE_EDIT, Crud::PAGE_DETAIL] as $action) {
                $this->client->request('GET', $this->adminUrl($controller, $action, $foreignEntity->getId()));
                self::assertResponseStatusCodeSame(403);
            }
            $this->client->request('GET', $this->adminUrl($controller, Crud::PAGE_NEW));
            self::assertResponseIsSuccessful();
            $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
            $stack->push($this->client->getRequest());
            try {
                $token = static::getContainer()->get('security.csrf.token_manager')->getToken('ea-batch-action-batchDelete-'.$controller::getEntityFqcn())->getValue();
                $this->client->getRequest()->getSession()->save();
            } finally {
                $stack->pop();
            }
            $this->client->request('POST', $this->adminUrl($controller, 'batchDelete'), [
                'batchActionName' => 'batchDelete', 'entityFqcn' => $controller::getEntityFqcn(), 'batchActionCsrfToken' => $token,
                'batchActionEntityIds' => [(string) $ownEntity->getId(), (string) $foreignEntity->getId()],
            ]);
            self::assertResponseStatusCodeSame(403);
            self::assertNotNull($this->em->find($controller::getEntityFqcn(), $ownEntity->getId()));
        }
        foreach (['tankStatus', 'tankMaintenance', 'clubInspection'] as $action) {
            $this->client->request('GET', $this->adminUrl(\App\Controller\Admin\TankCrudController::class, $action, $foreignTank->getId()));
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('POST', '/admin/tuv/club-tank/'.$foreignTank->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->adminUrl(\App\Controller\Admin\RegulatorCrudController::class, Crud::PAGE_NEW));
        self::assertSelectorNotExists('select[name="Regulator[manufacturer]"] option[value="'.$otherManufacturer->getId().'"]');
        self::assertSelectorNotExists('select[name="Regulator[firstStageModel]"] option[value="'.$otherFirst->getId().'"]');
        $crawler = $this->client->request('GET', $this->adminUrl(\App\Controller\Admin\RegulatorModelCrudController::class, Crud::PAGE_NEW));
        self::assertSelectorNotExists('select[name="RegulatorModel[manufacturer]"] option[value="'.$otherManufacturer->getId().'"]');
        $form = $crawler->filter('form[name="RegulatorModel"]')->form();
        $this->client->submit($form, ['RegulatorModel[manufacturer]' => (string) $ownManufacturer->getId(), 'RegulatorModel[stage]' => 'first', 'RegulatorModel[name]' => 'Created model']);
        self::assertResponseRedirects();
        self::assertSame($ownClub->getId(), (int) $this->em->getConnection()->fetchOne("SELECT club_id FROM regulator_model WHERE name = 'Created model'"));
        $crawler = $this->client->request('GET', $this->adminUrl(\App\Controller\Admin\RegulatorModelCrudController::class, Crud::PAGE_NEW));
        $staleForm = $crawler->filter('form[name="RegulatorModel"]')->form();
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        $this->client->submit($selection, ['admin_club[club]' => (string) $otherClub->getId()]);
        self::assertResponseRedirects();
        $this->client->submit($staleForm, ['RegulatorModel[manufacturer]' => (string) $ownManufacturer->getId(), 'RegulatorModel[stage]' => 'first', 'RegulatorModel[name]' => 'Stale model']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM regulator_model WHERE name = 'Stale model'"));
    }

    public function testEquipmentTechnicalDetailsRespectSelectedClub(): void
    {
        $super = $this->admin('equipment-tech-super', 'TechOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('equipment-tech-other', 'TechOther', User::ROLE_ADMIN);
        $ownClub = $super->getMember()->getClub();
        $otherClub = $other->getMember()->getClub();
        $ownCategory = (new EquipmentCategory())->setClub($ownClub)->setName('Tech own category')->setCode('tech-own');
        $otherCategory = (new EquipmentCategory())->setClub($otherClub)->setName('Tech foreign category')->setCode('tech-other');
        $ownItem = (new EquipmentItem())->setClub($ownClub)->setCategory($ownCategory)->setName('Tech own asset')->setInventoryNumber('TECH-OWN');
        $otherItem = (new EquipmentItem())->setClub($otherClub)->setCategory($otherCategory)->setName('Tech foreign asset')->setInventoryNumber('TECH-FOREIGN');
        $own = (new EquipmentRegulatorDetails())->setEquipmentItem($ownItem)->setFirstStageSerial('OWN-SERIAL')->setPrimarySecondStageSerial('OWN-SECOND');
        $foreign = (new EquipmentRegulatorDetails())->setEquipmentItem($otherItem)->setFirstStageSerial('FOREIGN-SERIAL')->setPrimarySecondStageSerial('FOREIGN-SECOND');
        foreach ([$ownCategory, $otherCategory, $ownItem, $otherItem, $own, $foreign] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', $this->adminUrl(EquipmentRegulatorDetailsCrudController::class));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.datagrid', 'OWN-SERIAL');
        self::assertSelectorTextNotContains('table.datagrid', 'FOREIGN-SERIAL');
        foreach ([Crud::PAGE_EDIT, Crud::PAGE_DETAIL] as $action) {
            $this->client->request('GET', $this->adminUrl(EquipmentRegulatorDetailsCrudController::class, $action, $foreign->getId()));
            self::assertResponseStatusCodeSame(403);
        }
        $crawler = $this->client->request('GET', $this->adminUrl(EquipmentRegulatorDetailsCrudController::class, Crud::PAGE_NEW));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="EquipmentRegulatorDetails[equipmentItem]"] option[value="'.$ownItem->getId().'"]');
        self::assertSelectorNotExists('select[name="EquipmentRegulatorDetails[equipmentItem]"] option[value="'.$otherItem->getId().'"]');
        $form = $crawler->filter('form[name="EquipmentRegulatorDetails"]')->form();
        $forged = $form->getPhpValues();
        $forged['EquipmentRegulatorDetails']['equipmentItem'] = (string) $otherItem->getId();
        $forged['EquipmentRegulatorDetails']['firstStageSerial'] = 'FORGED';
        $forged['EquipmentRegulatorDetails']['primarySecondStageSerial'] = 'FORGED2';
        $this->client->request('POST', $form->getUri(), $forged);
        self::assertResponseStatusCodeSame(422);
        $crawler = $this->client->request('GET', $this->adminUrl(EquipmentRegulatorDetailsCrudController::class));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $token = static::getContainer()->get('security.csrf.token_manager')->getToken('ea-batch-action-batchDelete-'.EquipmentRegulatorDetails::class)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        $this->client->request('POST', $this->adminUrl(EquipmentRegulatorDetailsCrudController::class, 'batchDelete'), [
            'batchActionName' => 'batchDelete', 'entityFqcn' => EquipmentRegulatorDetails::class, 'batchActionCsrfToken' => $token,
            'batchActionEntityIds' => [(string) $own->getId(), (string) $foreign->getId()],
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM equipment_regulator_details'));
    }

    public function testCompetitionRosterHidesInconsistentMemberships(): void
    {
        $super = $this->admin('roster-scope-super', 'RosterOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('roster-scope-other', 'RosterOther', User::ROLE_ADMIN);
        $sport = (new Sport())->setClub($super->getMember()->getClub())->setName('Roster sport');
        $team = (new Team())->setSport($sport)->setName('Roster team');
        $own = (new TeamMember())->setMember($super->getMember())->setTeam($team);
        $inconsistent = (new TeamMember())->setMember($other->getMember())->setTeam($team);
        foreach ([$sport, $team, $own, $inconsistent] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->client->loginUser($super);
        $this->client->request('GET', '/admin/teams/'.$team->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', $super->getMember()->getFullName());
        self::assertSelectorTextNotContains('body', $other->getMember()->getFullName());
        $this->client->request('GET', '/admin/teams/roster/'.$inconsistent->getId().'/edit');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTeamAndTeamMemberCrudRespectSelectedClub(): void
    {
        $super = $this->admin('team-scope-super', 'TeamOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('team-scope-other', 'TeamOther', User::ROLE_ADMIN);
        $ownSport = (new Sport())->setClub($super->getMember()->getClub())->setName('Own team sport');
        $otherSport = (new Sport())->setClub($other->getMember()->getClub())->setName('Other team sport');
        $ownTeam = (new Team())->setSport($ownSport)->setName('Own scoped team');
        $otherTeam = (new Team())->setSport($otherSport)->setName('Other scoped team');
        $ownAssignment = (new TeamMember())->setMember($super->getMember())->setTeam($ownTeam);
        $otherAssignment = (new TeamMember())->setMember($other->getMember())->setTeam($otherTeam);
        foreach ([$ownSport, $otherSport, $ownTeam, $otherTeam, $ownAssignment, $otherAssignment] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $ownTeamId = $ownTeam->getId();
        $otherTeamId = $otherTeam->getId();
        $ownAssignmentId = $ownAssignment->getId();
        $otherAssignmentId = $otherAssignment->getId();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', $this->adminUrl(TeamCrudController::class));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table.datagrid', 'Own scoped team');
        self::assertSelectorTextNotContains('table.datagrid', 'Other scoped team');
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        foreach ([
            'de' => 'Mitglieder und Zuordnungen',
            'en' => 'Members and assignments',
            'fr' => 'Membres et affectations',
            'es' => 'Miembros y asignaciones',
        ] as $locale => $heading) {
            $url = str_replace('/admin/de/', '/admin/'.$locale.'/', $this->adminUrl(TeamCrudController::class, Crud::PAGE_DETAIL, $ownTeamId));
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h3', $heading);
        }
        foreach ([
            [TeamCrudController::class, $otherTeamId],
            [TeamMemberCrudController::class, $otherAssignmentId],
        ] as [$controller, $id]) {
            foreach ([Crud::PAGE_EDIT, Crud::PAGE_DETAIL] as $action) {
                $this->client->request('GET', $this->adminUrl($controller, $action, $id));
                self::assertResponseStatusCodeSame(403);
            }
        }
        $this->client->request('GET', $this->adminUrl(TeamMemberCrudController::class));
        self::assertSelectorTextContains('table.datagrid', 'Own scoped team');
        self::assertSelectorTextNotContains('table.datagrid', 'Other scoped team');
        $crawler = $this->client->request('GET', $this->adminUrl(TeamCrudController::class, Crud::PAGE_NEW));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('select[name="Team[sport]"] option[value="'.$otherSport->getId().'"]');
        $staleTeam = $crawler->filter('form[name="Team"]')->form();
        $this->client->submit($staleTeam, ['Team[name]' => 'New scoped team', 'Team[sport]' => (string) $ownSport->getId()]);
        self::assertResponseRedirects();
        self::assertSame($ownSport->getId(), (int) $this->em->getConnection()->fetchOne("SELECT sport_id FROM team WHERE name = 'New scoped team'"));
        $crawler = $this->client->request('GET', $this->adminUrl(TeamMemberCrudController::class, Crud::PAGE_NEW));
        self::assertSelectorNotExists('select[name="TeamMember[member]"] option[value="'.$other->getMember()->getId().'"]');
        self::assertSelectorNotExists('select[name="TeamMember[team]"] option[value="'.$otherTeamId.'"]');
        $staleAssignment = $crawler->filter('form[name="TeamMember"]')->form();
        $this->client->request('GET', '/admin/team-member/sport-check?member='.$other->getMember()->getId().'&team='.$otherTeamId);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->adminUrl(TeamMemberCrudController::class, Crud::PAGE_NEW).'?teamId='.$otherTeamId);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->adminUrl(TeamCrudController::class));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $tokens = static::getContainer()->get('security.csrf.token_manager');
            $teamToken = $tokens->getToken('ea-batch-action-batchDelete-'.Team::class)->getValue();
            $assignmentToken = $tokens->getToken('ea-batch-action-batchDelete-'.TeamMember::class)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        foreach ([
            [TeamCrudController::class, Team::class, $teamToken, $ownTeamId, $otherTeamId, 'team'],
            [TeamMemberCrudController::class, TeamMember::class, $assignmentToken, $ownAssignmentId, $otherAssignmentId, 'team_member'],
        ] as [$controller, $entity, $token, $ownId, $otherId, $table]) {
            $this->client->request('POST', $this->adminUrl($controller, 'batchDelete'), [
                'batchActionName' => 'batchDelete', 'entityFqcn' => $entity, 'batchActionCsrfToken' => $token,
                'batchActionEntityIds' => [(string) $ownId, (string) $otherId],
            ]);
            self::assertResponseStatusCodeSame(403);
            self::assertSame(2, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM $table WHERE id IN (?, ?)", [$ownId, $otherId]));
        }
        $this->client->submit($selection, ['admin_club[club]' => (string) $other->getMember()->getClub()->getId()]);
        self::assertResponseRedirects();
        $this->client->submit($staleTeam);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'CSRF-Token');
        $this->client->submit($staleAssignment);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'CSRF-Token');
        $this->client->request('GET', $this->adminUrl(TeamCrudController::class));
        self::assertSelectorTextContains('table.datagrid', 'Other scoped team');
        self::assertSelectorTextNotContains('table.datagrid', 'Own scoped team');
    }

    public function testInvoiceSettingsFollowSelectedClubAndRejectStaleForms(): void
    {
        $super = $this->admin('invoice-super', 'InvoiceOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('invoice-other', 'InvoiceForeign', User::ROLE_ADMIN);
        $clubId = $super->getMember()->getClub()->getId();
        $otherId = $other->getMember()->getClub()->getId();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/de/invoice-settings');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.list-group', 'invoice-super');
        self::assertSelectorTextNotContains('.list-group', 'invoice-other');
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        foreach (['/admin/de/invoice-settings/'.$otherId, '/admin/tuv/invoice/settings/'.$otherId] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);
            $this->client->request('POST', $path);
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('GET', '/admin/tuv/invoice/settings');
        self::assertResponseRedirects('/admin/de/invoice-settings', 303);
        $this->client->request('GET', '/admin/tuv/invoice/settings/'.$clubId);
        self::assertResponseRedirects('/admin/de/invoice-settings/'.$clubId, 303);
        $this->client->request('POST', '/admin/tuv/invoice/settings/'.$clubId);
        self::assertResponseStatusCodeSame(410);

        $crawler = $this->client->request('GET', '/admin/de/invoice-settings/'.$clubId);
        self::assertResponseIsSuccessful();
        $staleForm = $crawler->filter('form[name="tuv_invoice_settings"]')->form();
        $this->client->request('POST', '/admin/de/invoice-settings/'.$clubId, [
            'tuv_invoice_settings' => ['taxMode' => 'standard', 'taxNumber' => '12345', '_token' => 'invalid'],
        ]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/admin/de/invoice-settings/'.$clubId, ['tax_mode' => 'standard']);
        self::assertResponseStatusCodeSame(400);
        $this->client->submit($staleForm, [
            'tuv_invoice_settings[taxMode]' => 'standard',
            'tuv_invoice_settings[taxNumber]' => '',
            'tuv_invoice_settings[vatId]' => '',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Bitte Steuernummer oder Umsatzsteuer-ID angeben.');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM tuv_invoice_settings'));

        $crawler = $this->client->request('GET', '/admin/de/invoice-settings/'.$clubId);
        $form = $crawler->filter('form[name="tuv_invoice_settings"]')->form();
        $this->client->submit($form, [
            'tuv_invoice_settings[taxMode]' => 'standard',
            'tuv_invoice_settings[taxNumber]' => '12345',
            'tuv_invoice_settings[invoiceNote]' => 'Own note',
            'tuv_invoice_settings[memberAgencyEnabled]' => '1',
        ]);
        self::assertResponseRedirects();
        self::assertSame('12345', $this->em->getConnection()->fetchOne('SELECT tax_number FROM tuv_invoice_settings WHERE club_id = ?', [$clubId]));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT member_agency_enabled FROM tuv_invoice_settings WHERE club_id = ?', [$clubId]));

        $this->client->submit($selection, ['admin_club[club]' => (string) $otherId]);
        self::assertResponseRedirects();
        $this->client->submit($staleForm, [
            'tuv_invoice_settings[taxMode]' => 'standard', 'tuv_invoice_settings[taxNumber]' => 'SHOULD-NOT-SAVE',
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('12345', $this->em->getConnection()->fetchOne('SELECT tax_number FROM tuv_invoice_settings WHERE club_id = ?', [$clubId]));
        $crawler = $this->client->request('GET', '/admin/de/invoice-settings/'.$otherId);
        $this->client->submit($crawler->filter('form[name="tuv_invoice_settings"]')->form(), [
            'tuv_invoice_settings[taxMode]' => 'small_business', 'tuv_invoice_settings[vatId]' => 'DE123',
        ]);
        self::assertResponseRedirects();
        self::assertSame('DE123', $this->em->getConnection()->fetchOne('SELECT vat_id FROM tuv_invoice_settings WHERE club_id = ?', [$otherId]));
        $this->client->loginUser($other);
        foreach (['/admin/de/invoice-settings', '/admin/de/invoice-settings/'.$otherId, '/admin/tuv/invoice/settings', '/admin/tuv/invoice/settings/'.$otherId] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(403);
        }
    }

    public function testEquipmentCenterUsesSelectedClubAndLocale(): void
    {
        $super = $this->admin('center-super', 'CenterOwn', User::ROLE_SUPER_ADMIN);
        $other = $this->admin('center-other', 'CenterOther', User::ROLE_ADMIN);
        foreach ([
            [$super->getMember()->getClub(), 'CENTER-OWN'],
            [$other->getMember()->getClub(), 'CENTER-OTHER'],
            [null, 'CENTER-UNASSIGNED'],
        ] as [$club, $inventory]) {
            $this->em->persist((new Tank())->setClub($club)->setInventory($inventory)->setSerialnumber($inventory)
                ->setSize(12)->setLastCheckDate(new \DateTime('2020-01-01')));
        }
        $this->em->flush();
        $this->client->loginUser($super);
        foreach ([
            'de' => ['Prüfungen mit Handlungsbedarf', 'Unbekannt'],
            'en' => ['Inspections requiring action', 'Unknown'],
            'fr' => ['Inspections nécessitant une action', 'Inconnu'],
            'es' => ['Inspecciones que requieren atención', 'Desconocido'],
        ] as $locale => [$heading, $status]) {
            $crawler = $this->client->request('GET', '/admin/'.$locale.'/equipment-center');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', $heading);
            self::assertSelectorTextContains('table', $status);
            self::assertSelectorTextContains('table', 'CENTER-OWN');
            self::assertSelectorTextNotContains('table', 'CENTER-OTHER');
            self::assertSelectorTextNotContains('table', 'CENTER-UNASSIGNED');
        }
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        $this->client->submit($selection, ['admin_club[club]' => (string) $other->getMember()->getClub()->getId()]);
        self::assertResponseRedirects();
        $this->client->request('GET', '/admin/de/equipment-center');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'CENTER-OTHER');
        self::assertSelectorTextNotContains('table', 'CENTER-OWN');
    }

    public function testDashboardQualificationDataAndGlobalEquipmentActionsRespectClubScope(): void
    {
        $a = $this->admin('a', 'OwnDashboardIdentity', User::ROLE_ADMIN);
        $b = $this->admin('b', 'ForeignDashboardIdentity', User::ROLE_ADMIN);
        $qualification = (new Qualification())->setName('Dashboard test');
        $this->em->persist($qualification);
        foreach ([$a, $b] as $user) {
            $this->em->persist((new MemberQualification())->setMember($user->getMember())
                ->setQualification($qualification)->setValidUntil(new \DateTime('yesterday')));
        }
        $this->em->flush();
        $this->client->loginUser($a);
        $this->client->request('GET', '/admin/de');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'OwnDashboardIdentity');
        self::assertSelectorTextNotContains('body', 'ForeignDashboardIdentity');
        foreach (['/admin/de/equipment-center', '/admin/de/equipment-booking-basket', '/member/', '/instructor/', '/student/'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('GET', $this->adminUrl(MemberCrudController::class, Crud::PAGE_NEW, personId: $b->getPerson()->getId()));
        self::assertResponseStatusCodeSame(403);
    }

    public function testAdministrationMenuAndShortcutsOnlyOfferAccessibleDistinctDestinations(): void
    {
        $admin = $this->admin('menu-admin', 'MenuAdmin', User::ROLE_ADMIN);
        $super = $this->admin('menu-super', 'MenuSuper', User::ROLE_SUPER_ADMIN);
        foreach ([$admin, $super] as $user) {
            $this->client->loginUser($user);
            $crawler = $this->client->request('GET', '/admin/de');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('aside.sidebar', 'Tägliche Verwaltung');
            self::assertSelectorTextContains('aside.sidebar', 'Mitglieder & Verein');
            self::assertSelectorTextContains('aside.sidebar', 'Ausbildungsportal');
            self::assertSelectorNotExists('aside.sidebar .submenu a[href="#"]');
            if ($user->getId() === $admin->getId()) {
                self::assertSelectorTextNotContains('aside.sidebar', 'Stammdaten & Einstellungen');
                self::assertSelectorTextNotContains('aside.sidebar', 'Prüfungsübersicht');
                self::assertSelectorNotExists('aside.sidebar a[href*="/settings/tuv-notifications"]');
                self::assertSelectorNotExists('aside.sidebar a[href*="/invoice-settings"]');
                self::assertSelectorNotExists('[data-dashboard-all-qualifications]');
                self::assertSelectorNotExists('[data-dashboard-metric="expired"] a');
                self::assertSelectorNotExists('[data-dashboard-metric="expiring"] a');
            } else {
                self::assertSelectorTextContains('aside.sidebar', 'Ausbildungsgrundlagen');
                self::assertSelectorTextContains('aside.sidebar', 'Ausrüstungsstammdaten');
                self::assertSelectorTextContains('aside.sidebar', 'System & Einstellungen');
                self::assertSelectorExists('aside.sidebar a[href*="/settings/tuv-notifications"]');
                self::assertSelectorExists('aside.sidebar a[href*="/invoice-settings"]');
                self::assertSelectorExists('[data-dashboard-all-qualifications]');
            }
            $menuUrls = $crawler->filter('aside.sidebar .menu a[href]:not(.submenu-toggle)')->extract(['href']);
            self::assertGreaterThan(5, count($menuUrls));
            self::assertSame(count($menuUrls), count(array_unique($menuUrls)), 'No duplicate sidebar destinations: '.implode(', ', array_keys(array_filter(array_count_values($menuUrls), static fn (int $count): bool => $count > 1))));
            $shortcuts = $crawler->filter('[data-dashboard-shortcuts] a')->extract(['href']);
            self::assertCount(4, $shortcuts);
            foreach (array_unique([...$menuUrls, ...$shortcuts]) as $url) {
                $this->client->request('GET', $url);
                if ($this->client->getResponse()->isRedirect()) {
                    $this->client->followRedirect();
                }
                self::assertResponseIsSuccessful('Visible navigation target: ' . $url);
                self::assertSelectorExists('aside.sidebar', 'Administration layout expected for '.$url);
            }
            $this->client->request('GET', '/admin/settings');
            self::assertResponseIsSuccessful();
            if ($user->getId() === $admin->getId()) {
                self::assertSelectorNotExists('a[href="/admin/de/settings/tuv-notifications"]');
            } else {
                self::assertSelectorExists('a[href="/admin/de/settings/tuv-notifications"]');
            }
        }
    }

    public function testDashboardQueuesCountsAndLimitsRespectClubAndCourseStatus(): void
    {
        $admin = $this->admin('dashboard-own', 'DashboardOwn', User::ROLE_ADMIN);
        $foreign = $this->admin('dashboard-foreign', 'DashboardForeign', User::ROLE_ADMIN);
        $super = $this->admin('dashboard-super', 'DashboardSuper', User::ROLE_SUPER_ADMIN);
        $course = (new Courses())->setClub($admin->getMember()->getClub())->setTitle('Own active course')
            ->setCategory('training')->setStatus(CourseStatus::OPEN);
        $running = (new Courses())->setClub($admin->getMember()->getClub())->setTitle('Own running course')
            ->setCategory('training')->setStatus(CourseStatus::RUNNING);
        $foreignCourse = (new Courses())->setClub($foreign->getMember()->getClub())->setTitle('Foreign active course')
            ->setCategory('training')->setStatus(CourseStatus::OPEN);
        foreach ([$course, $running, $foreignCourse] as $item) { $this->em->persist($item); }
        for ($i = 0; $i < 6; ++$i) {
            $application = new MembershipApplication($admin->getMember()->getClub());
            $application->setFirstname('Own application ' . $i);
            $application->setLastname('Diver');
            $application->setBirthday(new \DateTimeImmutable('2000-01-01'));
            $application->setEmail('application-' . $i . '@example.invalid');
            $application->setStreet('Test Street 1');
            $application->setPostalCode('12345');
            $application->setCity('Test City');
            $this->em->persist($application);
            $qualification = (new Qualification())->setName('Expired qualification ' . $i);
            $this->em->persist($qualification);
            $this->em->persist((new MemberQualification())->setMember($admin->getMember())->setQualification($qualification)
                ->setValidUntil(new \DateTime('-' . ($i + 1) . ' days')));
            $this->em->persist((new Schedule())->setCourses($course)->setTitle('Own session ' . $i)
                ->setStartDate(new \DateTime('+' . ($i + 2) . ' days'))->setStartTime(new \DateTime('10:00')));
        }
        foreach ([CourseStatus::DRAFT, CourseStatus::COMPLETED, CourseStatus::CANCELLED] as $status) {
            $hidden = (new Courses())->setClub($admin->getMember()->getClub())->setTitle('Hidden course ' . $status->value)
                ->setCategory('training')->setStatus($status);
            $this->em->persist($hidden);
            $this->em->persist((new Schedule())->setCourses($hidden)->setTitle('Hidden session ' . $status->value)
                ->setStartDate(new \DateTime('tomorrow')));
        }
        $this->em->persist((new Schedule())->setCourses($course)->setTitle('Past session')
            ->setStartDate(new \DateTime('yesterday')));
        $this->em->persist((new Schedule())->setCourses($foreignCourse)->setTitle('Foreign session')
            ->setStartDate(new \DateTime('tomorrow')));
        $application = new MembershipApplication($foreign->getMember()->getClub());
        $application->setFirstname('Foreign application');
        $application->setBirthday(new \DateTimeImmutable('2000-01-01'));
        $this->em->persist($application);
        $foreignQualification = (new Qualification())->setName('Foreign expired qualification');
        $this->em->persist($foreignQualification);
        $this->em->persist((new MemberQualification())->setMember($foreign->getMember())->setQualification($foreignQualification)
            ->setValidUntil(new \DateTime('yesterday')));
        $decided = new MembershipApplication($admin->getMember()->getClub());
        $decided->setFirstname('Decided application');
        $decided->setBirthday(new \DateTimeImmutable('2000-01-01'));
        $decided->decide(null, 'test', 'Not a pending application');
        $this->em->persist($decided);
        $this->em->flush();
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/de');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-dashboard-metric="courses"] .fs-1', '2');
        self::assertSelectorTextContains('[data-dashboard-metric="applications"] .fs-1', '6');
        self::assertSelectorTextContains('[data-dashboard-metric="expired"] .fs-1', '6');
        self::assertCount(5, $crawler->filter('[data-dashboard-schedules] tbody tr'));
        self::assertCount(5, $crawler->filter('[data-dashboard-applications] tbody tr'));
        self::assertSelectorTextContains('body', 'Own session 0');
        foreach (['Foreign session', 'Foreign application', 'Hidden session', 'Past session', 'Decided application', 'Own session 5', 'Own application 5', 'Expired qualification 0'] as $hidden) {
            self::assertSelectorTextNotContains('body', $hidden);
        }
        foreach ($crawler->filter('[data-dashboard-applications] a, [data-dashboard-schedules] a')->extract(['href']) as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful('Dashboard queue destination: ' . $url);
            self::assertSelectorExists('aside.sidebar');
        }
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/de');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-dashboard-metric="courses"] .fs-1', '0');
        self::assertSelectorTextContains('[data-dashboard-metric="applications"] .fs-1', '0');
        $this->client->submit($crawler->filter('form[name="admin_club"]')->first()->form(), [
            'admin_club[club]' => (string) $admin->getMember()->getClub()->getId(),
        ]);
        $crawler = $this->client->request('GET', '/admin/de');
        self::assertSelectorTextContains('[data-dashboard-metric="courses"] .fs-1', '2');
        self::assertSelectorTextContains('[data-dashboard-metric="applications"] .fs-1', '6');
        self::assertSelectorTextContains('[data-dashboard-metric="expired"] .fs-1', '6');
        self::assertSelectorTextNotContains('body', 'Foreign application');
        self::assertSelectorTextNotContains('body', 'Foreign expired qualification');
        $this->client->submit($crawler->filter('form[name="admin_club"]')->first()->form(), [
            'admin_club[club]' => (string) $foreign->getMember()->getClub()->getId(),
        ]);
        $this->client->request('GET', '/admin/de');
        self::assertSelectorTextContains('[data-dashboard-metric="courses"] .fs-1', '1');
        self::assertSelectorTextContains('[data-dashboard-metric="applications"] .fs-1', '1');
        self::assertSelectorTextContains('[data-dashboard-metric="expired"] .fs-1', '1');
        self::assertSelectorTextContains('[data-dashboard-schedules]', 'Foreign session');
        self::assertSelectorTextContains('body', 'Foreign application');
        self::assertSelectorTextContains('body', 'Foreign expired qualification');
        self::assertSelectorTextNotContains('body', 'Own session');
        self::assertSelectorTextNotContains('body', 'Own application');
    }

    public function testDashboardQualificationLinksDoNotLeakFiltersAndEnglishLabelsAreTranslated(): void
    {
        $super = $this->admin('dashboard-links', 'DashboardLinks', User::ROLE_SUPER_ADMIN);
        $qualification = (new Qualification())->setName('Qualification link test');
        $this->em->persist($qualification);
        $this->em->persist((new MemberQualification())->setMember($super->getMember())->setQualification($qualification)
            ->setValidUntil(new \DateTime('yesterday')));
        $this->em->flush();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/de?validity=expired&query=not-a-dashboard-filter');
        self::assertResponseIsSuccessful();
        $allUrl = $crawler->filter('[data-dashboard-all-qualifications]')->attr('href');
        self::assertStringNotContainsString('validity=', $allUrl);
        self::assertStringNotContainsString('query=', $allUrl);
        foreach (['expired', 'expiring'] as $filter) {
            $url = $crawler->filter('[data-dashboard-metric="' . $filter . '"] a')->attr('href');
            self::assertStringContainsString('validity=' . $filter, $url);
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
        }
        $this->client->request('GET', $allUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Qualification link test');
        $this->client->request('GET', '/admin/en');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#dashboard-shortcuts', 'Quick access');
        self::assertSelectorTextContains('aside.sidebar', 'Daily operations');
        self::assertSelectorTextContains('aside.sidebar', 'Training reference data');
        self::assertSelectorTextNotContains('body', 'Schnellzugriffe');
    }

    public function testInactiveInstructorKeepsFunctionalAccessButNotMemberPrivileges(): void
    {
        $instructor = $this->admin('instructor', 'InactiveInstructor', User::ROLE_INSTRUCTOR);
        $instructor->getMember()->setMembershipStatus(MembershipStatus::SUSPENDED);
        $this->em->flush();
        $this->client->loginUser($instructor);
        $this->client->request('GET', '/my');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/instructor-portal');
        self::assertResponseIsSuccessful();
    }

    public function testGuestPasswordResetIsPersistentAndTokenCannotBeReused(): void
    {
        $guest = (new User())->setUser('reset-guest')->setEmail('reset@example.invalid')
            ->setPassword('old-hash')->setIsVerified(true)
            ->setPerson((new Person())->setFirstname('Reset')->setLastname('Guest'));
        $this->em->persist($guest);
        $this->em->flush();
        $token = static::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($guest);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM reset_password_request'));
        $url = '/reset-password/reset/' . $token->getToken();
        $this->client->request('GET', $url);
        self::assertResponseRedirects('/reset-password/reset');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form')->form(), [
            'change_password_form[plainPassword][first]' => 'New-Test-Password-2026!',
            'change_password_form[plainPassword][second]' => 'New-Test-Password-2026!',
        ]);
        self::assertResponseRedirects('/login');
        $this->em->clear();
        $loaded = $this->em->find(User::class, $guest->getId());
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($loaded, 'New-Test-Password-2026!'));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM reset_password_request'));
        $this->client->request('GET', $url);
        $this->client->followRedirect();
        self::assertResponseRedirects('/reset-password');
    }

    public function testLogoutRequiresPostAndValidCsrf(): void
    {
        $user = $this->admin('logout-member', 'LogoutIdentity', User::ROLE_MEMBER);
        $this->client->loginUser($user);
        $this->client->request('GET', '/logout');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', '/logout', ['_csrf_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/my');
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/my');
        $this->client->submit($crawler->filter('form[action="/logout"]')->form());
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/my');
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testExpiredPasswordResetDoesNotChangeTheAccount(): void
    {
        $guest = (new User())->setUser('expired-reset')->setEmail('expired@example.invalid')->setPassword('unchanged');
        $this->em->persist($guest);
        $this->em->flush();
        $token = static::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($guest);
        $this->em->getConnection()->executeStatement("UPDATE reset_password_request SET expires_at = '2000-01-01 00:00:00'");
        $this->client->request('GET', '/reset-password/reset/' . $token->getToken());
        $this->client->followRedirect();
        self::assertResponseRedirects('/reset-password');
        $this->em->clear();
        self::assertSame('unchanged', $this->em->find(User::class, $guest->getId())->getPassword());
    }

    public function testModifiedEmailConfirmationCannotVerifyAnAccount(): void
    {
        $guest = (new User())->setUser('invalid-confirmation')->setEmail('invalid@example.invalid')->setPassword('unused');
        $this->em->persist($guest);
        $this->em->flush();
        $signature = static::getContainer()->get(VerifyEmailHelperInterface::class)
            ->generateSignature('app_verify_email', (string) $guest->getId(), $guest->getEmail(), ['id' => $guest->getId()]);
        $this->client->request('GET', $signature->getSignedUrl() . '&unexpected=1');
        self::assertResponseRedirects('/register');
        $this->em->clear();
        self::assertFalse($this->em->find(User::class, $guest->getId())->isVerified());
    }

    private function admin(string $login, string $firstname, string $role): User
    {
        $club = (new Club())->setName($login);
        $member = (new Member())->setClub($club)->setFirstname($firstname)->setLastname('Diver')
            ->setBirthday(new \DateTime('2000-01-01'));
        $user = (new User())->setUser($login)->setEmail($login . '@example.invalid')
            ->setPassword('unused-loginUser-fixture')->setIsVerified(true)->setRoles([$role])->setMember($member);
        $this->em->persist($club);
        $this->em->persist($user);
        $this->em->flush();
        return $user;
    }

    private function adminUrl(string $controller, string $action = Crud::PAGE_INDEX, ?int $id = null, ?string $query = null, ?int $personId = null): string
    {
        $url = (clone static::getContainer()->get(AdminUrlGenerator::class))->unsetAll()
            ->setDashboard(DashboardController::class)->setController($controller)->setAction($action)->set('_locale', 'de');
        if ($id !== null) {
            $url->setEntityId($id);
        }
        if ($query !== null) {
            $url->set('query', $query);
        }
        if ($personId !== null) {
            $url->set('personId', $personId);
        }
        return $url->generateUrl();
    }
}
