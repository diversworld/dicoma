<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class SoftwareUpdater
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        private readonly SoftwareBackup $backup,
        private readonly SoftwareReleaseArchive $release,
        #[Autowire(env: 'DICOMA_COMPOSER_PATH')] private readonly string $composerPath = '',
        #[Autowire(env: 'DICOMA_PHP_PATH')] private readonly string $phpPath = '',
    ) {}

    /** @return array{backup:string,backupSize:int,version:string} */
    public function install(string $version, string $tag, string $commit): array
    {
        if (PHP_SAPI !== 'cli') {
            throw new \RuntimeException('Softwareupdates müssen im Wartungsfenster über die PHP-CLI ausgeführt werden.');
        }

        $normalized = GitVersionChecker::normalize($version);
        if ($normalized === null || GitVersionChecker::normalize($tag) !== $normalized
            || !preg_match('/^[a-f0-9]{40}$/D', $commit)) {
            throw new \DomainException('Die Zielversion oder der Release-Commit ist ungültig.');
        }

        $lock = fopen($this->projectDir.'/var/.dicoma-update.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) { fclose($lock); }
            throw new \RuntimeException('Die Update-Sperre ist nicht verfügbar oder ein Update läuft bereits.');
        }

        $filesystem = new Filesystem();
        $backupDir = $this->projectDir.'/var/backups';
        $workDir = $backupDir.'/.dicoma-release-'.bin2hex(random_bytes(8));
        $marker = $this->projectDir.'/var/.dicoma-update-failed';
        $backupResult = null;
        try {
            if (file_exists($marker)) {
                throw new \RuntimeException('Ein vorheriges Update wurde nicht abgeschlossen. Bitte Backup wiederherstellen und die Update-Sperrdatei gemäß Installationsanleitung entfernen.');
            }
            if (is_link($backupDir)) {
                throw new \RuntimeException('Das Backup-Verzeichnis darf kein symbolischer Link sein.');
            }
            $filesystem->mkdir($backupDir, 0700);
            if (!chmod($backupDir, 0700)) {
                throw new \RuntimeException('Das Backup-Verzeichnis konnte nicht geschützt werden.');
            }
            $filesystem->mkdir($workDir, 0700);
            $paths = $this->release->prepare($commit, $workDir);
            if (!in_array('src/Service/SoftwareReleaseArchive.php', $paths, true)) {
                throw new \RuntimeException('Das Release enthält noch nicht den archivbasierten Updater. Bitte eine neuere Version mit dieser Funktion veröffentlichen.');
            }
            $releaseVersion = GitVersionChecker::normalize((string) file_get_contents($workDir.'/release/VERSION'));
            if ($releaseVersion === null || version_compare($releaseVersion, $normalized, '>')) {
                throw new \RuntimeException('Die Versionsdatei im Release-Archiv ist ungültig oder neuer als der Release-Tag.');
            }
            $php = $this->resolvePhpBinary();
            if ($php === null) {
                throw new \RuntimeException('Die PHP-CLI ist nicht verfügbar. Bitte den ausführbaren CLI-Interpreter in DICOMA_PHP_PATH konfigurieren; PHP-FPM und PHP-CGI sind nicht geeignet.');
            }
            $composer = $this->resolveComposerCommand($php);
            if ($composer === null) {
                throw new \RuntimeException('Composer ist nicht verfügbar. Installieren Sie Composer oder legen Sie composer.phar im Projektverzeichnis ab.');
            }
            $composerVersion = $this->run([...$composer, '--version', '--no-ansi'], 'Composer prüfen');
            if (!preg_match('/^Composer version \S+/m', $composerVersion)) {
                throw new \RuntimeException('Composer prüfen fehlgeschlagen: Der konfigurierte oder gefundene Befehl meldet keine gültige Composer-Version. Bitte DICOMA_COMPOSER_PATH prüfen.');
            }
            $this->run([$php, 'bin/console', 'about'], 'PHP-CLI prüfen');
            $this->validateDestinations($paths);
            $backupResult = $this->backup->create();
            $filesystem->dumpFile($marker, basename($backupResult['path'])."\n");
            $this->installFiles($workDir.'/release', $paths);

            $steps = [
                [[...$composer, 'install', '--no-dev', '--no-interaction', '--no-progress', '--prefer-dist', '--optimize-autoloader'], 'Abhängigkeiten installieren', 900],
                [[$php, 'bin/console', 'doctrine:migrations:migrate', '--no-interaction'], 'Datenbank aktualisieren', 600],
                [[$php, 'bin/console', 'app:installation:features', '--apply'], 'Kernfunktionen ergänzen', 300],
                [[$php, 'bin/console', 'cache:clear', '--env=prod', '--no-debug'], 'Produktionscache erneuern', 300],
                [[$php, 'bin/console', 'lint:container', '--env=prod', '--no-debug'], 'Dienstcontainer prüfen', 300],
            ];
            foreach ($steps as [$command, $label, $timeout]) {
                $this->run($command, $label, $timeout);
            }
            $filesystem->dumpFile($this->projectDir.'/VERSION', $normalized."\n");
            $filesystem->remove($marker);

            return ['backup' => $backupResult['path'], 'backupSize' => $backupResult['size'], 'version' => $normalized];
        } catch (\Throwable $exception) {
            if ($backupResult !== null) {
                throw new \RuntimeException(
                    sprintf('Update nicht vollständig installiert. Sicherheits-Backup: %s. %s', basename($backupResult['path']), $exception->getMessage()),
                    0,
                    $exception,
                );
            }
            throw $exception;
        } finally {
            $filesystem->remove($workDir);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function resolvePhpBinary(): ?string
    {
        $configured = trim($this->phpPath);
        if ($configured !== '') {
            $configured = str_starts_with($configured, '/') ? $configured : $this->projectDir.'/'.$configured;
            if (!$this->isPathAllowed($configured)) {
                throw new \RuntimeException('Der in DICOMA_PHP_PATH konfigurierte PHP-Pfad liegt außerhalb der von open_basedir erlaubten Pfade: '.$configured);
            }
            if ($this->isPhpCliBinary($configured)) {
                return $configured;
            }
            throw new \RuntimeException('Der in DICOMA_PHP_PATH konfigurierte PHP-Pfad ist kein ausführbarer PHP-CLI-Interpreter. PHP-FPM und PHP-CGI sind nicht geeignet: '.$configured);
        }

        $version = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
        $compactVersion = PHP_MAJOR_VERSION.PHP_MINOR_VERSION;
        $candidates = [PHP_BINARY, PHP_BINDIR.'/php'];
        foreach ($this->pathDirectories() as $directory) {
            $candidates[] = $directory.'/php'.$version;
            $candidates[] = $directory.'/php';
        }
        foreach ([
            '/usr/bin/php'.$version,
            '/usr/bin/php',
            '/usr/local/bin/php',
            '/opt/alt/php'.$compactVersion.'/usr/bin/php',
            '/opt/cpanel/ea-php'.$compactVersion.'/root/usr/bin/php',
            '/opt/cpanel/ea-php/bin/php',
            '/opt/plesk/php/'.$version.'/bin/php',
        ] as $candidate) {
            $candidates[] = $candidate;
        }

        foreach (array_unique($candidates) as $candidate) {
            if (is_string($candidate) && $candidate !== '' && $this->isPathAllowed($candidate) && $this->isPhpCliBinary($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private function isPhpCliBinary(string $candidate): bool
    {
        if (!is_file($candidate) || !is_executable($candidate)) {
            return false;
        }
        $process = new Process([$candidate, '-r', 'echo "DICOMA_PHP_SAPI:", PHP_SAPI;'], $this->projectDir);
        $process->setTimeout(10);
        $process->run();
        return $process->isSuccessful() && trim($process->getOutput()) === 'DICOMA_PHP_SAPI:cli';
    }

    /** @return list<string>|null */
    private function resolveComposerCommand(string $php): ?array
    {
        $configured = trim($this->composerPath);
        if ($configured !== '') {
            $configured = str_starts_with($configured, '/') ? $configured : $this->projectDir.'/'.$configured;
            if (!$this->isPathAllowed($configured)) {
                throw new \RuntimeException('Der in DICOMA_COMPOSER_PATH konfigurierte Composer-Pfad liegt außerhalb der von open_basedir erlaubten Pfade: '.$configured);
            }
            if (!is_file($configured) || !is_readable($configured)) {
                throw new \RuntimeException('Der in DICOMA_COMPOSER_PATH konfigurierte Composer ist nicht lesbar: '.$configured);
            }
            return $this->composerCommandForPath($php, $configured);
        }

        $candidates = [
            $this->projectDir.'/composer.phar',
            $this->projectDir.'/composer',
            PHP_BINDIR.'/composer',
            PHP_BINDIR.'/composer.phar',
        ];
        foreach ($this->pathDirectories() as $directory) {
            $candidates[] = $directory.'/composer';
        }
        foreach ([
            '/usr/local/bin/composer',
            '/usr/bin/composer',
            '/opt/cpanel/composer/bin/composer',
        ] as $candidate) {
            $candidates[] = $candidate;
        }

        foreach (array_unique($candidates) as $candidate) {
            if (!is_string($candidate) || $candidate === '' || !$this->isPathAllowed($candidate)
                || !is_file($candidate) || !is_readable($candidate)) {
                continue;
            }
            $command = $this->composerCommandForPath($php, $candidate);
            if ($command !== null) {
                return $command;
            }
        }
        return null;
    }

    /** @return list<string>|null */
    private function composerCommandForPath(string $php, string $path): ?array
    {
        $header = file_get_contents($path, false, null, 0, 256);
        if (!is_string($header)) {
            return null;
        }
        if (str_starts_with($header, '#!') && !str_contains(strtolower($header), 'php')) {
            return is_executable($path) ? [$path] : null;
        }
        if (str_ends_with($path, '.phar') || str_starts_with(ltrim($header), '<?php') || str_starts_with($header, '#!/')) {
            return [$php, $path];
        }
        return is_executable($path) ? [$path] : null;
    }

    /** @return list<string> */
    private function pathDirectories(): array
    {
        $path = (string) getenv('PATH');
        if ($path === '') {
            return [];
        }
        return array_values(array_filter(explode(PATH_SEPARATOR, $path), static fn (string $directory): bool => $directory !== ''));
    }

    private function isPathAllowed(string $path): bool
    {
        $openBasedir = (string) ini_get('open_basedir');
        if ($openBasedir === '') {
            return true;
        }

        $normalizedPath = rtrim(str_replace('\\', '/', $path), '/');
        foreach (explode(PATH_SEPARATOR, $openBasedir) as $allowedPath) {
            $normalizedAllowedPath = rtrim(str_replace('\\', '/', $allowedPath), '/');
            if ($normalizedAllowedPath === '' || ($normalizedPath !== $normalizedAllowedPath
                && !str_starts_with($normalizedPath, $normalizedAllowedPath.'/'))) {
                continue;
            }
            return true;
        }

        return false;
    }

    /** @param list<string> $paths */
    private function validateDestinations(array $paths): void
    {
        if (is_link($this->projectDir.'/VERSION')) {
            throw new \RuntimeException('Die Versionsdatei darf kein symbolischer Link sein.');
        }
        foreach ($paths as $path) {
            if ($this->isProtected($path)) { continue; }
            $current = $this->projectDir;
            foreach (explode('/', $path) as $part) {
                $current .= '/'.$part;
                if (is_link($current)) {
                    throw new \RuntimeException('Ein Update-Ziel enthält einen symbolischen Link: '.$path);
                }
            }
        }
    }

    /** @param list<string> $paths */
    private function installFiles(string $stage, array $paths): void
    {
        $filesystem = new Filesystem();
        foreach ($paths as $path) {
            if ($this->isProtected($path)) { continue; }
            $target = $this->projectDir.'/'.$path;
            $filesystem->mkdir(dirname($target));
            $source = fopen($stage.'/'.$path, 'rb');
            if ($source === false) {
                throw new \RuntimeException('Release-Datei konnte nicht gelesen werden: '.$path);
            }
            try {
                $filesystem->dumpFile($target, $source);
                $filesystem->chmod($target, fileperms($stage.'/'.$path) & 0777);
            } finally {
                fclose($source);
            }
        }
    }

    private function isProtected(string $path): bool
    {
        if ($path === 'VERSION' || $path === '.env.local.php'
            || str_starts_with($path, '.env.') && (str_ends_with($path, '.local') || file_exists($this->projectDir.'/'.$path))
            || $path === 'config/secrets/prod/prod.decrypt.private.php') {
            return true;
        }
        if ($path === '.env' && file_exists($this->projectDir.'/.env')) {
            return true;
        }
        foreach (['.git', '.ddev', 'files', 'var', 'vendor', 'public/uploads', 'public/images/kurse'] as $directory) {
            if ($path === $directory || str_starts_with($path, $directory.'/')) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $command */
    private function run(array $command, string $label, int $timeout = 120): string
    {
        $process = new Process($command, $this->projectDir, ['APP_ENV' => 'prod', 'APP_DEBUG' => '0']);
        $process->setTimeout($timeout);
        $process->run();
        if (!$process->isSuccessful()) {
            $error = trim($process->getErrorOutput());
            if ($error === '') { $error = trim($process->getOutput()); }
            throw new \RuntimeException($label.' fehlgeschlagen'.($error !== '' ? ': '.mb_substr($error, -1000) : '.'));
        }
        return $process->getOutput();
    }
}
