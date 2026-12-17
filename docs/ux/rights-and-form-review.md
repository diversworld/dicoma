# Rechte- und UX-Prüfung Verwaltung

Stand: 26.11.2026

## Vereinsfunktionen und Aufnahme

Vereinsfunktionen dienen als Rollen. Eine Person kann beispielsweise sowohl
Vorstand als auch Kassenwart sein; die Berechtigungen gültiger Zuordnungen
ergänzen sich. Die Bearbeitung zeigt die Modulrechte nach Bereich und Tätigkeit
in einer Matrix. Technische Kompatibilitätsrollen können weiterhin unabhängig
von den angehakten Modulrechten Zugriffe gewähren; die Oberfläche weist darauf
hin und zeigt die direkt aus dieser Funktion resultierenden Modulzugriffe.
Einzelne ältere Zugriffswege prüfen weiterhin technische Rollen. Eine nicht
angehakte Berechtigung ist daher kein ausdrückliches Verbot.

Für Dateien direkt im Hauptordner sind neben den allgemeinen Dateirechten die
geschützten Modulrechte „Dateiverwaltung: Hauptordner“ erforderlich. Diese
kann nur die Superadministration vergeben; die bisherige technische
Administratorrolle gewährt sie während des Übergangs weiterhin implizit.
Hochladen benötigt für beide Bereiche „Erstellen“; das Anlegen eines Ordners
benötigt „Erstellen“ für Dateien und „Bearbeiten“ für den Hauptordner.
Ordnerrechte für die erste Ordnerebene und ihre Unterordner werden separat
bearbeitet. Das Verschieben von Ordnern prüft weiterhin eine technische
Administratorrolle und ist noch nicht auf Funktionsrechte umgestellt.

Für den Aufnahmevorgang sind Mitglieder-Leserecht zum Einsehen,
Mitglieder-Bearbeitungsrecht und die konfigurierte Freigabegruppe zur
Entscheidung erforderlich. Bei der Freigabegruppe „Mitgliederverwaltung“
dürfen auch Vorstandsmitglieder bestätigen; das konfigurierte Quorum zählt
unterschiedliche Personen. Der Kassenwart muss dazu ebenfalls der Funktion
„Vorstand“ zugeordnet sein. Die Prüfung gilt serverseitig auch für Ablehnungen.

Alternativ kann die Freigabe über Funktionen erfolgen. Dazu muss das
Funktionsmodell aktiviert sein und eine gültige Funktion das geschützte Recht
„Aufnahmeanträge entscheiden: Bearbeiten“ besitzen; die bisherigen
Mitglieder-Modulrechte bleiben zusätzlich erforderlich. Nur die
Superadministration kann das Freigaberecht vergeben. Die bisherige
Freigabegruppe bleibt bis zu ihrer ausdrücklichen Übernahme wirksam.
Nach der Übernahme kann sie im Formular nicht auf eine technische Rolle
zurückgestellt werden. Bestätigen und Ablehnen dürfen nur aktive, nicht
archivierte Mitglieder desselben Vereins; das gilt auch für die
Superadministration.

Unter „Mitgliedschaftsregeln“ legt „Anzahl erforderlicher Bestätigungen“ das
Quorum zwischen 1 und 10 fest. Jedes berechtigte Mitglied zählt einmal.
Die letzte erforderliche Bestätigung startet Aufnahme und konfiguriertes
Onboarding. Mitglieder mit dem Bearbeitungsrecht für Mitgliedschaft können
die Anzahl auch ohne technische Rolle ändern; ohne Finanz-Bearbeitungsrecht
erhalten sie dabei grundsätzlich keinen Zugriff auf die übrigen Vereins- und
Finanzeinstellungen. Bestehende Vorstandsrechte bleiben in der Übergangszeit
erhalten. Wird das Quorum gesenkt, werden offene Anträge mit ausreichenden
Bestätigungen sofort aufgenommen. Können Identität oder Onboarding für einen
dieser Anträge nicht geklärt werden, wird die gesamte Änderung einschließlich
aller dabei begonnenen Aufnahmen zurückgerollt.

## Festgestellter Rechtefehler

Die direkte `ROLE_TREASURER` erhielt über `ModuleAccess` Lesen und Schreiben für
`finance` sowie `accounting`. Der EasyAdmin-Menüpunkt „Mitgliedsfinanzen“ wurde
jedoch nur bei aktiviertem Funktionsmodell berechnet. Dadurch konnten berechtigte
Kassenwarte die Route aufrufen, sahen sie aber nicht in der Navigation.

## Korrektur

Die Menüanzeige und Controllerberechtigung verwenden jetzt dieselben Modulprüfungen:

- `finance:read`: Mitgliedsfinanzen
- `accounting:read`: Buchhaltung & Jahresabschluss
- `finance:edit`: Beitragsarten & Regeln

Die Kassenwart-, Vorstand-, Administrator- und Funktionsrollenpfade bleiben
getrennt. Zusätzliche Berechtigungen werden nicht durch die Menüänderung
gewährt. Kassenwart, Schriftführung und Vorstand werden nach direkter
Authentifizierung ins administrative Dashboard geleitet.

Die früheren Kassenwart-, Schriftführer- und Vorstand-Sonderzweige wurden
entfernt. Dadurch werden zusätzliche Modulrechte einer Vereinsfunktion nicht mehr
nach dem ersten passenden Rollenlabel abgeschnitten.

Regressionstests:
- `Phase10FinanceAccessHttpTest::testDirectTreasurerRoleShowsAllEntitledMenuEntriesWithoutFunctionModel`
- `Phase10FinanceAccessHttpTest::testFunctionMenusFollowEveryEffectiveModulePermissionForTreasurerBoardSecretaryAndPress`

## UX-Maßnahmen

Das Standard-EasyAdmin-Design bleibt unverändert. Änderungen erfolgen nur lokal
über vorhandene EasyAdmin-/Bootstrap-Klassen in Nicht-CRUD-Seiten:

- semantische Karten und bestehende Card-Header
- responsive Zeilen/Spalten und Tabellencontainer
- bestehende `form-control`, `form-select`, `form-label` und `form-text`
- Standard-Buttonvarianten und EasyAdmin-Farben

Geprüfte Nicht-EasyAdmin-Formulare:

- Mitgliedsfinanzen und SEPA
- Buchhaltung und Jahresabschluss
- Mitglieder- und SEPA-Aktionen
- Beitragsarten und Vereinsregeln
- Kommunikation
- Audit und Datenschutz
- Sitzungsbeschlüsse und Dokumentupload

## UX-Prinzipien

- Pflichtangaben und primäre Aktion bleiben im sichtbaren Bereich.
- Seltene oder irreversible Vorgänge stehen in beschrifteten Details bzw. eigenen Karten.
- Finanzbeträge, Status und Warnungen sind nicht ausschließlich farbcodiert.
- Formulardaten bleiben nach Validierungsfehlern erhalten.
- Dateien, Freigaben und irreversible Finanzaktionen besitzen erläuternden Hilfetext.
- mobile Tabellen bleiben horizontal scrollbar statt Inhalte zu beschneiden.

## Verifikation

Automatisierte Prüfung umfasst Rollen-/Routenzugriff, Kassenwart-Menü,
Loginziel, Formularsyntax, Container und den Accessibility-Smoke-Test.
Manuelle WCAG-Expertenfreigabe sowie reale Vorstands-/Kassenwart-Abnahme bleiben
separate produktive Nachweise.

## Redaktion und Veranstaltungen

Seiten, Artikel und operative Veranstaltungen besitzen getrennte Einstiege:

- „Artikel & Neuigkeiten“
- „Website-Seiten“
- „Veranstaltungen & Buchungen“

Das Seitenformular enthält Hierarchie, Menüreihenfolge und Sichtbarkeit. Das
Artikelformular enthält nur Artikelinhalt und optionale Seitenzuordnung.
Veranstaltungsdaten werden ausschließlich im Veranstaltungsformular gepflegt.

Die Übersicht „Veranstaltungen & Buchungen“ lädt sowohl operative `ClubEvent`-
Datensätze als auch bestehende redaktionelle Altveranstaltungen. Dadurch fehlt
keine Veranstaltung mehr je nach verwendeter Einstiegsseite. Altveranstaltungen
werden klar als solche gekennzeichnet und verlinken auf ihr separates
Legacy-Formular; neue buchbare Veranstaltungen entstehen nur im operativen
Veranstaltungsworkflow.
