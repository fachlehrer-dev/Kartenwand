<div align="center">

<img src="public/favicon.svg" alt="" width="96" height="96">

# Kartenwand

**Selbst gehostete digitale Pinnwände für Schulen.**

Spalten und Karten wie bei einem Kanban-Board – aber für den Unterricht gemacht:<br>
Klassen per CSV, Gäste per QR-Code, läuft auf jedem PHP-Webspace.<br>
Keine Cloud, kein Abo, keine Fremddienste.

[![Lizenz: MIT](https://img.shields.io/badge/Lizenz-MIT-2f6f5e)](LICENSE)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4)
![MySQL / MariaDB](https://img.shields.io/badge/MySQL%20%2F%20MariaDB-✓-4479a1)
![Shared Hosting](https://img.shields.io/badge/Shared%20Hosting-geeignet-f2b84b)

[Funktionen](#funktionen) · [Screenshots](#screenshots) · [Schnellstart](#schnellstart) · [Installation](docs/INSTALLATION.md) · [Sicherheit](docs/SICHERHEIT.md) · [Entwicklung](docs/ENTWICKLUNG.md)

<br>

<img src="docs/screenshots/pinnwand.png" alt="Eine Pinnwand mit drei Spalten und farbigen Karten mit Text, Bildern und Dateien" width="900">

</div>

## Warum Kartenwand?

- 🏫 **Für Schulen gemacht:** Anmeldung mit der Schul-E-Mail (IMAP), Microsoft 365 oder lokalen Konten. Klassen und Rollen kommen per CSV aus der Schulverwaltung.
- 🔒 **Daten bleiben im Haus:** Alles liegt auf dem eigenen Server. Keine Tracker, keine externen Schriften, YouTube erst nach Klick.
- 🪶 **Leichtgewichtig:** PHP und MySQL genügen – ideal für Shared Hosting wie All-Inkl. Kein Composer, kein Node.js, keine Hintergrunddienste.
- 🧩 **Kanban, aber schulfertig:** Wo Wekan einen eigenen Server mit Node.js und MongoDB braucht und Kanboard auf Projektteams zielt, bleibt Kartenwand einfach: Spalten, Karten, fertig – auch für Schülerinnen und Schüler ohne Erklärung.
- 🛠️ **Gut wartbar:** einfache Struktur ohne Framework, ausführlich kommentiert, auf Deutsch.

## Funktionen

### Pinnwände und Karten

- Pinnwände mit **Spalten** und **Karten** in acht Farben
- **Formatierter Text** im Mini-Editor: fett, kursiv, unterstrichen, durchgestrichen, Listen, Zitat, Links
- **Anhänge:** Bilder, PDF, Word, Excel, PowerPoint, OpenOffice, ZIP, Audio, Video, GeoGebra … – per Auswahl, **Ziehen** oder **Strg+V**
- **Links mit Vorschau** (Titel und Bild); YouTube-Videos laden erst nach Klick
- **Karten verschieben** per Maus, am Griff auf Tablet und Handy, mit **Alt + Pfeiltasten** oder im Kartendialog
- Änderungen anderer erscheinen nach wenigen Sekunden
- Pinnwände **kopieren** – „nur Struktur“ (Spalten und Karten der Lehrkraft) als Vorlage oder „alles“ mit allen Karten und Anhängen
- **Drucken / PDF** mit Auswahl: welche Spalten, nur Titel, Titel und Text oder alles mit Bildern; Spalten untereinander oder nebeneinander
- **Exportieren:** Karten als Tabelle (CSV für Excel), alle Anhänge als ZIP (ein Ordner je Spalte), **Sicherung** zum späteren Wiedereinlesen
- **Suche** über alle eigenen und geteilten Pinnwände – Titel, Text, Links und Dateinamen; in der Pinnwand springt sie von Treffer zu Treffer (**Strg+K**)

### Teilen

- mit **einzelnen Personen**, **Klassen** oder **Rollen** (Studierende, Dozenten, Verwaltung – Namen änderbar)
- jeweils **lesen** oder **schreiben**
- **allgemeiner Link**: führt zur Anmeldung oder ist öffentlich lesbar
- zusätzlich ein **öffentlicher Schreib-Link** für Gäste ohne Konto (z. B. Schülerinnen und Schüler im Unterricht): eigener, erneuerbarer Link, Name freiwillig, eigene Karten im selben Browser änderbar, Bilder optional
- **QR-Code** für beide Links – zum Projizieren oder als PNG zum Ausdrucken
- Optionen pro Pinnwand: „Schreibende bearbeiten nur eigene Karten“, „Schreibende dürfen Spalten verwalten“

### Anmeldung und Nutzer

- **Lokale Konten**, **IMAP** (Schul-E-Mail) und **Microsoft 365** – beliebig kombinierbar
- **Nutzerabgleich per CSV** mit Vorname, Nachname, Rolle, Klassen und optional Startpasswort – im Browser, per SSH oder automatisch als Cronjob
- **Schuljahreswechsel:** Klassenfreigaben gehen auf die bisherigen Mitglieder über – die neue 10a sieht nicht die Pinnwände der alten
- **Datenauskunft** (Art. 15 DSGVO) per Klick: Konto, Klassen, Freigaben, Karten und Anhänge einer Person als ZIP
- **Deaktivierte Konten löschen** – einzeln oder alle auf einmal; Pinnwände und Freigaben lassen sich an andere übertragen, Beiträge bleiben als „ehemaliger Nutzer“ erhalten
- **Bot-Schutz** mit [ALTCHA](https://altcha.org) (ohne Bilderrätsel, ohne Cookies) und Sperre nach Fehlversuchen
- **Verwaltung im Browser:** Nutzer, CSV-Abgleich, Anmeldung, Dateitypen, Impressum- und Datenschutz-Links
- **Keine Cookie-Banner nötig:** nur technisch notwendige Cookies; „Datenschutz“ zeigt die Hinweise dazu und verlinkt die Datenschutzerklärung der Schule
- Lässt sich auf Handy und Tablet **wie eine App** auf den Startbildschirm legen

## Screenshots

<table>
  <tr>
    <td width="50%"><img src="docs/screenshots/karte.png" alt="Karte bearbeiten mit Editor, Anhängen und Farbe"><br><sub><b>Karte bearbeiten</b> – Editor, Anhänge per Ziehen oder Strg+V</sub></td>
    <td width="50%"><img src="docs/screenshots/teilen.png" alt="Teilen-Dialog mit allgemeinem Link, Schreib-Link und internen Freigaben"><br><sub><b>Teilen</b> – allgemeiner Link, Schreib-Link für Gäste, intern mit Personen, Klassen oder Rollen</sub></td>
  </tr>
  <tr>
    <td><img src="docs/screenshots/uebersicht.png" alt="Übersicht der eigenen Pinnwände"><br><sub><b>Übersicht</b> – eigene und geteilte Pinnwände</sub></td>
    <td><img src="docs/screenshots/verwaltung.png" alt="Verwaltung mit Nutzerliste"><br><sub><b>Verwaltung</b> – Nutzer, Klassen, CSV-Abgleich</sub></td>
  </tr>
  <tr>
    <td><img src="docs/screenshots/suche.png" alt="Suche in der Übersicht blendet Pinnwände ohne Treffer aus"><br><sub><b>Suche über alles</b> – Pinnwände ohne Treffer werden ausgeblendet</sub></td>
    <td><img src="docs/screenshots/suche-pinnwand.png" alt="Suchleiste in einer Pinnwand mit markierten Treffern"><br><sub><b>Suche in der Pinnwand</b> – Treffer markiert, mit Enter weiterspringen</sub></td>
  </tr>
  <tr>
    <td><img src="docs/screenshots/login.png" alt="Anmeldeseite mit ALTCHA"><br><sub><b>Anmeldung</b> – mit ALTCHA-Bot-Schutz</sub></td>
    <td align="center"><img src="docs/screenshots/handy.png" alt="Pinnwand auf dem Handy" width="230"><br><sub><b>Auf dem Handy</b></sub></td>
  </tr>
</table>

<sub>Alle Namen und Inhalte in den Screenshots sind frei erfunden.</sub>

## Schnellstart

**Voraussetzungen:** PHP 8.2+ (mit `mysqli`, `mbstring`, `curl`, `fileinfo`, `zip`), MySQL oder MariaDB, HTTPS.

1. [Neueste Version herunterladen](https://github.com/fachlehrer-dev/Kartenwand/releases) und per SFTP hochladen.
2. Die (Sub-)Domain auf den Ordner **`public/`** zeigen lassen.
3. `https://deine-domain/setup.php` aufrufen. Der Setup-Code steht in `storage/setup-code.txt`.
4. Datenbank eintragen, Admin-Konto anlegen – fertig.

Ausführlich, mit All-Inkl-Beispiel, IMAP, Microsoft 365, CSV-Format und Cronjob: **[Installation und Einrichtung](docs/INSTALLATION.md)**

## Dokumentation

| | |
|---|---|
| 📦 [Installation und Einrichtung](docs/INSTALLATION.md) | Hosting, Setup, Anmeldung, CSV, Cronjob, Updates |
| 🔒 [Sicherheit und Datenschutz](docs/SICHERHEIT.md) | Login-Schutz, XSS, Uploads, Link-Vorschau |
| 🍪 [Datenschutz-Textbaustein](docs/DATENSCHUTZ-BAUSTEIN.md) | Vorlage für die Datenschutzerklärung der Schule (Cookies, Gäste, Löschung) |
| 🛠️ [Entwicklung](docs/ENTWICKLUNG.md) | Aufbau, Regeln für Änderungen, Editor und Icons bauen |
| 📝 [Änderungen](CHANGELOG.md) | Was ist neu? |

## Mitmachen

Fehler gefunden oder eine Idee? Gern als [Issue](https://github.com/fachlehrer-dev/Kartenwand/issues) melden.
Sicherheitslücken bitte **nicht** öffentlich, sondern per E-Mail an fred@fachlehrer.dev.

## Lizenz und Autor

Kartenwand steht unter der **[MIT-Lizenz](LICENSE)**.<br>
Mitgelieferte fremde Bestandteile (Tiptap/ProseMirror, ALTCHA mit Teilen von Svelte) stehen ebenfalls unter MIT – siehe [THIRD_PARTY_LICENSES.md](THIRD_PARTY_LICENSES.md).

Entwickelt von **Fred Maier** · Herausgegeben vom **IFL Bayreuth**<br>
Kontakt: [fred@fachlehrer.dev](mailto:fred@fachlehrer.dev) · [fachlehrer.dev/Kartenwand](https://fachlehrer.dev/Kartenwand)
