<?php
/**
 * Exporte einer Pinnwand als Download:
 *   ?slug=…&type=csv     Karten als Tabelle        – alle, die die Pinnwand sehen dürfen (auch Gäste)
 *   ?slug=…&type=files   ZIP mit allen Anhängen    – nur angemeldet und mit Schreibrecht
 *   ?slug=…&type=backup  Sicherung zum Einlesen    – nur angemeldet und mit Schreibrecht
 * (Drucken läuft ganz im Browser.)
 */
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
$user = allow_guest();   // Login-Prüfung (Gast erlaubt, Rechte werden unten pro Pinnwand und Exportart geprüft)
session_write_close();

$board = board_by_slug((string)($_GET['slug'] ?? ''));
$acc = $board ? board_access($board, $user) : ACCESS_NONE;
if (!$board || $acc < ACCESS_READ) {
    deny($user ? 404 : 401, 'Pinnwand nicht gefunden');
}
$type = (string)($_GET['type'] ?? '');
$name = safe_filename((string)$board['title'], 60, 'Pinnwand');
$date = date('Y-m-d');

if ($type === 'csv') {
    $tmp = tmp_file();
    file_put_contents($tmp, board_csv($board));
    send_download($tmp, $name . ' ' . $date . '.csv', 'text/csv; charset=utf-8');
}

if ($type === 'files' || $type === 'backup') {
    // ZIP mit allen Abgaben bzw. komplette Sicherung: nicht für Gäste und nicht nur mit Lesezugriff
    if (!$user || $acc < ACCESS_WRITE) {
        deny(403, 'Diesen Export dürfen nur der Eigentümer und Personen mit Schreibrecht nutzen.');
    }
    if (!class_exists('ZipArchive')) {
        deny(500, NO_ZIP);
    }
    @set_time_limit(300);
    if ($type === 'files') {
        $zip = board_files_zip($board);
        if ($zip === null) {
            deny(404, 'Diese Pinnwand hat keine Anhänge.');
        }
        send_download($zip, 'Anhänge ' . $name . ' ' . $date . '.zip', 'application/zip');
    }
    send_download(board_backup_zip($board), 'Sicherung ' . $name . ' ' . $date . '.zip', 'application/zip');
}

deny(400, 'Unbekannte Exportart');
