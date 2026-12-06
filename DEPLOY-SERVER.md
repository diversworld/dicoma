# Server-Deployment-Checkliste

## Vor dem Kopieren

- [ ] Backup des Symfony-Projektverzeichnisses
- [ ] MySQL-Dump und konsistenter Dateisnapshot für private Dokumente
- [ ] Wiederherstellbarkeit des Backups geprüft
- [ ] PHP-, Symfony-, Doctrine- und MySQL/MariaDB-Version dokumentiert
- [ ] `.env.local` und produktive Secrets nicht in den Patch übernommen
- [ ] `DICOMA_MEMBERSHIP_BANK_KEY`, `MAILER_DSN`, `MEMBERSHIP_MAIL_FROM`,
      Datenbankzugang und Speicherpfade geprüft
- [ ] `DICOMA_CLAMAV_COMMAND` zeigt auf einen ausführbaren ClamAV-Scanner;
      Signaturen sind aktuell und EICAR-/Sauberdatei-Prüfung bestanden
- [ ] `php bin/console app:release-check --fail-on-blocked` ist grün oder alle
      verbleibenden externen Nachweise wurden dokumentiert
- [ ] `DICOMA_CLAMAV_COMMAND` zeigt auf einen ausführbaren ClamAV-Client;
      EICAR-Testupload wird vor Freigabe abgewiesen
- [ ] Bankprofil für pain.008.001.02 einschließlich BIC-/IBAN-Regeln mit einem
      Testupload durch die Zielbank bestätigt und im Freigabenachweis eingetragen
- [ ] Steuerberater hat die 49 internen SKR42-Unterkonten freigegeben
- [ ] Aufbewahrungsfristen fachlich/rechtlich bestätigt
- [ ] Manuelle WCAG-2.2-AA-Prüfung gemäß `docs/implementation/wcag-22-aa.md`
      mit Bericht dokumentiert

## Deployment

1. Wartungsmodus aktivieren und Dateischreibzugriffe begrenzen.
2. Datenbank- und Dateibackup konsistent erstellen.
3. Anwendungscode bereitstellen.
4. Migrationen prüfen und ausführen:

```sh
php bin/console doctrine:migrations:migrate --dry-run --no-interaction
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console doctrine:schema:validate
```

5. Produktionscache neu bauen und Services prüfen:

```sh
APP_ENV=prod APP_DEBUG=0 php bin/console cache:clear
APP_ENV=prod APP_DEBUG=0 php bin/console lint:container
APP_ENV=prod APP_DEBUG=0 php bin/console lint:twig templates
APP_ENV=prod APP_DEBUG=0 php bin/console app:release-check --fail-on-blocked
```

In DDEV entsprechend `ddev exec php ...` verwenden.

## Abnahme

- [ ] Website, Login und Mitgliederbereich
- [ ] Vorstandssicht, Sitzungen, Aufgaben und Dokumentdownload
- [ ] Finanzen, Jahreslauf, Mahnung und Zahlungsverbuchung
- [ ] SEPA-Entwurf, Vier-Augen-Freigabe und pain.008-Export
- [ ] Datenschutz-Dry-Run ohne gespeicherte oder freigegebene Richtlinie
- [ ] ZIP-Jahresbericht, Vorstands-Digest und Mitglieder-CSV-Dry-Run geprüft
- [ ] Private Dokumente bleiben außerhalb des öffentlichen Webroots
- [ ] Fokussierte Integrationssuite und Mapping-Validierung erfolgreich

Die Style-Tests können aktuelle, fachlich unabhängige Baselinefehler enthalten.
Neue Fehler müssen trotzdem vor Produktivsetzung bewertet und behoben werden.

## Periodische Jobs

- Täglich, z. B. 05:30: `php bin/console app:membership:daily --send`
- Täglich, z. B. 06:00: `php bin/console app:board:task-reminders`
- Täglich, z. B. 06:15: `php bin/console app:membership:queue-dunning`
- wöchentlich, z. B. Montag 07:00:
  `php bin/console app:board:digest --days=14 --confirm`
- Monatlich nach fachlicher Freigabe:
  `php bin/console app:membership:monthly-billing --period=YYYY-MM --due=YYYY-MM-DD --confirm`
- Datenschutzbereinigung nur nach Fachfreigabe und zunächst als Dry-Run:
  `php bin/console app:privacy:retention`
- Täglich: `php bin/console app:recycle-bin:purge --apply`. Ohne `--apply`
  werden abgelaufene Einträge nur gezählt. Derzeit werden nur Website-Inhalte,
  unabhängige Veranstaltungen, Mediendateien, leere Medienordner und Funktionen
  ohne Inhaber sowie Ausrüstungsgegenstände ohne abhängige Datensätze erfasst; andere Löschungen
  sowie technische und Datenschutzlöschungen sind nicht im Papierkorb.
  Einträge sind 30 Tage wiederherstellbar und werden erst durch diesen Job
  dauerhaft gelöscht. Datenbank und private Mediendateien konsistent sichern;
  Fehler bei der Bereinigung überwachen und vor erneutem Start beheben.
  Für Cron ausdrücklich den PHP-CLI-Binary und das Projektverzeichnis verwenden,
  nicht PHP-FPM; Version und Umgebung wie für die Anwendung wählen. Vor
  Aktivierung Dry-Run und Exitcode prüfen. Auf mehreren Knoten den Job exklusiv
  ausführen. Wiederhergestellte Ordner und Funktionen erhalten ihre gespeicherten
  Ordnerberechtigungen zurück; diese anschließend fachlich prüfen. Fehlende
  Referenzen, Konflikte oder spätere Schemaänderungen können die Wiederherstellung
  blockieren und erfordern gegebenenfalls eine geprüfte Snapshot-Migration.
  Bei Stapellöschung von Ausrüstung können vor einer gesperrten Position bereits
  andere Gegenstände in den Papierkorb verschoben worden sein.
  Für Datenschutzfälle können Superadmins gespeicherte Inhalte und Mediendateien
  prüfen und Papierkorbeinträge vorzeitig endgültig löschen. Eine automatische
  Zuordnung zu Betroffenen besteht nicht: Weitere Einträge, aktive Referenzen,
  Dateikopien, Sicherungen und gegebenenfalls Aufbewahrungspflichten sind im
  Datenschutzverfahren separat zu prüfen. Wird eine Datei durch einen weiteren
  Papierkorbeintrag benötigt, bleibt sie nach Löschung des ersten Eintrags bestehen;
  aktive Dateireferenzen blockieren die physische Löschung.

  Der echte Lauf verwendet den Symfony-Lock und protokolliert seinen Status in
  der Datenbank. `php bin/console app:recycle-bin:purge --check` liefert bei
  fehlendem, fehlgeschlagenem oder über 48 Stunden altem Erfolg Exitcode 1;
  ein laufender Job gilt höchstens eine Stunde als aktuell. Für die zusätzliche
  E-Mail-Alarmierung `--check --notify` verwenden und zentral `DICOMA_ADMIN_EMAIL`,
  `CONTACT_MAIL_FROM` und einen funktionsfähigen Mailtransport konfigurieren.
  Jede fehlgeschlagene Prüfung versendet erneut eine Warnung; fehlende oder
  ungültige Adressen und Versandfehler führen ebenfalls zu einem Fehler.
  Den Prüfaufruf unabhängig vom Bereinigungsjob planen und seinen Exitcode
  zusätzlich extern überwachen: Bei Ausfall des Schedulers, des Servers oder
  des Mailtransports kann die Anwendung selbst keinen zuverlässigen Alarm
  versenden. Bei mehreren Knoten muss der konfigurierte `LOCK_DSN` eine
  gemeinsame Sperre bereitstellen oder genau ein Knoten den Job ausführen.
  Die Migration für den Laufstatus muss vor der Aktivierung eingespielt sein.
  Für die lokale DDEV-Entwicklung können die Daemons in der nicht versionierten
  Datei `.ddev/config.recycle-bin.yaml` eingerichtet werden:

  ```yaml
  web_extra_daemons:
      - name: recycle-bin-purge
        command: bash /var/www/html/scripts/ddev-recycle-bin-job.sh purge
        directory: /var/www/html
      - name: recycle-bin-monitor
        command: bash /var/www/html/scripts/ddev-recycle-bin-job.sh check
        directory: /var/www/html
  ```

  Nach `ddev restart` laufen sie täglich bzw. stündlich, solange DDEV läuft;
  beim Neustart wird der Bereinigungslauf erneut gestartet. Ergebnisse stehen
  im Webcontainer-Log. DDEV ist kein Ersatz für die unabhängige Überwachung
  einer Produktivinstallation.

Jobs mit Output und Exitcode überwachen. Keine Bank-, E-Mail- oder
Verschlüsselungssecrets in Logs aufnehmen. Bei mehreren Ausführungsknoten die
bereits vorhandenen Lock-Mechanismen bzw. externes `flock` nutzen.

## Rollback

1. Anwendung stoppen bzw. Wartungsmodus aktivieren.
2. Datenbank- und Dateirestore aus dem konsistenten Vor-Deployment-Backup.
3. Vorherigen Application-Stand bereitstellen.
4. Produktionscache neu bauen.
5. Keine destruktiven Down-Migrationen ungeprüft produktiv ausführen;
   irreversible Migrationen gemäß ihrer Fehlermeldung separat behandeln.
