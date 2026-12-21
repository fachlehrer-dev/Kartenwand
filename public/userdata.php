<?php
/** Datenauskunft (Art. 15 DSGVO): alles, was zu einer Person gespeichert ist, als ZIP. Nur für Admins. */
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
$admin = require_admin();   // Login-Prüfung: nur Admins
session_write_close();

$t = one('SELECT * FROM users WHERE id = ?', [(int)($_GET['id'] ?? 0)]);
if (!$t) {
    deny(404, 'Konto nicht gefunden');
}
if (!class_exists('ZipArchive')) {
    deny(500, NO_ZIP);
}
@set_time_limit(300);
$name = safe_filename(trim($t['last_name'] . ' ' . $t['first_name']) ?: (string)$t['login'], 60, 'Konto');
send_download(user_data_zip($t), 'Datenauskunft ' . $name . ' ' . date('Y-m-d') . '.zip', 'application/zip');
