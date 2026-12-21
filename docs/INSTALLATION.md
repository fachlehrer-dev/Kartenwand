# Installation und Einrichtung

[← zurück zur Übersicht](../README.md)

- [Voraussetzungen](#voraussetzungen)
- [Installation (Beispiel All-Inkl)](#installation-beispiel-all-inkl)
- [Updates](#updates)
- [Anmeldung: lokal, IMAP, Microsoft 365](#anmeldung-lokal-imap-microsoft-365)
- [Nutzer per CSV abgleichen](#nutzer-per-csv-abgleichen)
- [Automatischer Abgleich (Cronjob)](#automatischer-abgleich-cronjob)
- [Impressum und Datenschutz](#impressum-und-datenschutz)
- [Hilfe bei Problemen](#hilfe-bei-problemen)

## Voraussetzungen

- **PHP 8.2** oder neuer mit den Erweiterungen `mysqli`, `mbstring`, `curl`, `fileinfo`, `openssl` und `zip` (bei Shared Hostern normalerweise vorhanden; `zip` nur für Anhänge-ZIP, Sicherungen und Datenauskunft)
- **MySQL 5.7+** oder **MariaDB 10.3+**
- Apache mit `.htaccess` (bei anderen Webservern die Ordner `src/`, `config/`, `storage/`, `bin/` und `sql/` selbst sperren)
- HTTPS (z. B. Let's Encrypt)

Kein Composer, kein Node.js, keine Hintergrunddienste auf dem Server.

## Installation (Beispiel All-Inkl)

1. **Datenbank anlegen:** KAS → Datenbanken → Neue Datenbank. Name, Benutzer und Passwort notieren.
2. **Dateien hochladen** (SFTP oder SSH), z. B. nach `/www/htdocs/w0xxxxxx/kartenwand/`.
3. **Domain oder Subdomain** (z. B. `wand.meine-schule.de`) auf den Ordner **`kartenwand/public`** zeigen lassen und SSL aktivieren.
   Geht das nicht, darf sie auch auf `kartenwand/` zeigen: Die `.htaccess` leitet nach `public/` um; `src/`, `config/` und `storage/` bleiben gesperrt.
4. **PHP-Version** auf 8.2 oder neuer stellen. `storage/` und `config/` müssen für PHP beschreibbar sein.
5. **Setup aufrufen:** `https://wand.meine-schule.de/setup.php`
   1. **Setup-Code** eingeben. Er liegt nach dem ersten Aufruf in `storage/setup-code.txt` (per SSH: `cat storage/setup-code.txt` oder per SFTP öffnen). So kann nur jemand mit Serverzugang die Installation übernehmen.
   2. **Datenbankdaten** eintragen. Das Setup prüft die Verbindung, schreibt `config/config.php` und legt die Tabellen an.
   3. Lokalen **Admin** anlegen: Vorname, Nachname, Benutzername, Passwort (mind. 12 Zeichen).

   Danach ist das Setup gesperrt.
6. Als Admin anmelden → **Verwaltung → Anmeldung**: IMAP und/oder Microsoft 365 einrichten.
7. **Verwaltung → Allgemein:** Name der Plattform, Links zu Impressum und Datenschutzerklärung.
8. **Verwaltung → CSV-Abgleich:** Nutzerliste hochladen (zuerst als Probelauf).
9. **Upload-Limit:** In den PHP-Einstellungen `upload_max_filesize` und `post_max_size` etwas über die in der Verwaltung eingestellte Größe setzen (Standard 20 MB).

## Updates

1. Sicherung der Datenbank machen (z. B. phpMyAdmin → Exportieren).
2. Alle Dateien ersetzen, **außer** `config/` und `storage/`. Dateien, die es in der neuen Version nicht mehr gibt, löschen.
3. Per SSH im Projektordner:

   ```bash
   php bin/migrate.php
   ```

   Das legt neue Tabellen an und führt nötige Änderungen aus (beliebig oft wiederholbar).

   > **Wichtig bei All-Inkl & Co.:** `php` auf der Kommandozeile ist oft eine **ältere** Version als die,
   > die im KAS für die Webseite eingestellt ist. `php -v` zeigt sie an. Dann die passende Version direkt
   > aufrufen – bei **All-Inkl** `php82 bin/migrate.php`, bei anderen Hostern heißt er z. B. auch `php8.2`
   > (welche es gibt: `compgen -c php | sort -u`). Das gilt für alle Befehle in `bin/`.
   Ohne SSH-Zugang: in phpMyAdmin `sql/schema.sql` einspielen und die Befehle aus `run_migrations()` in `src/schema.php` ausführen.

## Anmeldung: lokal, IMAP, Microsoft 365

Alle drei Wege lassen sich in **Verwaltung → Anmeldung** einzeln ein- und ausschalten. Lokale Admins können sich immer lokal anmelden – man sperrt sich also nicht aus.

### Lokale Konten

Passwörter liegen nur als Hash in der Datenbank. Konten entstehen über den CSV-Abgleich (mit Startpasswort, z. B. Geburtsdatum) oder werden in der Verwaltung von Hand angelegt. Wer sich mit einem Startpasswort anmeldet, muss zuerst ein eigenes festlegen.

### IMAP (Schul-E-Mail)

- Server, Port und Verschlüsselung (SSL, STARTTLS, keine) eintragen, Verbindungstest nutzen.
- **Login-Format**, z. B. `%s@meine-schule.de`: Dann reicht bei der Anmeldung der Teil vor dem @.
- Wer sich per IMAP anmeldet, braucht kein Startpasswort. Ein noch unbenutztes Startpasswort aus der CSV wird bei der ersten IMAP-Anmeldung gelöscht.
- Läuft die Anmeldung **nur** über IMAP: lokale Konten ausschalten. Dann ignoriert der CSV-Abgleich die Passwortspalte.

### Microsoft 365

1. Entra ID → App-Registrierungen → Neue Registrierung, Kontotyp „Nur Konten in diesem Organisationsverzeichnis“.
2. Umleitungs-URI (Plattform **Web**): `https://wand.meine-schule.de/oauth.php` (steht auch in der Verwaltung).
3. Zertifikate & Geheimnisse → Neuer geheimer Clientschlüssel.
4. Tenant-ID, Client-ID und Geheimnis in **Verwaltung → Anmeldung** eintragen und Microsoft 365 einschalten.
5. Der Claim `preferred_username` (meist die UPN bzw. E-Mail) muss zum `login` oder zur `email` aus der CSV passen.

### Schutz beim Login

- **ALTCHA** (Proof-of-Work statt Bilderrätsel, ohne Cookies und ohne Fremddienst) – abschaltbar, Schwierigkeit einstellbar.
- **Sperre pro Benutzername:** nach 3 Fehlversuchen 1 Minute, dann 5, 25, 60 Minuten. Bewusst **keine** Sperre pro IP, weil im Schulnetz alle hinter einer Adresse sitzen.
- Sperren aufheben: Verwaltung → Anmeldung oder per SSH:

  ```bash
  php bin/unlock.php max.muster
  ```

  ```bash
  php bin/unlock.php --all
  ```

## Nutzer per CSV abgleichen

```
login;vorname;nachname;email;rolle;klassen;geburtsdatum
max.muster;Max;Muster;;0;10a|Bio-LK;01.02.2010
anna.lehr;Anna;Lehr;anna.lehr@meine-schule.de;1;10a|10b;
sekretariat;;Sekretariat;;2;;
```

- **Trennzeichen** `;`, `,` oder Tab, **Kodierung** UTF-8 oder Windows-1252 – beides wird erkannt.
- **Spaltennamen:** gängige Alternativen werden erkannt (`benutzername`, `klasse`, `role`, `name` statt Vor-/Nachname …).
- **`rolle`:** `0` = Studierende, `1` = Dozenten, `2` = Verwaltung – oder ein Wort (Schüler, Lehrer, Dozent, Verwaltung …). Die Bezeichnungen sind in der Verwaltung änderbar.
- **`klassen`:** mehrere mit `|` trennen. Die Zuordnung wird bei jedem Abgleich genau so gesetzt.
- **`login`:** womit sich die Person anmeldet. Bei IMAP mit Login-Format `%s@schule.de` reicht der Teil vor dem @.
- **`passwort`** bzw. **`geburtsdatum`** (optional): wird als **Startpasswort** gehasht gespeichert; die Person muss es beim ersten Login ändern.
  - Bei späteren Abgleichen wird es nur neu gesetzt, solange die Person es noch nicht geändert hat (oder wenn „Startpasswörter neu setzen“ gewählt ist).
  - Wird nur übernommen, wenn **lokale Konten** eingeschaltet sind.
- **Probelauf:** In der Verwaltung ist der Haken „Probelauf“ voreingestellt – es wird nur angezeigt, was passieren würde.

Per SSH:

```bash
php bin/sync-users.php nutzer.csv --dry-run -v
```

```bash
php bin/sync-users.php nutzer.csv --deactivate-missing
```

Weitere Option: `--overwrite-passwords`.

**Testimport rückgängig machen** (phpMyAdmin, Admin-Konten bleiben erhalten):

```sql
DELETE FROM board_shares WHERE target_type = 'user' AND target_id IN (SELECT id FROM users WHERE is_admin = 0);
DELETE FROM board_shares WHERE target_type = 'class';
DELETE FROM users WHERE is_admin = 0;
DELETE FROM classes;
DELETE FROM login_locks;
```

## Schuljahreswechsel

Freigaben an eine **Klasse** gelten für alle, die *gerade* in der Klasse sind. Heißt die neue 10a wieder „10a“,
sähe sie nach dem Abgleich die Pinnwände der alten 10a. Deshalb **vor** dem ersten Abgleich des neuen Schuljahres:

1. **Verwaltung → CSV-Abgleich → Schuljahreswechsel → Vorschau** – zeigt, welche Klassenfreigaben umgewandelt werden.
2. **Schuljahreswechsel ausführen** – jede Klassenfreigabe wird zu Einzelfreigaben für die bisherigen Mitglieder
   (mit demselben Recht), danach wird die Klassenfreigabe entfernt.
3. Jetzt die neue CSV abgleichen.

Die alten Klassenmitglieder behalten so ihren Zugriff, die neue Klasse startet ohne alte Pinnwände.
Per SSH: `php bin/year-change.php --dry-run`, danach ohne `--dry-run`.

## Deaktivierte Konten löschen

Wer nicht mehr in der CSV steht, wird beim Abgleich deaktiviert – gelöscht wird nichts automatisch.

- **Einzeln:** Verwaltung → Nutzer → *Bearbeiten* → **Löschen …** (nur bei deaktivierten Konten). Für die eigenen
  Pinnwände wählst du eine neue Eigentümerin / einen neuen Eigentümer für alle und kannst einzelne Pinnwände
  abweichend übertragen oder löschen. Einzelfreigaben auf fremden Pinnwänden lassen sich übertragen oder entfernen.
- **Alle auf einmal:** Verwaltung → Nutzer → **Alle deaktivierten löschen …** – eine Person übernimmt alle Pinnwände
  (oder sie werden gelöscht), Einzelfreigaben werden entfernt.

Karten auf fremden Pinnwänden bleiben in beiden Fällen erhalten; als Verfasser steht danach „ehemaliger Nutzer“.

## Datenauskunft

Verwaltung → Nutzer → *Bearbeiten* → **Datenauskunft → Herunterladen** erzeugt ein ZIP mit allem, was zu der Person
gespeichert ist: Kontodaten, Klassen, eigene Pinnwände, Freigaben für die Person, alle ihre Karten (als `auskunft.json`
und `karten.csv`) und ihre Anhänge. Passwörter sind nur als Hash gespeichert und nicht enthalten.

## Automatischer Abgleich (Cronjob)

1. Die CSV regelmäßig nach `storage/import/nutzer.csv` legen, z. B. per SFTP aus der Schulverwaltungssoftware.
2. Die Cron-Adresse steht in **Verwaltung → CSV-Abgleich** (mit geheimem Schlüssel).
3. Beim Hoster einen Cronjob mit dieser URL anlegen (All-Inkl: KAS → Tools → Cronjobs), z. B. täglich um 5 Uhr.

## Impressum und Datenschutz

In **Verwaltung → Allgemein** die Links zu Impressum und Datenschutzerklärung der Schule eintragen. Sie erscheinen auf der Login-Seite und für Gäste auf öffentlichen Pinnwänden.

Auf der **Login-Seite** führt „Datenschutz“ direkt zur Datenschutzerklärung. **Gäste auf Pinnwänden** sehen beim Klick
zuerst ein Fenster mit den Hinweisen zu Cookies und Speicher (Sitzungscookie, Gast-Cookie bei Schreib-Links, Name im
sessionStorage) und darunter den Link zur Datenschutzerklärung. Ist kein Link eingetragen, zeigt auch die Login-Seite
dieses Fenster.
Alle verwendeten Cookies sind technisch notwendig – ein Cookie-Banner ist nicht nötig.
Einen Textbaustein für die Datenschutzerklärung der Schule gibt es in [DATENSCHUTZ-BAUSTEIN.md](DATENSCHUTZ-BAUSTEIN.md).

## Öffentliche Schreib-Links

In **Verwaltung → Allgemein** legst du fest, welche Rollen Schreib-Links für Gäste ohne Konto anlegen dürfen
(Standard: Dozenten und Verwaltung). Wer keine Pinnwände anlegen darf, darf ohnehin nicht teilen – so können
Schülerinnen und Schüler z. B. gar nicht teilen, wenn „Studierende“ dort nicht angehakt ist.

## Drucken, Exportieren, Sicherungen

Über das Download-Symbol in der Pinnwand: **Drucken / PDF**, **Tabelle (CSV)**, **Alle Anhänge (ZIP)** und **Sicherung**.
Eine Sicherung lässt sich in der Übersicht unter **Neue Pinnwand → Aus Sicherung einlesen …** wieder einlesen – auch auf
einer anderen Kartenwand-Installation. Dabei entsteht immer eine neue Pinnwand; „nur Struktur“ übernimmt nur die Spalten
und die Karten des damaligen Eigentümers (praktisch als Vorlage fürs neue Schuljahr).

Große Sicherungen brauchen passende PHP-Grenzen (`upload_max_filesize`, `post_max_size`, bei All-Inkl im KAS unter
PHP-Einstellungen). Zwischendateien liegen kurz in `storage/tmp/` und werden automatisch aufgeräumt.

## Hilfe bei Problemen

| Problem | Lösung |
|---|---|
| Setup sagt „Setup-Code falsch“ | Code aus `storage/setup-code.txt` kopieren, ohne Leerzeichen |
| Weiße Seite / Fehler 500 | PHP-Version prüfen (8.2+), Fehlerprotokoll des Hosters ansehen |
| Admin hat sich ausgesperrt | `php bin/unlock.php admin` |
| `Parse error … unexpected '=>'` bei `php bin/…` | Kommandozeilen-PHP ist zu alt – bei All-Inkl `php82 bin/…` statt `php bin/…` verwenden (siehe „Updates“) |
| Uploads oder Sicherungen scheitern bei großen Dateien | `upload_max_filesize` und `post_max_size` erhöhen |
| IMAP-Anmeldung geht nicht | Verbindungstest in der Verwaltung, Login-Format prüfen |
