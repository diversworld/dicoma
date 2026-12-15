<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\{BarDutyPolicy, Club, ClubEvent, ClubEventDocument, ClubEventRegistration, ClubFunction, ClubFunctionAssignment, ContributionClass, Courses, FileAction, MediaFile, MediaFolder, MediaFolderPermission, Member, MembershipPolicy, Person, Schedule, User, WebsiteDisplaySettings, WebsitePublication};
use App\Enum\{CourseStatus, MembershipStatus};
use App\Security\FolderPermissions;
use App\Service\MediaFileStorage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunTestsInSeparateProcesses};
use Symfony\Bundle\FrameworkBundle\{KernelBrowser, Test\WebTestCase};
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MediaFileHttpTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Club $club;
    private User $press;
    private User $admin;
    private User $member;
    private string $root;
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) { self::markTestSkipped('pdo_sqlite required.'); }
        foreach (['DATABASE_URL' => 'sqlite:///:memory:', 'MAILER_DSN' => 'null://null', 'PUBLIC_SITE_CLUB_ID' => '1'] as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value; putenv($key.'='.$value);
        }
        $_ENV['CLUB_FUNCTION_MEMBERSHIP_ENABLED'] = $_SERVER['CLUB_FUNCTION_MEMBERSHIP_ENABLED'] = str_starts_with($this->name(), 'testFunctionFolder') ? '1' : '0';
        $this->root = sys_get_temp_dir().'/dicoma-media-test-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->client = static::createClient(['environment' => 'test']); $this->client->disableReboot();
        static::getContainer()->set(MediaFileStorage::class, new MediaFileStorage($this->root));
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());
        $this->club = (new Club())->setName('Media club'); $this->em->persist($this->club); $this->em->flush();
        $this->press = $this->account('press', [User::ROLE_PRESS_OFFICER]);
        $this->admin = $this->account('admin', [User::ROLE_ADMIN]);
        $this->member = $this->account('member', []);
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) { if (is_file($path)) { unlink($path); } }
        if (isset($this->root)) {
            if (is_file($this->root.'/files/.website-media-active')) { unlink($this->root.'/files/.website-media-active'); }
            foreach ([$this->root.'/files/website_media', $this->root.'/files', $this->root] as $dir) {
                if (is_dir($dir)) { rmdir($dir); }
            }
        }
        parent::tearDown();
    }

    public function testFileManagerAndFolderErrorsAreTranslated(): void
    {
        $this->client->loginUser($this->admin);
        foreach ([
            'de' => ['Dateiverwaltung', 'Ordner anlegen', 'Der Ordnername muss', 'Erlaubt sind', '1 Datei(en) gespeichert.'],
            'en' => ['File manager', 'Create folder', 'The folder name must', 'Allowed formats are', '1 file(s) saved.'],
            'fr' => ['Gestion des fichiers', 'Créer un dossier', 'Le nom du dossier doit', 'Formats autorisés', '1 fichier(s) enregistré(s).'],
            'es' => ['Gestión de archivos', 'Crear carpeta', 'El nombre de carpeta debe', 'Se permiten', '1 archivo(s) guardado(s).'],
        ] as $locale => [$title, $button, $error, $uploadError, $saved]) {
            $this->client->request('GET', '/admin/'.$locale);
            self::assertResponseIsSuccessful();
            $this->client->request('GET', '/admin/media');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('body', $title);
            self::assertSelectorTextContains('body', $button);
            $token = $this->token('media_folder_create_'.$this->club->getId());
            $this->client->request('POST', '/admin/media/folders', ['_token' => $token, 'name' => '../invalid']);
            self::assertResponseRedirects('/admin/media', 303);
            $this->client->followRedirect();
            self::assertSelectorTextContains('body', $error);
            $this->postUpload('invalid.svg', '<svg></svg>', 'media_upload_'.$this->club->getId());
            $this->client->followRedirect();
            self::assertSelectorTextContains('[role="status"]', 'invalid.svg: '.$uploadError);
            $this->upload('test.pdf', "%PDF-1.4\n%%EOF\n");
            $this->client->followRedirect();
            self::assertSelectorTextContains('[role="status"]', $saved);
        }
        $this->postUpload('bad<img src=x onerror=alert(1)>.svg', '<svg></svg>', 'media_upload_'.$this->club->getId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'bad<img src=x onerror=alert(1)>.svg');
        self::assertSelectorNotExists('[role="status"] img');
    }

    public function testProtectedUploadDownloadValidationAndClubIsolation(): void
    {
        $this->client->loginUser($this->press);
        $png = $this->upload('bild.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l7sAAAAASUVORK5CYII=', true), 'Testbild');
        self::assertSame('image/png', $png->getMimeType());
        $this->client->request('GET', '/admin/media');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('img[src="/admin/media/'.$png->getId().'"]');
        $this->client->request('GET', '/admin/media/'.$png->getId());
        self::assertResponseIsSuccessful();
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
        $this->client->request('GET', '/admin/media/'.$png->getId().'/edit');
        $this->client->submitForm('Angaben speichern', ['form[originalName]' => 'Neu.png', 'form[altText]' => 'Neuer Alternativtext']);
        self::assertResponseRedirects('/admin/media', 303);
        $this->em->clear();
        $png = $this->em->find(MediaFile::class, $png->getId());
        self::assertSame('Neuer Alternativtext', $png->getAltText());
        $this->client->request('GET', '/admin/media/'.$png->getId().'/edit');
        $this->client->submitForm('Angaben speichern', ['form[originalName]' => '../bad', 'form[altText]' => '']);
        self::assertResponseStatusCodeSame(422);
        $this->em->clear();
        $png = $this->em->find(MediaFile::class, $png->getId());
        self::assertSame('Neu.png', $png->getOriginalName());
        $pdf = $this->upload('document.pdf', "%PDF-1.4\n%%EOF\n");
        $this->client->request('GET', '/admin/media/'.$pdf->getId());
        self::assertStringStartsWith('attachment', $this->client->getResponse()->headers->get('Content-Disposition'));

        $this->postUpload('fake.png', '<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'media_upload_'.$this->club->getId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Erlaubt sind');
        self::assertSame(2, $this->em->getRepository(MediaFile::class)->count([]));
        $this->postUpload('file.pdf', "%PDF-1.4\n%%EOF\n", 'invalid');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(2, $this->em->getRepository(MediaFile::class)->count([]));
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/admin/media/'.$png->getId());
        self::assertResponseStatusCodeSame(403);
        $other = (new Club())->setName('Other club'); $this->em->persist($other); $this->em->flush();
        $foreign = $this->account('foreign', [User::ROLE_ADMIN], $other);
        $this->client->loginUser($foreign);
        $this->client->request('GET', '/admin/media/'.$png->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testDeletedMediaIsProtectedAndCanBeRestoredOnlyWithItsOriginalBytes(): void
    {
        $this->client->loginUser($this->press);
        $content = "%PDF-1.4\n%%EOF\n";
        $file = $this->upload('recycle.pdf', $content);
        $id = $file->getId();
        $path = static::getContainer()->get(MediaFileStorage::class)->path($file);
        $this->post('/admin/media/'.$id.'/delete', 'media_delete_'.$id);
        self::assertResponseRedirects('/admin/media', 303);
        $this->em->clear();
        self::assertNull($this->em->find(MediaFile::class, $id));
        self::assertFileExists($path);
        $this->client->request('GET', '/admin/media/'.$id);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/recycle-bin');
        self::assertResponseStatusCodeSame(403);

        $super = $this->account('media-super', [User::ROLE_SUPER_ADMIN], $this->em->find(Club::class, $this->club->getId()));
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/recycle-bin');
        $form = $crawler->selectButton('Wiederherstellen')->form();
        unlink($path);
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Datei ist nicht lesbar oder fehlt');
        $form = $this->client->getCrawler()->selectButton('Wiederherstellen')->form();
        file_put_contents($path, 'changed');
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Datei wurde verändert');
        self::assertNull($this->em->find(MediaFile::class, $id));
        file_put_contents($path, $content);
        $this->client->submit($this->client->getCrawler()->selectButton('Wiederherstellen')->form());
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->em->clear();
        self::assertNotNull($this->em->find(MediaFile::class, $id));
        self::assertSame($content, file_get_contents($path));
        $this->client->loginUser($this->press);
        $this->client->request('GET', '/admin/media/'.$id);
        self::assertResponseIsSuccessful();
    }

    public function testExpiredMediaPurgeIsRetryableAndDoesNotDeleteChangedFiles(): void
    {
        $this->client->loginUser($this->press);
        $content = "%PDF-1.4\n%%EOF\n";
        $file = $this->upload('expired.pdf', $content);
        $id = $file->getId();
        $path = static::getContainer()->get(MediaFileStorage::class)->path($file);
        $this->post('/admin/media/'.$id.'/delete', 'media_delete_'.$id);
        $this->em->getConnection()->executeStatement("UPDATE recycle_bin_entry SET expires_at = '2000-01-01 00:00:00'");
        $this->em->clear();
        $tester = new \Symfony\Component\Console\Tester\CommandTester(static::getContainer()->get(\App\Command\RecycleBinPurgeCommand::class));
        file_put_contents($path, 'changed');
        try {
            $tester->execute(['--apply' => true]);
            self::fail('Changed files must not be purged.');
        } catch (\RuntimeException) {
            self::assertFileExists($path);
            self::assertSame(1, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
            self::assertSame('failed', $this->em->getConnection()->fetchOne('SELECT status FROM recycle_bin_purge_status WHERE id = 1'));
            self::assertSame(1, $tester->execute(['--check' => true]));
        }
        file_put_contents($path, $content);
        $replacement = new MediaFile($this->em->find(Club::class, $this->club->getId()), $file->getStorageName(), 'replacement.pdf', 'application/pdf', strlen($content), '');
        $this->em->persist($replacement);
        $this->em->flush();
        try {
            $tester->execute(['--apply' => true]);
            self::fail('A file used by a new record must not be purged.');
        } catch (\RuntimeException) {
            self::assertFileExists($path);
            self::assertSame(1, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
        }
        $this->em->remove($replacement);
        $this->em->flush();
        self::assertSame(0, $tester->execute(['--apply' => true]));
        self::assertFileDoesNotExist($path);
        self::assertSame(0, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));

        $file = $this->upload('retry.pdf', $content);
        $path = static::getContainer()->get(MediaFileStorage::class)->path($file);
        $this->post('/admin/media/'.$file->getId().'/delete', 'media_delete_'.$file->getId());
        $this->em->getConnection()->executeStatement("UPDATE recycle_bin_entry SET expires_at = '2000-01-01 00:00:00'");
        $this->em->clear();
        unlink($path);
        self::assertSame(0, $tester->execute(['--apply' => true]));
        self::assertSame(0, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
    }

    public function testPermanentMediaDeletionReportsSharedAndActiveReferences(): void
    {
        $this->client->loginUser($this->press);
        $content = "%PDF-1.4\n%%EOF\n";
        $file = $this->upload('privacy.pdf', $content);
        $name = $file->getStorageName();
        $path = static::getContainer()->get(MediaFileStorage::class)->path($file);
        $this->post('/admin/media/'.$file->getId().'/delete', 'media_delete_'.$file->getId());
        $firstId = $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->findOneBy([])->getId();
        $this->client->request('GET', '/admin/recycle-bin/'.$firstId.'/file');
        self::assertResponseStatusCodeSame(403);
        $club = $this->em->find(Club::class, $this->club->getId());
        $replacement = new MediaFile($club, $name, 'duplicate.pdf', 'application/pdf', strlen($content), '');
        $this->em->persist($replacement); $this->em->flush();
        $super = $this->account('privacy-media-super', [User::ROLE_SUPER_ADMIN], $club);
        $this->client->loginUser($super);
        $this->client->request('GET', '/admin/recycle-bin/'.$firstId.'/file');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('attachment', $this->client->getResponse()->headers->get('Content-Disposition'));
        $crawler = $this->client->request('GET', '/admin/recycle-bin');
        $form = $crawler->filter('form[action="/admin/recycle-bin/'.$firstId.'/delete"]')->form();
        $this->client->submit($form, ['confirm' => '1']);
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Endgültige Löschung fehlgeschlagen');
        self::assertFileExists($path);
        self::assertSame(1, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
        $this->client->loginUser($this->press);
        $this->post('/admin/media/'.$replacement->getId().'/delete', 'media_delete_'.$replacement->getId());
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/recycle-bin');
        $this->client->submit($crawler->filter('form[action="/admin/recycle-bin/'.$firstId.'/delete"]')->form(), ['confirm' => '1']);
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Die Datei bleibt für weitere Papierkorbeinträge erhalten');
        self::assertFileExists($path);
        self::assertSame(1, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
        $this->client->submit($crawler->selectButton('Endgültig löschen')->form(), ['confirm' => '1']);
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        self::assertFileDoesNotExist($path);
        self::assertSame(0, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
    }

    public function testPurgingOneMediaEntryKeepsBytesNeededByAnotherEntry(): void
    {
        $this->client->loginUser($this->press);
        $content = "%PDF-1.4\n%%EOF\n";
        $file = $this->upload('shared.pdf', $content);
        $name = $file->getStorageName();
        $path = static::getContainer()->get(MediaFileStorage::class)->path($file);
        $this->post('/admin/media/'.$file->getId().'/delete', 'media_delete_'.$file->getId());
        $firstId = $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->findOneBy([])->getId();
        $club = $this->em->find(Club::class, $this->club->getId());
        $replacement = new MediaFile($club, $name, 'reimported.pdf', 'application/pdf', strlen($content), '');
        $this->em->persist($replacement); $this->em->flush();
        $replacementId = $replacement->getId();
        $this->post('/admin/media/'.$replacementId.'/delete', 'media_delete_'.$replacementId);
        $this->em->getConnection()->update('recycle_bin_entry', ['expires_at' => '2000-01-01 00:00:00'], ['id' => $firstId]);
        $this->em->clear();
        $tester = new \Symfony\Component\Console\Tester\CommandTester(static::getContainer()->get(\App\Command\RecycleBinPurgeCommand::class));
        self::assertSame(0, $tester->execute(['--apply' => true]));
        self::assertSame($content, file_get_contents($path));
        self::assertSame(1, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
        $super = $this->account('shared-media-super', [User::ROLE_SUPER_ADMIN], $this->em->find(Club::class, $this->club->getId()));
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/recycle-bin');
        $this->client->submit($crawler->selectButton('Wiederherstellen')->form());
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->em->clear();
        self::assertNotNull($this->em->find(MediaFile::class, $replacementId));
        self::assertSame($content, file_get_contents($path));
    }

    public function testPurgeMonitoringDetectsMissingStaleAndSuccessfulRuns(): void
    {
        $tester = new \Symfony\Component\Console\Tester\CommandTester(static::getContainer()->get(\App\Command\RecycleBinPurgeCommand::class));
        self::assertSame(1, $tester->execute(['--check' => true]));
        self::assertSame(0, $tester->execute([]));
        self::assertSame(1, $tester->execute(['--check' => true]));
        self::assertSame(0, $tester->execute(['--apply' => true]));
        self::assertSame(0, $tester->execute(['--check' => true]));
        $this->em->getConnection()->update('recycle_bin_purge_status', ['status' => 'running'], ['id' => 1]);
        self::assertSame(0, $tester->execute(['--check' => true]));
        $this->em->getConnection()->update('recycle_bin_purge_status', ['status' => 'success'], ['id' => 1]);
        $this->em->getConnection()->update('recycle_bin_purge_status', ['completed_at' => '2000-01-01 00:00:00'], ['id' => 1]);
        self::assertSame(1, $tester->execute(['--check' => true]));
        $this->em->getConnection()->update('recycle_bin_purge_status', ['status' => 'running', 'started_at' => '2000-01-01 00:00:00'], ['id' => 1]);
        self::assertSame(1, $tester->execute(['--check' => true]));
        self::assertSame(2, $tester->execute(['--apply' => true, '--check' => true]));
        self::assertSame(2, $tester->execute(['--notify' => true]));
    }

    public function testPurgeMonitorNotifiesAdminWhenStatusCannotBeRead(): void
    {
        $this->em->getConnection()->executeStatement('DROP TABLE recycle_bin_purge_status');
        $mailer = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $mailer->expects(self::once())->method('send')->with(self::callback(
            static fn (\Symfony\Component\Mime\Email $message): bool =>
                $message->getTo()[0]->getAddress() === 'admin@example.invalid'
                && $message->getFrom()[0]->getAddress() === 'sender@example.invalid',
        ));
        $command = new \App\Command\RecycleBinPurgeCommand(
            $this->em,
            static::getContainer()->get(\App\Service\RecycleBin::class),
            new \Symfony\Component\Lock\LockFactory(new \Symfony\Component\Lock\Store\FlockStore()),
            $mailer,
            new \Psr\Log\NullLogger(),
            'admin@example.invalid',
            'sender@example.invalid',
        );
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        self::assertSame(1, $tester->execute(['--check' => true, '--notify' => true]));
    }

    public function testPurgeMonitorRequiresAdminAddressEvenAfterSuccessfulRun(): void
    {
        $this->em->getConnection()->insert('recycle_bin_purge_status', [
            'id' => 1,
            'status' => 'success',
            'started_at' => gmdate('Y-m-d H:i:s'),
            'completed_at' => gmdate('Y-m-d H:i:s'),
            'purged_count' => 0,
        ]);
        $mailer = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $command = new \App\Command\RecycleBinPurgeCommand(
            $this->em,
            static::getContainer()->get(\App\Service\RecycleBin::class),
            new \Symfony\Component\Lock\LockFactory(new \Symfony\Component\Lock\Store\FlockStore()),
            $mailer,
            new \Psr\Log\NullLogger(),
            '',
            'sender@example.invalid',
        );
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        self::assertSame(1, $tester->execute(['--check' => true, '--notify' => true]));
        self::assertStringContainsString('DICOMA_ADMIN_EMAIL', $tester->getDisplay());
    }

    public function testFunctionFolderPermissionsRestrictListsAndDirectFileRequests(): void
    {
        $function = new ClubFunction($this->club, 'Ablage lesen');
        $function->setModulePermissions(['files:read']);
        $allowedFolder = new MediaFolder($this->club, 'Freigegeben');
        $allowedRule = new MediaFolderPermission($function, $allowedFolder);
        $allowedRule->setPermission(FileAction::READ, true);
        $secret = new MediaFolder($this->club, 'Geschützt');
        $rule = new MediaFolderPermission($function, $secret);
        $rule->setPermission(FileAction::READ, false);
        $public = new MediaFile($this->club, str_repeat('a', 40).'.pdf', 'sichtbar.pdf', 'application/pdf', 14, '');
        $public->setFolder($allowedFolder);
        $hidden = new MediaFile($this->club, str_repeat('b', 40).'.pdf', 'geheim.pdf', 'application/pdf', 14, '');
        $hidden->setFolder($secret);
        $rootFile = new MediaFile($this->club, str_repeat('f', 40).'.pdf', 'hauptordner.pdf', 'application/pdf', 14, '');
        foreach ([$function, $allowedFolder, $allowedRule, $secret, $rule, $public, $hidden, $rootFile, new ClubFunctionAssignment($function, $this->member)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $storage = static::getContainer()->get(MediaFileStorage::class);
        $publicPath = $storage->path($public);
        file_put_contents($publicPath, "%PDF-1.4\n%%EOF\n");
        $this->paths[] = $publicPath;
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/admin/media');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#media-folder-tree', 'sichtbar.pdf');
        self::assertSelectorTextNotContains('body', 'hauptordner.pdf');
        self::assertSelectorTextNotContains('body', 'geheim.pdf');
        self::assertSelectorNotExists('form[action="/admin/media/upload"]');
        $this->client->request('GET', '/admin/media/'.$public->getId());
        self::assertResponseIsSuccessful();
        foreach (['/admin/media/'.$rootFile->getId(), '/admin/media/'.$hidden->getId(), '/admin/media/'.$hidden->getId().'/edit', '/admin/media?folder='.$secret->getId()] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('POST', '/admin/media/'.$hidden->getId().'/delete', ['_token' => $this->token('media_delete_'.$hidden->getId())]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/media/upload', ['_token' => $this->token('media_upload_'.$this->club->getId())]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testFunctionFolderPermissionsAllowAuthorizedWrites(): void
    {
        $function = new ClubFunction($this->club, 'Ablage verwalten');
        $function->setModulePermissions(['files:read', 'files:create', 'files:edit', 'files:delete']);
        $folder = new MediaFolder($this->club, 'Ablage');
        $child = new MediaFolder($this->club, 'Unterordner', $folder);
        $rule = new MediaFolderPermission($function, $folder);
        foreach (FileAction::cases() as $action) {
            $rule->setPermission($action, true);
        }
        $this->em->persist($function);
        $this->em->persist($folder);
        $this->em->persist($child);
        $this->em->persist($rule);
        $this->em->persist(new ClubFunctionAssignment($function, $this->member));
        $this->em->flush();
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/admin/media?folder='.$folder->getId());
        self::assertSelectorNotExists('form[action="/admin/media/folders/'.$folder->getId().'/edit"]');
        $snapshot = hash('sha256', json_encode([$folder->getId(), $folder->getName(), null], JSON_THROW_ON_ERROR));
        $this->client->request('POST', '/admin/media/folders/'.$folder->getId().'/edit', [
            '_token' => $this->token('media_folder_edit_'.$folder->getId()), 'snapshot' => $snapshot, 'name' => 'Umbenannt', 'parent' => '',
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/media/folders/'.$folder->getId().'/delete', [
            '_token' => $this->token('media_folder_delete_'.$folder->getId()), 'snapshot' => $snapshot,
        ]);
        self::assertResponseStatusCodeSame(403);
        $file = $this->upload('berechtigt.pdf', "%PDF-1.4\n%%EOF\n", '', $child);
        $id = $file->getId();
        $this->client->request('GET', '/admin/media/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Angaben speichern', ['form[originalName]' => 'geändert.pdf', 'form[altText]' => '']);
        self::assertResponseRedirects('/admin/media?folder='.$child->getId(), 303);
        self::assertSame('geändert.pdf', $this->em->find(MediaFile::class, $id)->getOriginalName());
        $this->post('/admin/media/'.$id.'/delete', 'media_delete_'.$id);
        self::assertResponseRedirects('/admin/media?folder='.$child->getId(), 303);
        self::assertNull($this->em->find(MediaFile::class, $id));
    }

    public function testFunctionFolderSuperAdminCanUploadAndMoveWithoutFolderRules(): void
    {
        $super = $this->account('folder-super-upload', [User::ROLE_SUPER_ADMIN]);
        $parent = new MediaFolder($this->club, 'Bilder');
        $child = new MediaFolder($this->club, 'Ausflüge', $parent);
        $other = (new Club())->setName('Fremder Verein');
        $foreign = new MediaFolder($other, 'Fremder Ordner');
        foreach ([$parent, $child, $other, $foreign] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $childId = $child->getId();
        $foreignId = $foreign->getId();
        $permissions = static::getContainer()->get(FolderPermissions::class);
        foreach (FileAction::cases() as $action) {
            self::assertTrue($permissions->can($super, $this->club, $parent, $action));
            self::assertTrue($permissions->can($super, $this->club, $child, $action));
            self::assertFalse($permissions->can($super, $this->club, $foreign, $action));
        }
        $this->client->loginUser($super);

        $this->client->request('GET', '/admin/media?folder='.$childId);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action="/admin/media/upload"] input[name="folder"][value="'.$childId.'"]');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l7sAAAAASUVORK5CYII=', true);
        $uploaded = $this->upload('ausflug.png', $png, '', $child);
        $uploadedId = $uploaded->getId();
        self::assertSame($childId, $uploaded->getFolder()->getId());
        $this->client->request('GET', '/admin/media/'.$uploadedId);
        self::assertResponseIsSuccessful();

        $rootFile = $this->upload('hauptordner.png', $png);
        $rootId = $rootFile->getId();
        $this->client->request('GET', '/admin/media');
        self::assertSelectorExists('select[name="folder"] option[value="'.$childId.'"]');
        $this->client->request('POST', '/admin/media/'.$rootId.'/move', [
            '_token' => $this->token('media_move_'.$rootId), 'folder' => (string) $childId,
        ]);
        self::assertResponseRedirects('/admin/media', 303);
        self::assertSame($childId, $this->em->find(MediaFile::class, $rootId)->getFolder()->getId());
        $this->client->request('POST', '/admin/media/'.$rootId.'/move', [
            '_token' => $this->token('media_move_'.$rootId), 'folder' => (string) $foreignId,
        ]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testFunctionFolderModuleActionsAndFolderRulesAreBothRequired(): void
    {
        $function = new ClubFunction($this->club, 'Nur lesen');
        $function->setModulePermissions(['files:read']);
        $folder = new MediaFolder($this->club, 'Gemeinsam');
        $rule = new MediaFolderPermission($function, $folder);
        foreach (FileAction::cases() as $action) {
            $rule->setPermission($action, true);
        }
        $file = new MediaFile($this->club, str_repeat('9', 40).'.pdf', 'lesbar.pdf', 'application/pdf', 14, '');
        $file->setFolder($folder);
        foreach ([$function, $folder, $rule, $file, new ClubFunctionAssignment($function, $this->member)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $storage = static::getContainer()->get(MediaFileStorage::class);
        $path = $storage->path($file);
        file_put_contents($path, "%PDF-1.4\n%%EOF\n");
        $this->paths[] = $path;
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/admin/media?folder='.$folder->getId());
        self::assertSelectorTextContains('table', 'lesbar.pdf');
        self::assertSelectorNotExists('form[action="/admin/media/upload"]');
        self::assertSelectorNotExists('form[action="/admin/media/folders"]');
        $this->client->request('GET', '/admin/media/'.$file->getId().'/edit');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/media/'.$file->getId().'/delete', ['_token' => $this->token('media_delete_'.$file->getId())]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/media/folders', [
            '_token' => $this->token('media_folder_create_'.$this->club->getId()), 'name' => 'Verweigert', 'parent' => $folder->getId(),
        ]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/media/upload', [
            '_token' => $this->token('media_upload_'.$this->club->getId()), 'folder' => $folder->getId(),
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->em->find(MediaFile::class, $file->getId()));
    }

    public function testFunctionFolderUploadWithoutReadRemainsUsableWithoutListingFiles(): void
    {
        $function = new ClubFunction($this->club, 'Nur Upload');
        $function->setModulePermissions(['files:create']);
        $folder = new MediaFolder($this->club, 'Abgabe');
        $rule = new MediaFolderPermission($function, $folder);
        $rule->setPermission(FileAction::UPLOAD, true);
        $rule->setPermission(FileAction::EDIT, true);
        $hidden = new MediaFile($this->club, str_repeat('e', 40).'.pdf', 'vertraulich.pdf', 'application/pdf', 14, '');
        $hidden->setFolder($folder);
        foreach ([$function, $folder, $rule, $hidden, new ClubFunctionAssignment($function, $this->member)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/admin/media');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('aside.sidebar a[href="/admin/media"]');
        self::assertSelectorTextContains('#media-folder-tree', 'Abgabe');
        $this->client->request('GET', '/admin/media', ['folder' => $folder->getId()]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action="/admin/media/upload"]');
        self::assertSelectorExists('form[action="/admin/media/folders"]');
        self::assertSelectorNotExists('form[action="/admin/media/folders/'.$folder->getId().'/edit"]');
        self::assertSelectorTextNotContains('body', 'vertraulich.pdf');
        $this->client->request('POST', '/admin/media/folders', [
            '_token' => $this->token('media_folder_create_'.$this->club->getId()), 'name' => 'Eingang', 'parent' => $folder->getId(),
        ]);
        self::assertResponseRedirects('/admin/media?folder='.$folder->getId(), 303);
        $path = tempnam($this->root, 'upload-');
        $this->paths[] = $path;
        file_put_contents($path, "%PDF-1.4\n%%EOF\n");
        $this->client->request('POST', '/admin/media/upload', [
            '_token' => $this->token('media_upload_'.$this->club->getId()), 'folder' => $folder->getId(),
        ], ['files' => [new UploadedFile($path, 'abgabe.pdf', null, null, true)]]);
        self::assertResponseRedirects('/admin/media?folder='.$folder->getId(), 303);
        $uploaded = $this->em->getRepository(MediaFile::class)->findOneBy(['originalName' => 'abgabe.pdf']);
        self::assertNotNull($uploaded);
        $this->paths[] = $this->root.'/files/website_media/'.$uploaded->getStorageName();
        $this->client->request('GET', '/admin/media/'.$uploaded->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testFunctionFolderMoveCannotOrphanFirstLevelRules(): void
    {
        $super = $this->account('folder-super', [User::ROLE_SUPER_ADMIN]);
        $function = new ClubFunction($this->club, 'Ziel bearbeiten');
        $source = new MediaFolder($this->club, 'Quelle');
        $target = new MediaFolder($this->club, 'Ziel');
        $sourceRule = new MediaFolderPermission($function, $source);
        $targetRule = new MediaFolderPermission($function, $target);
        $sourceRule->setPermission(FileAction::READ, true);
        $targetRule->setPermission(FileAction::EDIT, true);
        foreach ([$function, $source, $target, $sourceRule, $targetRule, new ClubFunctionAssignment($function, $super)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $sourceId = $source->getId();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/media?folder='.$sourceId);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action="/admin/media/folders/'.$sourceId.'/edit"]')->form();
        $this->client->submit($form, ['parent' => (string) $target->getId()]);
        self::assertResponseStatusCodeSame(409);
        $this->em->clear();
        self::assertNull($this->em->find(MediaFolder::class, $sourceId)->getParent());
        self::assertSame(1, $this->em->getRepository(MediaFolderPermission::class)->count(['folder' => $sourceId]));
    }

    public function testFunctionFolderRootRightsAllowCreationWithoutLegacyRoleAndAreRechecked(): void
    {
        $function = new ClubFunction($this->club, 'Hauptordner verwalten');
        $function->setModulePermissions(['files:read', 'files:create', 'files_root:read', 'files_root:edit']);
        $this->em->persist($function);
        $this->em->persist(new ClubFunctionAssignment($function, $this->member));
        $this->em->flush();
        $functionId = $function->getId();
        $this->client->loginUser($this->member);
        $token = $this->token('media_folder_create_'.$this->club->getId());
        self::assertSelectorExists('form[action="/admin/media/folders"]');
        $this->client->request('POST', '/admin/media/folders', ['_token' => $token, 'name' => 'Erlaubt', 'parent' => '']);
        self::assertResponseRedirects('/admin/media', 303);
        self::assertNotNull($this->em->getRepository(MediaFolder::class)->findOneBy(['name' => 'Erlaubt']));
        $function = $this->em->find(ClubFunction::class, $functionId);
        $function->setModulePermissions(['files:read', 'files:create', 'files_root:read']);
        $this->em->flush();
        $this->client->request('POST', '/admin/media/folders', ['_token' => $token, 'name' => 'Verweigert', 'parent' => '']);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->em->getRepository(MediaFolder::class)->findOneBy(['name' => 'Verweigert']));
    }

    public function testFunctionFolderRootAdminRightsAreRecheckedAfterRevocation(): void
    {
        $function = new ClubFunction($this->club, 'Vorstand');
        $function->setPermissions([User::ROLE_ADMIN]);
        $function->setModulePermissions(['files:create']);
        $assignment = new ClubFunctionAssignment($function, $this->member);
        $this->em->persist($function);
        $this->em->persist($assignment);
        $this->em->flush();
        $assignmentId = $assignment->getId();
        $this->client->loginUser($this->member);
        $token = $this->token('media_folder_create_'.$this->club->getId());
        $this->client->request('POST', '/admin/media/folders', ['_token' => $token, 'name' => 'Erlaubt', 'parent' => '']);
        self::assertResponseRedirects('/admin/media', 303);
        $assignment = $this->em->find(ClubFunctionAssignment::class, $assignmentId);
        $assignment->setValidity(null, new \DateTimeImmutable('yesterday'));
        $this->em->flush();
        $this->client->request('POST', '/admin/media/folders', ['_token' => $token, 'name' => 'Verweigert', 'parent' => '']);
        self::assertResponseRedirects('/login');
        self::assertNull($this->em->getRepository(MediaFolder::class)->findOneBy(['name' => 'Verweigert']));
    }

    public function testFunctionFolderPermissionsRestrictEditorialImageSelection(): void
    {
        $function = new ClubFunction($this->club, 'Redaktionsbilder');
        $function->setPermissions([User::ROLE_PRESS_OFFICER]);
        $function->setModulePermissions(['files:read', 'website:create']);
        $allowedFolder = new MediaFolder($this->club, 'Bilder');
        $allowedRule = new MediaFolderPermission($function, $allowedFolder);
        $allowedRule->setPermission(FileAction::READ, true);
        $secret = new MediaFolder($this->club, 'Vertraulich');
        $rule = new MediaFolderPermission($function, $secret);
        $rule->setPermission(FileAction::READ, false);
        $allowed = new MediaFile($this->club, str_repeat('c', 40).'.png', 'erlaubt.png', 'image/png', 1, '');
        $allowed->setFolder($allowedFolder);
        $hidden = new MediaFile($this->club, str_repeat('d', 40).'.png', 'vertraulich.png', 'image/png', 1, '');
        $hidden->setFolder($secret);
        foreach ([$function, $allowedFolder, $allowedRule, $secret, $rule, $allowed, $hidden, new ClubFunctionAssignment($function, $this->press)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->client->loginUser($this->press);
        $crawler = $this->client->request('GET', '/admin/de/editorial/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="website_publication[image]"] option[value="'.$allowed->getId().'"]');
        self::assertSelectorNotExists('select[name="website_publication[image]"] option[value="'.$hidden->getId().'"]');
        $values = $crawler->selectButton('Beitrag speichern')->form()->getPhpValues();
        $values['website_publication'] = array_replace($values['website_publication'], [
            'kind' => 'article', 'title' => 'Test', 'summary' => 'Test', 'body' => 'Test',
            'publishAt' => '2026-01-01T12:00', 'image' => (string) $hidden->getId(),
        ]);
        $this->client->request('POST', '/admin/de/editorial/new', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->em->getRepository(WebsitePublication::class)->count([]));
    }

    public function testNestedFoldersMultipleUploadsAndMovesStayClubScoped(): void
    {
        $this->client->loginUser($this->press);
        $token = $this->token('media_folder_create_'.$this->club->getId());
        $this->client->request('POST', '/admin/media/folders', ['_token' => $token, 'name' => 'Ausflüge', 'parent' => '']);
        self::assertResponseRedirects('/admin/media', 303);
        $parent = $this->em->getRepository(MediaFolder::class)->findOneBy(['club' => $this->club, 'name' => 'Ausflüge']);
        self::assertNotNull($parent);
        $this->client->request('POST', '/admin/media/folders', ['_token' => $token, 'name' => '2026', 'parent' => (string) $parent->getId()]);
        self::assertResponseRedirects('/admin/media?folder='.$parent->getId(), 303);
        $child = $this->em->getRepository(MediaFolder::class)->findOneBy(['club' => $this->club, 'name' => '2026']);
        self::assertSame('Ausflüge / 2026', $child->getPath());
        $this->client->request('POST', '/admin/media/folders', ['_token' => $token, 'name' => '../unsicher', 'parent' => '']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Ordnername');
        $this->client->request('POST', '/admin/media/folders', ['_token' => $token, 'name' => '2026', 'parent' => (string) $parent->getId()]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'existiert hier bereits');
        $this->client->request('POST', '/admin/media/folders', ['_token' => 'invalid', 'name' => 'Abgelehnt']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/media/upload', [], [], ['CONTENT_LENGTH' => '999999999999']);
        self::assertResponseStatusCodeSame(413);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l7sAAAAASUVORK5CYII=', true);
        $uploads = [];
        foreach (['eins.png' => $png, 'kaputt.svg' => '<svg></svg>', 'zwei.png' => $png] as $name => $contents) {
            $path = tempnam($this->root, 'upload-'); $this->paths[] = $path;
            file_put_contents($path, $contents);
            $uploads[] = new UploadedFile($path, $name, null, null, true);
        }

        $uploadToken = $this->token('media_upload_'.$this->club->getId());
        $this->client->request('POST', '/admin/media/upload', [
            '_token' => $uploadToken, 'folder' => (string) $child->getId(), 'alt_text' => 'Gemeinsamer Text', 'selected_count' => '4',
        ], ['files' => $uploads]);
        self::assertResponseRedirects('/admin/media?folder='.$child->getId(), 303);
        $files = $this->em->getRepository(MediaFile::class)->findBy(['club' => $this->club, 'folder' => $child], ['id' => 'ASC']);
        self::assertCount(2, $files);
        foreach ($files as $file) {
            $this->paths[] = $this->root.'/files/website_media/'.$file->getStorageName();
            self::assertSame('Gemeinsamer Text', $file->getAltText());
        }
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'kaputt.svg');
        self::assertSelectorTextContains('body', 'Nicht alle ausgewählten Dateien wurden vom Server angenommen');
        self::assertSelectorTextContains('body', '2 Datei(en) gespeichert');
        self::assertSelectorTextContains('nav[aria-label="Ordnerpfad"]', 'Ausflüge');
        self::assertSelectorExists('img[src="/admin/media/'.$files[0]->getId().'"]');
        $this->client->request('GET', '/admin/media');
        self::assertSelectorNotExists('img[src="/admin/media/'.$files[0]->getId().'"]');
        $this->client->request('GET', '/admin/de/editorial/new');
        self::assertSelectorTextContains('option[value="'.$files[0]->getId().'"]', 'Ausflüge / 2026 / eins.png');

        $publication = new WebsitePublication($this->em->find(Club::class, $this->club->getId()));
        $publication->setTitle('Test'); $publication->setSummary('Test'); $publication->setBody('Test');
        $publication->setPublished(true); $publication->setPublishAt(new \DateTimeImmutable('-1 hour'));
        $publication->setImage($this->em->find(MediaFile::class, $files[0]->getId())); $this->em->persist($publication); $this->em->flush();
        $moveToken = $this->token('media_move_'.$files[0]->getId());
        $this->client->request('POST', '/admin/media/'.$files[0]->getId().'/move', ['_token' => $moveToken, 'folder' => (string) $parent->getId()]);
        self::assertResponseRedirects('/admin/media?folder='.$child->getId(), 303);
        self::assertSame($parent->getId(), $this->em->find(MediaFile::class, $files[0]->getId())->getFolder()->getId());
        self::assertSame($files[0]->getId(), $this->em->find(WebsitePublication::class, $publication->getId())->getImage()->getId());
        $this->client->request('GET', '/admin/media/'.$files[0]->getId());
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/news/'.$publication->getId().'/image');
        self::assertResponseIsSuccessful();
        $this->post('/admin/media/'.$files[0]->getId().'/delete', 'media_delete_'.$files[0]->getId());
        self::assertNotNull($this->em->find(MediaFile::class, $files[0]->getId()));
        $this->client->request('POST', '/admin/media/'.$files[0]->getId().'/move', ['_token' => 'invalid', 'folder' => '']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/media/'.$files[0]->getId().'/move', ['_token' => $moveToken, 'folder' => '']);
        self::assertResponseRedirects('/admin/media?folder='.$parent->getId(), 303);
        self::assertNull($this->em->find(MediaFile::class, $files[0]->getId())->getFolder());

        $other = (new Club())->setName('Other club'); $this->em->persist($other); $this->em->flush();
        $foreign = new MediaFolder($other, 'Fremd'); $this->em->persist($foreign); $this->em->flush();
        $this->client->request('GET', '/admin/media?folder='.$foreign->getId());
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/admin/media/folders', ['_token' => $token, 'name' => 'Fremd', 'parent' => (string) $foreign->getId()]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/admin/media/upload', ['_token' => $uploadToken, 'folder' => (string) $foreign->getId()]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/admin/media/'.$files[0]->getId().'/move', ['_token' => $moveToken, 'folder' => (string) $foreign->getId()]);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->em->find(MediaFile::class, $files[0]->getId())->getFolder());
        $foreignAdmin = $this->account('other-media-admin', [User::ROLE_ADMIN], $this->em->find(Club::class, $other->getId()));
        $this->client->loginUser($foreignAdmin);
        $this->client->request('GET', '/admin/media?folder='.$child->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/media/'.$files[0]->getId());
        self::assertResponseStatusCodeSame(403);
        $foreignMoveToken = $this->token('media_move_'.$files[0]->getId());
        $this->client->request('POST', '/admin/media/'.$files[0]->getId().'/move', ['_token' => $foreignMoveToken, 'folder' => (string) $foreign->getId()]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testFolderTreeShowsNestedFilesAndSelectedPath(): void
    {
        $parent = new MediaFolder($this->club, 'Parent');
        $child = new MediaFolder($this->club, 'Child <folder>', $parent);
        $sibling = new MediaFolder($this->club, 'Sibling');
        $rootFile = new MediaFile($this->club, str_repeat('a', 40).'.pdf', 'Root.pdf', 'application/pdf', 10, '');
        $nestedFile = new MediaFile($this->club, str_repeat('b', 40).'.pdf', 'Nested <file>.pdf', 'application/pdf', 10, '');
        $nestedFile->setFolder($child);
        $other = (new Club())->setName('Other tree club');
        $foreign = new MediaFolder($other, 'Foreign folder');
        $foreignFile = new MediaFile($other, str_repeat('c', 40).'.pdf', 'Foreign file.pdf', 'application/pdf', 10, '');
        $foreignFile->setFolder($foreign);
        foreach ([$parent, $child, $sibling, $rootFile, $nestedFile, $other, $foreign, $foreignFile] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $parentId = $parent->getId(); $childId = $child->getId(); $siblingId = $sibling->getId();
        $this->client->loginUser($this->press);
        $this->client->request('GET', '/admin/media');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#media-folder-tree > a[aria-current="page"]');
        self::assertSelectorExists('#media-folder-tree a[href="/admin/media/'.$rootFile->getId().'"]');
        self::assertSelectorExists('#media-folder-tree details[data-folder-id="'.$parentId.'"] details[data-folder-id="'.$childId.'"] a[href="/admin/media/'.$nestedFile->getId().'"]');
        self::assertSelectorTextContains('#media-folder-tree', 'Nested <file>.pdf');
        self::assertSelectorNotExists('#media-folder-tree file');
        self::assertSelectorTextNotContains('#media-folder-tree', 'Foreign folder');
        self::assertSelectorTextNotContains('#media-folder-tree', 'Foreign file.pdf');

        $this->client->request('GET', '/admin/media?folder='.$childId);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#media-folder-tree details[data-folder-id="'.$parentId.'"][open] details[data-folder-id="'.$childId.'"][open] > summary a[aria-current="page"]');
        self::assertSelectorNotExists('#media-folder-tree details[data-folder-id="'.$siblingId.'"][open]');
        self::assertSelectorExists('table a[href="/admin/media/'.$nestedFile->getId().'"]');
    }

    public function testFolderEditingMovingAndDeletionProtectContents(): void
    {
        $parent = new MediaFolder($this->club, 'Parent');
        $child = new MediaFolder($this->club, 'Child', $parent);
        $target = new MediaFolder($this->club, 'Target');
        $duplicate = new MediaFolder($this->club, 'Duplicate', $target);
        $other = (new Club())->setName('Foreign folder club');
        $foreign = new MediaFolder($other, 'Foreign');
        foreach ([$parent, $child, $target, $duplicate, $other, $foreign] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $parentId = $parent->getId(); $childId = $child->getId(); $targetId = $target->getId(); $foreignId = $foreign->getId();
        $this->client->loginUser($this->press);
        $file = $this->upload('folder.pdf', "%PDF-1.4\n%%EOF\n");
        $fileId = $file->getId();
        $file->setFolder($this->em->find(MediaFolder::class, $childId));
        $this->em->flush();

        $crawler = $this->client->request('GET', '/admin/media?folder='.$parentId);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action="/admin/media/folders/'.$parentId.'/edit"]');
        self::assertSelectorNotExists('#media-parent-folder option[value="'.$parentId.'"]');
        self::assertSelectorNotExists('#media-parent-folder option[value="'.$childId.'"]');
        self::assertSelectorExists('button[disabled]');
        $snapshot = $crawler->filter('form[action="/admin/media/folders/'.$parentId.'/edit"] input[name="snapshot"]')->attr('value');
        $token = $this->token('media_folder_edit_'.$parentId);
        $edit = '/admin/media/folders/'.$parentId.'/edit';
        $this->client->request('POST', $edit, ['_token' => 'invalid', 'snapshot' => $snapshot, 'name' => 'Changed', 'parent' => '']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $edit, ['_token' => $token, 'snapshot' => $snapshot, 'name' => 'Changed', 'parent' => (string) $foreignId]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', $edit, ['_token' => $token, 'snapshot' => $snapshot, 'name' => 'Changed', 'parent' => (string) $childId]);
        self::assertResponseRedirects('/admin/media?folder='.$parentId, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'nicht in sich selbst');
        self::assertSame('Parent', $this->em->find(MediaFolder::class, $parentId)->getName());

        $this->client->request('POST', $edit, ['_token' => $token, 'snapshot' => $snapshot, 'name' => 'Duplicate', 'parent' => (string) $targetId]);
        self::assertResponseRedirects('/admin/media?folder='.$parentId, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'existiert hier bereits');
        $this->client->request('POST', $edit, ['_token' => $token, 'snapshot' => $snapshot, 'name' => 'Renamed', 'parent' => (string) $targetId]);
        self::assertResponseRedirects('/admin/media?folder='.$parentId, 303);
        $this->em->clear();
        self::assertSame('Target / Renamed / Child', $this->em->find(MediaFolder::class, $childId)->getPath());
        self::assertSame($childId, $this->em->find(MediaFile::class, $fileId)->getFolder()->getId());
        $this->client->request('POST', $edit, ['_token' => $token, 'snapshot' => $snapshot, 'name' => 'Stale', 'parent' => '']);
        self::assertResponseStatusCodeSame(409);

        $crawler = $this->client->request('GET', '/admin/media?folder='.$parentId);
        $newSnapshot = $crawler->filter('form[action="/admin/media/folders/'.$parentId.'/delete"] input[name="snapshot"]')->attr('value');
        $deleteToken = $this->token('media_folder_delete_'.$parentId);
        $delete = '/admin/media/folders/'.$parentId.'/delete';
        $this->client->request('POST', $delete, ['_token' => 'invalid', 'snapshot' => $newSnapshot]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $delete, ['_token' => $deleteToken, 'snapshot' => $newSnapshot]);
        self::assertResponseRedirects('/admin/media?folder='.$parentId, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[role="status"]', 'Nur leere Ordner');
        self::assertNotNull($this->em->find(MediaFolder::class, $parentId));

        $moveToken = $this->token('media_move_'.$fileId);
        $this->client->request('POST', '/admin/media/'.$fileId.'/move', ['_token' => $moveToken, 'folder' => '']);
        self::assertResponseRedirects('/admin/media?folder='.$childId, 303);
        $crawler = $this->client->request('GET', '/admin/media?folder='.$childId);
        $childSnapshot = $crawler->filter('form[action="/admin/media/folders/'.$childId.'/delete"] input[name="snapshot"]')->attr('value');
        $this->client->request('POST', '/admin/media/folders/'.$childId.'/delete', [
            '_token' => $this->token('media_folder_delete_'.$childId), 'snapshot' => $childSnapshot,
        ]);
        self::assertResponseRedirects('/admin/media?folder='.$parentId, 303);
        $this->client->request('POST', $delete, ['_token' => $deleteToken, 'snapshot' => $newSnapshot]);
        self::assertResponseRedirects('/admin/media?folder='.$targetId, 303);
        self::assertNull($this->em->find(MediaFolder::class, $parentId));
        self::assertNotNull($this->em->find(MediaFile::class, $fileId));
    }

    public function testRecycleBinRestoresFolderPermissionsAndRejectsNameConflicts(): void
    {
        $this->em->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        $folder = new MediaFolder($this->club, 'Recoverable folder');
        $function = new ClubFunction($this->club, 'Folder function');
        $permission = new MediaFolderPermission($function, $folder);
        $permission->setPermission(FileAction::READ, true);
        $permission->setPermission(FileAction::DELETE, false);
        foreach ([$folder, $function, $permission] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $folderId = $folder->getId(); $functionId = $function->getId(); $permissionId = $permission->getId();
        $super = $this->account('folder-super', [User::ROLE_SUPER_ADMIN]);
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/media?folder='.$folderId);
        $this->client->submit($crawler->filter('form[action="/admin/media/folders/'.$folderId.'/delete"]')->form());
        self::assertResponseRedirects('/admin/media', 303);
        $this->em->clear();
        self::assertNull($this->em->find(MediaFolder::class, $folderId));
        self::assertNull($this->em->find(MediaFolderPermission::class, $permissionId));
        $replacement = new MediaFolder($this->em->find(Club::class, $this->club->getId()), 'Recoverable folder');
        $this->em->persist($replacement); $this->em->flush();
        $replacementId = $replacement->getId();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/recycle-bin');
        $this->client->submit($crawler->selectButton('Wiederherstellen')->form());
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Ordner mit diesem Namen existiert');
        self::assertSame(1, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
        $this->em->remove($this->em->find(MediaFolder::class, $replacementId)); $this->em->flush();
        $this->client->submit($this->client->getCrawler()->selectButton('Wiederherstellen')->form());
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->em->clear();
        self::assertNotNull($this->em->find(MediaFolder::class, $folderId));
        $restored = $this->em->find(MediaFolderPermission::class, $permissionId);
        self::assertNotNull($restored);
        self::assertSame($functionId, $restored->getClubFunction()->getId());
        self::assertTrue($restored->permission(FileAction::READ));
        self::assertFalse($restored->permission(FileAction::DELETE));
    }

    public function testRecycleBinDoesNotRestorePermissionsForChangedFunctions(): void
    {
        $this->em->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        $folder = new MediaFolder($this->club, 'Protected folder');
        $function = new ClubFunction($this->club, 'Changed function');
        $permission = new MediaFolderPermission($function, $folder);
        $permission->setPermission(FileAction::READ, true);
        foreach ([$folder, $function, $permission] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $folderId = $folder->getId(); $functionId = $function->getId();
        $super = $this->account('changed-folder-super', [User::ROLE_SUPER_ADMIN]);
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/media?folder='.$folderId);
        $this->client->submit($crawler->filter('form[action="/admin/media/folders/'.$folderId.'/delete"]')->form());
        $this->em->clear();
        $this->em->find(ClubFunction::class, $functionId)->rename('Modified function');
        $this->em->flush();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/recycle-bin');
        $this->client->submit($crawler->selectButton('Wiederherstellen')->form());
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Funktion fehlt oder wurde geändert');
        $this->em->clear();
        self::assertNull($this->em->find(MediaFolder::class, $folderId));
        self::assertSame(1, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
    }

    public function testRecycleBinRestoresFunctionAndItsFolderPermissionsSafely(): void
    {
        $this->em->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        $folder = new MediaFolder($this->club, 'Function folder');
        $function = new ClubFunction($this->club, 'Recoverable function');
        $function->setModulePermissions(['files:read']);
        $permission = new MediaFolderPermission($function, $folder);
        $permission->setPermission(FileAction::READ, true);
        $assignment = new ClubFunctionAssignment($function, $this->member);
        foreach ([$folder, $function, $permission, $assignment] as $entity) { $this->em->persist($entity); }
        $this->em->flush();
        $folderId = $folder->getId(); $functionId = $function->getId();
        $permissionId = $permission->getId(); $assignmentId = $assignment->getId();
        $super = $this->account('function-recycle-super', [User::ROLE_SUPER_ADMIN]);
        $this->client->loginUser($super);
        $token = $this->token('club_function_delete_'.$functionId);
        $this->client->request('POST', '/admin/club-functions/'.$functionId.'/delete', ['_token' => $token, 'version' => '1']);
        self::assertResponseRedirects('/admin/club-functions/'.$functionId.'/edit', 303);
        self::assertNotNull($this->em->find(ClubFunction::class, $functionId));
        self::assertSame(0, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
        $this->em->remove($this->em->find(ClubFunctionAssignment::class, $assignmentId)); $this->em->flush();
        $this->client->request('POST', '/admin/club-functions/'.$functionId.'/delete', ['_token' => $token, 'version' => '1']);
        self::assertResponseRedirects('/admin/club-functions', 303);
        $this->em->clear();
        self::assertNull($this->em->find(ClubFunction::class, $functionId));
        self::assertNull($this->em->find(MediaFolderPermission::class, $permissionId));
        $this->em->find(MediaFolder::class, $folderId)->rename('Changed folder'); $this->em->flush();
        $crawler = $this->client->request('GET', '/admin/recycle-bin');
        $this->client->submit($crawler->selectButton('Wiederherstellen')->form());
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Ordner fehlt oder wurde geändert');
        self::assertSame(1, $this->em->getRepository(\App\Entity\RecycleBinEntry::class)->count([]));
        $this->em->find(MediaFolder::class, $folderId)->rename('Function folder'); $this->em->flush();
        $this->client->submit($this->client->getCrawler()->selectButton('Wiederherstellen')->form());
        self::assertResponseRedirects('/admin/recycle-bin', 303);
        $this->em->clear();
        $restored = $this->em->find(ClubFunction::class, $functionId);
        self::assertNotNull($restored);
        self::assertSame(['files:read'], $restored->getModulePermissions());
        self::assertTrue($this->em->find(MediaFolderPermission::class, $permissionId)->permission(FileAction::READ));
        self::assertSame(0, $this->em->getRepository(ClubFunctionAssignment::class)->count(['clubFunction' => $restored]));
    }

    public function testSuperAdminMediaRemainsInConfiguredClub(): void
    {
        $super = $this->account('media-super', [User::ROLE_SUPER_ADMIN]);
        $other = (new Club())->setName('Other media club');
        $this->em->persist($other);
        $this->em->flush();
        $this->client->loginUser($super);
        $crawler = $this->client->request('GET', '/admin/media');
        $oldFolder = $crawler->filter('form[action="/admin/media/folders"]')->form();
        $this->client->submit($oldFolder, ['name' => 'Own media folder']);
        self::assertResponseRedirects();
        $foreign = new MediaFolder($this->em->find(Club::class, $other->getId()), 'Foreign folder');
        $this->em->persist($foreign);
        $this->em->flush();
        $this->client->request('GET', '/admin/settings');
        self::assertSelectorNotExists('form[name="admin_club"]');
        $this->client->request('POST', '/admin/settings/club', ['admin_club' => ['club' => (string) $other->getId()]]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/media?club='.$other->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Own media folder');
        self::assertSelectorTextNotContains('body', 'Foreign folder');
        $this->client->request('GET', '/admin/media?folder='.$foreign->getId());
        self::assertResponseStatusCodeSame(404);
        $token = $this->token('media_folder_create_'.$this->club->getId());
        $this->client->request('POST', '/admin/media/folders', ['_token' => $token, 'name' => 'Blocked', 'parent' => (string) $foreign->getId()]);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->em->getRepository(MediaFolder::class)->findOneBy(['name' => 'Blocked']));
    }

    public function testOfficeFilesAreValidatedAndRemainPrivateDownloads(): void
    {
        $this->client->loginUser($this->press);
        foreach (['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml'] as $extension => $entry) {
            $path = tempnam($this->root, 'office-'); $this->paths[] = $path;
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($path, \ZipArchive::OVERWRITE));
            $zip->addFromString('[Content_Types].xml', '<Types/>');
            $zip->addFromString($entry, '<document/>');
            $zip->close();
            $file = $this->upload('synthetic.'.$extension, file_get_contents($path));
            self::assertFalse($file->isImage());
            $this->client->request('GET', '/admin/media/'.$file->getId());
            self::assertResponseIsSuccessful();
            self::assertStringStartsWith('attachment', $this->client->getResponse()->headers->get('Content-Disposition'));
        }
        $this->postUpload('fake.docx', 'Not an office document', 'media_upload_'.$this->club->getId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Erlaubt sind');
        $this->postUpload('large.pdf', "%PDF-1.4\n".str_repeat('x', 10 * 1024 * 1024), 'media_upload_'.$this->club->getId());
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'größer als 10 MB');
        self::assertSame(3, $this->em->getRepository(MediaFile::class)->count([]));
    }

    public function testPublicationImageRespectsVisibilityAndUsedFileCannotBeDeleted(): void
    {
        $this->client->loginUser($this->press);
        $image = $this->upload('bild.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l7sAAAAASUVORK5CYII=', true), 'Bildbeschreibung');
        $imageId = $image->getId();
        $this->client->request('GET', '/admin/de/editorial/new');
        $this->client->submitForm('Beitrag speichern', [
            'website_publication[kind]' => 'article', 'website_publication[title]' => 'Bildartikel',
            'website_publication[summary]' => 'Zusammenfassung', 'website_publication[body]' => 'Text',
            'website_publication[publishAt]' => '2026-01-01T12:00', 'website_publication[image]' => (string) $imageId,
        ]);
        self::assertResponseStatusCodeSame(303);
        $publication = $this->em->getRepository(WebsitePublication::class)->findOneBy([]);
        $id = $publication->getId();
        $this->client->request('GET', '/news/'.$id.'/image');
        self::assertResponseStatusCodeSame(404);
        $this->post('/admin/media/'.$imageId.'/delete', 'media_delete_'.$imageId);
        self::assertNotNull($this->em->find(MediaFile::class, $imageId));
        $this->em->find(WebsitePublication::class, $id)->setPublished(true); $this->em->flush();
        $this->client->request('GET', '/news/'.$id);
        self::assertSelectorExists('img[src="/news/'.$id.'/image"][alt="Bildbeschreibung"]');
        $this->client->request('GET', '/news/'.$id.'/image');
        self::assertResponseIsSuccessful();
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));
        $this->client->restart();
        $this->client->request('GET', '/news/'.$id.'/image');
        self::assertResponseIsSuccessful();
        $this->client->loginUser($this->press);
        $this->em->find(WebsitePublication::class, $id)->setImage(null); $this->em->flush();
        $this->post('/admin/media/'.$imageId.'/delete', 'media_delete_'.$imageId);
        self::assertNull($this->em->find(MediaFile::class, $imageId));
        self::assertFileExists($this->root.'/files/website_media/'.$image->getStorageName());
    }

    public function testCourseAndScheduleImageReferencesPreventMediaDeletion(): void
    {
        $this->client->loginUser($this->admin);
        $image = $this->upload('course.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l7sAAAAASUVORK5CYII=', true));
        $course = (new Courses())->setClub($this->em->find(Club::class, $this->club->getId()))->setTitle('Course')->setCategory('training')->setMediaImage($image);
        $schedule = (new Schedule())->setCourses($course)->setTitle('Schedule')->setMediaImage($image);
        $this->em->persist($course); $this->em->persist($schedule); $this->em->flush();
        $imageId = $image->getId(); $courseId = $course->getId(); $scheduleId = $schedule->getId();
        $this->client->request('GET', '/admin/media');
        self::assertSelectorTextContains('body', 'In Verwendung');
        $this->post('/admin/media/'.$imageId.'/delete', 'media_delete_'.$imageId);
        self::assertNotNull($this->em->find(MediaFile::class, $imageId));
        $this->em->find(Courses::class, $courseId)->setMediaImage(null); $this->em->flush();
        $this->post('/admin/media/'.$imageId.'/delete', 'media_delete_'.$imageId);
        self::assertNotNull($this->em->find(MediaFile::class, $imageId));
        $this->em->find(Schedule::class, $scheduleId)->setMediaImage(null); $this->em->flush();
        $this->post('/admin/media/'.$imageId.'/delete', 'media_delete_'.$imageId);
        self::assertNull($this->em->find(MediaFile::class, $imageId));
    }

    public function testCourseAndScheduleImageValidationRejectsForeignFilesAndDocuments(): void
    {
        $other = (new Club())->setName('Other club');
        $ownImage = new MediaFile($this->club, str_repeat('a', 40).'.png', 'own.png', 'image/png', 1, '');
        $foreignImage = new MediaFile($other, str_repeat('b', 40).'.png', 'foreign.png', 'image/png', 1, '');
        $document = new MediaFile($this->club, str_repeat('c', 40).'.pdf', 'document.pdf', 'application/pdf', 1, '');
        $course = (new Courses())->setClub($this->club)->setTitle('Course')->setCategory('training');
        $schedule = (new Schedule())->setCourses($course)->setTitle('Schedule');
        $validator = static::getContainer()->get('validator');
        foreach ([$course, $schedule] as $entity) {
            $entity->setMediaImage($ownImage);
            self::assertCount(0, $validator->validate($entity));
            foreach ([$foreignImage, $document] as $invalid) {
                $entity->setMediaImage($invalid);
                $errors = $validator->validate($entity);
                self::assertCount(1, $errors);
                self::assertSame('mediaImage', $errors[0]->getPropertyPath());
            }
        }
    }

    public function testFunctionFolderCourseImageRequiresFileAndFolderReadPermission(): void
    {
        $function = new ClubFunction($this->club, 'Kursbilder lesen');
        $function->setModulePermissions(['files:read']);
        $folder = new MediaFolder($this->club, 'Kursbilder');
        $rule = new MediaFolderPermission($function, $folder);
        $rule->setPermission(FileAction::READ, true);
        $image = new MediaFile($this->club, str_repeat('d', 40).'.png', 'course.png', 'image/png', 68, 'Kursbild');
        $image->setFolder($folder);
        $course = (new Courses())->setClub($this->club)->setTitle('Readable course')->setCategory('training')
            ->setStatus(CourseStatus::OPEN)->setImage('legacy.png')->setMediaImage($image);
        $schedule = (new Schedule())->setCourses($course)->setTitle('Readable schedule')->setMediaImage($image);
        foreach ([$function, $folder, $rule, $image, $course, $schedule, new ClubFunctionAssignment($function, $this->member)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $path = static::getContainer()->get(MediaFileStorage::class)->path($image);
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l7sAAAAASUVORK5CYII=', true));
        $this->paths[] = $path;
        $courseId = $course->getId(); $scheduleId = $schedule->getId(); $ruleId = $rule->getId(); $functionId = $function->getId();
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/courses/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('img[src="/courses/'.$courseId.'/image"][alt="Kursbild"]');
        self::assertSelectorExists('a[href="/courses/'.$courseId.'"]');
        $this->client->request('GET', '/courses/'.$courseId);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('img[src="/courses/'.$courseId.'/image"][alt="Kursbild"]');
        $this->client->request('GET', '/courses/'.$courseId.'/image');
        self::assertResponseIsSuccessful();
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));
        $this->client->request('GET', '/schedule/'.$scheduleId);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('img[src="/schedule/'.$scheduleId.'/image"]');
        $this->client->request('GET', '/schedule/'.$scheduleId.'/image');
        self::assertResponseIsSuccessful();
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));
        $this->em->find(MediaFolderPermission::class, $ruleId)->setPermission(FileAction::READ, false);
        $this->em->flush();
        $this->client->request('GET', '/courses/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('img[src="/courses/'.$courseId.'/image"]');
        $this->client->request('GET', '/courses/'.$courseId);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('img[src="/courses/'.$courseId.'/image"]');
        $this->client->request('GET', '/courses/'.$courseId.'/image');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/schedule/'.$scheduleId.'/image');
        self::assertResponseStatusCodeSame(404);
        $this->em->find(MediaFolderPermission::class, $ruleId)->setPermission(FileAction::READ, true);
        $this->em->find(ClubFunction::class, $functionId)->setModulePermissions([]);
        $this->em->flush();
        $this->client->request('GET', '/courses/'.$courseId.'/image');
        self::assertResponseStatusCodeSame(404);

        $this->em->find(ClubFunction::class, $functionId)->setModulePermissions(['files:read']);
        $this->em->find(Courses::class, $courseId)->setStatus(CourseStatus::DRAFT);
        $this->em->flush();
        $this->client->request('GET', '/courses/'.$courseId.'/image');
        self::assertResponseStatusCodeSame(404);

        $foreignClub = (new Club())->setName('Foreign club');
        $foreignImage = new MediaFile($foreignClub, str_repeat('e', 40).'.png', 'foreign.png', 'image/png', 68, '');
        $this->em->persist($foreignClub);
        $this->em->persist($foreignImage);
        $this->em->find(Courses::class, $courseId)->setStatus(CourseStatus::OPEN)->setMediaImage($foreignImage);
        $this->em->flush();
        $this->client->request('GET', '/courses/'.$courseId.'/image');
        self::assertResponseStatusCodeSame(404);
    }

    public function testFunctionFolderCourseAndScheduleMediaSelectionChecksCurrentPermissions(): void
    {
        $function = new ClubFunction($this->club, 'Kursbilder bearbeiten');
        $function->setModulePermissions(['training:edit', 'files:read']);
        $folder = new MediaFolder($this->club, 'Lesbar');
        $hiddenFolder = new MediaFolder($this->club, 'Nicht lesbar');
        $rule = new MediaFolderPermission($function, $folder);
        $rule->setPermission(FileAction::READ, true);
        $allowed = new MediaFile($this->club, str_repeat('a', 40).'.png', 'allowed.png', 'image/png', 1, '');
        $allowed->setFolder($folder);
        $hidden = new MediaFile($this->club, str_repeat('b', 40).'.png', 'hidden.png', 'image/png', 1, '');
        $hidden->setFolder($hiddenFolder);
        $foreignClub = (new Club())->setName('Foreign club');
        $foreign = new MediaFile($foreignClub, str_repeat('c', 40).'.png', 'foreign.png', 'image/png', 1, '');
        $foreignCourse = (new Courses())->setClub($foreignClub)->setTitle('Foreign course')->setCategory('training');
        $course = (new Courses())->setClub($this->club)->setTitle('Course')->setCategory('training');
        $schedule = (new Schedule())->setCourses($course)->setTitle('Schedule');
        foreach ([$function, $folder, $hiddenFolder, $rule, $allowed, $hidden, $foreignClub, $foreign, $foreignCourse, $course, $schedule, new ClubFunctionAssignment($function, $this->member)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $courseId = $course->getId(); $scheduleId = $schedule->getId();
        $allowedId = $allowed->getId(); $hiddenId = $hidden->getId(); $foreignId = $foreign->getId();
        $foreignCourseId = $foreignCourse->getId(); $ruleId = $rule->getId(); $functionId = $function->getId();
        $this->client->loginUser($this->member);

        $this->client->request('GET', '/admin/course-images/course/'.$foreignCourseId);
        self::assertResponseStatusCodeSame(404);
        $crawler = $this->client->request('GET', '/admin/course-images/course/'.$courseId);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="form[image]"] option[value="'.$allowedId.'"]');
        self::assertSelectorNotExists('select[name="form[image]"] option[value="'.$hiddenId.'"]');
        self::assertSelectorNotExists('select[name="form[image]"] option[value="'.$foreignId.'"]');
        $token = $crawler->filter('input[name="form[_token]"]')->attr('value');
        $this->client->request('POST', '/admin/course-images/course/'.$courseId, ['form' => ['image' => $allowedId, '_token' => 'invalid']]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/admin/course-images/course/'.$courseId, ['form' => ['image' => $foreignId, '_token' => $token]]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/admin/course-images/course/'.$courseId, ['form' => ['image' => $hiddenId, '_token' => $token]]);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->em->find(Courses::class, $courseId)->getMediaImage());

        $crawler = $this->client->request('GET', '/admin/course-images/course/'.$courseId);
        $this->client->submit($crawler->selectButton('Bild speichern')->form(['form[image]' => $allowedId]));
        self::assertResponseRedirects('/admin/course-images/course/'.$courseId, 303);
        self::assertSame($allowedId, $this->em->find(Courses::class, $courseId)->getMediaImage()?->getId());

        $crawler = $this->client->request('GET', '/admin/course-images/course/'.$courseId);
        $staleForm = $crawler->selectButton('Bild speichern')->form();
        $this->em->find(Courses::class, $courseId)->setMediaImage($this->em->find(MediaFile::class, $hiddenId));
        $this->em->flush();
        $this->client->submit($staleForm);
        self::assertResponseStatusCodeSame(403);
        self::assertSame($hiddenId, $this->em->find(Courses::class, $courseId)->getMediaImage()?->getId());
        $this->em->find(Courses::class, $courseId)->setMediaImage($this->em->find(MediaFile::class, $allowedId));
        $this->em->flush();

        $crawler = $this->client->request('GET', '/admin/course-images/schedule/'.$scheduleId);
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Bild speichern')->form(['form[image]' => $allowedId]);
        $this->em->find(MediaFolderPermission::class, $ruleId)->setPermission(FileAction::READ, false);
        $this->em->flush();
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->em->find(Schedule::class, $scheduleId)->getMediaImage());
        $this->client->request('GET', '/admin/course-images/course/'.$courseId);
        self::assertResponseStatusCodeSame(403);

        $this->em->find(MediaFolderPermission::class, $ruleId)->setPermission(FileAction::READ, true);
        $this->em->flush();
        $crawler = $this->client->request('GET', '/admin/course-images/schedule/'.$scheduleId);
        $this->client->submit($crawler->selectButton('Bild speichern')->form(['form[image]' => $allowedId]));
        self::assertResponseRedirects('/admin/course-images/schedule/'.$scheduleId, 303);
        self::assertSame($allowedId, $this->em->find(Schedule::class, $scheduleId)->getMediaImage()?->getId());

        $crawler = $this->client->request('GET', '/admin/course-images/schedule/'.$scheduleId);
        $form = $crawler->selectButton('Bild speichern')->form();
        $this->em->find(ClubFunction::class, $functionId)->setModulePermissions(['files:read']);
        $this->em->flush();
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(403);
    }

    public function testCourseMediaSelectionIsUnavailableBeforeFunctionActivation(): void
    {
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/course-images/course/1');
        self::assertResponseStatusCodeSame(404);
    }

    public function testFunctionFolderCourseMediaActionIsShownOnlyWithEditPermission(): void
    {
        $function = new ClubFunction($this->club, 'Kursverwaltung');
        $function->setPermissions([User::ROLE_ADMIN]);
        $function->setModulePermissions(['files:read']);
        $course = (new Courses())->setClub($this->club)->setTitle('Course')->setCategory('training');
        foreach ([$function, $course, new ClubFunctionAssignment($function, $this->member)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $courseId = $course->getId();
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/admin/de/courses/'.$courseId);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/admin/course-images/course/'.$courseId.'"]');

        $function->setModulePermissions(['training:edit', 'files:read']);
        $this->em->flush();
        $this->client->request('GET', '/admin/de/courses/'.$courseId);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/admin/course-images/course/'.$courseId.'"]');
    }

    public function testFunctionFolderScheduleMediaActionLinksToSelector(): void
    {
        $this->member->setRoles([User::ROLE_SUPER_ADMIN]);
        $course = (new Courses())->setClub($this->club)->setTitle('Course')->setCategory('training');
        $schedule = (new Schedule())->setCourses($course)->setTitle('Schedule');
        $this->em->persist($course); $this->em->persist($schedule); $this->em->flush();
        $this->client->loginUser($this->member);
        $crawler = $this->client->request('GET', '/admin/de/schedule/'.$schedule->getId());
        self::assertResponseIsSuccessful();
        $this->client->click($crawler->selectLink('Terminbild auswählen')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Terminbild: Schedule');
    }

    public function testBookedMemberEventImageCanChangeWithoutMakingItPublic(): void
    {
        $this->client->loginUser($this->admin);
        $image = $this->upload('bild.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l7sAAAAASUVORK5CYII=', true));
        $event = new ClubEvent($this->em->find(Club::class, $this->club->getId()));
        $event->setTitle('Members only'); $event->setDescription('Private event'); $event->setLocation('Club');
        $event->setStartsAt(new \DateTimeImmutable('+10 days')); $event->setEndsAt(new \DateTimeImmutable('+11 days')); $event->setPublished(true);
        $registration = new ClubEventRegistration($event, $this->em->find(Person::class, $this->member->getPerson()->getId()), 'registered', 0, 'member');
        $this->em->persist($event); $this->em->persist($registration); $this->em->flush();
        $id = $event->getId();
        $this->client->request('GET', '/admin/club-events/'.$id.'/image');
        $this->client->submitForm('Bild speichern', ['form[image]' => (string) $image->getId()]);
        self::assertResponseRedirects('/admin/club-events/'.$id, 303);
        $this->em->clear();
        self::assertSame('Members only', $this->em->find(ClubEvent::class, $id)->getTitle());
        self::assertNotNull($this->em->find(ClubEvent::class, $id)->getImage());
        $this->post('/admin/media/'.$image->getId().'/delete', 'media_delete_'.$image->getId());
        self::assertNotNull($this->em->find(MediaFile::class, $image->getId()));
        $this->client->restart();
        $this->client->request('GET', '/events/'.$id.'/image');
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/events/'.$id.'/image');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
        $this->em->find(ClubEvent::class, $id)->cancel(); $this->em->flush();
        $this->client->request('GET', '/events/'.$id.'/image');
        self::assertResponseStatusCodeSame(404);
    }

    public function testForeignFilesAndDocumentsCannotBeSelectedOrExposedAsImages(): void
    {
        $other = (new Club())->setName('Other club');
        $this->em->persist($other);
        $foreign = new MediaFile($other, str_repeat('a', 40).'.png', 'foreign.png', 'image/png', 10, '');
        $document = new MediaFile($this->club, str_repeat('b', 40).'.pdf', 'doc.pdf', 'application/pdf', 10, '');
        $this->em->persist($foreign); $this->em->persist($document); $this->em->flush();
        $this->client->loginUser($this->press);
        foreach ([$foreign, $document] as $file) {
            $this->client->request('GET', '/admin/de/editorial/new');
            self::assertSelectorNotExists('select[name="website_publication[image]"] option[value="'.$file->getId().'"]');
            $form = $this->client->getCrawler()->selectButton('Beitrag speichern')->form();
            $values = $form->getPhpValues();
            $values['website_publication'] = array_replace($values['website_publication'], [
                'kind' => 'article', 'title' => 'Forged', 'summary' => 'Summary', 'body' => 'Body',
                'publishAt' => '2026-01-01T12:00', 'image' => (string) $file->getId(),
            ]);
            $this->client->request('POST', '/admin/de/editorial/new', $values);
            self::assertResponseStatusCodeSame(422);
        }
        self::assertSame(0, $this->em->getRepository(WebsitePublication::class)->count([]));
        $publication = new WebsitePublication($this->em->find(Club::class, $this->club->getId()));
        $publication->setTitle('Test'); $publication->setSummary('Test'); $publication->setBody('Test');
        $publication->setPublished(true); $publication->setPublishAt(new \DateTimeImmutable('-1 hour'));
        $publication->setImage($this->em->find(MediaFile::class, $foreign->getId()));
        $this->em->persist($publication); $this->em->flush();
        $this->client->request('GET', '/news/'.$publication->getId().'/image');
        self::assertResponseStatusCodeSame(404);
    }

    public function testCentralConfigurationRespectsRolesAndPersistsEachSection(): void
    {
        $manager = $this->account('bar-manager', [User::ROLE_BAR_MANAGER]);
        $super = $this->account('super', [User::ROLE_SUPER_ADMIN]);
        $other = (new Club())->setName('Other club'); $this->em->persist($other); $this->em->flush();
        $this->client->loginUser($this->press);
        $crawler = $this->client->request('GET', '/admin/settings/website');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[name="website_display_settings"]');
        self::assertSelectorNotExists('form[name="membership_policy"]');
        self::assertSelectorNotExists('form[name="bar_duty_policy"]');
        $this->client->submit($crawler->filter('form[name="website_display_settings"]')->form(), [
            'website_display_settings[articlesPerPage]' => '4', 'website_display_settings[eventsPerPage]' => '7',
        ]);
        self::assertResponseRedirects();
        self::assertSame(4, $this->em->find(WebsiteDisplaySettings::class, $this->club->getId())->getArticlesPerPage());
        $crawler = $this->client->request('GET', '/admin/settings/website');
        $this->client->submit($crawler->filter('form[name="website_display_settings"]')->form(), [
            'website_display_settings[articlesPerPage]' => '101',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#website_display_settings_articlesPerPage.is-invalid');
        $settings = $this->em->find(WebsiteDisplaySettings::class, $this->club->getId());
        $this->em->refresh($settings);
        self::assertSame(4, $settings->getArticlesPerPage());
        $this->client->request('POST', '/admin/settings/bar-services', ['bar_duty_policy' => ['_token' => $this->token('bar_duty_policy_0'), 'minutes' => '60']]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/settings/bar-services');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($manager);
        $crawler = $this->client->request('GET', '/admin/settings/bar-services?year=2027');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Thekendiensteinstellungen');
        self::assertSelectorNotExists('form[name="membership_policy"]');
        self::assertSelectorNotExists('form[name="website_display_settings"]');
        $this->client->submit($crawler->filter('form[name="bar_duty_policy"]')->form(), [
            'bar_duty_policy[minutes]' => '73',
            'bar_duty_policy[reason]' => 'Beschluss des Vereins',
        ]);
        self::assertResponseRedirects('/admin/settings/bar-services?year=2027', 303);
        self::assertSame(73, $this->em->getRepository(BarDutyPolicy::class)->findOneBy(['club' => $this->club, 'year' => 2027])->getRequiredMinutes());
        $this->client->request('GET', '/admin/settings/bar-services?club='.$other->getId());
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/settings/bar-services?year=2028');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[name="website_display_settings"]');
        self::assertSelectorNotExists('form[name="membership_policy"]');
        self::assertSelectorExists('input[name="year"][value="2028"].form-control');
        self::assertSelectorExists('input[name="bar_duty_policy[minutes]"].form-control');
        self::assertSelectorExists('input[name="bar_duty_policy[cash]"].form-check-input');
        $this->client->submitForm('Jahresregel speichern', [
            'bar_duty_policy[minutes]' => '120', 'bar_duty_policy[cash]' => '1', 'bar_duty_policy[reason]' => 'Beschluss des Vereins',
        ]);
        self::assertResponseRedirects('/admin/settings/bar-services?year=2028', 303);
        self::assertSame(120, $this->em->getRepository(BarDutyPolicy::class)->findOneBy(['club' => $this->club, 'year' => 2028])->getRequiredMinutes());
        $crawler = $this->client->request('GET', '/admin/settings/bar-services?year=2028');
        $this->client->submit($crawler->filter('form[name="bar_duty_policy"]')->form(), [
            'bar_duty_policy[minutes]' => '60001', 'bar_duty_policy[reason]' => 'Zu kurz',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#bar_duty_policy_minutes.is-invalid');
        self::assertSelectorExists('#bar_duty_policy_reason.is-invalid');
        self::assertSame(120, $this->em->getRepository(BarDutyPolicy::class)->findOneBy(['club' => $this->club, 'year' => 2028])->getRequiredMinutes());
        foreach (['0', '60000'] as $minutes) {
            $crawler = $this->client->request('GET', '/admin/settings/bar-services?year=2028');
            $this->client->submit($crawler->filter('form[name="bar_duty_policy"]')->form(), [
                'bar_duty_policy[minutes]' => $minutes, 'bar_duty_policy[reason]' => 'Beschluss des Vereins',
            ]);
            self::assertResponseRedirects('/admin/settings/bar-services?year=2028', 303);
            self::assertSame((int) $minutes, $this->em->getRepository(BarDutyPolicy::class)->findOneBy(['club' => $this->club, 'year' => 2028])->getRequiredMinutes());
        }
        $crawler = $this->client->request('GET', '/admin/settings/bar-services?year=2028');
        $this->client->submit($crawler->filter('form[name="bar_duty_policy"]')->form(), [
            'bar_duty_policy[minutes]' => '1.5', 'bar_duty_policy[reason]' => '         x         ',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#bar_duty_policy_minutes.is-invalid');
        self::assertSelectorExists('#bar_duty_policy_reason.is-invalid');
        self::assertSame(60000, $this->em->getRepository(BarDutyPolicy::class)->findOneBy(['club' => $this->club, 'year' => 2028])->getRequiredMinutes());
        $this->client->request('POST', '/admin/settings/bar-services?year=2028', ['bar_duty_policy' => ['_token' => 'invalid', 'minutes' => '10']]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/settings/bar-services?year=1999');
        self::assertResponseStatusCodeSame(404);

        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/admin/settings/membership');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="membership_policy"]')->form(), [
            'membership_policy[contactEmail]' => 'test@example.org',
            'membership_policy[cancellationCutoff]' => '09-30', 'membership_policy[membershipYearEnd]' => '12-31',
        ]);
        self::assertResponseRedirects();
        self::assertSame('09-30', $this->em->getRepository(MembershipPolicy::class)->findOneBy(['club' => $this->club])->getCancellationCutoff());
        $crawler = $this->client->request('GET', '/admin/settings/contributions');
        $this->client->submit($crawler->filter('form[name="contribution_class"]')->form(), [
            'contribution_class[name]' => 'Standard', 'contribution_class[annualCents]' => '123.45',
        ]);
        self::assertResponseRedirects();
        $class = $this->em->getRepository(ContributionClass::class)->findOneBy(['club' => $this->club, 'name' => 'Standard']);
        self::assertSame(12345, $class->getAnnualCents());
        $crawler = $this->client->request('GET', '/admin/settings/contributions');
        $name = 'contribution_class_'.$class->getId();
        $this->client->submit($crawler->filter('form[name="'.$name.'"]')->form(), [$name.'[annualCents]' => '150.00']);
        self::assertResponseRedirects();
        self::assertSame(15000, $this->em->find(ContributionClass::class, $class->getId())->getAnnualCents());
        $this->client->request('GET', '/admin/settings/membership?club='.$other->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($super);
        $this->client->request('GET', '/admin/settings');
        self::assertSelectorNotExists('form[name="admin_club"]');
        $this->client->request('POST', '/admin/settings/club', ['admin_club' => ['club' => (string) $other->getId()]]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/settings/membership?club='.$other->getId());
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->em->getRepository(BarDutyPolicy::class)->findOneBy(['club' => $other, 'year' => 2031]));
        $crawler = $this->client->request('GET', '/admin/settings/website');
        $this->client->submit($crawler->filter('form[name="website_display_settings"]')->form(), [
            'website_display_settings[articlesPerPage]' => '8',
            'website_display_settings[eventsPerPage]' => '9',
        ]);
        self::assertResponseRedirects('/admin/settings/website', 303);
        self::assertNull($this->em->find(WebsiteDisplaySettings::class, $other->getId()));
        self::assertSame(8, $this->em->find(WebsiteDisplaySettings::class, $this->club->getId())->getArticlesPerPage());
        $crawler = $this->client->request('GET', '/admin/settings/membership');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Mitgliedschaftsregeln – Media club');
        self::assertSelectorNotExists('form[name="bar_duty_policy"]');
        self::assertNull($this->em->getRepository(BarDutyPolicy::class)->findOneBy(['club' => $other, 'year' => 2029]));
        $this->client->submit($crawler->filter('form[name="membership_policy"]')->form(), [
            'membership_policy[contactEmail]' => 'updated@example.org',
        ]);
        self::assertResponseRedirects();
        self::assertNull($this->em->getRepository(MembershipPolicy::class)->findOneBy(['club' => $other]));
        self::assertSame('updated@example.org', $this->em->getRepository(MembershipPolicy::class)->findOneBy(['club' => $this->club])->getContactEmail());
        $crawler = $this->client->request('GET', '/admin/settings/bar-services?year=2029');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="bar_duty_policy"]')->form(), [
            'bar_duty_policy[minutes]' => '60', 'bar_duty_policy[reason]' => 'Beschluss des Vereins',
        ]);
        self::assertResponseRedirects('/admin/settings/bar-services?year=2029', 303);
        self::assertSame(60, $this->em->getRepository(BarDutyPolicy::class)->findOneBy(['club' => $this->club, 'year' => 2029])->getRequiredMinutes());
        $this->client->request('GET', '/admin/settings/bar-services?year=2029');
        $this->client->submitForm('Jahr auswählen', ['year' => '2030'], 'GET');
        self::assertResponseIsSuccessful();
        self::assertSame('/admin/settings/bar-services?year=2030', $this->client->getRequest()->getRequestUri());
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/admin/settings');
        self::assertResponseStatusCodeSame(403);
    }

    public function testEventDocumentsAreScopedToConfirmedRegistrationsAndSeparateFromMedia(): void
    {
        $otherMember = $this->account('second', []);
        $waiting = $this->account('waiting', []);
        $ineligible = $this->account('ineligible', []);
        $guestPerson = (new Person())->setFirstname('Guest')->setLastname('Test')->setEmail('guest@example.invalid');
        $guest = (new User())->setUser('guest')->setEmail('guest@example.invalid')->setPassword('unused')->setIsVerified(true)->setPerson($guestPerson);
        $this->em->persist($guestPerson); $this->em->persist($guest);
        $otherClub = (new Club())->setName('Foreign'); $this->em->persist($otherClub); $this->em->flush();
        $foreignAdmin = $this->account('foreign-admin', [User::ROLE_ADMIN], $otherClub);
        $event = new ClubEvent($this->club);
        $event->setTitle('Document event'); $event->setDescription('Test'); $event->setLocation('Club');
        $event->setStartsAt(new \DateTimeImmutable('+10 days')); $event->setEndsAt(new \DateTimeImmutable('+11 days')); $event->setPublished(true);
        $this->em->persist($event); $this->em->flush();
        $registrations = [];
        foreach ([$this->member, $otherMember, $waiting, $ineligible, $guest] as $i => $user) {
            $r = new ClubEventRegistration($event, $user->getPerson(), $i === 2 ? 'waitlisted' : 'registered', 0, 'member');
            if ($i === 3) { $r->disqualify(); }
            $this->em->persist($r); $registrations[] = $r;
        }

        $this->em->flush();
        $id = $event->getId(); $first = $registrations[0]->getId(); $second = $registrations[1]->getId(); $third = $registrations[2]->getId();
        $fourth = $registrations[3]->getId(); $guestId = $registrations[4]->getId();
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/admin/club-events/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="registration"] option[value="'.$first.'"]');
        $shared = $this->uploadEventDocument($id, 'all', '', 'all.pdf');
        $personal = $this->uploadEventDocument($id, 'individual', (string) $first, 'personal.pdf');
        $this->client->request('GET', '/admin/media');
        self::assertSelectorTextNotContains('body', 'personal.pdf');
        self::assertSame(0, $this->em->getRepository(MediaFile::class)->count([]));
        $this->client->request('GET', '/admin/club-events/'.$id.'/documents/'.$personal);
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/admin/club-events/'.$id.'/documents', ['_token' => 'invalid', 'audience' => 'all']);
        self::assertResponseStatusCodeSame(403);
        $token = $this->token('event_document_upload_'.$id);
        $this->client->request('POST', '/admin/club-events/'.$id.'/documents', ['_token' => $token, 'audience' => 'individual', 'registration' => '999999']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/admin/club-events/'.$id.'/documents', ['_token' => $token, 'audience' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($foreignAdmin);
        $this->client->request('GET', '/admin/club-events/'.$id.'/documents/'.$personal);
        self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($this->press);
        $this->client->request('GET', '/admin/club-events/'.$id.'/documents/'.$personal);
        self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/event-registrations/'.$first);
        self::assertSelectorTextContains('body', 'all.pdf');
        self::assertSelectorTextContains('body', 'personal.pdf');
        $this->client->request('GET', '/event-registrations/'.$first.'/documents/'.$personal);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('attachment', $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
        $this->client->loginUser($otherMember);
        $this->client->request('GET', '/event-registrations/'.$second.'/documents/'.$shared);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/event-registrations/'.$second.'/documents/'.$personal);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/event-registrations/'.$first.'/documents/'.$shared);
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($waiting);
        $this->client->request('GET', '/event-registrations/'.$third.'/documents/'.$shared);
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($ineligible);
        $this->client->request('GET', '/event-registrations/'.$fourth.'/documents/'.$shared);
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($guest);
        $this->client->request('GET', '/event-registrations/'.$guestId.'/documents/'.$shared);
        self::assertResponseIsSuccessful();
        $this->em->find(ClubEventRegistration::class, $first)->cancel(); $this->em->flush();
        $this->client->loginUser($this->member);
        $this->client->request('GET', '/event-registrations/'.$first.'/documents/'.$shared);
        self::assertResponseStatusCodeSame(404);
        $this->em->find(ClubEvent::class, $id)->cancel(); $this->em->flush();
        $this->client->loginUser($otherMember);
        $this->client->request('GET', '/event-registrations/'.$second.'/documents/'.$shared);
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($this->admin);
        $this->post('/admin/club-events/'.$id.'/documents/'.$personal.'/delete', 'event_document_delete_'.$personal);
        self::assertNull($this->em->find(ClubEventDocument::class, $personal));
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/event-registrations/'.$guestId.'/documents/'.$shared);
        self::assertResponseRedirects();
    }

    public function testEventDocumentUploadRejectsUnsupportedAndOversizedFiles(): void
    {
        $event = new ClubEvent($this->club);
        $event->setTitle('Document event'); $event->setDescription('Test'); $event->setLocation('Club');
        $event->setStartsAt(new \DateTimeImmutable('+10 days')); $event->setEndsAt(new \DateTimeImmutable('+11 days'));
        $this->em->persist($event); $this->em->flush();
        $id = $event->getId();
        $this->client->loginUser($this->admin);
        foreach (['bad.svg' => '<svg></svg>', 'large.pdf' => null] as $name => $content) {
            $path = tempnam($this->root, 'upload-'); $this->paths[] = $path;
            if ($content !== null) { file_put_contents($path, $content); }
            else {
                $stream = fopen($path, 'wb'); fwrite($stream, '%PDF-1.4'); ftruncate($stream, 10 * 1024 * 1024 + 1); fclose($stream);
            }
            $token = $this->token('event_document_upload_'.$id);
            $this->client->request('POST', '/admin/club-events/'.$id.'/documents', ['_token' => $token, 'audience' => 'all'],
                ['file' => new UploadedFile($path, $name, null, null, true)]);
            self::assertResponseRedirects('/admin/club-events/'.$id, 303);
            $this->client->followRedirect();
            self::assertSelectorTextContains('body', $content !== null ? 'Erlaubt sind' : 'größer als 10 MB');
            self::assertSame(0, $this->em->getRepository(ClubEventDocument::class)->count([]));
        }
    }

    private function uploadEventDocument(int $eventId, string $audience, string $registration, string $name): int
    {
        $path = tempnam($this->root, 'upload-'); $this->paths[] = $path;
        file_put_contents($path, "%PDF-1.4\n%%EOF\n");
        $token = $this->token('event_document_upload_'.$eventId);
        $this->client->request('POST', '/admin/club-events/'.$eventId.'/documents', [
            '_token' => $token, 'audience' => $audience, 'registration' => $registration,
        ], ['file' => new UploadedFile($path, $name, null, null, true)]);
        self::assertResponseRedirects('/admin/club-events/'.$eventId, 303);
        $document = $this->em->getRepository(ClubEventDocument::class)->findOneBy([], ['id' => 'DESC']);
        self::assertNotNull($document);
        $this->paths[] = $this->root.'/files/website_media/'.$document->file()->getStorageName();
        return $document->getId();
    }

    private function account(string $name, array $roles, ?Club $club = null): User
    {
        $person = (new Person())->setFirstname($name)->setLastname('Test')->setEmail($name.'@example.invalid');
        $member = (new Member())->setClub($club ?? $this->club)->setPerson($person)->setMembershipStatus(MembershipStatus::ACTIVE);
        $user = (new User())->setUser($name)->setEmail($name.'@example.invalid')->setPassword('unused')->setIsVerified(true)->setMember($member)->setRoles($roles);
        $this->em->persist($user); $this->em->flush(); return $user;
    }

    private function upload(string $name, string $content, string $alt = '', ?MediaFolder $folder = null): MediaFile
    {
        $this->postUpload($name, $content, 'media_upload_'.$this->club->getId(), $alt, $folder);
        self::assertResponseRedirects('/admin/media'.($folder ? '?folder='.$folder->getId() : ''), 303);
        $file = $this->em->getRepository(MediaFile::class)->findOneBy([], ['id' => 'DESC']);
        self::assertNotNull($file);
        $this->paths[] = $this->root.'/files/website_media/'.$file->getStorageName();
        return $file;
    }

    private function postUpload(string $name, string $content, string $token, string $alt = '', ?MediaFolder $folder = null): void
    {
        $path = tempnam($this->root, 'upload-');
        file_put_contents($path, $content); $this->paths[] = $path;
        $csrf = $token === 'invalid' ? 'invalid' : $this->token($token);
        $this->client->request('POST', '/admin/media/upload', ['_token' => $csrf, 'alt_text' => $alt, 'folder' => $folder?->getId() ?? ''],
            ['file' => new UploadedFile($path, $name, null, null, true)]);
    }

    private function post(string $url, string $token): void
    {
        $this->client->request('POST', $url, ['_token' => $this->token($token)]);
    }

    private function token(string $token): string
    {
        $this->client->request('GET', '/admin/media');
        $stack = static::getContainer()->get(RequestStack::class);
        $stack->push($this->client->getRequest());
        try {
            $value = static::getContainer()->get('security.csrf.token_manager')->getToken($token)->getValue();
            $this->client->getRequest()->getSession()->save();
        } finally { $stack->pop(); }
        return $value;
    }
}
