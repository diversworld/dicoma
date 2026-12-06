<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Booking;
use App\Entity\Club;
use App\Entity\Courses;
use App\Entity\DivisionRoleAssignment;
use App\Entity\Member;
use App\Entity\MemberSport;
use App\Entity\Person;
use App\Entity\Schedule;
use App\Entity\Sport;
use App\Entity\Team;
use App\Entity\TeamMember;
use App\Entity\TeamTraining;
use App\Entity\Tournament;
use App\Entity\TournamentDocument;
use App\Entity\TournamentEntry;
use App\Entity\TournamentMatch;
use App\Entity\TournamentPayment;
use App\Entity\TournamentPlayer;
use App\Entity\User;
use App\Enum\CourseStatus;
use App\Enum\DivisionRole;
use App\Enum\MembershipStatus;
use App\Enum\TeamMemberRole;
use App\Enum\TournamentStatus;
use App\Service\PrivateMemberDocumentStorage;
use App\Service\TournamentService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\SchemaValidator;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class Phase5CompetitionHttpTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Club $club;
    private Sport $sport;
    private Team $team;
    private User $admin;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) { self::markTestSkipped('pdo_sqlite required.'); }
        foreach ([
            'DATABASE_URL' => 'sqlite:///:memory:',
            'MAILER_DSN' => 'null://null',
            'PUBLIC_SITE_CLUB_ID' => '1',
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
        $this->club = (new Club())->setName('Own Competition Club');
        $this->sport = (new Sport())->setClub($this->club)->setName('Unterwasserrugby')->setShortName('uwr');
        $this->team = (new Team())->setName('Own Team')->setSport($this->sport);
        foreach ([$this->club, $this->sport, $this->team] as $entity) { $this->em->persist($entity); }
        $this->admin = $this->account('admin', User::ROLE_ADMIN);
        $this->em->flush();
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/teams');
        self::assertResponseIsSuccessful();
    }

    public function testTeamRosterTrainingAndTournamentCreationUseScopedBackendForms(): void
    {
        $crawler = $this->client->request('GET', '/admin/teams/new');
        $this->client->submit($crawler->selectButton('Speichern')->form(), [
            'form[name]' => 'New Competition Team', 'form[sport]' => (string) $this->sport->getId(),
            'form[type]' => 'team', 'form[active]' => '1',
        ]);
        self::assertResponseRedirects();
        $newTeam = $this->em->getRepository(Team::class)->findOneBy(['name' => 'New Competition Team']);
        self::assertNotNull($newTeam);
        $crawler = $this->client->request('GET', '/admin/teams/' . $newTeam->getId() . '/training/new');
        $this->client->submit($crawler->selectButton('Speichern')->form(), [
            'form[title]' => 'League practice', 'form[startsAt]' => '2027-02-01T18:00',
            'form[endsAt]' => '2027-02-01T19:30', 'form[location]' => 'Own pool',
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorExists('aside.sidebar');
        self::assertSelectorTextContains('body', 'League practice');
        $crawler = $this->client->request('GET', '/admin/tournaments/new');
        $this->client->submit($crawler->selectButton('Speichern')->form(), [
            'tournament[name]' => 'Phase 5 Cup', 'tournament[sportCode]' => 'uwr', 'tournament[division]' => (string) $this->sport->getId(),
            'tournament[organizer]' => 'Own Club', 'tournament[location]' => 'Competition pool',
            'tournament[startsAt]' => '2027-02-10T09:00', 'tournament[endsAt]' => '2027-02-10T18:00',
            'tournament[feeCents]' => '25,50', 'tournament[maxTeams]' => '8',
            'tournament[minPlayers]' => '0', 'tournament[maxPlayers]' => '12',
            'tournament[winPoints]' => '3', 'tournament[drawPoints]' => '1', 'tournament[lossPoints]' => '0',
        ]);
        self::assertResponseRedirects();
        $tournament = $this->em->getRepository(Tournament::class)->findOneBy(['name' => 'Phase 5 Cup']);
        self::assertSame(2550, $tournament->getFeeCents());
        $this->client->followRedirect();
        self::assertSelectorExists('aside.sidebar');
        self::assertSelectorTextContains('body', 'Phase 5 Cup');
        self::assertSame([], (new SchemaValidator($this->em))->validateMapping());
    }

    public function testLegacyTournamentAssignmentAndDisabledModulePreserveExistingWorkflows(): void
    {
        $tournament = $this->tournament();
        $tournament->setDivision(null);
        $tournament->setStatus(TournamentStatus::OPEN);
        $entry = new TournamentEntry($tournament);
        $entry->setName('Existing external entry');
        $entry->setFeeCents(2550);
        $this->em->persist($entry);
        $this->em->flush();
        $path = '/admin/tournaments/'.$tournament->getId();
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="'.$path.'/division"]');
        self::assertSelectorNotExists('a[href="'.$path.'/entry"]');
        $this->client->request('GET', $path.'/entry');
        self::assertResponseStatusCodeSame(403);

        $crawler = $this->client->request('GET', $path.'/division');
        $form = $crawler->selectButton('Speichern')->form();
        $this->client->submit($form, ['form[division]' => (string) $this->sport->getId(), 'form[_token]' => 'invalid']);
        self::assertNull($tournament->getDivision());
        $crawler = $this->client->request('GET', $path.'/division');
        $this->client->submit($crawler->selectButton('Speichern')->form(), ['form[division]' => (string) $this->sport->getId()]);
        self::assertResponseRedirects($path);
        self::assertSame($this->sport->getId(), $this->em->find(Tournament::class, $tournament->getId())->getDivision()?->getId());

        $staleForm = $this->client->request('GET', '/admin/teams/new')->selectButton('Speichern')->form();
        $this->sport = $this->em->find(Sport::class, $this->sport->getId());
        $this->sport->setCompetitionEnabled(false);
        $this->em->flush();
        $this->client->submit($staleForm, [
            'form[name]' => 'Blocked new team', 'form[sport]' => (string) $this->sport->getId(), 'form[type]' => 'team',
        ]);
        self::assertNull($this->em->getRepository(Team::class)->findOneBy(['name' => 'Blocked new team']));
        $this->client->request('GET', '/admin/teams/'.$this->team->getId().'/roster/new');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/teams/'.$this->team->getId().'/training/new');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $path.'/entry');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/tournaments/entry/'.$entry->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Mannschaftsmeldung zurückziehen');
        self::assertSelectorTextNotContains('body', 'Spieler registrieren');
        $crawler = $this->client->request('GET', '/admin/tournaments/entry/'.$entry->getId().'/payment');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Speichern')->form(), [
            'form[amount]' => '10,00', 'form[reference]' => 'MODULE-TEST-1',
        ]);
        self::assertResponseRedirects();
        self::assertSame(1, $this->em->getRepository(TournamentPayment::class)->count([]));
        $crawler = $this->client->request('GET', '/admin/tournaments/entry/'.$entry->getId());
        $this->client->submit($crawler->selectButton('Mannschaftsmeldung zurückziehen')->form());
        self::assertResponseRedirects($path);
        self::assertTrue($this->em->find(TournamentEntry::class, $entry->getId())->isWithdrawn());

        $this->sport = $this->em->find(Sport::class, $this->sport->getId());
        $this->sport->setCompetitionEnabled(true);
        $this->em->flush();
        $this->client->request('GET', $path.'/entry');
        self::assertResponseIsSuccessful();
    }

    public function testSuperAdminCompetitionUsesSelectedClub(): void
    {
        $otherClub = (new Club())->setName('Other Competition Club');
        $otherSport = (new Sport())->setClub($otherClub)->setName('Other competition sport');
        $otherTeam = (new Team())->setSport($otherSport)->setName('Other competition team');
        $ownTournament = new Tournament($this->club);
        $ownTournament->setName('Own scoped tournament');
        $ownTournament->setStartsAt(new \DateTimeImmutable('2027-01-01 10:00'));
        $ownTournament->setEndsAt(new \DateTimeImmutable('2027-01-01 18:00'));
        $ownTournament->setStatus(TournamentStatus::OPEN);
        $otherTournament = new Tournament($otherClub);
        $otherTournament->setName('Other scoped tournament');
        $otherTournament->setStartsAt(new \DateTimeImmutable('2027-01-02 10:00'));
        $otherTournament->setEndsAt(new \DateTimeImmutable('2027-01-02 18:00'));
        $otherTournament->setStatus(TournamentStatus::OPEN);
        $otherEntry = new TournamentEntry($otherTournament);
        $otherEntry->setName('Other entry');
        $otherOpponent = new TournamentEntry($otherTournament);
        $otherOpponent->setName('Other opponent');
        $otherPlayer = new TournamentPlayer($otherEntry);
        $otherPlayer->setName('Other player');
        $otherPlayer->setEligibilityEvidence('Evidence');
        $otherMatch = new TournamentMatch($otherTournament);
        $otherMatch->setHome($otherEntry);
        $otherMatch->setAway($otherOpponent);
        $otherDocument = new TournamentDocument($otherTournament, 'fixture.pdf', 'fixture.pdf', 'application/pdf', 1);
        foreach ([$otherClub, $otherSport, $otherTeam, $ownTournament, $otherTournament, $otherEntry, $otherOpponent, $otherPlayer, $otherMatch, $otherDocument] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $super = $this->account('scope-competition-super', User::ROLE_SUPER_ADMIN);
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/teams');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Own Team');
        self::assertSelectorTextNotContains('body', 'Other competition team');
        $selection = $crawler->filter('form[name="admin_club"]')->first()->form();
        $crawler = $this->client->request('GET', '/admin/teams/new');
        self::assertSelectorNotExists('select[name="form[sport]"] option[value="'.$otherSport->getId().'"]');
        $staleTeamForm = $crawler->filter('form[name="form"]')->form();
        $this->client->request('GET', '/admin/teams/'.$otherTeam->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/tournaments');
        self::assertSelectorTextContains('body', 'Own scoped tournament');
        self::assertSelectorTextNotContains('body', 'Other scoped tournament');
        $this->client->request('GET', '/admin/tournaments/'.$otherTournament->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/tournaments/new?club='.$otherClub->getId());
        self::assertResponseStatusCodeSame(403);
        foreach ([
            '/admin/tournaments/'.$otherTournament->getId().'/edit',
            '/admin/tournaments/'.$otherTournament->getId().'/entry',
            '/admin/tournaments/'.$otherTournament->getId().'/match/new',
            '/admin/tournaments/'.$otherTournament->getId().'/generate',
            '/admin/tournaments/entry/'.$otherEntry->getId(),
            '/admin/tournaments/entry/'.$otherEntry->getId().'/payment',
            '/admin/tournaments/match/'.$otherMatch->getId().'/edit',
            '/admin/tournaments/match/'.$otherMatch->getId().'/result',
            '/admin/tournaments/document/'.$otherDocument->getId(),
        ] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $csrf = static::getContainer()->get('security.csrf.token_manager');
            $tokens = [
                'entry' => $csrf->getToken('entry_withdraw_'.$otherEntry->getId())->getValue(),
                'player' => $csrf->getToken('player_remove_'.$otherPlayer->getId())->getValue(),
                'reset' => $csrf->getToken('tournament_reset_'.$otherTournament->getId())->getValue(),
                'status' => $csrf->getToken('tournament_status_'.$otherTournament->getId())->getValue(),
            ];
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        foreach ([
            ['/admin/tournaments/entry/'.$otherEntry->getId().'/withdraw', ['_token' => $tokens['entry']]],
            ['/admin/tournaments/player/'.$otherPlayer->getId().'/remove', ['_token' => $tokens['player']]],
            ['/admin/tournaments/'.$otherTournament->getId().'/reset-schedule', ['_token' => $tokens['reset'], 'confirm' => '1']],
            ['/admin/tournaments/'.$otherTournament->getId().'/status', ['_token' => $tokens['status'], 'status' => 'cancelled']],
            ['/admin/tournaments/'.$otherTournament->getId().'/document', []],
        ] as [$url, $parameters]) {
            $this->client->request('POST', $url, $parameters);
            self::assertResponseStatusCodeSame(403, $url);
        }
        self::assertFalse($otherEntry->isWithdrawn());
        self::assertSame(TournamentStatus::OPEN, $otherTournament->getStatus());
        self::assertNotNull($this->em->find(TournamentPlayer::class, $otherPlayer->getId()));
        $this->client->submit($selection, ['admin_club[club]' => (string) $otherClub->getId()]);
        self::assertResponseRedirects();
        $this->client->submit($staleTeamForm, ['form[name]' => 'Stale team', 'form[type]' => 'team']);
        self::assertSelectorTextContains('body', 'CSRF-Token');
        self::assertSame(0, $this->em->getRepository(Team::class)->count(['name' => 'Stale team']));
        $this->client->request('GET', '/admin/teams');
        self::assertSelectorTextContains('body', 'Other competition team');
        self::assertSelectorTextNotContains('body', 'Own Team');
        $this->client->request('GET', '/admin/tournaments');
        self::assertSelectorTextContains('body', 'Other scoped tournament');
        self::assertSelectorTextNotContains('body', 'Own scoped tournament');
        $this->client->request('GET', '/admin/tournaments/'.$ownTournament->getId());
        self::assertResponseStatusCodeSame(403);
        foreach (['/admin/tournaments/entry/'.$otherEntry->getId(), '/admin/tournaments/match/'.$otherMatch->getId().'/result'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
        }
    }

    public function testDivisionAdministrationIsClubScopedAndPreservesExistingTeams(): void
    {
        $ownClubId = $this->club->getId();
        $sportId = $this->sport->getId();
        $this->client->request('GET', '/admin/settings/sports');
        self::assertResponseRedirects('/admin/de/sport');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('table.datagrid');
        self::assertSelectorExists('.navbar-custom-menu [data-sport-club-context] + .user-menu-wrapper');
        $this->client->clickLink('Funktionen');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Funktionen');
        $crawler = $this->client->request('GET', '/admin/de/sport/new');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="Sport"]')->form(), [
            'Sport[name]' => 'EasyAdmin Sport',
            'Sport[sortOrder]' => '3',
        ]);
        self::assertResponseRedirects();
        $easySport = $this->em->getRepository(Sport::class)->findOneBy(['name' => 'EasyAdmin Sport']);
        self::assertNotNull($easySport);
        self::assertSame($ownClubId, $easySport->getClub()->getId());
        $crawler = $this->client->request('GET', '/admin/de/sport/new');
        $this->client->submit($crawler->filter('form[name="Sport"]')->form(), [
            'Sport[name]' => 'EasyAdmin Sport',
            'Sport[sortOrder]' => '3',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Diese Sparte existiert in diesem Verein bereits.');
        $crawler = $this->client->request('GET', '/admin/de/sport/'.$easySport->getId().'/edit');
        $this->client->submit($crawler->filter('form[name="Sport"]')->form(), [
            'Sport[name]' => 'EasyAdmin Sport aktualisiert',
        ]);
        self::assertResponseRedirects();
        self::assertNotNull($this->em->getRepository(Sport::class)->findOneBy(['name' => 'EasyAdmin Sport aktualisiert']));
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $toggleToken = static::getContainer()->get('security.csrf.token_manager')->getToken('ea-toggle')->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        $this->client->request('PATCH', '/admin/de/sport/'.$sportId.'/edit?'.http_build_query([
            'fieldName' => 'active', 'newValue' => 'false', 'csrfToken' => $toggleToken,
        ]), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->em->find(Sport::class, $sportId)->isActive());
        $crawler = $this->client->request('GET', '/admin/divisions/club/'.$ownClubId.'/new');
        $this->client->submit($crawler->selectButton('Sparte speichern')->form(), [
            'division[name]' => 'Triathlon', 'division[shortName]' => 'TRI', 'division[sortOrder]' => '5',
        ]);
        self::assertResponseRedirects('/admin/settings/sports', 303);
        $created = $this->em->getRepository(Sport::class)->findOneBy(['name' => 'Triathlon']);
        self::assertNotNull($created);
        self::assertSame($ownClubId, $created->getClub()->getId());
        $crawler = $this->client->request('GET', '/admin/divisions/club/'.$ownClubId.'/new');
        $this->client->submit($crawler->selectButton('Sparte speichern')->form(), ['division[name]' => 'Triathlon']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Diese Sparte existiert in diesem Verein bereits.');
        $crawler = $this->client->request('GET', '/admin/divisions/'.$sportId.'/edit');
        $this->client->submit($crawler->selectButton('Sparte speichern')->form(), ['division[name]' => 'Unterwasserrugby neu']);
        self::assertResponseRedirects();
        self::assertSame($sportId, $this->em->find(Team::class, $this->team->getId())->getSport()->getId());

        $other = (new Club())->setName('Other club');
        $this->em->persist($other); $this->em->flush();
        $otherSport = (new Sport())->setClub($other)->setName('Other sport');
        $this->em->persist($otherSport); $this->em->flush();
        $this->client->request('GET', '/admin/de/sport/'.$sportId.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="Sport[active]"]');
        $this->client->request('POST', '/admin/de/sport/'.$sportId.'/delete');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/settings/sports?club='.$other->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/divisions/club/'.$other->getId().'/new');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/divisions/'.$otherSport->getId().'/edit');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/divisions/club/'.$ownClubId.'/new', [
            'division' => ['name' => 'Without CSRF', 'sortOrder' => '0', '_token' => 'invalid'],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->em->getRepository(Sport::class)->findOneBy(['name' => 'Without CSRF']));
        $member = $this->account('division-member', User::ROLE_MEMBER);
        $this->client->loginUser($member);
        $this->client->request('GET', '/admin/divisions/club/'.$ownClubId.'/new');
        self::assertResponseStatusCodeSame(403);
        $super = $this->account('division-super', User::ROLE_SUPER_ADMIN);
        $this->client->loginUser($super);
        $this->client->request('GET', '/admin/settings/sports?club='.$other->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/settings/sports');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('[data-sport-club-context]', 'Own Competition Club');
        $selectionForm = $crawler->filter('form[name="admin_club"]')->first()->form();
        $this->client->request('POST', '/admin/settings/club', ['admin_club' => ['club' => (string) $other->getId(), '_token' => 'invalid']]);
        self::assertResponseStatusCodeSame(422);
        $this->client->submit($selectionForm, ['admin_club[club]' => (string) $other->getId()]);
        self::assertResponseRedirects('/admin/settings/sports', 303);
        $this->client->followRedirect();
        self::assertResponseRedirects('/admin/de/sport');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-sport-club-context]', 'Other club');
        self::assertSelectorTextContains('body', 'Other sport');
        self::assertSelectorNotExists('a[href="/admin/divisions/'.$sportId.'/edit"]');
        $this->client->request('GET', '/admin/de/sport');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Other sport');
        self::assertSelectorTextNotContains('body', 'Unterwasserrugby neu');
        $this->client->request('GET', '/admin/de/sport/'.$sportId.'/edit');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/de/sport/'.$otherSport->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('select[name="Sport[club]"]');
        $stack = static::getContainer()->get(\Symfony\Component\HttpFoundation\RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $toggleToken = static::getContainer()->get('security.csrf.token_manager')->getToken('ea-toggle')->getValue();
            $batchToken = static::getContainer()->get('security.csrf.token_manager')
                ->getToken('ea-batch-action-batchDelete-'.Sport::class)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally {
            $stack->pop();
        }
        $this->client->request('PATCH', '/admin/de/sport/'.$otherSport->getId().'/edit?'.http_build_query([
            'fieldName' => 'active', 'newValue' => 'false', 'csrfToken' => $toggleToken,
        ]), [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->em->find(Sport::class, $otherSport->getId())->isActive());
        $this->client->request('POST', '/admin/de/sport/batch-delete', [
            'batchActionName' => 'batchDelete',
            'entityFqcn' => Sport::class,
            'batchActionCsrfToken' => $batchToken,
            'batchActionEntityIds' => [(string) $otherSport->getId(), (string) $sportId],
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->em->find(Sport::class, $otherSport->getId()));
        self::assertNotNull($this->em->find(Sport::class, $sportId));
        $crawler = $this->client->request('GET', '/admin/de/sport/new');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="Sport"]')->form(), [
            'Sport[name]' => 'Sport im ausgewählten Verein',
            'Sport[sortOrder]' => '2',
        ]);
        self::assertResponseRedirects();
        $legacyCreated = $this->em->getRepository(Sport::class)->findOneBy(['name' => 'Sport im ausgewählten Verein']);
        self::assertNotNull($legacyCreated);
        self::assertSame($other->getId(), $legacyCreated->getClub()->getId());
        $this->client->request('GET', '/admin/divisions/'.$sportId.'/edit');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/divisions/club/'.$ownClubId.'/new', [
            'division' => ['name' => 'Wrong context', '_token' => 'invalid'],
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/divisions/'.$otherSport->getId().'/edit');
        self::assertResponseIsSuccessful();
    }

    public function testDivisionLeaderAssignmentIsScopedAndTimeLimited(): void
    {
        $leader = $this->account('division-leader', User::ROLE_MEMBER);
        $trainer = $this->account('division-trainer', User::ROLE_MEMBER);
        $otherSport = (new Sport())->setClub($this->em->find(Club::class, $this->club->getId()))->setName('Triathlon');
        $this->em->persist($otherSport); $this->em->flush();
        $otherTeam = (new Team())->setSport($otherSport)->setName('Other team');
        $this->em->persist($otherTeam); $this->em->flush();
        $otherClub = (new Club())->setName('Foreign club'); $this->em->persist($otherClub); $this->em->flush();
        $foreign = $this->account('foreign-division', User::ROLE_MEMBER, $otherClub);
        $sportId = $this->sport->getId();
        $formUrl = '/admin/divisions/'.$sportId.'/functions/new';
        $crawler = $this->client->request('GET', $formUrl);
        self::assertSelectorNotExists('option[value="'.$foreign->getMember()->getId().'"]');
        $token = $crawler->filter('input[name="division_role_assignment[_token]"]')->attr('value');
        $this->client->request('POST', $formUrl, ['division_role_assignment' => [
            'member' => (string) $foreign->getMember()->getId(), 'role' => 'leader',
            'startsAt' => '2020-01-01', 'endsAt' => '', '_token' => $token,
        ]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->em->getRepository(DivisionRoleAssignment::class)->count([]));
        $this->client->request('POST', $formUrl, ['division_role_assignment' => [
            'member' => (string) $leader->getMember()->getId(), 'role' => 'leader',
            'startsAt' => '2020-01-01', 'endsAt' => '', '_token' => 'invalid',
        ]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->em->getRepository(DivisionRoleAssignment::class)->count([]));
        $crawler = $this->client->request('GET', $formUrl);
        $this->client->submit($crawler->selectButton('Funktion speichern')->form(), [
            'division_role_assignment[member]' => (string) $leader->getMember()->getId(),
            'division_role_assignment[role]' => 'leader',
            'division_role_assignment[startsAt]' => '2020-01-01',
            'division_role_assignment[endsAt]' => '',
        ]);
        self::assertResponseRedirects('/admin/divisions/'.$sportId.'/functions', 303);
        $assignment = $this->em->getRepository(DivisionRoleAssignment::class)->findOneBy(['role' => DivisionRole::LEADER]);
        self::assertNotNull($assignment);
        $assignmentId = $assignment->getId();
        $this->client->loginUser($leader);
        $this->client->request('GET', '/admin/teams/'.$this->team->getId());
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/admin/teams/'.$otherTeam->getId());
        self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request('GET', '/admin/teams/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('option[value="'.$sportId.'"]');
        self::assertSelectorNotExists('option[value="'.$otherSport->getId().'"]');
        $teamToken = $crawler->filter('input[name="form[_token]"]')->attr('value');
        $this->client->request('POST', '/admin/teams/new', ['form' => [
            'name' => 'Forbidden team', 'sport' => (string) $otherSport->getId(),
            'type' => 'team', 'active' => '1', '_token' => $teamToken,
        ]]);
        self::assertNull($this->em->getRepository(Team::class)->findOneBy(['name' => 'Forbidden team']));
        $crawler = $this->client->request('GET', '/admin/teams/new');
        $this->client->submit($crawler->selectButton('Speichern')->form(), [
            'form[name]' => 'Leader team', 'form[sport]' => (string) $sportId,
            'form[type]' => 'team', 'form[active]' => '1',
        ]);
        self::assertResponseRedirects();
        $this->client->request('GET', $formUrl);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/divisions/functions/'.$assignmentId.'/edit');
        self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/divisions/functions/'.$assignmentId.'/edit');
        $this->client->submit($crawler->selectButton('Funktion speichern')->form(), [
            'division_role_assignment[endsAt]' => '2019-12-31',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Das Ende darf nicht vor dem Beginn liegen.');
        $crawler = $this->client->request('GET', '/admin/divisions/functions/'.$assignmentId.'/edit');
        $this->client->submit($crawler->selectButton('Funktion speichern')->form(), [
            'division_role_assignment[endsAt]' => '2020-01-02',
        ]);
        self::assertResponseRedirects();
        $this->client->loginUser($leader);
        $this->client->request('GET', '/admin/teams/'.$this->team->getId());
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/divisions/functions/'.$assignmentId.'/edit');
        $this->client->submit($crawler->selectButton('Funktion speichern')->form(), [
            'division_role_assignment[startsAt]' => '2099-01-01',
            'division_role_assignment[endsAt]' => '',
        ]);
        self::assertResponseRedirects();
        $this->client->loginUser($leader);
        $this->client->request('GET', '/admin/teams/'.$this->team->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/divisions/functions/'.$assignmentId.'/edit');
        $this->client->submit($crawler->selectButton('Funktion speichern')->form(), [
            'division_role_assignment[startsAt]' => '2020-01-01',
            'division_role_assignment[endsAt]' => '',
        ]);
        self::assertResponseRedirects();
        $leaderMember = $this->em->find(Member::class, $leader->getMember()->getId());
        $leaderMember->setMembershipStatus(MembershipStatus::FORMER);
        $this->em->flush();
        $this->client->loginUser($leader);
        $this->client->request('GET', '/admin/teams/'.$this->team->getId());
        self::assertResponseRedirects('/login');
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', $formUrl);
        $this->client->submit($crawler->selectButton('Funktion speichern')->form(), [
            'division_role_assignment[member]' => (string) $trainer->getMember()->getId(),
            'division_role_assignment[role]' => 'trainer',
            'division_role_assignment[startsAt]' => '2020-01-01',
            'division_role_assignment[endsAt]' => '',
        ]);
        self::assertResponseRedirects();
        $this->client->loginUser($trainer);
        $this->client->request('GET', '/admin/teams/'.$this->team->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testRoundRobinResultsStandingsCorrectionFeesAndImmutableArchive(): void
    {
        $tournament = $this->tournament();
        $service = $this->service();
        $entries = $this->externalEntries($tournament, 3);
        $service->generate($tournament, 20);
        $matches = $service->matches($tournament);
        self::assertCount(3, $matches);
        $pairs = [];
        foreach ($matches as $match) {
            $pair = [$match->getHome()->getId(), $match->getAway()->getId()]; sort($pair);
            $pairs[] = implode('-', $pair);
        }
        self::assertCount(3, array_unique($pairs));
        $service->transition($tournament, TournamentStatus::OPEN);
        $service->transition($tournament, TournamentStatus::RUNNING);
        foreach ($matches as $match) {
            $service->recordResult($match, 2, 1, 'test', 'Initial result', $match->getVersion());
        }
        $first = $matches[0];
        $oldVersion = $first->getVersion();
        $service->recordResult($first, 4, 4, 'test', 'Referee correction', $first->getVersion());
        self::assertCount(2, $first->getResultHistory());
        self::assertGreaterThan($oldVersion, $first->getVersion());
        $standings = $service->standings($tournament)['A'];
        self::assertCount(3, $standings);
        self::assertSame(6, array_sum(array_column($standings, 'played')));
        self::assertSame(8, array_sum(array_column($standings, 'points')));
        self::assertSame(array_sum(array_column($standings, 'for')), array_sum(array_column($standings, 'against')));
        $service->payment($entries[0], 2550, 'pay-1', 'test');
        $service->payment($entries[0], -550, 'refund-1', 'test');
        self::assertSame(2000, $service->paidCents($entries[0]));
        $service->transition($tournament, TournamentStatus::COMPLETED);
        $archive = $tournament->getArchive();
        self::assertNotNull($archive);
        self::assertSame($standings, $archive['standings']['A']);
        $this->client->request('GET', '/admin/tournaments/' . $tournament->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-tournament-standings]');
        self::assertSelectorNotExists('a[href$="/generate"]');
        $this->client->request('GET', '/admin/tournaments/' . $tournament->getId() . '/edit');
        self::assertResponseStatusCodeSame(403);
        try { $service->recordResult($first, 9, 0, 'test', 'Forbidden edit', $first->getVersion()); self::fail('Archive must lock results.'); }
        catch (\DomainException) { self::assertSame($archive, $tournament->getArchive()); }
    }

    public function testEvenAndGroupedRoundRobinContainsEveryPairWithoutRoundConflicts(): void
    {
        $tournament = $this->tournament();
        $tournament->setEndsAt($tournament->getStartsAt()->modify('+2 days'));
        $entries = $this->externalEntries($tournament, 6);
        foreach ($entries as $i => $entry) { $entry->setGroupName($i < 4 ? 'A' : 'B'); }
        $this->em->flush();
        $this->service()->generate($tournament, 10);
        $matches = $this->service()->matches($tournament);
        self::assertCount(7, $matches);
        $rounds = []; $pairs = [];
        foreach ($matches as $match) {
            self::assertSame($match->getHome()->getGroupName(), $match->getAway()->getGroupName());
            foreach ([$match->getHome(), $match->getAway()] as $entry) {
                $key = $match->getRoundNumber() . '-' . $entry->getId();
                self::assertArrayNotHasKey($key, $rounds);
                $rounds[$key] = true;
            }
            $pair = [$match->getHome()->getId(), $match->getAway()->getId()]; sort($pair); $pairs[] = implode('-', $pair);
        }
        self::assertCount(7, array_unique($pairs));
        try { $this->service()->generate($tournament, 10); self::fail('Must not overwrite existing games.'); }
        catch (\DomainException) { self::assertCount(7, $this->service()->matches($tournament)); }
    }

    public function testEligibilityRosterLimitsAndExternalPlayersNeverCreateMemberships(): void
    {
        $tournament = $this->tournament();
        $tournament->setMaxPlayers(1);
        $assignment = $this->player('eligible-player');
        $entry = new TournamentEntry($tournament); $entry->setTeam($this->team); $entry->setName('Own entry');
        $this->service()->register($entry);
        $player = new TournamentPlayer($entry); $player->setTeamMember($assignment); $player->setEligibilityEvidence('Licence checked');
        $this->service()->addPlayer($player);
        self::assertSame('eligible-player Diver', $player->getName());
        self::assertSame('Defence', $player->getPosition());
        self::assertNull($this->service()->eligibility($assignment, $tournament));
        $assignment->setEligibilityUntil($tournament->getEndsAt()->modify('-1 day'));
        self::assertNotNull($this->service()->eligibility($assignment, $tournament));
        $assignment->setEligibilityUntil($tournament->getEndsAt());
        $before = $this->em->getRepository(Member::class)->count([]);
        $external = $this->externalEntries($tournament, 1)[0];
        $externalPlayer = new TournamentPlayer($external);
        $externalPlayer->setName('External Guest Player'); $externalPlayer->setEligibilityEvidence('External licence verified by organizer');
        $this->service()->addPlayer($externalPlayer);
        self::assertSame($before, $this->em->getRepository(Member::class)->count([]));
        self::assertNull($externalPlayer->getTeamMember());
        $duplicate = new TournamentPlayer($entry); $duplicate->setTeamMember($assignment); $duplicate->setEligibilityEvidence('Checked');
        try { $this->service()->addPlayer($duplicate); self::fail('Roster limit must be enforced.'); }
        catch (\DomainException) { self::assertSame(2, $this->em->getRepository(TournamentPlayer::class)->count([])); }
        self::assertCount(0, $this->em->getRepository(Booking::class)->findAll());
    }

    public function testDivisionTrainerRequiresExplicitTeamAssignment(): void
    {
        $trainer = $this->account('division-trainer', User::ROLE_MEMBER);
        $divisionRole = new DivisionRoleAssignment($this->sport);
        $divisionRole->setMember($trainer->getMember());
        $divisionRole->setRole(DivisionRole::TRAINER);
        $otherTeam = (new Team())->setSport($this->sport)->setName('Other team in same division');
        $otherSport = (new Sport())->setClub($this->club)->setName('Other division')->setShortName('other');
        $otherDivisionTeam = (new Team())->setSport($otherSport)->setName('Other division team');
        $foreignClub = (new Club())->setName('Foreign trainer club');
        $foreignSport = (new Sport())->setClub($foreignClub)->setName('Foreign division')->setShortName('foreign');
        $foreignTeam = (new Team())->setSport($foreignSport)->setName('Foreign team');
        foreach ([$divisionRole, $otherTeam, $otherSport, $otherDivisionTeam, $foreignClub, $foreignSport, $foreignTeam] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $this->client->loginUser($trainer);
        $this->client->request('GET', '/admin/teams/'.$this->team->getId());
        self::assertResponseStatusCodeSame(403);

        $assignment = (new TeamMember())->setTeam($this->em->find(Team::class, $this->team->getId()))
            ->setMember($this->em->find(Member::class, $trainer->getMember()->getId()))->setRole(TeamMemberRole::TRAINER);
        $this->em->persist($assignment); $this->em->flush();
        $this->client->request('GET', '/admin/teams/'.$this->team->getId());
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/admin/teams/'.$this->team->getId().'/training/new');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Speichern')->form(), [
            'form[title]' => 'Assigned team training', 'form[startsAt]' => '2027-02-01T18:00',
            'form[endsAt]' => '2027-02-01T19:00', 'form[location]' => 'Pool',
        ]);
        self::assertResponseRedirects();
        foreach ([$otherTeam, $otherDivisionTeam, $foreignTeam] as $team) {
            foreach (['', '/training/new'] as $suffix) {
                $this->client->request('GET', '/admin/teams/'.$team->getId().$suffix);
                self::assertResponseStatusCodeSame(403);
            }
        }
        $this->em->find(TeamMember::class, $assignment->getId())->setLeftAt(new \DateTime('yesterday'));
        $this->em->flush();
        $this->client->request('GET', '/admin/teams/'.$this->team->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testClubTrainerAndMemberBoundariesAndCsrfProtectAllWrites(): void
    {
        $tournament = $this->tournament();
        $foreignClub = (new Club())->setName('Foreign Competition Club');
        $this->em->persist($foreignClub);
        $foreign = $this->account('foreign-admin', User::ROLE_ADMIN, $foreignClub);
        $trainer = $this->account('trainer', User::ROLE_MEMBER);
        $assignment = (new TeamMember())->setTeam($this->team)->setMember($trainer->getMember())->setRole(TeamMemberRole::TRAINER);
        $this->em->persist($assignment); $this->em->flush();
        $this->client->loginUser($foreign);
        foreach (['/admin/teams/' . $this->team->getId(), '/admin/tournaments/' . $tournament->getId(), '/admin/tournaments/' . $tournament->getId() . '/edit'] as $url) {
            $this->client->request('GET', $url); self::assertResponseStatusCodeSame(403);
        }
        $this->client->loginUser($trainer);
        $this->client->request('GET', '/admin/teams/' . $this->team->getId());
        self::assertResponseIsSuccessful(); self::assertSelectorExists('[data-competition-navigation]');
        self::assertSelectorExists('aside.sidebar');
        self::assertSelectorNotExists('body[data-site-theme]');
        self::assertSelectorNotExists('#frontendNavbar');
        $managedAssignment = $this->em->find(TeamMember::class, $assignment->getId());
        $managedAssignment->setLeftAt(new \DateTime('yesterday')); $this->em->flush();
        $this->client->request('GET', '/admin/teams/' . $this->team->getId()); self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/tournaments/new'); self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/teams/new'); self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($this->admin);
        $this->client->request('POST', '/admin/tournaments/' . $tournament->getId() . '/status', ['status' => 'open', '_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(TournamentStatus::DRAFT, $this->em->find(Tournament::class, $tournament->getId())->getStatus());
        $crawler = $this->client->request('GET', '/admin/tournaments/' . $tournament->getId());
        $token = $crawler->filter('form[action$="/status"] input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/admin/tournaments/' . $tournament->getId() . '/status', ['status' => 'open', '_token' => $token]);
        self::assertResponseRedirects();
        $this->client->loginUser($foreign);
        $this->client->request('GET', '/admin/tournaments/' . $tournament->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href$="/edit"]');
        $this->client->request('GET', '/admin/tournaments/' . $tournament->getId() . '/edit');
        self::assertResponseStatusCodeSame(403);
        $ordinary = $this->account('ordinary', User::ROLE_MEMBER);
        $this->client->loginUser($ordinary);
        foreach (['/admin/teams', '/admin/tournaments'] as $url) {
            $this->client->request('GET', $url); self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('GET', '/admin/calendar'); self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-event-key="tournament-'.$tournament->getId().'"]');
        $contextless = $this->account('contextless-admin', User::ROLE_ADMIN);
        $contextless->setMember(null); $this->em->flush();
        $this->client->loginUser($contextless);
        foreach (['/admin/teams', '/admin/tournaments', '/admin/calendar'] as $url) {
            $this->client->request('GET', $url); self::assertResponseStatusCodeSame(403);
        }
    }

    public function testSharedCalendarProjectsOriginalDatesWithoutDuplicateRecords(): void
    {
        $tournament = $this->tournament(); $tournament->setStatus(TournamentStatus::OPEN);
        $session = new TeamTraining($this->team);
        $session->setTitle('Own team practice'); $session->setStartsAt($tournament->getStartsAt()->modify('-1 day'));
        $session->setEndsAt($session->getStartsAt()->modify('+2 hours')); $session->setLocation('Training pool');
        $course = (new Courses())->setClub($this->club)->setTitle('Own dive course')->setCategory('training')->setStatus(CourseStatus::OPEN);
        $schedule = (new Schedule())->setCourses($course)->setTitle('Own theory session')->setStartDate($tournament->getStartsAt())->setStartTime(new \DateTime('10:00'))->setDuration(60);
        foreach ([$session, $course, $schedule] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $month = $tournament->getStartsAt()->format('Y-m');
        $crawler = $this->client->request('GET', '/admin/calendar?month=' . $month);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-club-calendar]', 'Own team practice');
        self::assertSelectorTextContains('[data-club-calendar]', 'Own theory session');
        self::assertSelectorTextContains('[data-club-calendar]', 'Competition Cup');
        self::assertCount(3, $crawler->filter('[data-event-key]'));
        self::assertSame('/admin/calendar', $crawler->filter('form[method="get"]')->attr('action'));
        $crawler = $this->client->request('GET', '/admin?routeName=club_calendar&month=' . $month);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Anzeigen')->form(), ['month' => $month]);
        self::assertRequestAttributeValueSame('_route', 'club_calendar');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->em->getRepository(TeamTraining::class)->count([]));
        self::assertSame(1, $this->em->getRepository(Schedule::class)->count([]));
        self::assertSame(1, $this->em->getRepository(Tournament::class)->count([]));
        $this->em->find(TeamTraining::class, $session->getId())->setCancelled(true); $this->em->flush();
        $this->client->request('GET', '/admin/calendar?month=' . $month);
        self::assertSelectorTextNotContains('[data-club-calendar]', 'Own team practice');
    }

    public function testProtectedDocumentsAndInvalidUploads(): void
    {
        $tournament = $this->tournament();
        $crawler = $this->client->request('GET', '/admin/tournaments/' . $tournament->getId());
        $token = $crawler->filter('form[enctype] input[name="_token"]')->attr('value');
        $source = tempnam(sys_get_temp_dir(), 'competition_pdf_');
        file_put_contents($source, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF");
        $storagePath = null;
        try {
            foreach (['not a PDF', str_repeat('x', 5 * 1024 * 1024 + 1)] as $invalidContents) {
                $invalidSource = tempnam(sys_get_temp_dir(), 'competition_invalid_');
                try {
                    file_put_contents($invalidSource, $invalidContents);
                    $this->client->request('POST', '/admin/tournaments/' . $tournament->getId() . '/document',
                        ['_token' => $token], ['document' => new UploadedFile($invalidSource, 'forged.pdf', 'application/pdf', null, true)]);
                    self::assertResponseRedirects();
                    self::assertSame(0, $this->em->getRepository(TournamentDocument::class)->count([]));
                } finally { if (is_file($invalidSource)) { unlink($invalidSource); } }
            }
            $this->client->request('POST', '/admin/tournaments/' . $tournament->getId() . '/document',
                ['_token' => $token], ['document' => new UploadedFile($source, 'rules.pdf', 'application/pdf', null, true)]);
            self::assertResponseRedirects();
            $document = $this->em->getRepository(TournamentDocument::class)->findOneBy(['tournament' => $tournament]);
            self::assertNotNull($document);
            $storagePath = static::getContainer()->get(PrivateMemberDocumentStorage::class)->path($document->getStorageName());
            $this->client->request('GET', '/admin/tournaments/document/' . $document->getId());
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
            self::assertStringContainsString('attachment;', $this->client->getResponse()->headers->get('Content-Disposition'));
            $member = $this->account('document-reader', User::ROLE_MEMBER);
            $this->client->loginUser($member);
            $this->client->request('GET', '/admin/tournaments/document/' . $document->getId());
            self::assertResponseStatusCodeSame(403);
        } finally {
            if (is_file($source)) { unlink($source); }
            if ($storagePath !== null && is_file($storagePath)) { unlink($storagePath); }
        }
    }

    public function testEmptyAndInvalidFormsReturnErrorsInsteadOfServerFailures(): void
    {
        $crawler = $this->client->request('GET', '/admin/tournaments/new');
        $this->client->submit($crawler->selectButton('Speichern')->form(), [
            'tournament[name]' => '', 'tournament[sportCode]' => '', 'tournament[organizer]' => '', 'tournament[location]' => '',
            'tournament[startsAt]' => '', 'tournament[endsAt]' => '', 'tournament[feeCents]' => '',
            'tournament[maxTeams]' => '', 'tournament[minPlayers]' => '', 'tournament[maxPlayers]' => '',
            'tournament[winPoints]' => '', 'tournament[drawPoints]' => '', 'tournament[lossPoints]' => '',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->em->getRepository(Tournament::class)->count([]));
        $tournament = $this->tournament();
        $crawler = $this->client->request('GET', '/admin/tournaments/' . $tournament->getId() . '/entry');
        $this->client->submit($crawler->selectButton('Speichern')->form(), ['form[name]' => '', 'form[groupName]' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->em->getRepository(TournamentEntry::class)->count([]));
        $tournament = $this->em->find(Tournament::class, $tournament->getId());
        $entry = $this->externalEntries($tournament, 1)[0];
        $crawler = $this->client->request('GET', '/admin/tournaments/entry/' . $entry->getId());
        $this->client->submit($crawler->selectButton('Spieler registrieren')->form(), ['form[name]' => '', 'form[eligibilityEvidence]' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->em->getRepository(TournamentPlayer::class)->count([]));
        $crawler = $this->client->request('GET', '/admin/teams/' . $this->team->getId() . '/training/new');
        $this->client->submit($crawler->selectButton('Speichern')->form(), [
            'form[title]' => '', 'form[location]' => '', 'form[startsAt]' => '', 'form[endsAt]' => '',
        ]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testPaymentFormUsesExactCentsAndRejectsDuplicatesOverpaymentsAndExcessRefunds(): void
    {
        $tournament = $this->tournament(); $entry = $this->externalEntries($tournament, 1)[0];
        foreach ([['12,34', 'payment-1'], ['13,16', 'payment-2'], ['-0,50', 'refund-1']] as [$amount, $reference]) {
            $crawler = $this->client->request('GET', '/admin/tournaments/entry/' . $entry->getId() . '/payment');
            $this->client->submit($crawler->selectButton('Speichern')->form(), ['form[amount]' => $amount, 'form[reference]' => $reference]);
            self::assertResponseRedirects();
        }
        $entry = $this->em->find(TournamentEntry::class, $entry->getId());
        self::assertSame(2500, $this->service()->paidCents($entry));
        foreach ([[1, 'payment-1'], [51, 'overpayment'], [-2501, 'excess-refund'], [0, 'empty-payment']] as [$amount, $reference]) {
            try { $this->service()->payment($entry, $amount, $reference, 'test'); self::fail('Invalid ledger booking must be rejected.'); }
            catch (\DomainException) { self::assertSame(2500, $this->service()->paidCents($entry)); }
        }
        self::assertSame(3, $this->em->getRepository(TournamentPayment::class)->count([]));
    }

    public function testManualScheduleRejectsSameTeamsGroupsCollisionsAndSupportsExplicitReset(): void
    {
        $tournament = $this->tournament(); $entries = $this->externalEntries($tournament, 3);
        $match = new TournamentMatch($tournament);
        $match->setHome($entries[0]); $match->setAway($entries[0]);
        try { $this->service()->saveMatch($match); self::fail('Same team cannot be its own opponent.'); } catch (\DomainException) {}
        $match->setAway($entries[1]); $match->setStartsAt($tournament->getStartsAt());
        $this->service()->saveMatch($match);
        $conflict = new TournamentMatch($tournament); $conflict->setHome($entries[0]); $conflict->setAway($entries[2]); $conflict->setRoundNumber(2);
        $conflict->setStartsAt($match->getStartsAt());
        try { $this->service()->saveMatch($conflict); self::fail('Simultaneous games for one team must be rejected.'); } catch (\DomainException) {}
        $conflict->setStartsAt($match->getStartsAt()->modify('+10 minutes'));
        try { $this->service()->saveMatch($conflict); self::fail('Overlapping match windows must be rejected.'); } catch (\DomainException) {}
        $conflict->setStartsAt($match->getStartsAt()->modify('+30 minutes'));
        $entries[2]->setGroupName('B');
        try { $this->service()->saveMatch($conflict); self::fail('Different groups must be rejected.'); } catch (\DomainException) {}
        $entries[2]->setGroupName('A'); $this->em->flush();
        $this->service()->saveMatch($conflict);
        self::assertCount(2, $this->service()->matches($tournament));
        $crawler = $this->client->request('GET', '/admin/tournaments/' . $tournament->getId());
        $token = $crawler->filter('form[action$="/reset-schedule"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/tournaments/' . $tournament->getId() . '/reset-schedule', ['_token' => $token, 'confirm' => '1']);
        self::assertResponseRedirects();
        self::assertSame(0, $this->em->getRepository(TournamentMatch::class)->count([]));
    }

    public function testClosedRostersConfigurationLocksAndOptimisticResultConflict(): void
    {
        $tournament = $this->tournament(); $entries = $this->externalEntries($tournament, 2);
        $this->client->request('GET', '/admin/tournaments/' . $tournament->getId() . '/edit');
        self::assertResponseStatusCodeSame(403);
        $tournament = $this->em->find(Tournament::class, $tournament->getId());
        $this->service()->generate($tournament, 20);
        $this->service()->transition($tournament, TournamentStatus::OPEN);
        $this->service()->transition($tournament, TournamentStatus::RUNNING);
        $match = $this->service()->matches($tournament)[0]; $version = $match->getVersion();
        $this->service()->recordResult($match, 0, 0, 'referee', 'Scoreless draw', $version);
        try {
            $this->service()->recordResult($match, 1, 0, 'referee', 'Stale correction', $version);
            self::fail('Stale score versions must not overwrite results.');
        } catch (\Doctrine\ORM\OptimisticLockException) { self::assertSame(0, $match->getHomeScore()); }
        $this->client->request('POST', '/admin/tournaments/entry/' . $entries[0]->getId(), ['form' => ['name' => 'Late player']]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/tournaments/entry/' . $entries[0]->getId());
        self::assertSelectorNotExists('button:contains("Spieler registrieren")');
        self::assertSame(0, $this->em->getRepository(TournamentPlayer::class)->count([]));
        $tournament = $this->em->find(Tournament::class, $tournament->getId());
        foreach ($this->service()->standings($tournament)['A'] as $row) {
            self::assertSame(1, $row['rank']); self::assertSame(1, $row['points']); self::assertSame(1, $row['drawn']);
        }
    }

    public function testRosterFormsPreserveSportAssignmentsAndRejectDuplicateMembers(): void
    {
        $account = $this->account('new-squad-player', User::ROLE_MEMBER);
        $sport = (new MemberSport())->setMember($account->getMember())->setSport($this->em->find(Sport::class, $this->sport->getId()));
        $account->getMember()->addSport($sport); $this->em->persist($sport); $this->em->flush();
        $crawler = $this->client->request('GET', '/admin/teams/' . $this->team->getId() . '/roster/new');
        $values = [
            'team_member[member]' => (string) $account->getMember()->getId(), 'team_member[role]' => 'player',
            'team_member[position]' => 'Goalkeeper', 'team_member[jerseyNumber]' => '0',
            'team_member[competitionEligible]' => '1', 'team_member[eligibilityNote]' => 'Valid player licence',
            'team_member[eligibilityUntil]' => '2028-12-31',
        ];
        $this->client->submit($crawler->selectButton('Speichern')->form(), $values);
        self::assertResponseRedirects();
        $assignment = $this->em->getRepository(TeamMember::class)->findOneBy(['member' => $account->getMember()->getId()]);
        self::assertSame(0, $assignment->getJerseyNumber()); self::assertTrue($assignment->isCompetitionEligible());
        self::assertSame('Goalkeeper', $assignment->getPosition());
        self::assertSame(1, $this->em->getRepository(MemberSport::class)->count([]));
        $crawler = $this->client->request('GET', '/admin/teams/' . $this->team->getId() . '/roster/new');
        $this->client->submit($crawler->selectButton('Speichern')->form(), $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Dieses Mitglied gehört bereits zum Kader.');
        self::assertSame(1, $this->em->getRepository(TeamMember::class)->count([]));
    }

    public function testResultFormsAcceptZeroScoresAndRejectStaleCorrectionsAndOutOfRangeScores(): void
    {
        $tournament = $this->tournament(); $this->externalEntries($tournament, 2);
        $this->service()->generate($tournament, 20);
        $this->service()->transition($tournament, TournamentStatus::OPEN);
        $this->service()->transition($tournament, TournamentStatus::RUNNING);
        $match = $this->service()->matches($tournament)[0];
        $path = '/admin/tournaments/match/' . $match->getId() . '/result';
        $crawler = $this->client->request('GET', $path);
        $form = $crawler->selectButton('Speichern')->form();
        $stale = $form->getPhpValues();
        $this->client->submit($form, ['form[home]' => '0', 'form[away]' => '0', 'form[reason]' => 'Scoreless draw']);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', '0 : 0');
        self::assertSelectorTextContains('details', 'Scoreless draw');
        $stale['form']['home'] = '1'; $stale['form']['away'] = '0'; $stale['form']['reason'] = 'Stale correction';
        $this->client->request('POST', $path, $stale);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Das Ergebnis wurde zwischenzeitlich geändert.');
        $crawler = $this->client->request('GET', $path);
        $this->client->submit($crawler->selectButton('Speichern')->form(), ['form[home]' => '10000', 'form[away]' => '-1', 'form[reason]' => 'Invalid scores']);
        self::assertResponseStatusCodeSame(422);
        $persisted = $this->em->find(TournamentMatch::class, $match->getId());
        self::assertSame(0, $persisted->getHomeScore()); self::assertSame(0, $persisted->getAwayScore());
        self::assertCount(1, $persisted->getResultHistory());
    }

    public function testEasyAdminAliasFormsAlwaysSubmitToCanonicalBackendRoutes(): void
    {
        $tournament = $this->tournament(); $editable = $this->tournament();
        $entries = $this->externalEntries($tournament, 2);
        $match = new TournamentMatch($tournament); $match->setHome($entries[0]); $match->setAway($entries[1]);
        $this->service()->saveMatch($match);
        $teamId = $this->team->getId(); $tournamentId = $tournament->getId(); $entryId = $entries[0]->getId();
        foreach ([
            ['competition_team_new', [], '/admin/teams/new'],
            ['competition_team_edit', ['id' => $teamId], '/admin/teams/' . $teamId . '/edit'],
            ['competition_roster_new', ['id' => $teamId], '/admin/teams/' . $teamId . '/roster/new'],
            ['competition_training_new', ['id' => $teamId], '/admin/teams/' . $teamId . '/training/new'],
            ['competition_tournament_new', [], '/admin/tournaments/new?club=' . $this->club->getId()],
            ['competition_tournament_edit', ['id' => $editable->getId()], '/admin/tournaments/' . $editable->getId() . '/edit'],
            ['competition_entry_new', ['id' => $tournamentId], '/admin/tournaments/' . $tournamentId . '/entry'],
            ['competition_entry', ['id' => $entryId], '/admin/tournaments/entry/' . $entryId],
            ['competition_match_new', ['id' => $tournamentId], '/admin/tournaments/' . $tournamentId . '/match/new'],
            ['competition_match_edit', ['matchId' => $match->getId()], '/admin/tournaments/match/' . $match->getId() . '/edit'],
            ['competition_result', ['id' => $match->getId()], '/admin/tournaments/match/' . $match->getId() . '/result'],
            ['competition_generate', ['id' => $tournamentId], '/admin/tournaments/' . $tournamentId . '/generate'],
            ['competition_payment', ['id' => $entryId], '/admin/tournaments/entry/' . $entryId . '/payment'],
        ] as [$route, $parameters, $action]) {
            $crawler = $this->client->request('GET', '/admin?' . http_build_query(['routeName' => $route, 'routeParams' => $parameters]));
            self::assertResponseIsSuccessful();
            self::assertSame($action, $crawler->filter('form[name]')->attr('action'), $route);
        }
        $crawler = $this->client->request('GET', '/admin?routeName=competition_team_new');
        $this->client->submit($crawler->selectButton('Speichern')->form(), [
            'form[name]' => 'Created via menu alias', 'form[sport]' => (string) $this->sport->getId(), 'form[type]' => 'team',
        ]);
        self::assertResponseRedirects();
        self::assertNotNull($this->em->getRepository(Team::class)->findOneBy(['name' => 'Created via menu alias']));
    }

    private function tournament(): Tournament
    {
        $tournament = new Tournament($this->em->find(Club::class, $this->club->getId()));
        $tournament->setDivision($this->em->find(Sport::class, $this->sport->getId()));
        $tournament->setName('Competition Cup'); $tournament->setSportCode('uwr'); $tournament->setOrganizer('Own Club');
        $tournament->setLocation('Competition pool'); $tournament->setFeeCents(2550);
        $tournament->setStartsAt((new \DateTimeImmutable('first day of next month'))->modify('+9 days')->setTime(9, 0));
        $tournament->setEndsAt($tournament->getStartsAt()->setTime(19, 0));
        $this->em->persist($tournament); $this->em->flush();
        return $tournament;
    }

    private function account(string $name, string $role, ?Club $club = null): User
    {
        $person = (new Person())->setFirstname($name)->setLastname('Diver')->setEmail($name . '@example.invalid');
        $club ??= $this->club;
        if ($club->getId() !== null) { $club = $this->em->find(Club::class, $club->getId()); }
        $member = (new Member())->setClub($club)->setPerson($person)->setMembershipStatus(MembershipStatus::ACTIVE);
        $user = (new User())->setUser($name)->setEmail($name . '@example.invalid')->setPassword('unused')->setIsVerified(true)->setMember($member)->setRoles([$role]);
        $this->em->persist($user); $this->em->flush();
        return $user;
    }

    private function player(string $name): TeamMember
    {
        $account = $this->account($name, User::ROLE_MEMBER);
        $sport = (new MemberSport())->setMember($account->getMember())->setSport($this->sport);
        $account->getMember()->addSport($sport);
        $assignment = (new TeamMember())->setMember($account->getMember())->setTeam($this->team)
            ->setRole(TeamMemberRole::PLAYER)->setPosition('Defence')->setCompetitionEligible(true)->setEligibilityNote('Licence checked');
        $this->em->persist($sport); $this->em->persist($assignment); $this->em->flush();
        return $assignment;
    }

    /** @return list<TournamentEntry> */
    private function externalEntries(Tournament $tournament, int $count): array
    {
        $entries = [];
        $offset = count($this->service()->entries($tournament));
        for ($i = 0; $i < $count; ++$i) {
            $entry = new TournamentEntry($tournament); $entry->setName('Guest Team ' . ($i + $offset));
            $this->service()->register($entry); $entries[] = $entry;
        }
        return $entries;
    }

    private function service(): TournamentService { return static::getContainer()->get(TournamentService::class); }
}
