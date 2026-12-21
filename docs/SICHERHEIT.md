# Sicherheit und Datenschutz

[← zurück zur Übersicht](../README.md)

Kartenwand ist für Schulen gedacht. Deshalb laufen alle Daten auf dem eigenen Server, und es werden keine Fremddienste eingebunden.

## Anmeldung

- **Passwörter** werden nur als `password_hash` (bcrypt) gespeichert.
- **Startpasswörter** (z. B. Geburtsdatum aus der CSV) müssen beim ersten Login ersetzt werden. Ein Datum, reine Ziffern oder der eigene Name werden als neues Passwort abgelehnt.
- Wer sich per IMAP oder Microsoft 365 anmeldet, braucht kein lokales Passwort. Ein unbenutztes Startpasswort wird dann gelöscht und bleibt nicht als leicht zu erratender Zweitzugang bestehen.
- **ALTCHA v3** gegen Bots: Proof-of-Work mit HMAC-signierter Aufgabe, jede Lösung gilt nur einmal. Ohne Cookies und ohne Fremddienst.
- **Sperre nach Fehlversuchen** (lokal, IMAP und Passwortwechsel):
  - pro Benutzername nach **3 Fehlversuchen** eine kurze Sperre, jede weitere 5× so lang: 1 → 5 → 25 → 60 Minuten (einstellbar). „max“ und „max@schule.de“ gelten als dasselbe Konto.
  - Bewusst **keine Sperre pro IP**: Im Schulnetz teilen sich alle eine Adresse (NAT). Ein paar Tippfehler würden sonst die ganze Schule aussperren.
  - Während einer Sperre wird auch das richtige Passwort abgelehnt, und der **IMAP-Server wird gar nicht gefragt**. Jeder Fehlversuch dauert zusätzlich etwa 1 Sekunde.
  - Sperren stehen im Fehlerprotokoll und unter Verwaltung → Anmeldung. Dort lassen sie sich aufheben, notfalls per SSH mit `php bin/unlock.php`.
- **Setup** nur mit Setup-Code aus `storage/setup-code.txt` – also nur mit Zugang zum Server. Danach ist es gesperrt.

## Sitzung und Zugriff

- CSRF-Schutz für alle schreibenden Aktionen. Session-Cookies mit HttpOnly, SameSite=Lax und bei HTTPS Secure.
- Strikte **Content-Security-Policy**: nur eigene Skripte, keine eingebetteten Fremdinhalte außer YouTube (erst nach Klick, über youtube-nocookie).
- Jede Datei prüft als Erstes die Anmeldung (`require_login()`, `require_admin()` oder `allow_guest()`). Rechte auf Pinnwände werden bei jedem Zugriff serverseitig geprüft.
- **Deaktivierte Konten** verlieren den Zugriff sofort. **Admins** sehen fremde Pinnwände standardmäßig nicht.
- **Allgemeiner Link** und **Schreib-Link** sind getrennt: Wer nur den allgemeinen Link hat, kann nie schreiben. Der Schreib-Link enthält einen eigenen 128-Bit-Zufallscode, lässt sich jederzeit erneuern (der alte gilt sofort nicht mehr) und wird nur dem Eigentümer angezeigt. Welche Rollen Schreib-Links anlegen dürfen, legt der Admin fest; ohne Erlaubnis sind bestehende Links wirkungslos.
- **Gäste** (Schreib-Link) bearbeiten nur ihre eigenen Karten – erkannt am Cookie `kw_guest` (Zufallskennung; gespeichert wird nur deren SHA-256-Wert) – und sind mengenbegrenzt. Anhänge nur, wenn der Eigentümer sie erlaubt: nur Bilder (Inhalt wird geprüft), max. 5 MB, höchstens 3 je Karte.
- **Gelöschte Konten**: Pinnwände und Einzelfreigaben werden übertragen oder entfernt, Karten auf fremden Pinnwänden bleiben mit dem Verfasser „ehemaliger Nutzer“ – der Name wird nicht weiter gespeichert.

- **Exporte:** Drucken und CSV darf, wer die Pinnwand sehen darf (auch Gäste). Das **ZIP mit allen Anhängen** und die
  **Sicherung** nur angemeldete Personen mit Schreibrecht – Gäste mit Schreib-Link nicht. **Kopieren** setzt das Recht
  voraus, Pinnwände anzulegen; „nur Struktur“ reicht Lesezugriff, „alles“ (mit den Karten anderer) erst Schreibrecht.
  Die **Datenauskunft** dürfen nur Admins erstellen.

## Eingaben und Ausgaben (XSS)

- **Texteingaben werden entschärft:** Titel, Namen, CSV, Einstellungen, Dateinamen, Editor-Text und Link-Vorschauen laufen durch `clean_text()`. HTML-Tags, Kommentare, Steuerzeichen und unsichtbare Richtungszeichen werden entfernt. Normaler Text wie „3 < 5“ bleibt erhalten.
- **Ausgaben werden sicher geschrieben:** PHP mit `e()`, JSON mit `JSON_HEX_TAG`, im Browser nur über `textContent` – nie `innerHTML`.
- **Kartentext** wird als JSON gespeichert und serverseitig gegen eine feste Liste erlaubter Elemente geprüft. Links nur `http`, `https` und `mailto`.
- **Datenbank** nur über Prepared Statements (mysqli).
- **CSV-Export:** Zellen, die mit `=`, `+`, `-` oder `@` beginnen, bekommen ein `'` davor – Excel führt sie dann nicht als Formel aus.
- **Sicherungen einlesen:** Jede Angabe wird wie eine normale Eingabe geprüft (Text entschärft, Farben und Links gegen
  feste Listen). Dateien nur mit erlaubter Endung und Größe; Pfade aus dem ZIP werden nie zum Speichern benutzt.
  Freigaben, Links und Konten werden nicht übernommen.

## Dateien

- Uploads liegen **außerhalb des Webroots** und werden nur nach Rechteprüfung ausgeliefert.
- Nur erlaubte Dateiendungen. Bilder und PDF werden angezeigt, **Office- und ZIP-Dateien immer als Download**. PHP, HTML, SVG, JavaScript und ausführbare Dateien lassen sich auch in der Verwaltung nicht freischalten.

## Link-Vorschau

- Der Server ruft nur öffentliche Adressen ab: keine internen IPs, DNS fest angepinnt, Weiterleitungen geprüft, Größenlimit.
- Vorschaubilder werden lokal gespeichert, damit Besucher keine fremden Server kontaktieren.
- Die Link-Vorschau ist in der Verwaltung abschaltbar.

## Sicherheitslücke gefunden?

Bitte **nicht** als öffentliches Issue melden, sondern per E-Mail an fred@fachlehrer.dev.
