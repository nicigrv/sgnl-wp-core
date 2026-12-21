# SG Neptun Funktionen – WordPress-Plugin

Vereinsfunktionen für [sgnl.de](https://sgnl.de), gehört zum Theme
[sgnl-wp-theme](https://github.com/nicigrv/sgnl-wp-theme):

- **Tabellen** im Dashboard (Editor, CSV-Import/-Export, Block „Tabelle“, `[sgnl_tabelle id="…"]`)
- **Cookie-Banner** (externe iFrames und Chatwoot erst nach Zustimmung)
- **Hinweise (Popup)** mit Zeitraum und Ort
- **E-Mail-Versand** über Microsoft 365 (Graph): Zugangsdaten einmal unter Einstellungen → E-Mail-Versand, danach
  gehen alle Mails der Website (`wp_mail`, auch Contact Form 7 und der Chat) von dieser einen Adresse raus
- **Kontaktdaten ändern**: Formular für Mitglieder (Block „Kontaktdaten ändern“, `[sgnl_kontaktdaten]`),
  Bestätigung per E-Mail-Code, danach Meldung unter Dashboard → Datenänderungen mit PDF und Mail an die
  Mitgliederverwaltung, Hinweis an die in der Mitgliederdatenbank (Anmeldeportal) hinterlegte Adresse
  (Anschrift, Telefon, E-Mail – Bankverbindung nur per E-Mail)
- **Mediathek-Ordner** (ersetzt FileBird): Ordnerbaum links in Medien → Mediathek (Raster und Liste)
  und in der Medienauswahl im Editor, Dateien und Ordner per Drag & Drop verschieben, Uploads landen im
  gewählten Ordner, Feld „Ordner“ in den Datei-Details. Bestehende FileBird-Ordner werden automatisch übernommen.
- **Protokoll** (ersetzt Simple History): Dashboard → Protokoll und Dashboard-Widget – Anmeldungen, Inhalte,
  Medien, Benutzer, Plugins/Themes/Updates, wichtige Einstellungen und Menüs; IP gekürzt, Aufbewahrung einstellbar,
  CSV-Export. Einträge aus Simple History werden übernommen.
- **Seiten-Cache** (wie WP Super Cache): fertige HTML-Seiten für Besucher ohne Anmeldung, direkt von Apache
  ausgeliefert (.htaccess), sonst vom Plugin; leert sich bei Änderungen und täglich um Mitternacht.
  Einstellungen → Seiten-Cache, „Cache leeren“ in der Werkzeugleiste. Eigene Seiten ausnehmen: `sgnl_cache_skip()`
  bzw. `DONOTCACHEPAGE`.
- **Weiterleitungen** (Werkzeuge → Weiterleitungen)
- Block **„Eingebettete Seite (iFrame)“**
- Kommentare überall aus
- **Umstellung** von TablePress, Modula, Team Members, SiteOrigin, Popup Maker, Advanced iFrame,
  Mesmerize Companion, FileBird (Werkzeuge → SG Neptun Umstellung), siehe [ANLEITUNG.md](ANLEITUNG.md)

## Updates auf der Website
Das Plugin fragt das neueste [Release](../../releases) ab. Neue Versionen erscheinen unter
**Dashboard → Aktualisierungen** bzw. **Plugins** („Details anzeigen“ zeigt die Änderungen).

## Neue Version veröffentlichen
1. Änderungen machen und die Versionsnummer erhöhen in `sgnl-core.php` – im Kopf (`Version:`) **und** bei `SGNL_CORE_VERSION`, z. B. auf `1.2.1`.
2. Commit auf `main` pushen. Die Commit-Nachrichten seit der letzten Version erscheinen in WordPress als Änderungsliste.
3. Die GitHub-Action merkt die neue Versionsnummer, baut die ZIP und legt das Release `v1.2.1` an.
   Ohne neue Versionsnummer wird kein Release erstellt.
