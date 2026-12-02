# CMS- und Veranstaltungsvereinheitlichung

## Ergebnis

Die Anwendung verwendet ab diesem Stand genau einen Erstellungsweg für neue
öffentliche Veranstaltungen:

- Kurse, Turniere, Vereinsveranstaltungen, Tauchgänge, Ausfahrten und sonstige
  Ereignisse werden als `ClubEvent` angelegt und verwaltet.
- Anmeldungen, Warteliste, Zahlungen, Dokumente, Storno und Erinnerungen bleiben
  Teil dieses einen Workflows.
- Ein `ClubEvent` kann optional genau einen Kurs oder ein Turnier als Fachmodul
  referenzieren. Dessen bestehende Ausbildung-/Turnierlogik wird nicht
  dupliziert.
- Vorhandene `WebsitePublication(kind=event)` bleiben ausschließlich als
  Legacy-Bestand les-, bearbeit- und löschbar. Über die Redaktion können keine neuen
  solchen Doppel-Ereignisse angelegt werden.

## CMS-Struktur

- Impressum und Datenschutzerklärung sind dauerhaft über `/impressum` und
  `/datenschutz` erreichbar und über „Rechtsseiten“ in EasyAdmin bearbeitbar.
  Sie sind nicht lösch- oder deaktivierbar. Fehlende Texte werden deutlich
  angezeigt; der Verein muss sie selbst eintragen und rechtlich prüfen.
  Die Migration legt für bestehende Vereine leere Einträge an; für später
  angelegte Vereine können fehlende Einträge im CRUD erstellt werden.
  Ein Rückrollen der Migration löscht diese Texte. Die Migration wurde mit
  synthetischen Daten in einer isolierten MariaDB vorwärts, rückwärts und
  erneut vorwärts geprüft.
- `WebsitePublication(kind=page)` bildet Seiten und Unterseiten.
- Website-Seiten und Artikel/Neuigkeiten werden in getrennten EasyAdmin-CRUDs
  verwaltet. Die bestehenden Redaktionsformulare, Rechte- und Versionsprüfungen
  sowie Alt-URLs bleiben erhalten.
- Eine Seite hat Sortierreihenfolge, Menüsichtbarkeit und optionale Sparte.
- Hauptseiten und erste Unterseiten erscheinen im öffentlichen Menü als
  Dropdown.
- Artikel können einer Seite zugeordnet werden.
- Ist beim Artikel keine eigene Sparte gesetzt, erbt er die Sparte der Seite.
- Eine eigene Artikelsparte überschreibt die Vererbung.
- Jede Seite zeigt ihre sichtbaren Unterseiten und zugeordneten Artikel.
- Nur veröffentlichte, fällige und einer aktiven Sparte zugeordnete Inhalte
  erscheinen öffentlich.
- Berechtigte können Seiten, Artikel und Altankündigungen nach Bestätigung
  löschen. Die Löschung ist gesperrt, solange Unterseiten, Artikel oder die
  Website-Anzeigeeinstellungen auf eine Seite verweisen. Die Abhängigkeiten
  müssen vorher entfernt werden; beim Löschen einer Seite wird das öffentliche
  Seitenmenü invalidiert.
- Buchbare Veranstaltungen können nach Bestätigung gelöscht werden, sofern
  keine Anmeldungen, Zahlungen, Dokumente oder Serientermine davon abhängen.
  Andernfalls bleibt die Veranstaltung erhalten und die Sperrgründe werden
  angezeigt. Eine Absage bleibt ein separater Vorgang.
- Löschaktionen prüfen Vereinszuordnung, Berechtigung und CSRF-Token erneut;
  redaktionelle Inhalte prüfen zusätzlich ihre Version. Rechtsseiten bleiben
  dauerhaft erhalten und sind von der Löschfunktion ausgenommen.

## Erweiterung zum vollständigen CMS: Zwischenstand

Die Rechtsseiten, Vereinsseiten-Zuordnung, Redaktions-CRUDs und die
Portal-Freigabe für interne Nachrichten sind Teile der Erweiterung, nicht deren
Abschluss. Die Nachrichtenfreigabe verbirgt Links und sperrt direkte Aufrufe;
bestehende Fachberechtigungen gelten zusätzlich.
Ein umfassender Freigabekatalog für öffentliche und angemeldete Bereiche,
die konfigurierbare Navigation sowie die vollständige Prüfung und Sperre
direkter Aufrufe und Aktionen fehlen weiterhin. Bisherige Freigaben bleiben
davon unverändert. Rechtstexte sind nicht vorhanden und müssen vom Verein
eingetragen und geprüft werden; die Platzhalter stellen keine Rechtsberatung
oder rechtliche Abnahme dar.

Der Website-Einstellungstest und gezielte Rollen- und Freigabeprüfungen
bestanden isoliert. Die Löschwege und Redaktions-CRUDs wurden mit synthetischen
SQLite-Daten geprüft. Der zuletzt gelesene Migrationsstatus der laufenden
Umgebung meldet keine ausstehenden Migrationen; in diesem Arbeitsschritt wurde
keine Migration ausgeführt. Der Schema-Abgleich und die vollständige
Freigabeprüfung bleiben gesondert abzuschließen.

## EasyAdmin-UX

- Redaktionsformular: einklappbare Bereiche für Grunddaten/Hierarchie und
  Sparte/Medien/Veröffentlichung.
- Veranstaltungsformular: einklappbare Bereiche für Inhalt, Termin,
  Wiederholung, Fachmodul/Anmeldung/Preise und Bild.
- Responsive Spalten, gemeinsame Formularstile, Feldfehler und Aktionen.
- Bestehende Kurs-CRUD-Formulare behalten ihre vorhandenen Fieldsets und
  Spalten.

## Fehler `Member id(1) was not found`

Die Kursliste dereferenzierte den `leadInstructor`-Proxy in EasyAdmin. Bei
inkonsistenten oder verwaisten Testdaten führte das zu HTTP 500.

Korrektur:

- Der Index verwendet eine LEFT-JOIN-hydrierte Instructor-Zuordnung.
- `leadInstructor` bleibt in Formularen eine normale Association.
- In der Indexansicht wird nur ein skalarer Name gerendert.
- `app:courses:check-references` meldet verwaiste Kursreferenzen lesend.
- Der Prüfbefehl ändert keine Daten.

Die lokale Datenbank meldet aktuell null verwaiste Ausbilderreferenzen. Auf
`fakt.diversworld.eu` muss die Korrektur zuerst deployed und danach der
Prüfbefehl ausgeführt werden. Falls dort weiterhin verwaiste IDs gemeldet
werden, sind diese anhand der betroffenen Kurs-IDs fachlich zu klären und
nicht pauschal zu löschen.

## Migration

`Version20261119130000` ergänzt:

- Seiteneltern, Sortierung und Menüsichtbarkeit;
- optionale Anmeldefreigabe;
- optionale Kurs-/Turnierverknüpfung einer Veranstaltung.

Die Migration wurde auf isolierter MariaDB vorwärts, rückwärts und erneut
vorwärts geprüft.

## Tests

- CMS-Hierarchie und Spartenerbung: bestanden.
- Kursliste mit künstlicher verwaister Member-ID: 200 und Anzeige erhalten.
- Konsistenzbefehl: verwaiste ID gemeldet, Daten unverändert.
- CMS-Seiten- und Artikelformulare: bestehende Workflows bestanden.
- Zentrale Veranstaltungs- und vorhandene Buchungssuite:
  19 Tests, 183 Assertions bestanden.
- Zusammenfassung CMS/Event/Orphan: 21 Tests, 195 Assertions bestanden.

Vor einem Testsystem-Deployment sind Datenbankbackup und Restore-Nachweis
erneut erforderlich. Productivdaten werden nicht automatisch repariert.
