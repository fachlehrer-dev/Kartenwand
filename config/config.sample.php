<?php
/**
 * Kartenwand – Datenbankzugang
 *
 * Normalerweise schreibt der Setup-Assistent (setup.php) diese Datei selbst.
 * Nur wenn der Webserver nicht nach config/ schreiben darf: als config/config.php
 * kopieren, anpassen und hochladen.
 *
 * Alle anderen Einstellungen (Anmeldung über IMAP / Microsoft 365, Captcha, Rollen,
 * Uploads …) stehen in der Datenbank und werden im Admin-Bereich geändert.
 */
return [
    // All-Inkl: Host „localhost“, Daten aus dem KAS unter „Datenbanken“
    'db' => [
        'host' => 'localhost',
        'name' => 'd0xxxxxx',
        'user' => 'd0xxxxxx',
        'password' => 'GEHEIM',
    ],
    'timezone' => 'Europe/Berlin',
    'session_hours' => 10,
];
