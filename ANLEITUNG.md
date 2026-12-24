# SG Neptun – Umstellung auf das neue Theme (Version 2)

Ergebnis: eigenes Theme ohne Mesmerize, alle Inhalte als normale WordPress-Blöcke,
15 Fremd-Plugins weniger. Lokal mit einer Kopie der Live-Datenbank getestet:
132 Seiten/Beiträge, alle Inhalte im Editor ohne Fehler.

## Was bleibt
| Plugin | Wofür |
|---|---|
| SG Neptun Funktionen (neu) | Tabellen-Verwaltung, Cookie-Banner, Hinweise/Popups, Weiterleitungen, iFrame-Block, Kommentare aus, Umstellung |
| Contact Form 7 | die 4 Formulare |
| ManageWP Worker | Verwaltung über ManageWP Orion |
| Media Cleaner | Verwaltung |
| greylo-login, greylo-chatwoot, sgnl-microsoft-login | eigene Plugins |

## Reihenfolge (ca. 15 Minuten)

1. **Backup** von Dateien und Datenbank (z. B. über ManageWP).
2. **Plugin** hochladen: Plugins → Installieren → Plugin hochladen → `sgnl-core-1.1.0.zip` → Aktivieren.
3. **Theme** hochladen: Design → Themes → Theme hinzufügen → Theme hochladen → `sgnl-neptun-2.0.0.zip`
   → „Aktuelle Version durch hochgeladene ersetzen“. Danach eine beliebige Seite einmal aufrufen
   (das Theme trennt sich dabei selbst von Mesmerize).
   *Ab hier bis Schritt 4 sieht die Startseite unformatiert aus – also direkt weitermachen.*
4. **Werkzeuge → SG Neptun Umstellung**
   - Schritt 1 muss „passt“ zeigen.
   - Schritt 2: Liste prüfen, Backup-Haken setzen, **Jetzt umstellen**.
     (Originalinhalte werden gesichert; „Umstellung rückgängig machen“ stellt sie wieder her.)
   - Schritt 3: alte Plugins **deaktivieren**.
5. **Seite durchklicken**: Startseite, Terminplan, Vorstand, Trainerteam, Mannschaften,
   Links & Downloads, Galerien, Rekorde, Mitglied werden, ein Beitrag – auch am Handy.
6. Unter **Plugins** die deaktivierten Plugins löschen, unter **Design → Themes**
   Mesmerize, EmpowerWP und SiteOrigin Corp löschen.
7. Optional **Schritt 4 „Aufräumen“**: löscht Daten alter Plugins (Datenbank ca. 68 MB → 26 MB).
   Gespeicherte Flamingo-Kontaktanfragen sind standardmäßig *nicht* angehakt.
   Nicht rückgängig zu machen – nur nach Prüfung.

## Danach per FTP löschen (Altlasten, ca. 2,1 GB)
- `wp-content/ai1wm-backups/` (alte All-in-One-Backups von Jan. 2025, ~2 GB)
- `wp-content/uploads/omgf/`, `wp-content/uploads/siteorigin-widgets/`
- `wp-content/advanced-cache.php`, `wp-content/wphb-cache/`, `wp-content/jetpack-waf/`,
  `wp-content/shield/`, `wp-content/updraft/`, `wp-content/wflogs/`, `wp-content/temp-write-test-*`
- Wordfence-Reste: Block „Wordfence WAF“ in `.htaccess` und `.user.ini` (zeigt noch auf einen
  alten STRATO-Pfad) und danach `wordfence-waf.php` – **erst die Einträge entfernen, dann die Datei.**

## Was sich inhaltlich geändert hat
- Startseite: gleiche Abschnitte, jetzt normale Blöcke. News zeigen automatisch die 4 neuesten Beiträge.
- Alle 8 TablePress-Tabellen (auch die ungenutzte „Trainingszeiten“) liegen danach unter **Tabellen**;
  auf den Seiten steht der Block „Tabelle“. Ausgeblendete Zeilen/Spalten bleiben ausgeblendet.
- Korrigiert: Button „Jetzt Vorschwimmen anfragen“ (war `matilo:` statt `mailto:`),
  Link „Terminplan“ auf der Startseite (zeigte auf `/sgnl.de/terminplan`).
- Entfernt, weil schon vorher nichts angezeigt wurde: `[wpspeedo-team]` (Ansprechpartner, Kontakt,
  Schwimmschule) und `[wpforms]` (Online-Ausschreibungen) – die Plugins waren bereits gelöscht.
- **Bitte ergänzen:** Button „Meldeergebnis Herunterladen“ auf *Aktuelle Meldeergebnisse* hatte nie einen Link.
- Externe Einbettungen (Rekorde/webclub, Spond, Kalender) laden erst nach Zustimmung oder Klick.
  Eigene Subdomains (*.sgnl.de, z. B. die Umfrage) laden direkt.
- Der Chat (Chatwoot) startet erst nach Zustimmung im Cookie-Banner.
- Die WPMU-DEV-Besucherstatistik (Matomo) entfällt mit dem WPMU-DEV-Plugin.
- **Datenschutzerklärung prüfen:** CookieYes und ggf. WPMU-DEV/Matomo herausnehmen,
  eigenen Cookie-Banner (nur notwendiges Cookie `sgnl_consent`) und Chatwoot beschreiben.

## Termine (Terminplan + Archiv) – ab Version 1.3.0
- **Einmalig nach dem Update:** Werkzeuge → SG Neptun Umstellung → Schritt 5 „Termine übernehmen“.
  Die Tabellen „Terminplan“ und „Archiv 2024–2026“ werden zu einzelnen Terminen, die Seiten
  bekommen den Block „Termine“. Die alten Tabellen bleiben als Entwurf erhalten, rückgängig machbar.
- Dashboard → **Termine** → „Neuer Termin“: Name, Datum von/bis, Ort, Bahn, Mannschaft,
  Ausschreibung (PDF aus der Mediathek oder Link).
- Nach dem letzten Tag verschwindet der Termin automatisch aus dem Terminplan und steht im
  **Archiv seines Jahres**. Dort beim Termin **Ergebnisse** und **Protokoll** ergänzen.
- Gibt es im Archiv ein neues Jahr (z. B. 2027), wird die Seite „Archiv 2027“ automatisch
  angelegt und im Menü unter „Archiv“ eingefügt.
- Der Button **„Terminplan herunterladen“** erzeugt das PDF jedes Mal frisch aus den Terminen. Ab 1.24.0 im Aufbau des
  gedruckten Terminplans: A4 quer, Logo, Monatsbalken, Datum/Veranstaltung/Ort/Bahn/Teilnehmer, unten Stand und Version.
  Ferien stehen kursiv in jedem Monat, in den sie reichen. Blaue Veranstaltungen öffnen beim Anklicken die Ausschreibung.
  Fett wird ein Termin mit dem Häkchen „Im Terminplan-PDF fett hervorheben“. Die Version (z. B. 26.19) zählt bei
  geänderten Terminen automatisch weiter und beginnt jedes Jahr neu.
- Besucher können zwischen **Liste** und **Kacheln** wechseln; die Standardansicht ist im Block einstellbar.
- In der Terminliste: Filter „Terminplan“ / „Archiv JJJJ“, A/E/P zeigt Ausschreibung/Ergebnisse/Protokoll,
  „Duplizieren“ für wiederkehrende Veranstaltungen.

## Vereinsdaten ohne webclub-Adresse – ab Version 1.7.0
- Die webclub-Ansichten laufen über sgnl.de/vereinsdaten/… – kein „Neues Fenster“, kein Scrollen im Rahmen.
- Weitergereicht werden nur die öffentlichen Ansichten und deren Datenabfragen (Anmeldung usw. gesperrt).

## Startseite: nächste Termine – ab Version 1.6.0
- In der Kachel „Terminplan“ auf der Startseite stehen automatisch die nächsten 3 Termine
  (wird beim Update einmalig eingesetzt; vorher gesicherter Inhalt bleibt erhalten).
- Block „Nächste Termine“: Anzahl, Kategorien und Link „Zum Terminplan“ einstellbar – auch auf anderen Seiten nutzbar.

## Kategorien – ab Version 1.5.0
- Termine haben Kategorien: **Wettkämpfe, Veranstaltungen, Ferien, Jugendveranstaltungen**.
  Weitere unter Termine → Kategorien anlegen (mit Farbe).
- Beim Update werden vorhandene Termine automatisch einsortiert (bitte kurz prüfen).
- Nur Datum und Name sind Pflicht – Ausschreibung, Ort, Bahn usw. können leer bleiben.
  Ist eine andere Kategorie als „Wettkämpfe“ angehakt, blendet das Formular Bahn, Meldungen/Live-Timing,
  Nachrichten und Ergebnisse/Protokoll aus.
- Auf der Website: farbige Etiketten und Filter („Alle / Wettkämpfe / Ferien …“). Im Block „Termine“
  lassen sich Kategorien auswählen, z. B. eine Jugend-Seite nur mit Jugendveranstaltungen.
- **Im Archiv stehen nur Wettkämpfe.** Ferien, Veranstaltungen und Jugendtermine werden nach dem
  letzten Tag einfach ausgeblendet (im Dashboard bleiben sie erhalten, Spalte „Erscheint in“: ausgeblendet).
- Ferien werden im Live-Bereich nicht als „Live jetzt“ angezeigt.
- Am selben Tag (auch am selben Ort) kann es beliebig viele Termine geben.

## Datenbank + Live – ab Version 1.4.0
- **Einmalig:** Werkzeuge → SG Neptun Umstellung → Schritt 7.
  a) phpMyAdmin der alten Datenbank (datenbank.sgnl.de) → Exportieren → SQL, Datei hochladen →
     Vorschau → Zuordnung prüfen (pro Wettkampf wählbar: „Neu anlegen“ oder „Ergänzen: …“) →
     „Wettkämpfe übernehmen“. Passende Termine werden ergänzt (Uhrzeiten, Meldeübersicht,
     Meldeergebnis, Live-Timing, Protokoll, Nachrichten), fehlende angelegt.
  b) „Datenbank einrichten“: Seite /datenbank/ mit den Reitern Live, Termine, Ergebnisse, Bestenliste,
     Rekorde. Optional Trainerbereich /datenbank/trainer/ (Schwimmer, Meldungen) mit Passwort.
     Menüpunkte und Links auf datenbank.sgnl.de zeigen danach auf die neue Seite (#live usw. bleibt).
- **Termine sind die einzige Quelle**: Der Terminplan von webclub wird nicht mehr eingebunden.
  Alles wird unter Dashboard → Termine eingetragen.
- **Am Wettkampftag** beim Termin eintragen: Uhrzeit, Meldeübersicht, Meldeergebnis, Live-Timing,
  später Protokoll/Ergebnisse. Im Kasten „Nachrichten (Live)“ kurze Infos veröffentlichen
  (z. B. geänderte Startzeit) – erscheinen sofort groß auf der Live-Karte.
- Im Reiter **Live** steht ein Wettkampf, solange er läuft, und vorher bzw. bis 48 Stunden danach,
  sobald ein Link oder eine Nachricht eingetragen ist. Läuft gerade einer, pulsiert ein roter Punkt am Reiter.
- **Rolle „Terminverwaltung“** (Benutzer → Neu): darf nur Termine pflegen und Dateien hochladen –
  z. B. für Trainer, die bisher im Datenbank-Admin (Microsoft-Login) eingetragen haben.
- Ergebnisse, Bestenliste, Rekorde, Schwimmer, Meldungen kommen weiter aus der Vereinsdatenbank (webclub),
  werden aber **über sgnl.de ausgeliefert** (/vereinsdaten/…): Besucher sehen nie die webclub-Adresse,
  der Rahmen wächst mit dem Inhalt (kein Scrollen im Rahmen) und es ist keine Zustimmung zu externen
  Inhalten nötig. Auch der Block „Eingebettete Seite“ mit einer webclub-Adresse (z. B. Rekorde) läuft so.
- Block „Datenbank“ (Reiter frei wählbar) und Block „Live-Wettkämpfe“ lassen sich auf jeder Seite einsetzen.

### Subdomain datenbank.sgnl.de entfernen
Nach Schritt 7 (a und b) läuft alles auf sgnl.de – die Subdomain wird nicht mehr gebraucht:
1. **IONOS → Domains & SSL → datenbank.sgnl.de**: Ziel auf denselben Ordner wie sgnl.de setzen
   (oder „Weiterleitung“ auf https://sgnl.de/datenbank/). Dann landen alte Links, QR-Codes und
   Lesezeichen automatisch auf der neuen Seite – inkl. Reiter (#live) und /trainer.html.
   Wer die Subdomain ganz löscht, nimmt in Kauf, dass alte Links ins Leere gehen.
2. Den alten Ordner der Subdomain auf dem Webspace löschen (vorher sichern).
3. Die alte MySQL-Datenbank der Subdomain löschen (erst nach Schritt 7a!).
4. In Microsoft Entra (portal.azure.com) die App-Registrierung für den alten Datenbank-Login löschen.
5. Die Höhenmeldung (iframe-hoehe.html) in webclub wird nicht mehr gebraucht.

## Galerien – ab Version 1.3.0
- **Einmalig:** Werkzeuge → SG Neptun Umstellung → Schritt 6 „Galerien einrichten“.
  Aus „Galerie 2024/2025/2026“ wird: /galerie/ (Jahre) → /galerie/2026/ (Alben) → /galerie/2026/dlp/ (Fotos).
  Alte Adressen leiten weiter, Menüpunkte zeigen auf die neuen Seiten. Rückgängig machbar.
- **Neues Album:** Seiten → Neu, Titel z. B. „Vereinsmeisterschaften“, rechts „Übergeordnete Seite“ =
  „Galerie 2026“, Galerie-Block einfügen, **Beitragsbild** = Titelbild der Kachel. Fertig – die Kachel
  erscheint automatisch.
- **Neues Jahr:** Seite „Galerie 2027“ mit Übergeordneter Seite „Galerie“, als Adresse (Permalink) „2027“ eintragen,
  Block **„Galerie-Übersicht“** einfügen.
- Alle Galerien sind automatisch per Klick vergrößerbar (mit Blättern) – auch alte Galerien in Beiträgen.

## Tabellen
- Dashboard → **Tabellen** → Tabelle anklicken. Zellen direkt bearbeiten, mit Tab zur nächsten Zelle.
- Zeilennummer bzw. Spaltenbuchstabe anklicken: einfügen, verschieben, duplizieren, ausblenden, löschen.
- Aus Excel mehrere Zellen kopieren und in eine Zelle einfügen – wird automatisch verteilt.
- Zeile, in der nur die erste Zelle gefüllt ist (z. B. „Oktober“), erscheint als Zwischenüberschrift.
- „Aktualisieren“ speichert; jede Version bleibt unter „Revisionen“ wiederherstellbar.
- Rechts: Kopf-/Fußzeile, Name über der Tabelle, Hinweis darunter, **CSV importieren / herunterladen**
  (Excel: „CSV (Trennzeichen-getrennt)“).
- Auf einer Seite einbinden: Block **„Tabelle“** einfügen und Tabelle auswählen (oder `[sgnl_tabelle id="…"]`).
- Eingeloggt sieht man auf der Website unter jeder Tabelle den Link „Tabelle bearbeiten“.

## Bearbeiten im Alltag
- **Design → Anpassen → SG Neptun**: Startseiten-Überschrift, Buttons, Slideshow-Bilder,
  Kopfbilder der Unterseiten, Button „Mitglied werden“, Footer.
- **Hinweise (Popup)** im Menü: Hinweis anlegen, „Hinweis anzeigen“ anhaken, optional Enddatum.
- **Werkzeuge → Weiterleitungen**: eine Zeile pro Weiterleitung.
- **Einstellungen → Cookie-Banner**: Texte und Links.
- Im Editor unter Muster → **SG Neptun**: Team-Raster, Info-Box mit Button, Abschnitt Text + Bild.
- Block-Stile (rechts unter „Stile“): Überschrift „Mit Bahnleine“, Gruppe „Karte“/„Info-Box“,
  Bild „Porträt (rund)“/„Foto mit Schatten“, Button „Mit Mail-/Download-/Link-Symbol“,
  Absatz „Kennzahl (zählt hoch)“, Tabelle „Vereinstabelle“.
- Galerien: normaler Galerie-Block – Bilder vergrößern sich automatisch beim Klicken.

## Mannschaften-Übersicht und Team-Karten (ab 1.8.0 / Theme 2.1.0)

- **„Unsere Mannschaften“** zeigt alle Unterseiten (1.–4. Mannschaft, Bambinis, Masters …) als Kacheln –
  wie die Galerie-Übersicht. Der Block wird beim ersten Öffnen des Dashboards nach dem Update einmal
  automatisch unter den vorhandenen Text gesetzt.
- **Bild der Kachel** = ein Foto von der Mannschaftsseite (die runden Trainer-Porträts zählen nicht).
  Gibt es dort kein Foto, wird das Beitragsbild genommen. Unter dem Namen stehen die Trainer aus den Team-Karten.
  - **Welches Foto:** Übersicht im Editor anklicken → rechts **„Bilder der Mannschaften → Automatisch verwenden“**:
    1., **2.**, 3. … Foto der Seite (gilt für alle Mannschaften).
  - **Eigenes Bild:** darunter bei der jeweiligen Mannschaft **„Wählen“** → Bild aus der Mediathek. „Automatisch“
    setzt es zurück. Ein eigenes Bild hat immer Vorrang. (ab 1.8.1)
- **Reihenfolge:** Seiten → Mannschaft → „Reihenfolge“ (kleinere Zahl = weiter vorne).
- **Neue Mannschaft:** Seite anlegen, „Übergeordnete Seite“ = „Unsere Mannschaften“ – fertig.
- **Block selbst einfügen:** „/Mannschaften-Übersicht“ (oder Galerie-Übersicht → rechts „Art: Mannschaften“).
- **Team-Karten ausrichten:** Team-Raster anklicken → rechts **„Team-Karten → Ausrichtung“**:
  *Mittig* (Standard) oder *Linksbündig* – dann beginnen die Karten auf einer Linie mit Text und Überschrift.

## Trainingszeiten (ab 1.9.0)

- **Seite:** Nach dem Update wird einmalig die Seite **„Über uns → Trainingszeiten“** angelegt (Stand vom
  15.10.2026, gültig ab 19.10.2026) und im Menü neben „Unsere Mannschaften“ eingetragen.
- **Ändern:** Dashboard → **Termine → Trainingszeiten**. Jede Zeile = eine Trainingseinheit (Tag, Zeit, Zusatz
  wie „Okt. – März“, Gruppe, Ort, Übungsleiter – ein Name pro Zeile). „Trainingszeit hinzufügen“, Zeile duplizieren
  oder löschen, oben „Gültig ab“ und ein optionaler Hinweis. **Speichern** – die Website ist sofort aktuell.
  Darf jeder mit Termin-Rechten (auch die Rolle „Terminverwaltung“).
- **Farben:** Jede Gruppe bekommt automatisch eine Farbe; unten auf der Seite änderbar.
- **Frühere Stände:** Die letzten 10 Stände werden aufbewahrt und lassen sich mit einem Klick wiederherstellen.
- **Auf der Website:** Karten je Tag (der heutige Tag ist markiert) oder „Nach Gruppen“; oben lässt sich eine
  Gruppe wählen – die Auswahl merkt sich der Browser. Gruppen mit gleichnamiger Mannschaftsseite sind verlinkt.
- **Block „Trainingszeiten“** lässt sich auch auf anderen Seiten einfügen – z. B. auf der Seite der 1. Mannschaft
  mit „Nur eine Gruppe zeigen: 1. Mannschaft“.

## Kontaktdaten ändern (ab 1.14.0)

- **Einrichten:** Dashboard → **Datenänderungen → Einstellungen**: Empfänger der Meldungen eintragen
  (mehrere mit Komma, z. B. Mitgliederverwaltung und Kassenwart), dann **„Seite anlegen“** – es entsteht die Seite
  „Kontaktdaten ändern“ (/kontaktdaten-aendern/, nicht im Menü). Alternativ den Block **„Kontaktdaten ändern“**
  auf einer beliebigen Seite einfügen.
- **Formular:** Mitglied (Name, Geburtsdatum, optional Mitgliedsnummer), wer meldet (Mitglied selbst oder Eltern),
  dann die Bereiche wählen: **Anschrift, Telefon, E-Mail-Adresse, Sonstiges**. Nur die gewählten Bereiche klappen auf.
  Optional „gilt auch für“ weitere Familienmitglieder.
- **Bestätigung per Code (ab 1.20.0):** Nach dem Ausfüllen geht ein 6-stelliger Code an die angegebene E-Mail-Adresse
  (30 Minuten gültig, 5 Versuche, bis zu 3 Codes). Erst mit dem richtigen Code wird die Meldung gespeichert und
  weitergegeben. Ohne Code passiert nichts, die vorgemerkten Angaben verfallen.
- **Hinterlegte E-Mail-Adresse (ab 1.20.0):** Nach der Bestätigung sucht die Website das Mitglied in der Datenbank des
  Anmeldeportals (Name + Geburtsdatum, sonst Mitgliedsnummer + Geburtsdatum) und schickt an die dort hinterlegte
  Adresse einen Hinweis – ohne die neuen Angaben. Das Ergebnis steht im PDF, in der Mail an den Verein und im
  Dashboard unter „Prüfung“; „ACHTUNG“ heißt: vor dem Eintragen nachfragen.
  **Einrichten:** im Anmeldeportal unter Mitglieder → „Verbindung zur Vereinswebsite“ einen Schlüssel erzeugen und hier
  unter Datenänderungen → Einstellungen → „Schlüssel Anmeldeportal“ eintragen.
- **Bankverbindung nur per E-Mail:** Eine neue Bankverbindung lässt sich nicht online ändern. Das Formular zeigt
  stattdessen einen Hinweis mit E-Mail-Link (Einstellungen → **„Bankverbindung an“**, z. B. Kassenwart; leer = erster
  Empfänger). Schreibt jemand trotzdem eine IBAN unter „Sonstiges“, wird die Meldung mit diesem Hinweis abgelehnt –
  es werden nie Bankdaten über die Website gespeichert.
- **Gespeichert als Formular:** Jede Meldung steht unter **Dashboard → Datenänderungen** (Zähler im Menü zeigt neue
  Meldungen). Knopf **PDF** = ausgefülltes Formular „Änderung der Mitgliedsdaten“ zum Ablegen/Drucken.
  Nach dem Eintragen **„Erledigt“** anhaken (Datum und Bearbeiter landen auch im PDF), dazu eine interne Notiz.
- **Mails:** An die Empfänger mit allen Angaben und dem PDF im Anhang – oder datensparsam
  nur ein Hinweis mit Link. Die angegebene Adresse bekommt immer eine Bestätigung; „Antworten“ geht jeweils an die andere Seite.
- **Wer sieht die Daten:** nur Administratoren und die neue Rolle **„Mitgliederverwaltung“** (keine Redakteure).
- **Datenschutz:** Erledigte Meldungen werden nach 180 Tagen automatisch gelöscht (einstellbar). Die Meldungen sind
  in **Werkzeuge → Personenbezogene Daten exportieren/löschen** eingebunden.

## Mediathek-Ordner (ab Version 1.15.0, ersetzt FileBird)
1. Plugin aktualisieren (Dashboard → Aktualisierungen). Beim ersten Aufruf des Dashboards werden alle
   FileBird-Ordner samt Unterordnern, Reihenfolge und Zuordnung der Dateien automatisch übernommen.
2. **Werkzeuge → SG Neptun Umstellung**, Schritt 8 zeigt das Ergebnis. Steht dort ein Hinweis auf den Block
   „FileBird-Galerie“, die betroffenen Inhalte vorher auf einen normalen Galerie-Block umstellen.
3. Schritt 3: **FileBird deaktivieren**. Dabei werden die Ordner noch einmal abgeglichen (falls seit der
   Übernahme in FileBird etwas geändert wurde). Danach steht der neue Ordnerbaum links in der Mediathek.
4. Mediathek durchklicken; danach FileBird unter Plugins löschen. Die alten Tabellen (`…fbv…`) können
   später bei „Aufräumen“ gelöscht werden.

Bedienung: Ordner anklicken zeigt dessen Dateien. Dateien auf einen Ordner ziehen (mehrere: vorher
auswählen bzw. in der Liste anhaken), auf „Ohne Ordner“ ziehen nimmt sie heraus. Ordner per Drag & Drop
umsortieren (oberer/unterer Rand = davor/danach, Mitte = hinein, auf „Alle Dateien“ = oberste Ebene).
„…“ oder Rechtsklick: Unterordner anlegen, umbenennen, löschen (Dateien bleiben erhalten). Tastatur: F2
umbenennen, Entf löschen. Ordner anlegen/ändern dürfen Redakteure und Administratoren, einsortieren alle,
die Dateien hochladen dürfen.

## Protokoll und Seiten-Cache (ab Version 1.16.0, ersetzen Simple History und ein Cache-Plugin)
1. Plugin aktualisieren. Ab dann schreibt das eigene **Protokoll** mit (Dashboard → Protokoll). Die alten
   Einträge aus Simple History werden beim Aufrufen des Dashboards nach und nach übernommen
   (Werkzeuge → SG Neptun Umstellung, Schritt 9 zeigt den Stand).
2. Schritt 3: **Simple History deaktivieren** (der Rest wird dabei übernommen), danach löschen.
   Die alten Tabellen (`…simple_history…`) können später bei „Aufräumen“ gelöscht werden.
3. Der **Seiten-Cache** ist sofort an. Einstellungen → Seiten-Cache → „Auslieferung testen“ zeigt, ob der Server
   die Seiten direkt ausliefert (am schnellsten) oder das Plugin. Ein anderes Cache-Plugin (WP Super Cache, W3 Total
   Cache …) nicht zusätzlich verwenden.
4. Prüfen: eine Seite **abgemeldet** (z. B. im privaten Fenster) zweimal aufrufen; im Quelltext steht ganz unten
   „SG Neptun Seiten-Cache“. Angemeldet merkst du vom Cache nichts – du siehst immer den aktuellen Stand.
   Nach Änderungen leert sich der Cache von selbst; falls nötig oben in der Werkzeugleiste „Cache leeren“.


## Meldeergebnisse auf der Startseite (ab Version 1.17.0)
Die Karte „Meldeergebnisse“ auf der Startseite (Knopf zu `/datenbank/#live`) zeigt automatisch für jeden
anstehenden oder laufenden Wettkampf direkte Links zu **Meldeergebnis** und **Live-Timing**, sobald sie beim
Termin eingetragen sind (Dashboard → Termine → „Meldungen & Live-Timing“). Der Knopf zur Übersicht bleibt
darunter stehen. Nach dem Wettkampf verschwinden die Links von selbst.

## Dokumente immer in neuem Tab (ab Version 1.17.0)
Jeder Link auf ein Dokument (PDF, Word, Excel, PowerPoint, OpenDocument, ZIP …) und auf Dateien aus der
Mediathek (außer Bildern/Videos) öffnet auf der ganzen Website in einem neuen Tab – egal, wo der Link steht
(Beiträge, Seiten, Termine, Live-Bereich, Vereinsdatenbank). Dafür muss nichts eingestellt werden.

## Weihnachten & Silvester (ab Version 1.17.0)
Design → **Weihnachten & Silvester**. Standard ist „Automatisch“:
- 1.–30. Dezember: Schneefall und Schneedecke auf der Kopfzeile; auf der Startseite rodelt einmal pro Besuch der
  Weihnachtsmann mit Rentieren und Banner „Frohe Weihnachten!“ auf der Welle unter dem Kopfbild entlang (ab 1.22.0).
- 31. Dezember: Leiste „Guten Rutsch! Noch hh:mm:ss bis …“; die letzten 10 Sekunden groß, um Mitternacht Feuerwerk
  mit „Happy New Year“.
- 1.–6. Januar: Leiste „Happy New Year …!“ (anklicken = Feuerwerk); auf der Startseite einmal pro Besuch Feuerwerk.
Besucher können die Effekte unten links ausschalten. Bei „Bewegung reduzieren“ im Betriebssystem gibt es keine
Animationen. Zum Ausprobieren gibt es „Immer Weihnachten“ bzw. „Immer Happy New Year“ – danach zurück auf
„Automatisch“ stellen.

## Team-Karten: Startblock / Bahnkarte (ab Version 1.18.0, Startblock ab 1.19.0)
Alle Team-Karten (Gruppen mit der Klasse `sgnl-team`, z. B. Vorstand und Trainerteam) und der Block „Personen“
werden automatisch neu dargestellt – die Seiten müssen nicht umgebaut werden. Auswahl unter **Personen → Darstellung**:
- **Startblock** (Standard): Farbband je Bereich – Vorstand dunkelblau, Trainerteam blau, Jugend rot (an „Jugend“ in
  der Aufgabe erkannt; Seiten mit „Trainer“ im Titel gelten als Trainerteam). Rundes Foto ragt ins Band, darunter
  Name, Aufgabe und Knopf (E-Mail bzw. bei Trainern „Trainingszeiten“). 4 Karten nebeneinander, Handy 2.
- **Bahnkarte**:
- quer: Foto links, rechts Name, Aufgaben als Schilder („1. Mannschaft / Schwimmschule“ → zwei Schilder), E-Mail-Knopf
- Bahnleine oben auf jeder Karte; 3 Karten nebeneinander, Tablet 2, Handy 1
- ohne Foto: Initialen in Vereinsblau. Tipp: Platzhalter-Silhouetten (schwarze Umrisse) einfach aus der Karte
  löschen – dann erscheinen automatisch die Initialen.
- Karte ohne Foto, aber mit Knopf (z. B. „Dein Platz“) → breiter Aufruf in Vereinsblau
- „mittig“ bzw. „linksbündig“ (Klasse `is-team-left`) gilt weiter.

## E-Mail-Versand über Microsoft 365 (ab Version 1.21.0)
1. **Einstellungen → E-Mail-Versand** öffnen. Sind im Chat schon Zugangsdaten hinterlegt: „Zugangsdaten aus dem Chat
   übernehmen“. Sonst Absenderadresse, Verzeichnis-ID, Anwendungs-ID und geheimen Clientschlüssel eintragen.
2. „Speichern und Anmeldung prüfen“, danach eine **Test-Mail** schicken.

- Gilt für **alle** Mails der Website: WordPress (Passwörter, Benachrichtigungen), Contact Form 7, Datenänderungen und
  Chat (ab sgnl-chat 1.2.0). Absender ist immer die eingestellte Adresse; die Antwortadresse bestimmt das Formular.
- **Vereinsdesign (ab 1.23.0):** Alle Mails haben denselben Rahmen wie die des Anmeldeportals (Logo, Titel, Bahnleine). Auch
  reine Textmails von WordPress oder Contact Form 7 bekommen ihn automatisch; fertige HTML-Mails bleiben unverändert.
- Die App in Entra braucht die Anwendungsberechtigung **Mail.Send** mit Administratorzustimmung.
- Der Schlüssel wird verschlüsselt gespeichert. Alternativ in der `wp-config.php`: `define( 'SGNL_MAIL_SECRET', '…' );`
- Klappt Microsoft 365 nicht (z. B. Schlüssel abgelaufen), geht die Mail über den Webserver raus (abschaltbar) und im
  Dashboard erscheint ein Hinweis mit dem Grund.
- Anhänge zusammen höchstens etwa 3 MB (Grenze von Microsoft), größere gehen über den Webserver.
