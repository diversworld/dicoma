<?php

declare(strict_types=1);
namespace App\Tests\Integration;

use App\Entity\{Club, ClubEvent, ClubEventDocument, ClubEventPayment, ClubEventRegistration, ClubFunction, ClubFunctionAssignment, MediaFile, Member, Person, User, WebsiteDisplaySettings, WebsitePublication};
use App\Enum\MembershipStatus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunTestsInSeparateProcesses};
use Symfony\Bundle\FrameworkBundle\{KernelBrowser, Test\WebTestCase};

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ClubEventBookingHttpTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Club $club;
    private User $admin;
    private User $member;
    private User $guest;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) { self::markTestSkipped('pdo_sqlite required.'); }
        foreach (['DATABASE_URL' => 'sqlite:///:memory:', 'MAILER_DSN' => 'null://null', 'PUBLIC_SITE_CLUB_ID' => '1'] as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value; putenv($key.'='.$value);
        }
        $enabled = str_starts_with($this->name(), 'testFunctionModel') ? '1' : '0';
        $_ENV['CLUB_FUNCTION_MEMBERSHIP_ENABLED'] = $_SERVER['CLUB_FUNCTION_MEMBERSHIP_ENABLED'] = $enabled;
        putenv('CLUB_FUNCTION_MEMBERSHIP_ENABLED='.$enabled);
        $this->client = static::createClient(['environment' => 'test']); $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->club = (new Club())->setName('Events club'); $this->em->persist($this->club); $this->em->flush();
        $this->admin = $this->account('admin', true, [User::ROLE_ADMIN]);
        $this->member = $this->account('member', true);
        $this->guest = $this->account('guest', false);
    }

    public function testEventCrudCreatesAndEditsUsingStandardForms(): void
    {
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/de/event-management');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/admin/de/event-management/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form.ea-new-form');
        $form = $this->client->getCrawler()->filter('button.action-saveAndReturn')->form();
        $this->client->submit($form, [
            'ClubEvent[title]' => 'Standard CRUD event',
            'ClubEvent[description]' => 'Meeting',
            'ClubEvent[pricing]' => 'paid',
            'ClubEvent[memberFeeCents]' => '12,50',
            'ClubEvent[guestFeeCents]' => '20,00',
            'ClubEvent[startsAt]' => '2028-06-01T18:00',
            'ClubEvent[endsAt]' => '2028-06-01T20:00',
            'ClubEvent[location]' => 'Clubhouse',
            'ClubEvent[recurrence]' => 'weekly',
            'ClubEvent[recurrenceUntil]' => '2028-06-08',
        ]);
        self::assertResponseRedirects();
        $event = $this->em->getRepository(ClubEvent::class)->findOneBy(['title' => 'Standard CRUD event', 'seriesParent' => null]);
        self::assertNotNull($event);
        self::assertSame(1250, $event->getMemberFeeCents());
        self::assertSame(1, $this->em->getRepository(ClubEvent::class)->count(['seriesParent' => $event]));
        $this->client->request('GET', '/admin/de/event-management/'.$event->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form.ea-edit-form');
        $form = $this->client->getCrawler()->filter('button.action-saveAndReturn')->form();
        $this->client->submit($form, ['ClubEvent[title]' => 'Edited CRUD event']);
        self::assertResponseRedirects();
        self::assertSame('Edited CRUD event', $this->em->find(ClubEvent::class, $event->getId())->getTitle());
        $this->client->request('GET', '/admin/de/event-management');
        self::assertSelectorTextContains('body', 'Edited CRUD event');
        self::assertSelectorExists('tr[data-id="'.$event->getId().'"] .action-bookings');
    }

    public function testEventCrudLinksToExistingLegacyEventsOnlyInSelectedClub(): void
    {
        $otherClub = (new Club())->setName('Other club');
        $foreign = new WebsitePublication($otherClub);
        $foreign->setKind('event');
        $foreign->setTitle('Foreign legacy event');
        $this->em->persist($otherClub);
        $this->em->persist($foreign);
        $this->em->flush();
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/de/event-management');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.action-legacyEvents');

        $legacy = new WebsitePublication($this->club);
        $legacy->setKind('event');
        $legacy->setTitle('Existing legacy event');
        $this->em->persist($legacy);
        $this->em->flush();
        $crawler = $this->client->request('GET', '/admin/de/event-management');
        self::assertResponseIsSuccessful();
        $this->client->click($crawler->filter('.action-legacyEvents')->link());
        if ($this->client->getResponse()->isRedirect()) {
            $this->client->followRedirect();
        }
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Existing legacy event');
        self::assertSelectorTextNotContains('body', 'Foreign legacy event');
    }

    public function testEventCrudProtectsRegisteredEventsAndUsesRecycleBin(): void
    {
        $event = $this->event('paid');
        $id = $event->getId();
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/de/event-management/'.$id.'/edit');
        $form = $this->client->getCrawler()->filter('button.action-saveAndReturn')->form();
        $registration = new ClubEventRegistration($event, $this->guest->getPerson(), 'registered', 2000, 'guest');
        $this->em->persist($registration); $this->em->flush();
        $this->client->submit($form, ['ClubEvent[title]' => 'Blocked update']);
        self::assertResponseStatusCodeSame(409);
        self::assertNotSame('Blocked update', $this->em->find(ClubEvent::class, $id)->getTitle());
        $crawler = $this->client->request('GET', '/admin/de/event-management');
        self::assertSelectorNotExists('tr[data-id="'.$id.'"] .action-edit');
        $url = $crawler->filter('tr[data-id="'.$id.'"] .action-delete')->attr('formaction');
        $token = $crawler->filter('#action-confirmation-form input[name="token"]')->attr('value');
        $this->client->request('GET', '/admin/de/event-management/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.action-edit');
        $this->client->request('POST', $url, ['token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $url, ['token' => $token]);
        self::assertResponseRedirects();
        self::assertNotNull($this->em->find(ClubEvent::class, $id));

        $empty = $this->event('paid');
        $emptyId = $empty->getId();
        $crawler = $this->client->request('GET', '/admin/de/event-management');
        $url = $crawler->filter('tr[data-id="'.$emptyId.'"] .action-delete')->attr('formaction');
        $token = $crawler->filter('#action-confirmation-form input[name="token"]')->attr('value');
        $this->client->request('POST', $url, ['token' => $token]);
        self::assertResponseRedirects();
        self::assertNull($this->em->find(ClubEvent::class, $emptyId));
        self::assertSame(1, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
    }

    public function testFunctionModelEventCrudPreservesImageAndRechecksPermissions(): void
    {
        $event = $this->event('paid');
        $image = new MediaFile($this->club, str_repeat('b', 40).'.png', 'confidential.png', 'image/png', 1, 'Secret image description');
        $event->setImage($image);
        $function = new ClubFunction($this->club, 'Event CRUD editor');
        $function->setModulePermissions(['website:read', 'website:edit']);
        $this->em->persist($image); $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $this->member)); $this->em->flush();
        $id = $event->getId(); $imageId = $image->getId(); $functionId = $function->getId();
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/admin/de/event-management/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="ClubEvent[image]"][disabled]');
        self::assertSelectorTextNotContains('body', 'Secret image description');
        $form = $this->client->getCrawler()->filter('button.action-saveAndReturn')->form();
        $this->client->submit($form, ['ClubEvent[title]' => 'Edited without image access']);
        self::assertResponseRedirects();
        self::assertSame($imageId, $this->em->find(ClubEvent::class, $id)->getImage()?->getId());
        $this->client->request('GET', '/admin/de/event-management/'.$id.'/edit');
        $form = $this->client->getCrawler()->filter('button.action-saveAndReturn')->form();
        $this->em->find(ClubFunction::class, $functionId)->setModulePermissions(['website:read']);
        $this->em->flush();
        $this->client->submit($form, ['ClubEvent[title]' => 'Revoked update']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Edited without image access', $this->em->find(ClubEvent::class, $id)->getTitle());
    }

    public function testEventCrudRejectsInvalidPrices(): void
    {
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/de/event-management/new');
        $form = $this->client->getCrawler()->filter('button.action-saveAndReturn')->form();
        $this->client->submit($form, [
            'ClubEvent[title]' => 'Invalid event',
            'ClubEvent[description]' => 'Meeting',
            'ClubEvent[pricing]' => 'paid',
            'ClubEvent[memberFeeCents]' => '0',
            'ClubEvent[guestFeeCents]' => '0',
            'ClubEvent[startsAt]' => '2028-06-01T18:00',
            'ClubEvent[endsAt]' => '2028-06-01T20:00',
            'ClubEvent[location]' => 'Clubhouse',
        ]);
        self::assertSelectorTextContains('body', 'kostenpflichtige Veranstaltungen zwei positive Beträge');
        self::assertSame(0, $this->em->getRepository(ClubEvent::class)->count([]));
    }

    public function testEventCrudRejectsSchedulingConflictsAndForeignEvents(): void
    {
        $event = $this->event('paid');
        $event->setResponsible($this->member->getMember());
        $otherClub = (new Club())->setName('Foreign club');
        $foreign = new ClubEvent($otherClub);
        $foreign->setTitle('Foreign event');
        $foreign->setDescription('Description');
        $foreign->setStartsAt(new \DateTimeImmutable('2028-07-01'));
        $foreign->setEndsAt(new \DateTimeImmutable('2028-07-02'));
        $foreign->setLocation('Other venue');
        $this->em->persist($otherClub); $this->em->persist($foreign); $this->em->flush();
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/de/event-management/'.$foreign->getId().'/edit');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/de/event-management/new');
        $form = $this->client->getCrawler()->filter('button.action-saveAndReturn')->form();
        $this->client->submit($form, [
            'ClubEvent[title]' => 'Conflicting event',
            'ClubEvent[description]' => 'Meeting',
            'ClubEvent[startsAt]' => $event->getStartsAt()->format('Y-m-d\TH:i'),
            'ClubEvent[endsAt]' => $event->getEndsAt()->format('Y-m-d\TH:i'),
            'ClubEvent[location]' => 'Clubhouse',
            'ClubEvent[responsible]' => (string) $this->member->getMember()->getId(),
        ]);
        self::assertSelectorTextContains('body', 'bereits eingeteilt');
        self::assertNull($this->em->getRepository(ClubEvent::class)->findOneBy(['title' => 'Conflicting event']));
    }

    public function testBackendCreatesPaidEventAndGuestsAndMembersPayDifferentPrices(): void
    {
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/club-events/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('aside.sidebar');
        $this->client->submitForm('Veranstaltung speichern', [
            'club_event[title]' => 'Summer meeting', 'club_event[description]' => 'A club meeting with guests',
            'club_event[pricing]' => 'paid', 'club_event[memberFeeCents]' => '12,50', 'club_event[guestFeeCents]' => '20,00',
            'club_event[startsAt]' => (new \DateTimeImmutable('+10 days 18:00'))->format('Y-m-d\TH:i'),
            'club_event[endsAt]' => (new \DateTimeImmutable('+10 days 20:00'))->format('Y-m-d\TH:i'),
            'club_event[location]' => 'Clubhouse', 'club_event[capacity]' => '2', 'club_event[published]' => true,
        ]);
        self::assertResponseStatusCodeSame(303);
        $event = $this->em->getRepository(ClubEvent::class)->findOneBy([]);
        self::assertSame(1250, $event->getMemberFeeCents());
        self::assertSame(2000, $event->getGuestFeeCents());
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/events/'.$event->getId()); self::assertResponseIsSuccessful();
        $this->client->submitForm('Verbindlich anmelden'); self::assertResponseStatusCodeSame(303);
        $memberRegistration = $this->em->getRepository(ClubEventRegistration::class)->findOneBy(['person' => $this->member->getPerson()]);
        self::assertSame(1250, $memberRegistration->getFeeCents());
        $this->client->loginUser($this->guest);
        $this->client->request('GET', '/events/'.$event->getId());
        $this->client->submitForm('Verbindlich anmelden'); self::assertResponseStatusCodeSame(303);
        $guestRegistration = $this->em->getRepository(ClubEventRegistration::class)->findOneBy(['person' => $this->guest->getPerson()]);
        self::assertSame(2000, $guestRegistration->getFeeCents());
        $this->client->request('GET', '/event-registrations/'.$memberRegistration->getId());
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/club-events/'.$event->getId());
        self::assertSelectorTextContains('body', 'guest Synthetic');
        $this->postWithToken('/admin/club-events/registrations/'.$guestRegistration->getId().'/payment', 'event_payment_'.$guestRegistration->getId(),
            ['amount' => '20,00', 'method' => 'cash', 'reference' => 'guest-receipt']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->em->getRepository(ClubEventPayment::class)->count([]));
    }

    public function testEventImageSizeAndPositionCanBeConfiguredAndRendered(): void
    {
        $image = new MediaFile($this->club, str_repeat('b', 40).'.jpg', 'event.jpg', 'image/jpeg', 10, '');
        $event = $this->event('members_free');
        $event->setImage($image);
        $event->setImageWidth('medium');
        $event->setImagePosition('left');
        $event->setPublished(true);
        $this->em->persist($image);
        $this->em->flush();
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/events/'.$event->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.website-content-image--medium.website-content-image--left');
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/club-events/'.$event->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="club_event[imageWidth]"]');
        self::assertSelectorExists('select[name="club_event[imagePosition]"] option[value="bottom"]');
        $this->client->submitForm('Veranstaltung speichern', [
            'club_event[imageWidth]' => 'full',
            'club_event[imagePosition]' => 'bottom',
        ]);
        self::assertResponseRedirects();
        $this->em->clear();
        $saved = $this->em->find(ClubEvent::class, $event->getId());
        self::assertSame('full', $saved->getImageWidth());
        self::assertSame('bottom', $saved->getImagePosition());
    }

    public function testSuperAdminEventManagementUsesConfiguredClub(): void
    {
        $own = $this->event('paid');
        $own->setTitle('Own event');
        $otherClub = (new Club())->setName('Other events club');
        $other = new ClubEvent($otherClub);
        $other->setTitle('Other event');
        $other->setDescription('Other event description');
        $other->setPricing('paid');
        $other->setMemberFeeCents(1000);
        $other->setGuestFeeCents(2000);
        $other->setStartsAt(new \DateTimeImmutable('+10 days'));
        $other->setEndsAt(new \DateTimeImmutable('+11 days'));
        $other->setLocation('Other clubhouse');
        $other->setPublished(true);
        $this->em->persist($otherClub);
        $this->em->persist($other);
        $super = $this->account('events-super', true, [User::ROLE_SUPER_ADMIN]);
        $this->em->flush();
        $this->client->loginUser($super);
        $this->client->request('GET', '/admin/settings');
        self::assertSelectorNotExists('form[name="admin_club"]');
        $this->client->request('GET', '/admin/club-events/new');
        $this->client->submitForm('Veranstaltung speichern', [
            'club_event[title]' => 'New event', 'club_event[description]' => 'A club meeting',
            'club_event[pricing]' => 'paid', 'club_event[memberFeeCents]' => '12,50', 'club_event[guestFeeCents]' => '20,00',
            'club_event[startsAt]' => (new \DateTimeImmutable('+10 days 18:00'))->format('Y-m-d\TH:i'),
            'club_event[endsAt]' => (new \DateTimeImmutable('+10 days 20:00'))->format('Y-m-d\TH:i'),
            'club_event[location]' => 'Clubhouse',
        ]);
        self::assertResponseStatusCodeSame(303);
        $created = $this->em->getRepository(ClubEvent::class)->findOneBy(['title' => 'New event']);
        self::assertSame($this->club->getId(), $created->getClub()->getId());
        $this->client->request('GET', '/admin/club-events');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Own event');
        self::assertSelectorTextNotContains('body', 'Other event');
        $this->client->request('GET', '/admin/club-events/'.$own->getId());
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/admin/club-events/'.$other->getId());
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/club-events/'.$other->getId().'/edit');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/events');
        self::assertSelectorTextContains('body', 'Own event');
        self::assertSelectorTextNotContains('body', 'Other event');
    }

    public function testEventDeletionRequiresPermissionAndBlocksDependencies(): void
    {
        $empty = $this->event('paid');
        $registered = $this->event('paid');
        $documented = $this->event('paid');
        $series = $this->event('paid');
        $child = $this->event('paid'); $child->setSeriesParent($series);
        $registration = new ClubEventRegistration($registered, $this->member->getPerson(), 'registered', 1000, 'member');
        $payment = new ClubEventPayment($registration, 1000, 'cash', 'receipt', 'tester');
        $file = new MediaFile($this->club, str_repeat('d', 40).'.pdf', 'event.pdf', 'application/pdf', 1, '');
        $document = new ClubEventDocument($documented, null, $file);
        $otherClub = (new Club())->setName('Foreign club');
        $foreign = new ClubEvent($otherClub);
        $foreign->setTitle('Foreign'); $foreign->setDescription('Foreign event');
        $foreign->setStartsAt(new \DateTimeImmutable('+10 days')); $foreign->setEndsAt(new \DateTimeImmutable('+11 days'));
        $foreign->setLocation('Elsewhere');
        foreach ([$registration, $payment, $document, $otherClub, $foreign] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $emptyId = $empty->getId(); $registeredId = $registered->getId(); $documentedId = $documented->getId();
        $seriesId = $series->getId(); $foreignId = $foreign->getId();
        $this->client->loginUser($this->member);
        $this->postWithToken('/admin/club-events/'.$emptyId.'/delete', 'event_admin_delete_'.$emptyId);
        self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($this->admin);
        $this->client->request('POST', '/admin/club-events/'.$emptyId.'/delete', ['_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
        $this->postWithToken('/admin/club-events/'.$foreignId.'/delete', 'event_admin_delete_'.$foreignId);
        self::assertResponseStatusCodeSame(404);
        foreach ([$registeredId => 'Anmeldungen oder Zahlungen', $documentedId => 'Dokumente', $seriesId => 'Serientermine'] as $id => $reason) {
            $crawler = $this->client->request('GET', '/admin/club-events/'.$id);
            $this->client->submit($crawler->filter('form[action="/admin/club-events/'.$id.'/delete"]')->form());
            self::assertResponseRedirects('/admin/club-events/'.$id, 303);
            $this->client->followRedirect();
            self::assertSelectorTextContains('body', $reason);
            self::assertNotNull($this->em->find(ClubEvent::class, $id));
        }
        self::assertNotNull($this->em->find(ClubEventPayment::class, $payment->getId()));
        self::assertNotNull($this->em->find(ClubEventDocument::class, $document->getId()));
        $this->submitEventCrudDelete($emptyId);
        self::assertResponseRedirects('/admin/club-events', 303);
        self::assertNull($this->em->find(ClubEvent::class, $emptyId));
        $this->client->request('GET', '/events/'.$emptyId);
        self::assertResponseStatusCodeSame(404);
    }

    public function testFunctionModelEventDeletionRechecksPermission(): void
    {
        $event = $this->event('paid'); $id = $event->getId();
        $function = new ClubFunction($this->club, 'Event deleter');
        $function->setModulePermissions(['website:read', 'website:delete']);
        $this->em->persist($function); $this->em->persist(new ClubFunctionAssignment($function, $this->member)); $this->em->flush();
        $functionId = $function->getId();
        $this->client->loginUser($this->member);
        $crawler = $this->client->request('GET', '/admin/club-events/'.$id);
        $form = $crawler->filter('form[action="/admin/club-events/'.$id.'/delete"]')->form();
        $this->em->find(ClubFunction::class, $functionId)->setModulePermissions(['website:read']); $this->em->flush();
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->em->find(ClubEvent::class, $id));
        $this->em->find(ClubFunction::class, $functionId)->setModulePermissions(['website:read', 'website:delete']); $this->em->flush();
        $crawler = $this->client->request('GET', '/admin/club-events/'.$id);
        $this->client->submit($crawler->filter('form[action="/admin/club-events/'.$id.'/delete"]')->form());
        self::assertResponseRedirects('/admin/club-events', 303);
        self::assertNull($this->em->find(ClubEvent::class, $id));
    }

    public function testStandaloneEventCanBeRestoredFromRecycleBin(): void
    {
        $event = $this->event('paid');
        $id = $event->getId();
        $this->client->loginUser($this->admin);
        $this->submitEventCrudDelete($id);
        self::assertResponseStatusCodeSame(303);
        self::assertNull($this->em->find(ClubEvent::class, $id));
        $super = $this->account('recycle-events-super', true, [User::ROLE_SUPER_ADMIN]);
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/recycle-bin');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Wiederherstellen')->form());
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->em->clear();
        self::assertNotNull($this->em->find(ClubEvent::class, $id));
        $this->client->request('GET', '/events/'.$id);
        self::assertResponseIsSuccessful();
    }

    public function testEventRestoreRejectsSchedulingConflictsWithoutLosingTheEntry(): void
    {
        $event = $this->event('paid');
        $event->setResponsible($this->member->getMember());
        $this->em->flush();
        $id = $event->getId();
        $this->client->loginUser($this->admin);
        $this->submitEventCrudDelete($id);
        $other = $this->event('paid');
        $other->setResponsible($this->em->find(Member::class, $this->member->getMember()->getId()));
        $other->setTitle('Another event');
        $this->em->flush();
        $super = $this->account('conflict-events-super', true, [User::ROLE_SUPER_ADMIN]);
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/recycle-bin');
        $this->client->submit($crawler->selectButton('Wiederherstellen')->form());
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'bereits eingeteilt');
        $this->em->clear();
        self::assertNull($this->em->find(ClubEvent::class, $id));
        self::assertSame(1, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
    }

    public function testInvalidPricesNeverCreateAnEvent(): void
    {
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/club-events/new');
        $this->client->submitForm('Veranstaltung speichern', [
            'club_event[title]' => 'Invalid', 'club_event[description]' => 'Invalid prices',
            'club_event[pricing]' => 'paid', 'club_event[memberFeeCents]' => '', 'club_event[guestFeeCents]' => '0',
            'club_event[startsAt]' => (new \DateTimeImmutable('+10 days 18:00'))->format('Y-m-d\TH:i'),
            'club_event[endsAt]' => (new \DateTimeImmutable('+10 days 20:00'))->format('Y-m-d\TH:i'),
            'club_event[location]' => 'Clubhouse',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'positive Beträge');
        self::assertSame(0, $this->em->getRepository(ClubEvent::class)->count([]));
    }

    public function testDraftCanBeEditedBeforeTheFirstRegistration(): void
    {
        $event = $this->event('paid');
        $id = $event->getId();
        $this->em->find(ClubEvent::class, $id)->setPublished(false); $this->em->flush();
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/club-events/'.$id.'/edit');
        $this->client->submitForm('Veranstaltung speichern', ['club_event[title]' => 'Updated event', 'club_event[published]' => true]);
        self::assertResponseRedirects('/admin/club-events/'.$id, 303);
        $this->em->clear();
        $saved = $this->em->find(ClubEvent::class, $id);
        self::assertSame('Updated event', $saved->getTitle());
        self::assertTrue($saved->isPublished());
    }

    public function testFreeMemberEventRejectsGuestsAndWaitlistPromotesAfterCancellation(): void
    {
        $event = $this->event('members_free', 1);
        $this->client->loginUser($this->guest);
        $this->client->request('GET', '/events/'.$event->getId()); self::assertResponseStatusCodeSame(404);
        $this->postWithToken('/events/'.$event->getId().'/register', 'event_register_'.$event->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/events/'.$event->getId());
        $this->client->submitForm('Verbindlich anmelden');
        $first = $this->em->getRepository(ClubEventRegistration::class)->findOneBy(['person' => $this->member->getPerson()]);
        self::assertSame('registered', $first->getStatus()); self::assertSame(0, $first->getFeeCents());
        $secondUser = $this->account('second', true);
        $this->client->loginUser($secondUser);
        $this->client->request('GET', '/events/'.$event->getId()); $this->client->submitForm('Verbindlich anmelden');
        $second = $this->em->getRepository(ClubEventRegistration::class)->findOneBy(['person' => $secondUser->getPerson()]);
        self::assertSame('waitlisted', $second->getStatus());
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/event-registrations/'.$first->getId());
        $this->client->submitForm('Anmeldung stornieren');
        $this->em->clear();
        self::assertSame('cancelled', $this->em->find(ClubEventRegistration::class, $first->getId())->getStatus());
        self::assertSame('registered', $this->em->find(ClubEventRegistration::class, $second->getId())->getStatus());
    }

    public function testGuestCanViewAndCancelExistingRegistrationAfterWebsiteClubIsDeactivated(): void
    {
        $event = $this->event('paid');
        $this->client->loginUser($this->guest);
        $this->client->request('GET', '/events/'.$event->getId());
        $this->client->submitForm('Verbindlich anmelden');
        self::assertResponseStatusCodeSame(303);
        $registration = $this->em->getRepository(ClubEventRegistration::class)->findOneBy(['person' => $this->guest->getPerson()]);
        $id = $registration->getId();
        $this->em->find(Club::class, $this->club->getId())->setActive(false);
        $this->em->flush();

        $this->client->request('GET', '/event-registrations/'.$id);
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Anmeldung stornieren');
        self::assertResponseRedirects('/event-registrations/'.$id, 303);
        $this->em->clear();
        self::assertSame('cancelled', $this->em->find(ClubEventRegistration::class, $id)->getStatus());
    }

    public function testCsrfClubIsolationAndDuplicatePaymentsAreEnforced(): void
    {
        $event = $this->event('paid');
        $this->client->loginUser($this->guest);
        $this->client->request('POST', '/events/'.$event->getId().'/register', ['_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/events/'.$event->getId()); $this->client->submitForm('Verbindlich anmelden');
        $registration = $this->em->getRepository(ClubEventRegistration::class)->findOneBy([]);
        $this->client->loginUser($this->admin);
        $this->postWithToken('/admin/club-events/registrations/'.$registration->getId().'/payment', 'event_payment_'.$registration->getId(),
            ['amount' => '20,00', 'method' => 'transfer', 'reference' => 'unique']);
        self::assertResponseStatusCodeSame(303);
        $this->postWithToken('/admin/club-events/registrations/'.$registration->getId().'/payment', 'event_payment_'.$registration->getId(),
            ['amount' => '20,00', 'method' => 'transfer', 'reference' => 'unique']);
        self::assertSame(1, $this->em->getRepository(ClubEventPayment::class)->count([]));
        $otherClub = (new Club())->setName('Other club'); $this->em->persist($otherClub); $this->em->flush();
        $foreign = $this->account('foreign', true, [User::ROLE_ADMIN], $otherClub);
        $this->client->loginUser($foreign);
        $this->client->request('GET', '/admin/club-events/'.$event->getId());
        self::assertResponseStatusCodeSame(403);
        $this->postWithToken('/admin/club-events/registrations/'.$registration->getId().'/payment', 'event_payment_'.$registration->getId(), ['amount' => '-20', 'method' => 'cash', 'reference' => 'foreign']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->em->getRepository(ClubEventPayment::class)->count([]));
    }

    public function testDeadlinesAndDuplicateRegistrationsDoNotCreateAnotherBooking(): void
    {
        $event = $this->event('paid');
        $this->client->loginUser($this->guest);
        $this->client->request('GET', '/events/'.$event->getId()); $this->client->submitForm('Verbindlich anmelden');
        $this->postWithToken('/events/'.$event->getId().'/register', 'event_register_'.$event->getId());
        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->em->getRepository(ClubEventRegistration::class)->count([]));
        $expired = $this->event('paid');
        $expired = $this->em->find(ClubEvent::class, $expired->getId());
        $expired->setDeadline(new \DateTimeImmutable('-1 hour')); $this->em->flush();
        $this->postWithToken('/events/'.$expired->getId().'/register', 'event_register_'.$expired->getId());
        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->em->getRepository(ClubEventRegistration::class)->count([]));
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'geschlossen');
    }

    public function testRefundAndEventCancellationKeepThePaymentJournal(): void
    {
        $event = $this->event('paid');
        $this->client->loginUser($this->guest);
        $this->client->request('GET', '/events/'.$event->getId()); $this->client->submitForm('Verbindlich anmelden');
        $registration = $this->em->getRepository(ClubEventRegistration::class)->findOneBy([]);
        $this->client->loginUser($this->admin);
        $path = '/admin/club-events/registrations/'.$registration->getId().'/payment';
        $token = 'event_payment_'.$registration->getId();
        $this->postWithToken($path, $token, ['amount' => '20,00', 'method' => 'cash', 'reference' => 'receipt']);
        $this->postWithToken($path, $token, ['amount' => '0,01', 'method' => 'cash', 'reference' => 'overpayment']);
        self::assertSame(1, $this->em->getRepository(ClubEventPayment::class)->count([]));
        $this->postWithToken('/admin/club-events/'.$event->getId().'/cancel', 'event_admin_cancel_'.$event->getId());
        self::assertResponseStatusCodeSame(303);
        $this->client->request('GET', '/admin/club-events/'.$event->getId());
        self::assertSelectorTextContains('body', 'Erstattung offen: 20,00 EUR');
        self::assertSelectorTextContains('body', 'zunächst tatsächlich manuell erstatten');
        $this->postWithToken($path, $token, ['amount' => '1', 'method' => 'cash', 'reference' => 'after-cancel']);
        self::assertSame(1, $this->em->getRepository(ClubEventPayment::class)->count([]));
        $this->postWithToken($path, $token, ['amount' => '-20,00', 'method' => 'cash', 'reference' => 'refund']);
        self::assertSame(2, $this->em->getRepository(ClubEventPayment::class)->count([]));
        $this->client->loginUser($this->guest);
        $this->client->request('GET', '/event-registrations/'.$registration->getId());
        self::assertSelectorTextContains('body', 'Veranstaltung abgesagt');
        self::assertSelectorTextContains('body', 'Erstattung offen: 0,00 EUR');
    }

    public function testEventAppearsInCalendarAndLockedDetailsCannotBeEditedAfterBooking(): void
    {
        $event = $this->event('paid');
        $id = $event->getId();
        $month = $event->getStartsAt()->format('Y-m');
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/calendar?month='.$month);
        self::assertSelectorExists('[data-event-key="club-event-'.$id.'"] a[href="/events/'.$id.'"]');
        $this->client->request('GET', '/events/'.$id); $this->client->submitForm('Verbindlich anmelden');
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/club-events/'.$id.'/edit');
        $this->client->submitForm('Veranstaltung speichern', ['club_event[title]' => 'Changed after booking']);
        self::assertSelectorNotExists('.invalid-feedback', $this->client->getCrawler()->filter('form[name="club_event"]')->text());
        self::assertSelectorTextContains('body', 'kann nicht geändert werden');
        $this->em->clear();
        self::assertSame('Test event', $this->em->find(ClubEvent::class, $id)->getTitle());
        $this->client->request('GET', '/admin/calendar?month='.$month);
        self::assertSelectorExists('[data-event-key="club-event-'.$id.'"] a[href="/admin/club-events/'.$id.'"]');
    }

    public function testHomepageAndEventListShowAllVisibleEventsInChronologicalOrder(): void
    {
        $settings = new WebsiteDisplaySettings($this->club);
        $settings->setEventsPerPage(100);
        $this->em->persist($settings);
        for ($i = 1; $i <= 8; ++$i) {
            $publication = new WebsitePublication($this->club);
            $publication->setKind('event'); $publication->setTitle('Announcement '.$i);
            $publication->setSummary('Announcement summary'); $publication->setBody('Announcement body');
            $publication->setLocation('Clubhouse'); $publication->setPublished(true);
            $publication->setStartsAt(new \DateTimeImmutable('+'.($i * 2).' days'));
            $publication->setEndsAt(new \DateTimeImmutable('+'.($i * 2).' days +1 hour'));
            $this->em->persist($publication);
        }
        $this->em->flush();
        $event = $this->event('paid');
        $event->setTitle('Bookable between announcements');
        $event->setStartsAt(new \DateTimeImmutable('+3 days'));
        $event->setEndsAt(new \DateTimeImmutable('+3 days +1 hour'));
        $this->em->flush();
        for ($i = 1; $i <= 7; ++$i) {
            $extra = $this->event('paid');
            $extra->setTitle('Bookable extra '.$i);
        }
        $draft = $this->event('paid');
        $draft->setTitle('Unpublished event'); $draft->setPublished(false);
        $past = $this->event('paid');
        $past->setTitle('Past event'); $past->setStartsAt(new \DateTimeImmutable('-2 days')); $past->setEndsAt(new \DateTimeImmutable('-1 day'));
        $this->em->flush();
        $this->event('members_free');
        foreach (['/', '/events'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            $text = $this->client->getCrawler()->filter('body')->text();
            self::assertStringContainsString('Announcement 8', $text);
            self::assertStringContainsString('Bookable extra 7', $text);
            self::assertStringNotContainsString('Test event', $text);
            self::assertStringNotContainsString('Unpublished event', $text);
            self::assertStringNotContainsString('Past event', $text);
            self::assertLessThan(strpos($text, 'Announcement 2'), strpos($text, 'Bookable between announcements'));
            self::assertLessThan(strpos($text, 'Bookable between announcements'), strpos($text, 'Announcement 1'));
        }
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/');
        self::assertSelectorTextContains('body', 'Test event');
    }

    public function testInactiveWaitingMemberIsNotPromotedForFreeEvent(): void
    {
        $event = $this->event('members_free', 1);
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/events/'.$event->getId()); $this->client->submitForm('Verbindlich anmelden');
        $first = $this->em->getRepository(ClubEventRegistration::class)->findOneBy(['person' => $this->member->getPerson()]);
        $waiting = $this->account('waiting', true);
        $this->client->loginUser($waiting);
        $this->client->request('GET', '/events/'.$event->getId()); $this->client->submitForm('Verbindlich anmelden');
        $queued = $this->em->getRepository(ClubEventRegistration::class)->findOneBy(['person' => $waiting->getPerson()]);
        $this->em->find(Member::class, $waiting->getMember()->getId())->setMembershipStatus(MembershipStatus::FORMER);
        $this->em->flush();
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/event-registrations/'.$first->getId()); $this->client->submitForm('Anmeldung stornieren');
        $this->em->clear();
        self::assertSame('ineligible', $this->em->find(ClubEventRegistration::class, $queued->getId())->getStatus());
    }

    public function testFunctionModelSeparatesWebsiteParticipantsAndPayments(): void
    {
        $event = $this->event('paid');
        $registration = new ClubEventRegistration($event, $this->guest->getPerson(), 'registered', 2000, 'guest');
        $payment = new ClubEventPayment($registration, 500, 'cash', 'private-receipt', 'bookkeeper');
        $function = new ClubFunction($this->club, 'Event rights');
        $function->setModulePermissions(['website:read']);
        $this->em->persist($registration); $this->em->persist($payment); $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $this->member)); $this->em->flush();
        $eventId = $event->getId(); $registrationId = $registration->getId(); $functionId = $function->getId();
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/admin/club-events/'.$eventId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('body', 'guest Synthetic');
        self::assertSelectorNotExists('a[href="/admin/club-events/new"]');
        $this->client->request('GET', '/admin/club-events/new');
        self::assertResponseStatusCodeSame(403);
        $this->postWithToken('/admin/club-events/registrations/'.$registrationId.'/payment', 'event_payment_'.$registrationId,
            ['amount' => '1', 'method' => 'cash', 'reference' => 'forbidden']);
        self::assertResponseStatusCodeSame(403);

        $function = $this->em->find(ClubFunction::class, $functionId);
        $function->setModulePermissions(['website:read', 'membership:read']); $this->em->flush();
        $this->client->request('GET', '/admin/club-events/'.$eventId);
        self::assertSelectorTextContains('body', 'guest Synthetic');
        self::assertSelectorTextNotContains('body', 'private-receipt');
        self::assertSelectorNotExists('form[action="/admin/club-events/registrations/'.$registrationId.'/payment"]');

        $function = $this->em->find(ClubFunction::class, $functionId);
        $function->setModulePermissions(['website:read', 'membership:read', 'finance:read', 'finance:create']); $this->em->flush();
        $this->client->request('GET', '/admin/club-events/'.$eventId);
        self::assertSelectorTextContains('body', 'private-receipt');
        self::assertSelectorExists('form[action="/admin/club-events/registrations/'.$registrationId.'/payment"]');
        $this->postWithToken('/admin/club-events/registrations/'.$registrationId.'/payment', 'event_payment_'.$registrationId,
            ['amount' => '1', 'method' => 'cash', 'reference' => 'new-receipt']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(2, $this->em->getRepository(ClubEventPayment::class)->count([]));
        $this->postWithToken('/admin/club-events/registrations/'.$registrationId.'/payment', 'event_payment_'.$registrationId,
            ['amount' => '1', 'method' => 'cash', 'reference' => 'new-receipt']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(2, $this->em->getRepository(ClubEventPayment::class)->count([]));
    }

    public function testFunctionModelPreservesUnreadableEventImageAndRechecksWrites(): void
    {
        $event = $this->event('paid');
        $image = new MediaFile($this->club, str_repeat('b', 40).'.png', 'confidential.png', 'image/png', 1, 'Secret image description');
        $event->setImage($image);
        $function = new ClubFunction($this->club, 'Event editing');
        $function->setModulePermissions(['website:read', 'website:edit']);
        $this->em->persist($image); $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $this->member)); $this->em->flush();
        $eventId = $event->getId(); $imageId = $image->getId(); $functionId = $function->getId();
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/admin/club-events/'.$eventId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('body', 'Secret image description');
        self::assertSelectorNotExists('a[href="/admin/club-events/'.$eventId.'/image"]');
        $this->client->request('GET', '/admin/club-events/'.$eventId.'/image');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/de/event-management/'.$eventId.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="ClubEvent[image]"][disabled]');
        $form = $this->client->getCrawler()->filter('button.action-saveAndReturn')->form();
        $this->client->submit($form, ['ClubEvent[title]' => 'Updated event']);
        self::assertResponseRedirects();
        self::assertSame($imageId, $this->em->find(ClubEvent::class, $eventId)->getImage()?->getId());
        $this->client->request('GET', '/admin/de/event-management/'.$eventId.'/edit');
        $form = $this->client->getCrawler()->filter('button.action-saveAndReturn')->form(['ClubEvent[title]' => 'Forbidden update']);
        $function = $this->em->find(ClubFunction::class, $functionId);
        $function->setModulePermissions(['website:read']); $this->em->flush();
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Updated event', $this->em->find(ClubEvent::class, $eventId)->getTitle());
    }

    public function testFunctionModelSeparatesCreateAndCancelAndRejectsRevokedPermissions(): void
    {
        $event = $this->event('paid');
        $function = new ClubFunction($this->club, 'Event creation');
        $function->setModulePermissions(['website:create']);
        $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $this->member)); $this->em->flush();
        $eventId = $event->getId(); $functionId = $function->getId();
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/admin/club-events');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/de/event-management/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form.ea-new-form');
        $form = $this->client->getCrawler()->filter('button.action-saveAndReturn')->form([
            'ClubEvent[title]' => 'New event', 'ClubEvent[description]' => 'Test description',
            'ClubEvent[pricing]' => 'paid', 'ClubEvent[memberFeeCents]' => '10,00', 'ClubEvent[guestFeeCents]' => '20,00',
            'ClubEvent[startsAt]' => (new \DateTimeImmutable('+10 days 18:00'))->format('Y-m-d\TH:i'),
            'ClubEvent[endsAt]' => (new \DateTimeImmutable('+10 days 20:00'))->format('Y-m-d\TH:i'),
            'ClubEvent[location]' => 'Clubhouse',
        ]);
        $function = $this->em->find(ClubFunction::class, $functionId);
        $function->setModulePermissions([]); $this->em->flush();
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->em->getRepository(ClubEvent::class)->findOneBy(['title' => 'New event']));
        $function = $this->em->find(ClubFunction::class, $functionId);
        $function->setModulePermissions(['website:create']); $this->em->flush();
        $this->client->submit($form);
        self::assertResponseRedirects('/portal', 303);
        self::assertNotNull($this->em->getRepository(ClubEvent::class)->findOneBy(['title' => 'New event']));
        $this->postWithToken('/admin/club-events/'.$eventId.'/cancel', 'event_admin_cancel_'.$eventId);
        self::assertResponseStatusCodeSame(403);
        $function = $this->em->find(ClubFunction::class, $functionId);
        $function->setModulePermissions(['website:delete']); $this->em->flush();
        $this->client->request('POST', '/admin/club-events/'.$eventId.'/cancel', ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $this->postWithToken('/admin/club-events/'.$eventId.'/cancel', 'event_admin_cancel_'.$eventId);
        self::assertResponseRedirects('/portal', 303);
        self::assertTrue($this->em->find(ClubEvent::class, $eventId)->isCancelled());
        $function = $this->em->find(ClubFunction::class, $functionId);
        $function->setValidity(null, new \DateTimeImmutable('yesterday')); $this->em->flush();
        $this->postWithToken('/admin/club-events/'.$eventId.'/cancel', 'event_admin_cancel_'.$eventId);
        self::assertResponseStatusCodeSame(403);
    }

    public function testFunctionModelRequiresParticipantFinanceAndDocumentActionRights(): void
    {
        $event = $this->event('paid');
        $file = new MediaFile($this->club, str_repeat('c', 40).'.pdf', 'confidential-document.pdf', 'application/pdf', 1, '');
        $document = new ClubEventDocument($event, null, $file);
        $function = new ClubFunction($this->club, 'Event documents');
        $function->setModulePermissions(['website:read', 'website:edit', 'membership:read']);
        $this->em->persist($document); $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $this->member)); $this->em->flush();
        $eventId = $event->getId(); $documentId = $document->getId(); $functionId = $function->getId();
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/admin/club-events/'.$eventId);
        self::assertSelectorTextNotContains('body', 'confidential-document.pdf');
        $this->client->request('GET', '/admin/club-events/'.$eventId.'/documents/'.$documentId);
        self::assertResponseStatusCodeSame(403);
        $function = $this->em->find(ClubFunction::class, $functionId);
        $function->setModulePermissions(['website:read', 'website:edit', 'membership:read', 'finance:read']); $this->em->flush();
        $this->client->request('GET', '/admin/club-events/'.$eventId);
        self::assertSelectorTextContains('body', 'confidential-document.pdf');
        self::assertSelectorNotExists('form[action="/admin/club-events/'.$eventId.'/documents"]');
        self::assertSelectorNotExists('form[action="/admin/club-events/'.$eventId.'/documents/'.$documentId.'/delete"]');
        $this->postWithToken('/admin/club-events/'.$eventId.'/documents', 'event_document_upload_'.$eventId, ['audience' => 'all']);
        self::assertResponseStatusCodeSame(403);
        $this->postWithToken('/admin/club-events/'.$eventId.'/documents/'.$documentId.'/delete', 'event_document_delete_'.$documentId);
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->em->find(ClubEventDocument::class, $documentId));
        $function = $this->em->find(ClubFunction::class, $functionId);
        $function->setModulePermissions(['website:read', 'website:create', 'membership:read', 'finance:read']); $this->em->flush();
        $this->client->request('GET', '/admin/club-events/'.$eventId);
        self::assertSelectorExists('form[action="/admin/club-events/'.$eventId.'/documents"]');
        $this->postWithToken('/admin/club-events/'.$eventId.'/documents', 'event_document_upload_'.$eventId, ['audience' => 'all']);
        self::assertResponseRedirects('/admin/club-events/'.$eventId, 303);
        self::assertSame(1, $this->em->getRepository(ClubEventDocument::class)->count([]));
    }

    private function submitEventCrudDelete(int $id): void
    {
        $crawler = $this->client->request('GET', '/admin/de/event-management');
        $url = $crawler->filter('tr[data-id="'.$id.'"] .action-delete')->attr('formaction');
        $token = $crawler->filter('#action-confirmation-form input[name="token"]')->attr('value');
        $this->client->request('POST', $url, ['token' => $token]);
    }

    private function event(string $pricing, ?int $capacity = null): ClubEvent
    {
        $event = new ClubEvent($this->em->find(Club::class, $this->club->getId()));
        $event->setTitle('Test event'); $event->setDescription('Synthetic event');
        $event->setPricing($pricing); $event->setMemberFeeCents($pricing === 'paid' ? 1000 : 0);
        $event->setGuestFeeCents($pricing === 'paid' ? 2000 : 0);
        $event->setStartsAt(new \DateTimeImmutable('+10 days')); $event->setEndsAt(new \DateTimeImmutable('+11 days'));
        $event->setLocation('Clubhouse'); $event->setCapacity($capacity); $event->setPublished(true);
        $this->em->persist($event); $this->em->flush();
        return $event;
    }

    private function account(string $name, bool $isMember, array $roles = [], ?Club $club = null): User
    {
        $person = (new Person())->setFirstname($name)->setLastname('Synthetic')->setEmail($name.'@example.invalid');
        $user = (new User())->setUser($name)->setEmail($name.'@example.invalid')->setPassword('unused')->setIsVerified(true)->setRoles($roles)->setPerson($person);
        if ($isMember) {
            $club = $this->em->find(Club::class, ($club ?? $this->club)->getId());
            $member = (new Member())->setClub($club)->setPerson($person)->setMembershipStatus(MembershipStatus::ACTIVE);
            $user->setMember($member);
        }
        $this->em->persist($user); $this->em->flush(); return $user;
    }

    private function postWithToken(string $url, string $tokenId, array $data = []): void
    {
        $this->client->request('GET', '/events');
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $token = static::getContainer()->get('security.csrf.token_manager')->getToken($tokenId)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally { $stack->pop(); }
        $this->client->request('POST', $url, ['_token' => $token] + $data);
    }
}
