# Installation und Funktionsprüfung

## Voraussetzungen

- PHP mit `pdo_mysql` oder `pdo_pgsql`, `ctype`, `intl`, `mbstring`, `xml` und `zip`
- Schreibrechte für `var/` sowie `.env.local`
- Eine vorhandene leere Datenbank bzw. Rechte zum Anlegen dieser Datenbank
- Ein Datenbankbenutzer mit Rechten zum Erstellen/Ändern von Tabellen innerhalb dieser vorhandenen Datenbank; das globale Recht zum Anlegen neuer Datenbanken ist nicht erforderlich
- Ausreichender Prozess-Timeout zum Ausführen der Doctrine-Migrationen

## Erstinstallation

1. Setzen Sie für den Webprozess einmalig `DICOMA_INSTALL_ENABLED=1`.
2. Rufen Sie `/install` auf.
3. Hinterlegen Sie die Datenbankverbindung. Die Verbindung und ein neu erzeugtes `APP_SECRET` werden mit Modus `0600` in `.env.local` geschrieben.
4. Fortfahren zu `/install/setup`.
5. Verein, Superadministrator und Mitgliedskonto erfassen.
6. Die Anwendung prüft die Verbindung zur bereits vorhandenen Datenbank, führt alle Doctrine-Migrationen aus und installiert idempotent:
   - Vereinsfunktionen und Modulrechte
   - SKR42-Konten sowie Kassenkonten
   - Mitgliedschafts- und Mahnrichtlinien
   - Datenschutz- und Aufbewahrungsrichtlinien
   - Website-Anzeigeeinstellungen
7. Nach der erfolgreichen Datenanlage werden automatisch `SITE_THEME`, `PUBLIC_SITE_CLUB_ID`, die Absenderadressen, `DICOMA_SINGLE_CLUB_MODE`, `CLUB_FUNCTION_MEMBERSHIP_ENABLED`, der Base64-Schlüssel `DICOMA_MEMBERSHIP_BANK_KEY` sowie die Abschlusswerte `DICOMA_INSTALL_ENABLED=1` und `DICOMA_INSTALL_COMPLETED=1` in `.env.local` geschrieben. Ein bereits vorhandener Bankschlüssel bleibt erhalten.
8. Melden Sie sich nach erfolgreicher Installation als Superadministrator an.

`DICOMA_INSTALL_ENABLED` bleibt standardmäßig `1`, damit Deployments die Konfiguration nicht versehentlich wieder aktivieren müssen. Die Kombination aus `DICOMA_INSTALL_COMPLETED=1` und `var/install-completed.marker` sperrt die Erstinstallation zuverlässig. Die öffentliche Route darf deshalb nicht ausschließlich anhand von `DICOMA_INSTALL_ENABLED` beurteilt werden.

Die Datenbank muss vorab durch den Hosting-Provider oder in der Hosting-Verwaltung angelegt sein. DiCoMa führt absichtlich kein `doctrine:database:create` aus, da verwaltete Hosting-Zugänge meist keine Berechtigung zum globalen Anlegen von Datenbanken besitzen. Bei eingeschränkten Rechten führen Sie
`php bin/console doctrine:migrations:migrate` manuell aus, bevor Schritt 5 wiederholt wird. Der Web-Installer selbst führt Migrationen direkt über die Doctrine-Migrations-API aus und startet dafür keinen zusätzlichen PHP- oder PHP-FPM-Prozess.

## Neue Kernfunktionen prüfen

Im Backend steht Superadministratoren unter **Installation & Funktionsprüfung** eine Übersicht aller fehlenden Kernfunktionen zur Verfügung. Die Installation ist idempotent und überschreibt keine vorhandenen individuellen Datensätze.

Dieselbe Seite prüft über die GitHub-Tags des Repositories `DICOMA_UPDATE_REPOSITORY` (Standard: `diversworld/dicoma`), ob eine neuere stabile Version als die installierte `VERSION` vorhanden ist. Das Ergebnis wird sechs Stunden zwischengespeichert; **Jetzt erneut prüfen** verwirft den Cache und fragt GitHub direkt erneut ab. Prüfen Sie installierte Releases ausschließlich anhand eines fachlich veröffentlichten Git-Tags; Pre-Release-Tags werden nicht als stabile Version akzeptiert.

Wenn eine stabile neuere Version verfügbar ist, wird sie in einem extern abgesicherten
Wartungsfenster über die PHP-CLI installiert. Die Weboberfläche bietet nur die
Versionsprüfung an. Vor dem ersten Schreibzugriff auf den Anwendungscode erzeugt
DiCoMa ein nur für den Systembenutzer zugängliches Verzeichnis
`var/backups` und ein
Archiv mit Projektdateien, `.env.local`, privaten Dateien und einem Datenbank-Dump.
Das Archiv ist nur für den Systembenutzer lesbar. Git-Metadaten, Vendor-Dateien,
`public/bundles`, Caches und vorhandene Backup-Archive sind ausgeschlossen.
Bei symbolischen Links außerhalb dieser Bereiche wird das Update abgebrochen;
deren Ziele müssen separat gesichert werden.

Der ausführende Systembenutzer benötigt Schreibrechte für das Projekt, PHP-CLI, Composer, die
PHP-Erweiterungen cURL und ZIP sowie `mysqldump` für MySQL/MariaDB oder `pg_dump`
für PostgreSQL. Auf Shared-Hosting-Systemen kann der genaue Composer-Pfad in
`.env.local` festgelegt werden, zum Beispiel
`DICOMA_COMPOSER_PATH=/opt/cpanel/composer/bin/composer` und
`DICOMA_PHP_PATH=/opt/plesk/php/8.4/bin/php`.
Relative Pfade werden vom Projektverzeichnis aus aufgelöst. Der Composer-Pfad darf
nur auf die Composer-Datei zeigen; PHP-CLI und Composer müssen getrennt konfiguriert
werden. Ohne diese Einstellungen sucht der Updater nach `composer.phar` oder
`composer` und nach einem ausführbaren PHP-CLI-Interpreter in PATH- und bekannten
Systempfaden. Ein Git-Repository ist nicht erforderlich.
Der PHP-Pfad muss auf die PHP-CLI zeigen, nicht auf `php-fpm` oder `php-cgi`.
Bei einer Fehlermeldung zu `DICOMA_PHP_PATH` den CLI-Pfad des Hosters eintragen;
die Prüfung erfolgt vor Backup und Installation. Der Composer-Aufruf muss bei
`--version` eine Composer-Version melden; ein PHP-Interpreter allein ist kein
Composer-Befehl. Für die automatische PHP-Suche werden auch versionsbezogene
CLI-Pfade von cPanel/CloudLinux und Plesk berücksichtigt.
Das Archiv wird über
HTTPS für den bei der Versionsprüfung ermittelten GitHub-Commit heruntergeladen und
vor dem Backup geprüft. SQLite wird konsistent per `VACUUM INTO` gesichert.
Bei parallelen Update-Anfragen gewinnt nur der erste Vorgang.
Das Zielrelease muss den archivbasierten Updater enthalten, damit dieser beim
Update nicht durch einen älteren Git-basierten Updater ersetzt wird.

Webzugriffe am Webserver oder im Hosting-Panel sperren, laufende Anfragen beenden
lassen und Hintergrundjobs sowie andere Datenbank- und Dateischreibzugriffe stoppen.
Eine bloße Bestätigung oder das Unterlassen von Änderungen ersetzt diese Sperre
nicht. Danach im Projektverzeichnis mit der zum Webserver passenden PHP-CLI:

```sh
APP_ENV=prod APP_DEBUG=0 php bin/console app:software:update --maintenance-confirmed
```

Der Befehl überprüft das neueste stabile Release erneut und erstellt das Backup vor
der Installation. Sein Container verwendet für jeden Aufruf einen eigenen Cache,
der durch das Neuerstellen des Produktionscaches nicht gelöscht und beim regulären
Prozessende entfernt wird. Bei einem gewaltsamen Prozessabbruch können Cache-Dateien
unter `var/cache/updater` zurückbleiben; sie werden nicht wiederverwendet.
Die externe Zugriffssperre
bleibt erforderlich: Die Installation ist nicht atomar und der Befehl aktiviert
keinen Wartungsmodus. Bei einem Abbruch nach Beginn der Installation ist das Backup
vor einem erneuten Versuch wiederherzustellen. Vor der Freigabe den Cache, Dienste
und fachliche Abläufe prüfen; siehe [`DEPLOY-SERVER.md`](../DEPLOY-SERVER.md).

Auf einem öffentlich erreichbaren Server muss `APP_DEBUG=0` auch in den
Hosting-Umgebungsvariablen, lokalen Overrides und gegebenenfalls in einer
kompilierten `.env.local.php` gelten. Das Update überschreibt bestehende
`.env`-Dateien nicht; deren Debug-Einstellung muss gegebenenfalls separat
korrigiert werden. Produktions-Caches nur
im Wartungsfenster mit der zur Webanwendung passenden PHP-CLI neu aufbauen.
Andernfalls können laufende Anfragen noch Dateien eines bereits ersetzten
Containers benötigen. Ein Cache-Neuaufbau ersetzt keine Wiederherstellung eines
unvollständigen Updates.

Die Folgemigration `Version20261130231000` gleicht Indexnamen und den
Doctrine-Typkommentar einer Freigabezeit ab, ohne Datensätze zu ändern. Sie prüft
die erwarteten Index- und Spaltendefinitionen vor den DDL-Änderungen und bricht
bei abweichendem Bestand ab; MySQL/MariaDB-DDL ist nicht transaktional. Vor einem
erneuten Versuch muss der konkrete Bestand geprüft werden. Die Migration liest
nur die benötigten Tabellen, um keinen vollständigen Doctrine-Schemavergleich
auszulösen: Ein solcher Vergleich kann ältere JSON-kommentierte Textspalten
auf MySQL 5.7 fälschlich ändern wollen. Die Migration `Version20261205170000`
ergänzt `tank.baz_number` und `tank.manufacturer` optional mit 50 bzw. 255
Zeichen. Bereits vorhandene kompatible Spalten und Werte bleiben erhalten;
ältere Spalten mit 20 bzw. 120 Zeichen werden erweitert. Abweichende Definitionen
führen weiterhin zu einem Abbruch. Zusätzliche historische Tankspalten können
den allgemeinen Schemaabgleich weiterhin als Differenz erscheinen lassen und
dürfen nicht ungeprüft entfernt werden.

Nach dem Backup werden Release-Dateien bereitgestellt, Produktionsabhängigkeiten
installiert, Doctrine-Migrationen sowie der Installationskatalog ausgeführt und der
Produktionscache neu gebaut. Bereits vorhandene `.env`-Dateien, lokale Konfiguration,
`files/`, `var/`, `vendor/` und hochgeladene Dateien unter `public/images/kurse`
und `public/uploads` werden nicht durch Archivdateien ersetzt. Andere individuell
geänderte Programmdateien werden überschrieben; im Release fehlende Dateien werden
nicht automatisch gelöscht. Die Datei `VERSION` wird erst nach Abschluss aktualisiert.
Ein älterer Inhalt der `VERSION` im Release wird durch den geprüften Tag ersetzt.

Ein automatischer Rollback wird absichtlich
nicht durchgeführt, weil eine Datenbankmigration unter Umständen fachliche oder
irreversible Änderungen enthält. Bei einem Folgefehler enthält die Meldung den Namen
des erstellten Backups; die Wiederherstellung erfolgt gemäß
[`DEPLOY-SERVER.md`](../DEPLOY-SERVER.md). Anschließend muss die Sperrdatei
`var/.dicoma-update-failed` manuell entfernt werden, bevor ein erneutes Update
gestartet werden kann.

CLI-Alternative:

```bash
php bin/console app:installation:features
php bin/console app:installation:features --apply
```

Der Prüfmodus beendet sich mit einem Fehlerstatus, wenn Komponenten fehlen. Damit ist er für Deployment-Prüfungen verwendbar. Der öffentliche Erstinstaller bleibt unabhängig von dieser Updateprüfung gesperrt.
