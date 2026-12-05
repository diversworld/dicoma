<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Command\SoftwareUpdateCommand;
use App\Kernel;
use App\Service\GitVersionChecker;
use App\Service\SoftwareBackup;
use App\Service\SoftwareReleaseArchive;
use App\Service\SoftwareUpdater;
use App\UpdateKernel;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class SoftwareUpdaterTest extends TestCase
{
    private string $root;
    private string $oldPath;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/dicoma-update-test-'.bin2hex(random_bytes(6));
        $fs = new Filesystem();
        $fs->mkdir([$this->root.'/project/var', $this->root.'/project/bin', $this->root.'/project/src', $this->root.'/commands']);
        file_put_contents($this->root.'/project/VERSION', "1.0.3\n");
        file_put_contents($this->root.'/project/.env', 'DATABASE_URL=local');
        file_put_contents($this->root.'/project/.env.local', 'APP_SECRET=local');
        file_put_contents($this->root.'/project/src/app.php', 'old code');
        file_put_contents($this->root.'/project/bin/console', "<?php exit(0);\n");
        file_put_contents($this->root.'/commands/composer', "#!/bin/sh\nif [ \"\$1\" = '--version' ]; then echo 'Composer version 2.0.0'; exit 0; fi\nif [ -f fail-composer ]; then exit 1; fi\nexit 0\n");
        chmod($this->root.'/commands/composer', 0755);
        $this->oldPath = (string) getenv('PATH');
        putenv('PATH='.$this->root.'/commands:'.$this->oldPath);
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->oldPath);
        (new Filesystem())->remove($this->root);
    }

    public function testInstallsArchiveWithoutGitAfterCreatingBackup(): void
    {
        $this->archive([
            'VERSION' => "1.0.4\n",
            '.env' => 'DATABASE_URL=release',
            '.env.local' => 'APP_SECRET=release',
            'src/app.php' => 'new code',
            'files/private.txt' => 'release file',
        ]);
        mkdir($this->root.'/project/files');
        file_put_contents($this->root.'/project/files/private.txt', 'private');
        file_put_contents($this->root.'/project/custom.txt', 'local file');

        $result = $this->updater()->install('1.0.4', '1.0.4', str_repeat('a', 40));

        self::assertSame('1.0.4', trim(file_get_contents($this->root.'/project/VERSION')));
        self::assertSame('new code', file_get_contents($this->root.'/project/src/app.php'));
        self::assertSame('DATABASE_URL=local', file_get_contents($this->root.'/project/.env'));
        self::assertSame('APP_SECRET=local', file_get_contents($this->root.'/project/.env.local'));
        self::assertSame('private', file_get_contents($this->root.'/project/files/private.txt'));
        self::assertSame('local file', file_get_contents($this->root.'/project/custom.txt'));
        self::assertFileDoesNotExist($this->root.'/project/var/.dicoma-update-failed');
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($result['backup']));
        self::assertSame('old code', $zip->getFromName('src/app.php'));
        self::assertNotFalse($zip->getFromName('_database/database.dump'));
        $zip->close();
    }

    public function testCommandRequiresConfirmedMaintenanceAndProductionKernel(): void
    {
        $versions = new GitVersionChecker($this->root.'/project', new ArrayAdapter(), 'diversworld/dicoma');
        $command = new SoftwareUpdateCommand($versions, $this->updater(), new UpdateKernel('prod', false));
        $tester = new CommandTester($command);
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('--maintenance-confirmed', $tester->getDisplay());
        self::assertFileDoesNotExist($this->root.'/project/var/.dicoma-update-failed');

        $command = new SoftwareUpdateCommand($versions, $this->updater(), new UpdateKernel('test', false));
        $tester = new CommandTester($command);
        self::assertSame(Command::FAILURE, $tester->execute(['--maintenance-confirmed' => true]));
        self::assertStringContainsString('APP_ENV=prod', $tester->getDisplay());
        self::assertFileDoesNotExist($this->root.'/project/var/.dicoma-update-failed');
    }

    public function testUpdateKernelSurvivesNormalCacheClear(): void
    {
        $environment = 'updatertest'.bin2hex(random_bytes(6));
        $updateKernel = new UpdateKernel($environment, false);
        $normalKernel = new Kernel($environment, false);
        $filesystem = new Filesystem();
        $updateEnvironmentDir = dirname($updateKernel->getCacheDir());
        self::assertDirectoryDoesNotExist($updateEnvironmentDir);
        self::assertDirectoryDoesNotExist($normalKernel->getCacheDir());
        self::assertNotSame($updateKernel->getCacheDir(), (new UpdateKernel($environment, false))->getCacheDir());

        try {
            $updateKernel->boot();
            $normalKernel->boot();
            $normalKernel->shutdown();
            $clear = new Process([PHP_BINARY, 'bin/console', 'cache:clear', '--env='.$environment, '--no-debug'], dirname(__DIR__, 2), ['APP_ENV' => $environment, 'APP_DEBUG' => '0']);
            $clear->setTimeout(120);
            $clear->mustRun();

            self::assertDirectoryExists($updateKernel->getCacheDir());
            self::assertNotNull($updateKernel->getContainer()->get('router'));
        } finally {
            $updateKernel->shutdown();
            $normalKernel->shutdown();
            $filesystem->remove([$updateEnvironmentDir, $normalKernel->getCacheDir()]);
        }
    }

    public function testUpdateCommandRemovesItsCacheOnExit(): void
    {
        $environment = 'updatertest'.bin2hex(random_bytes(6));
        $cacheDir = dirname((new UpdateKernel($environment, false))->getCacheDir());
        self::assertDirectoryDoesNotExist($cacheDir);

        try {
            $process = new Process([PHP_BINARY, 'bin/console', 'app:software:update'], dirname(__DIR__, 2), ['APP_ENV' => $environment, 'APP_DEBUG' => '0']);
            $process->setTimeout(120);
            $process->run();

            self::assertSame(1, $process->getExitCode());
            self::assertStringContainsString('--maintenance-confirmed', $process->getOutput().$process->getErrorOutput());
            self::assertDirectoryExists($cacheDir);
            self::assertEmpty(iterator_to_array(new \FilesystemIterator($cacheDir)));
        } finally {
            (new Filesystem())->remove($cacheDir);
        }
    }

    public function testInstallsWithProjectLocalComposerPhar(): void
    {
        $this->archive(['VERSION' => '1.0.4', 'src/app.php' => 'new code']);
        file_put_contents(
            $this->root.'/project/composer.phar',
            "<?php\n\$action = isset(\$argv[1]) ? \$argv[1] : '';\nif (\$action === '--version') { echo 'Composer version 2.0.0'; exit(0); }\nexit(\$action === 'install' ? 0 : 1);\n",
        );

        $result = $this->updater()->install('1.0.4', '1.0.4', str_repeat('a', 40));

        self::assertSame('1.0.4', trim(file_get_contents($this->root.'/project/VERSION')));
        self::assertSame('new code', file_get_contents($this->root.'/project/src/app.php'));
        self::assertStringContainsString('dicoma-', basename($result['backup']));
    }

    public function testConfiguredComposerPathIsUsedBeforeAutoDetection(): void
    {
        $this->archive(['VERSION' => '1.0.4', 'src/app.php' => 'new code']);
        $composer = $this->root.'/project/tools/composer.phar';
        mkdir(dirname($composer));
        file_put_contents(
            $composer,
            "<?php\n\$action = isset(\$argv[1]) ? \$argv[1] : '';\nif (\$action === '--version') { echo 'Composer version 2.0.0'; exit(0); }\nexit(\$action === 'install' ? 0 : 1);\n",
        );

        $result = $this->updater($composer)->install('1.0.4', '1.0.4', str_repeat('a', 40));

        self::assertSame('1.0.4', trim(file_get_contents($this->root.'/project/VERSION')));
        self::assertSame('new code', file_get_contents($this->root.'/project/src/app.php'));
        self::assertStringContainsString('dicoma-', basename($result['backup']));
    }

    public function testConfiguredPhpCliPathIsUsedForComposerAndConsole(): void
    {
        $this->archive(['VERSION' => '1.0.4', 'src/app.php' => 'new code']);
        $composer = $this->root.'/project/tools/composer.phar';
        mkdir(dirname($composer));
        file_put_contents(
            $composer,
            "<?php\n\$action = isset(\$argv[1]) ? \$argv[1] : '';\nif (\$action === '--version') { echo 'Composer version 2.0.0'; exit(0); }\nexit(\$action === 'install' ? 0 : 1);\n",
        );
        $php = PHP_BINARY;

        $result = $this->updater($composer, $php)->install('1.0.4', '1.0.4', str_repeat('a', 40));

        self::assertSame('1.0.4', trim(file_get_contents($this->root.'/project/VERSION')));
        self::assertSame('new code', file_get_contents($this->root.'/project/src/app.php'));
        self::assertStringContainsString('dicoma-', basename($result['backup']));
    }

    public function testPhpFpmWithSuccessfulExitIsRejectedBeforeBackupOrInstallation(): void
    {
        $this->archive(['VERSION' => '1.0.4', 'src/app.php' => 'new code']);
        $fpm = $this->root.'/commands/php-fpm';
        file_put_contents($fpm, "#!/bin/sh\necho 'Usage: php-fpm' >&2\nexit 0\n");
        chmod($fpm, 0755);
        try {
            $this->updater('', $fpm)->install('1.0.4', '1.0.4', str_repeat('a', 40));
            self::fail('A successful FPM process must not be accepted as PHP CLI.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('kein ausführbarer PHP-CLI-Interpreter', $exception->getMessage());
        }
        self::assertSame('old code', file_get_contents($this->root.'/project/src/app.php'));
        self::assertSame('1.0.3', trim(file_get_contents($this->root.'/project/VERSION')));
        self::assertFileDoesNotExist($this->root.'/project/var/.dicoma-update-failed');
    }

    public function testPhpCgiIsRejectedBeforeBackupOrInstallation(): void
    {
        $this->archive(['VERSION' => '1.0.4', 'src/app.php' => 'new code']);
        $cgi = $this->root.'/commands/php-cgi';
        file_put_contents($cgi, "#!/bin/sh\nprintf 'DICOMA_PHP_SAPI:cgi-fcgi'\nexit 0\n");
        chmod($cgi, 0755);
        $this->expectExceptionMessage('kein ausführbarer PHP-CLI-Interpreter');
        $this->updater('', $cgi)->install('1.0.4', '1.0.4', str_repeat('a', 40));
    }

    public function testPhpFpmCannotBeMistakenForComposer(): void
    {
        $this->archive(['VERSION' => '1.0.4', 'src/app.php' => 'new code']);
        $fpm = $this->root.'/commands/fpm';
        file_put_contents($fpm, "#!/bin/sh\necho 'PHP 8.4.0 (fpm-fcgi)'\nexit 0\n");
        chmod($fpm, 0755);
        try {
            $this->updater($fpm)->install('1.0.4', '1.0.4', str_repeat('a', 40));
            self::fail('A PHP-FPM version response must not be accepted as Composer.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('keine gültige Composer-Version', $exception->getMessage());
        }
        self::assertSame('old code', file_get_contents($this->root.'/project/src/app.php'));
        self::assertFileDoesNotExist($this->root.'/project/var/.dicoma-update-failed');
    }

    public function testFailedInstallationKeepsOldVersionAndBlocksRetry(): void
    {
        $this->archive(['VERSION' => '1.0.4', 'src/app.php' => 'new code']);
        file_put_contents($this->root.'/project/fail-composer', '');
        try {
            $this->updater()->install('1.0.4', '1.0.4', str_repeat('a', 40));
            self::fail('A failed Composer run must fail the update.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Sicherheits-Backup:', $exception->getMessage());
        }
        self::assertSame('1.0.3', trim(file_get_contents($this->root.'/project/VERSION')));
        self::assertFileExists($this->root.'/project/var/.dicoma-update-failed');
        $this->expectExceptionMessage('vorheriges Update wurde nicht abgeschlossen');
        $this->updater()->install('1.0.4', '1.0.4', str_repeat('a', 40));
    }

    public function testMigrationFailureIncludesTheErrorAfterLongDeprecationOutput(): void
    {
        $this->archive([
            'VERSION' => '1.0.4',
            'bin/console' => <<<'PHP'
                <?php
                if (($argv[1] ?? '') === 'doctrine:migrations:migrate') {
                    fwrite(STDERR, str_repeat("Deprecated notice\n", 100)."SQLSTATE: migration failed\n");
                    exit(1);
                }
                PHP,
        ]);

        try {
            $this->updater()->install('1.0.4', '1.0.4', str_repeat('a', 40));
            self::fail('A failed migration must fail the update.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Datenbank aktualisieren fehlgeschlagen', $exception->getMessage());
            self::assertStringContainsString('SQLSTATE: migration failed', $exception->getMessage());
        }
        self::assertFileExists($this->root.'/project/var/.dicoma-update-failed');
    }

    public function testUnsafeArchiveIsRejectedBeforeBackupOrInstallation(): void
    {
        $this->archive(['VERSION' => '1.0.4', '../outside.php' => 'unsafe']);
        try {
            $this->updater()->install('1.0.4', '1.0.4', str_repeat('a', 40));
            self::fail('An unsafe archive must be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('ungültigen Pfad', $exception->getMessage());
        }
        self::assertSame('old code', file_get_contents($this->root.'/project/src/app.php'));
        self::assertSame('1.0.3', trim(file_get_contents($this->root.'/project/VERSION')));
        self::assertFileDoesNotExist($this->root.'/outside.php');
        self::assertFileDoesNotExist($this->root.'/project/var/.dicoma-update-failed');
    }

    public function testOlderReleaseCannotReplaceTheArchiveUpdater(): void
    {
        $this->archive(['VERSION' => '1.0.4'], false);
        $this->expectExceptionMessage('Release enthält noch nicht den archivbasierten Updater');
        $this->updater()->install('1.0.4', '1.0.4', str_repeat('a', 40));
    }

    public function testReleaseVersionNewerThanTagIsRejectedBeforeInstallation(): void
    {
        $this->archive(['VERSION' => '1.0.5', 'src/app.php' => 'new code']);
        try {
            $this->updater()->install('1.0.4', '1.0.4', str_repeat('a', 40));
            self::fail('A release newer than its tag must be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Versionsdatei im Release-Archiv', $exception->getMessage());
        }
        self::assertSame('old code', file_get_contents($this->root.'/project/src/app.php'));
        self::assertSame('1.0.3', trim(file_get_contents($this->root.'/project/VERSION')));
        self::assertFileDoesNotExist($this->root.'/project/var/.dicoma-update-failed');
    }

    public function testReleaseVersionOlderThanTagIsAllowed(): void
    {
        $this->archive(['VERSION' => '1.0.3', 'src/app.php' => 'new code']);
        $result = $this->updater()->install('1.0.4', '1.0.4', str_repeat('a', 40));
        self::assertSame('1.0.4', trim(file_get_contents($this->root.'/project/VERSION')));
        self::assertSame('new code', file_get_contents($this->root.'/project/src/app.php'));
        self::assertFileDoesNotExist($this->root.'/project/var/.dicoma-update-failed');
        self::assertStringContainsString('dicoma-', basename($result['backup']));
    }

    public function testSymlinkedTargetIsRejectedWithoutModifyingIt(): void
    {
        $this->archive(['VERSION' => '1.0.4', 'src/app.php' => 'new code']);
        unlink($this->root.'/project/src/app.php');
        file_put_contents($this->root.'/outside.php', 'outside');
        symlink($this->root.'/outside.php', $this->root.'/project/src/app.php');
        try {
            $this->updater()->install('1.0.4', '1.0.4', str_repeat('a', 40));
            self::fail('A symlinked destination must be rejected.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('symbolischen Link', $exception->getMessage());
        }
        self::assertSame('outside', file_get_contents($this->root.'/outside.php'));
        self::assertSame('1.0.3', trim(file_get_contents($this->root.'/project/VERSION')));
    }

    public function testIncompleteBackupStopsUpdateBeforeFilesAreChanged(): void
    {
        $this->archive(['VERSION' => '1.0.4', 'src/app.php' => 'new code']);
        file_put_contents($this->root.'/outside.txt', 'private');
        symlink($this->root.'/outside.txt', $this->root.'/project/linked-data');
        try {
            $this->updater()->install('1.0.4', '1.0.4', str_repeat('a', 40));
            self::fail('An incomplete backup must stop the update.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('nicht automatisch gesichert', $exception->getMessage());
        }
        self::assertSame('old code', file_get_contents($this->root.'/project/src/app.php'));
        self::assertSame('1.0.3', trim(file_get_contents($this->root.'/project/VERSION')));
        self::assertFileDoesNotExist($this->root.'/project/var/.dicoma-update-failed');
    }

    public function testGithubReleaseDownloadWhenExplicitlyEnabled(): void
    {
        $commit = getenv('DICOMA_TEST_RELEASE_COMMIT');
        if (!is_string($commit) || $commit === '') {
            self::markTestSkipped('DICOMA_TEST_RELEASE_COMMIT is not set.');
        }
        $directory = $this->root.'/github';
        mkdir($directory);
        $paths = (new SoftwareReleaseArchive('diversworld/dicoma'))->prepare($commit, $directory);
        self::assertContains('VERSION', $paths);
        self::assertContains('bin/console', $paths);
        self::assertFileExists($directory.'/release/composer.lock');
        $status = (new GitVersionChecker($this->root.'/project', new ArrayAdapter(), 'diversworld/dicoma'))->check(true);
        self::assertTrue($status['checked'], $status['error'] ?? '');
        self::assertNotNull($status['tag']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/', $status['commit']);
    }

    /** @param array<string,string> $entries */
    private function archive(array $entries, bool $includeUpdater = true): void
    {
        $entries += [
            'VERSION' => '1.0.4',
            'composer.json' => '{}',
            'composer.lock' => '{}',
            'bin/console' => "<?php exit(0);\n",
        ];
        if ($includeUpdater) {
            $entries['src/Service/SoftwareReleaseArchive.php'] = '<?php';
        }
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->root.'/release.zip', \ZipArchive::CREATE));
        foreach ($entries as $path => $content) {
            self::assertTrue($zip->addFromString('dicoma-release/'.$path, $content));
        }
        self::assertTrue($zip->close());
    }

    private function updater(string $composerPath = '', string $phpPath = ''): SoftwareUpdater
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->root.'/project/var/database.sqlite']);
        $connection->executeStatement('CREATE TABLE IF NOT EXISTS example (id INTEGER PRIMARY KEY)');
        $archive = new class($this->root.'/release.zip') extends SoftwareReleaseArchive {
            public function __construct(private readonly string $fixture) { parent::__construct('diversworld/dicoma'); }
            protected function download(string $commit, string $destination): void
            {
                if (!copy($this->fixture, $destination)) { throw new \RuntimeException('Fixture copy failed.'); }
            }
        };
        return new SoftwareUpdater($this->root.'/project', new SoftwareBackup($this->root.'/project', $connection), $archive, $composerPath, $phpPath);
    }
}
