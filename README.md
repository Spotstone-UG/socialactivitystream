# Social Activity Stream – MVP 1.0.5

Eigenständiges HumHub-Modul für **HumHub 1.18.6 und 1.19.6**. Der bestehende persönliche Dashboard-Stream zeigt zusätzlich zugängliche Originalbeiträge, auf die Freund:innen oder Personen, denen man folgt, reagiert haben oder die sie kommentiert haben. Profil- und Space-Streams bleiben unverändert.

## Installation

1. Testinstallation beziehungsweise Backup von HumHub vorbereiten. Dieses Modul wurde mit HumHub 1.18.6 und 1.19.6 getestet. Andere Zwischenversionen wurden nicht separat getestet.
2. ZIP entpacken. Den enthaltenen Ordner `socialactivitystream` nach `protected/modules/` innerhalb der HumHub-Installation kopieren. Die Datei `protected/modules/socialactivitystream/module.json` muss direkt auf dieser Ebene liegen.
3. Bei einem Update der Version 1.0.1 bis 1.0.4 zunächst das Modul deaktivieren, die Dateien ersetzen und den HumHub-Cache leeren (z. B. aus `protected` mit `php yii cache/flush-all`). In der HumHub-Administration unter Module das Modul **Social Activity Stream** aktivieren. Alternativ aus dem HumHub-Ordner `protected` mit dem PHP-Benutzer der Installation:
   ```sh
   php yii module/enable socialactivitystream
   ```
4. Das Dashboard neu laden. Freundschaften werden berücksichtigt, sofern das vorhandene HumHub-Freundschaftssystem aktiviert ist.

Es gibt keine eigene Datenbankmigration, keine separate Stream-Ansicht und keinen zusätzlichen Cronjob. Bei einer Deaktivierung greift die normale HumHub-Streamabfrage. Das Modul legt weder eigene Aktivitätstabellen noch Beitragskopien an; es werden keine Originalbeiträge, Interaktionen oder Beziehungen beim Abschalten gelöscht.

## Verhalten

- Follower werden in der Richtung **Empfänger folgt interagierender Person** berücksichtigt; bestätigte Freundschaften zusätzlich.
- Native Likes und Emoji-Reaktionen aus Conversations 1.22.5 direkt am Original sowie Kommentare einschließlich Antworten zählen. Likes und Emoji-Reaktionen an Kommentaren werden nicht als Reaktion am Original interpretiert. Ein Lesen, Scrollen oder erneutes Anzeigen ist keine Interaktion.
- Es wird der Original-Datensatz mit Original-ID, ursprünglichem Datum, Standard-Widget und Standard-Interaktionsmöglichkeiten verwendet. Mehrere Interaktionen ergeben einen gemeinsamen Grund und keine Duplikate.
- Der neueste relevante Interaktionszeitpunkt kann den Beitrag weiter nach oben befördern. Die gewählte native Sortierung (Erstellung oder Aktualisierung) bleibt die Basis; die zusätzliche Zeit ist nur eine Abfrageprojektion.
- Der Grund oberhalb des Beitrags wird mit der aktuellen Seite geladen; Deutsch und Englisch sind enthalten.
- Entfernte Interaktionen, beendete Beziehungen und entzogene Zugriffe wirken bei der nächsten Streamabfrage. Bereits ausgelieferter HTML-Inhalt wird wie beim normalen HumHub-Stream nicht aus einem offenen Browserfenster rückwirkend entfernt; die Seite muss ggf. neu geladen werden.

## Bewusst eng begrenzter Sicherheitsumfang

Die zusätzliche Auswahl ist für die überprüften Typen `Post` (HumHub) und – wenn das bestehende Modul vorhanden ist – `Media` und `LiveSession` aus `community\\videolibrary` vorgesehen. Unbekannte Drittanbieter-Inhaltstypen behalten ihr bisheriges natives Streamverhalten; vor einer zusätzlichen Verbreitung müssen ihre individuellen Zugriffsregeln geprüft werden. Der Erweiterungspunkt ist `ActivityQuery::contentTypes()` zusammen mit den zugehörigen SQL-Zugriffsbedingungen.

- Alle sonstigen nativen Filter und die originale Bedingung des Standard-Dashboard-Member-Filters bleiben bestehen. Die neue OR-Verzweigung hat eigene, restriktive Sichtbarkeitsbedingungen.
- Keine soziale Empfehlung für Gäste, fremde Benutzerperspektiven, durch HumHub eingeschränkte Impersonation (1.19) bzw. ungültige Impersonation (1.18), andere Streamkanäle, deaktivierte Akteure, private Inhalte ohne Berechtigung, blockierte Beziehungen, archivierte/gelöschte/ausgeblendete Entitäten oder Space-Mitgliedschaften mit ausgeblendeter Dashboard-Anzeige.
- Invisible/private Spaces brauchen für die zusätzliche Anzeige eine echte Mitgliedschaft; es wird nicht aufgrund eines fehlerhaft öffentlichen Content-Datensatzes empfohlen. Der Grund wird zusätzlich mit HumHubs Modell-Zugriffskontrolle geprüft. Nutzernamen werden HTML-escaped.
- Bei einem vom Standard abweichenden Dashboard-Member-Filter oder benutzerdefinierten Benutzer-Sichtbarkeitshooks fällt das Modul auf die **unveränderte native** Streamabfrage zurück. Registrierte Space-Sichtbarkeitshooks werden über HumHubs `Space::find()->visible($viewer)` ausgewertet und zusätzlich mit den restriktiven Space-Regeln des Moduls verknüpft. Profilbeiträge sind von Space-Verzeichnis-Hooks nicht betroffen.
- PeerTube: Geplante und mediathek-exklusive Videos sind ausgeschlossen, selbst wenn der Content-Kanal einen veralteten Wert enthält, sofern die geprüfte Zeitplanstruktur vorhanden ist. Keine PeerTube-API-Aufrufe, keine Änderungen an Passwörtern oder Sichtbarkeit.
- Keine KI, Profilbildung, Gewichtung, Reichweitenstatistik oder persistenten sozialen Empfehlungen.

## Architektur

- `Events.php`: tatsächliche Erweiterungspunkte `DashboardStreamQuery::EVENT_BEFORE_FILTER` und `DashboardStreamAction::EVENT_AFTER_FETCH`.
- `ActivityQuery.php`: erkennt die vorhandene Interaktionsstruktur (1.18: Objektmodell und Objekt-ID; 1.19: Content-ID). Bei unbekanntem/unvollständigem Schema bleibt der native Stream unverändert. Lesende Datenbankprojektion über vorhandene Tabellen `like`, `comment`, `user_follow`, `user_friendship`, `space_membership`, `contentcontainer_blocked_users` und die Originalinhalte. Netzwerk, Zugriffe und Interaktionen werden live ausgewertet.
- `SocialFilter.php`: bewahrt den nativen Member-Filter und ergänzt die geprüfte soziale Auswahl. Die Aggregation hat genau eine Zeile pro Content-ID.
- `Cursor.php`: Keyset-Pagination mit dem effektiven Datum und Content-ID. Die ursprüngliche Zeit wird nicht überschrieben; bei einer nicht erkannten nativen Cursor-Struktur bleibt der native Stream unverändert.
- `Reasons.php`: seitenweise gebündelte Anzeigegründe; HTML wird in das native Stream-Widget eingefügt und nicht als zusätzlicher Beitrag.

Die SQL-Projektion verwendet vorhandene Indizes, ohne eine Fan-out-Tabelle zu füllen. Die 1.0.1 reduziert die Cursor-Abfrage auf die einzelne Anker-ID und aggregiert relevante Interaktionen vor den Inhalts-Zugriffschecks. Ein synthetischer Lasttest ist nachstehend dokumentiert. Wie bei einer dynamischen nativen Zeitsortierung kann eine Interaktion zwischen zwei Seiten die Reihenfolge verschieben; HumHub ersetzt bereits geladene Einträge mit gleicher Content-ID.

## Änderungen in 1.0.5

- Optionale Integration mit Conversations (Chats) 1.22.5: Dessen verallgemeinerte Emoji-Reaktionen werden aus `content_emoji_reaction` gelesen, wenn das Modul aktiv und das erwartete Schema vorhanden ist. Die Zuordnung verwendet Modellklasse und Objekt-Primärschlüssel; die Content-ID wird über die native Content-Tabelle ermittelt. Das gilt für beide unterstützten HumHub-Versionen.
- Nur die bereits geprüften Original-Inhaltstypen, bestehende Netzwerke und aktuelle Zugriffsrechte werden berücksichtigt. Mehrere Emojis werden zusammengefasst; der Hinweis lautet bei einem Emoji neutral „hat auf diesen Beitrag reagiert“.
- Die alte Tabelle `post_emoji_reaction` wird nicht gelesen, da sie nach der Migration veraltete Reaktionen enthalten kann. Keine Integration von Chat-Nachrichten, keine Änderungen an Originalinhalten oder PeerTube-Sichtbarkeit, keine eigenen Datenbankmigrationen.
- Mit installiertem Conversations 1.22.5 und PeerTube bestanden 88 Integrationsprüfungen für HumHub 1.18.6, 83 für 1.19.6 und 14 HTTP-Prüfungen zur Identitätsübernahme einschließlich eines PeerTube-Videos mit ausschließlich Emoji-Reaktion. Der Governance-Verzeichnis-Hook wurde im Integrationstest nachgebildet. Keine Produktivinstallation.

## Änderungen in 1.0.4

- Ein registrierter Space-Verzeichnis-Hook allein deaktiviert die soziale Verbreitung nicht mehr. Insbesondere registriert Sociocratic Governance 0.6.7 einen Hook, der nur `SpaceDirectoryQuery` filtert.
- Benutzerdefinierte Space-Sichtbarkeit bleibt eine zusätzliche Bedingung für die soziale Auswahl von Space-Beiträgen und deren Anzeigegründen. Sicherheitsfallbacks für unbekannte Benutzer- und Dashboard-Filter bleiben erhalten.
- Getestet mit einer Nachbildung des registrierten Verzeichnis-Hooks und einem zusätzlichen Space-Zugriffshook; keine Installation des vollständigen Governance-Moduls im Testsystem.
- 69 Integrationsprüfungen und 14 Impersonation-HTTP-Prüfungen auf HumHub 1.18.6 sowie 64 Integrationsprüfungen auf 1.19.6 bestanden. Keine Produktivinstallation.

## Änderungen in 1.0.3

- HumHub 1.18.6: Eine gültige administrative Identitätsübernahme unterstützt den Social Activity Stream. Der Administrator wird nur zur Prüfung der weiterhin gültigen Identitätsübernahme herangezogen; Beitragsauswahl, Netzwerk und Anzeigegründe werden ausschließlich für die aktuell übernommene Benutzeridentität berechnet.
- Ungültige Identitätsübernahmen bleiben von der zusätzlichen Verbreitung ausgeschlossen. Die native HumHub-1.19-Impersonation-Richtlinie bleibt unverändert.
- Keine zusätzlichen Zugriffsrechte, keine Datenbankmigration und keine Änderung der PeerTube-Sichtbarkeit.

## Änderungen in 1.0.2

- Kompatibilitätsfix für HumHub 1.18.6: Likes und Kommentare werden über die ursprüngliche Modellklasse und Objekt-ID dem Originalbeitrag zugeordnet. Antworten auf Kommentare werden aufgelöst; Likes an Kommentaren werden nicht als Like am Beitrag ausgelegt.
- Schutz bei älterem und neuerem Identitätswechsel; auf 1.18 werden soziale Empfehlungen während der Impersonation vollständig deaktiviert.
- Kein Eingriff in HumHub-Core, keine eigene Datenbankmigration und keine Änderung der PeerTube-Sichtbarkeit.

## Tests

Nur in einer **separaten, entbehrlichen Testinstallation** ausführen. Die Integrationstests erzeugen Testbenutzer, Beiträge, Interaktionen, Spaces, Änderungen an Testdaten und aktivieren Freundschaften. Sie sind nicht für den Produktivbetrieb geeignet. Vorausgesetzt sind PHP, ein installiertes HumHub 1.18.6 oder 1.19.6 mit Datenbank und aktiviertem Modul.

```sh
export HUMHUB_TEST_DISPOSABLE=1
export HUMHUB_TEST_ROOT=/pfad/zur/testinstallation
php /pfad/zum/modul/tests/integration.php
```

Für die zusätzlichen Emoji-Reaktionstests Conversations 1.22.5 vorab in der Testinstallation installieren und aktivieren; für die PeerTube-Fälle das Community-Mediathek-Modul ebenfalls aktivieren. Die Testdatenbankverbindung muss Emojis unterstützen (`utf8mb4`).

Optional: HTTP-Test im lokalen Testserver (Python 3, requests und beautifulsoup4):

```sh
export HUMHUB_TEST_HTTP_FIXTURE=/tmp/social-test-fixture.json
php /pfad/zum/modul/tests/integration.php
# Nur im lokalen Testsystem; in einem zweiten Terminal:
cd "$HUMHUB_TEST_ROOT"
php -S 127.0.0.1:33317 -t .
# Separat:
python3 /pfad/zum/modul/tests/dashboard_http.py
# Deaktivierung separat nur in der Testinstallation:
cd "$HUMHUB_TEST_ROOT/protected"
php yii module/disable socialactivitystream
python3 /pfad/zum/modul/tests/dashboard_http.py --disabled
php yii module/enable socialactivitystream
rm -f "$HUMHUB_TEST_HTTP_FIXTURE"
```

### Interaktiver Chromium-Test

Installiertes Playwright (Node.js) und Chromium verwenden. Vorher mit `HUMHUB_TEST_BROWSER=1` und dem oben genannten Fixture-Pfad das Integrationstestskript ausführen. Den lokalen PHP-Testserver laufen lassen. Optional `HUMHUB_TEST_CHROMIUM` auf die lokale Browser-Binärdatei setzen.

```sh
export HUMHUB_TEST_BROWSER=1
php /pfad/zum/modul/tests/integration.php
node /pfad/zum/modul/tests/browser.cjs
```

Der Browser-Test verwendet zwei disposable Konten, native Like-/Unlike- und Kommentaraktionen, Infinite Scroll und prüft die tatsächliche Weiterverbreitung. Externe Browseranfragen werden blockiert. Ein optionaler Screenshot bleibt lokal.

### Administrativer Identitätswechsel (HumHub 1.18.6)

In einer entbehrlichen HumHub-1.18.6-Instanz mit aktiviertem Modul:

```sh
export HUMHUB_TEST_IMPERSONATION=1
export HUMHUB_TEST_HTTP_FIXTURE=/tmp/social-impersonation-fixture.json
php /pfad/zum/modul/tests/integration.php
# Lokalen PHP-Testserver wie oben starten; separat:
python3 /pfad/zum/modul/tests/impersonation_http.py
rm -f "$HUMHUB_TEST_HTTP_FIXTURE"
```

Der Test erzeugt einen temporären Administrator und separate Testkonten. Er meldet sich direkt an, wechselt über HumHubs echten administrativen Endpunkt zur Testidentität und vergleicht Beiträge, Anzeigegründe, Netzwerk und private Space-Berechtigungen. Bei installiertem PeerTube-Modul wird auch ein stream-veröffentlichtes Testvideo geprüft.

**Ergebnis 1.0.3:** 62 Integrationsprüfungen und 14 HTTP-Prüfungen zur Identitätsübernahme unter HumHub 1.18.6, einschließlich PeerTube-Video und Rückkehr zur Administratoridentität; 57 Integrationsprüfungen unter HumHub 1.19.6 bestanden. Keine reale PeerTube-Wiedergabe und keine Produktivinstallation.

### Ergebnis 1.0.2

In separaten lokalen Testinstallationen mit MariaDB und PHP 8.4.27: HumHub 1.18.6 – 59 Integrationsprüfungen, 10 HTTP-Prüfungen (inklusive Deaktivierung) und 15 Chromium-Prüfungen bestanden; HumHub 1.19.6 – 58 Integrationsprüfungen und 10 HTTP-Prüfungen bestanden. Beide Integrationstests enthielten die PeerTube-Sichtbarkeitsregeln. Der Lasttest wurde für 1.0.2 nicht erneut durchgeführt; die historischen Messungen von 1.0.1 gelten nur für HumHub 1.19.6.

### Synthetischer Lasttest (HumHub 1.19.6)

```sh
php /pfad/zum/modul/tests/load.php
```

Der Test erzeugt temporär 300 synthetische Mitglieder, 30.000 Originalbeiträge, 120.000 Likes und 60.000 Kommentare; der Testempfänger folgt 40 Konten. Die ersten fünf Seiten (100 IDs) werden mit einer unabhängig berechneten Sollreihenfolge verglichen, einschließlich der privaten Beiträge, die nicht zusätzlich gezeigt werden dürfen. Die Testdaten werden zum Ende zurückgerollt. Auto-Increment-IDs können dabei voranschreiten.

**Ergebnis, Version 1.0.1:** HumHub 1.19.6, PHP 8.4.27, MariaDB 11.8.9, Chromium 156.0.8078.79; 55 Integrationstests (inklusive PeerTube), 10 HTTP-Prüfungen, 15 interaktive Browserprüfungen, Lasttest bestanden. Keine echte PeerTube-Instanz kontaktiert, keine Produktion verändert.

30 Messungen je Fall, 20 Beiträge je Seite, einzelne lokale DB-Verbindung, SQL/ActiveRecord und ggf. Anzeigegründe, **ohne** komplettes HTTP-Rendering:

| Fall | p50 | p95 |
|---|---:|---:|
| Native Dashboard-Abfrage | 80,0 ms | 91,7 ms |
| Erster Social-Stream | 532,5 ms | 829,1 ms |
| Nächste Social-Stream-Seite | 431,6 ms | 536,0 ms |
| Anzeigegründe | 41,5 ms | 99,7 ms |
| Erster Stream inklusive Gründen | 529,8 ms | 655,5 ms |

Die gewählte Entwicklungsgrenze von 1.000 ms p95 für Streamabfragen inklusive Gründe wurde eingehalten. Diese Messung ist kein Produktions-SLA und keine Aussage über parallele Nutzerlast auf deinem tatsächlichen Server.
