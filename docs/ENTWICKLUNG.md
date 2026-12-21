# Entwicklung

[← zurück zur Übersicht](../README.md)

Kartenwand ist bewusst einfach gehalten: PHP ohne Framework, mysqli, Vanilla-JavaScript ohne Build-Schritt. Nur der Editor (Tiptap) ist ein fertig gebautes Bundle.

## Lokal starten

Benötigt PHP 8.2+ mit `mysqli` und eine MySQL- oder MariaDB-Datenbank.

```bash
php -S localhost:8080 -t public
```

Dann `http://localhost:8080/setup.php` öffnen und die Datenbankdaten eintragen.

## Aufbau

```
public/          Webroot (nur das hier ist im Browser erreichbar)
  index.php      die App (eine Seite, baut sich per assets/app.js auf)
  login.php, logout.php, oauth.php (Microsoft-Rücksprung), altcha.php, setup.php
  file.php       Anhänge ausliefern (mit Rechteprüfung), preview.php: Vorschaubilder
  export.php     Pinnwand als CSV, Anhänge-ZIP oder Sicherung (Rechte je Exportart)
  userdata.php   Datenauskunft einer Person als ZIP (nur Admins)
  cron.php       CSV-Abgleich per URL (mit geheimem Schlüssel)
  manifest.php   Web-App-Manifest („Zum Startbildschirm hinzufügen“)
  favicon.svg    das Logo (auch in Kopfzeile, Login, Info); favicon.ico, apple-touch-icon.png
  api/           JSON-API, eine Datei je Bereich:
    me.php         wer bin ich?               account.php  eigenes Passwort
    boards.php     Pinnwand-Liste, anlegen    board.php    eine Pinnwand + Spalten
    cards.php      Karten, Anhänge, Links     share.php    Teilen
    admin.php      Verwaltung (nur Admins)
  assets/        app.js, app.css, login.js, about.js, editor.js (Tiptap), altcha/, icons/
                 icons.js: Symbole (Lucide) · fonts/: Inter und Space Grotesk (lokal, keine Google-Fonts)
                 qrcode.js: QR-Codes (qrcode-generator, wird erst bei Bedarf geladen)
src/             PHP-Code (nicht erreichbar)
  bootstrap.php  lädt alles; Projektangaben (Version …), e(), clean_text()
  db.php         mysqli-Verbindung und Helfer q(), one(), all(), val(), tx()
  schema.php     spielt sql/schema.sql ein, Änderungen für Updates
  auth.php       Sitzung, Login (lokal/IMAP/M365), Sperren, require_login() & Co.
  api.php        gemeinsamer Rahmen der API: api_run(), str_in(), fail(), JSON-Ausgabe
  access.php     Rechte auf Pinnwände, Schreib-Link, Gast-Cookie · settings.php · captcha.php (ALTCHA)
  userdelete.php deaktivierte Konten löschen (Pinnwände/Freigaben übertragen)
  boardio.php    Pinnwände kopieren, exportieren (CSV, ZIP, Sicherung), einlesen; Datenauskunft
  richtext.php   Editor-Inhalt prüfen · linkpreview.php · sync.php (CSV)
sql/schema.sql   alle Tabellen (MySQL/MariaDB)
bin/             migrate.php, sync-users.php, year-change.php, unlock.php (für SSH)
config/          config.php (vom Setup geschrieben: nur DB-Zugang), config.sample.php
storage/         uploads/, previews/, sessions/, import/, tmp/ (nicht im Repository)
docs/            diese Dokumentation, Datenschutz-Textbaustein und Screenshots
tools/editor/    Quellcode des Editor-Bundles
tools/icons/     make-icons.js: erzeugt alle Icons aus dem Logo
```

## Regeln für Änderungen am Code

1. **Login-Prüfung ist die erste Zeile** nach den `require`s jeder Datei:
   `$user = require_login();` · `$user = require_admin();` · `$user = allow_guest();` (Gast erlaubt, Rechte werden pro Pinnwand geprüft).
   Dateien ohne Prüfung (login, oauth, altcha, setup, cron, manifest) sagen im Kopfkommentar, warum.
2. **Datenbank nur über `q()`, `one()`, `all()`, `val()`** mit `?`-Platzhaltern (Prepared Statements). Nie Werte direkt in SQL einbauen.
3. **Texteingaben entschärfen:** in der API mit `str_in($in, 'feld', maxLänge)`, sonst mit `clean_text()`. Passwörter werden **nicht** verändert.
4. **Ausgabe:** in PHP-Seiten immer `e($wert)`; in `app.js` nur `textContent` bzw. `el()`, kein `innerHTML`.
5. **Neue API-Aktion:** passenden `case` in `public/api/<bereich>.php` ergänzen; lesende Aktionen in die Liste bei `api_run([...])` eintragen (alle anderen brauchen POST + CSRF). In `app.js` ggf. `apiFile()` ergänzen.
6. **Tabellen ändern:** neue Tabellen in `sql/schema.sql` ergänzen (wird mit `CREATE TABLE IF NOT EXISTS` eingespielt). Neue Spalten in bestehenden Tabellen: in `sql/schema.sql` **und** als `ALTER TABLE` in `run_migrations()` (`src/schema.php`), `SCHEMA_VERSION` erhöhen.
7. **Version:** `APP_VERSION` in `src/bootstrap.php` erhöhen und `CHANGELOG.md` ergänzen.

## Editor neu bauen

`public/assets/editor.js` ist ein Bundle aus [Tiptap](https://tiptap.dev) (MIT). Nur nötig, wenn der Editor geändert wird:

```bash
cd tools/editor
```

```bash
npm install
```

```bash
npm run build
```

Bei neuen Abhängigkeiten `THIRD_PARTY_LICENSES.md` ergänzen.

## Symbole

Die Symbole stammen aus [Lucide](https://lucide.dev) (ISC-Lizenz) und stehen als Pfaddaten in `public/assets/icons.js` –
nur die, die gebraucht werden. Neues Symbol: auf lucide.dev die SVG-Pfade kopieren und unter einem Namen eintragen,
dann `ico('name')` (bzw. `iconBtn('name', 'Beschriftung')` für Knöpfe mit Tooltip) in `app.js` verwenden.

## Logo und Icons ändern

Das Logo steht in `tools/icons/make-icons.js` (ein paar SVG-Zeilen). Danach im Projektordner:

```bash
node tools/icons/make-icons.js
```

Das braucht Node.js mit Playwright und Python mit Pillow. Es erzeugt `favicon.svg`, `favicon.ico`, `apple-touch-icon.png` und die Android-Icons neu.
