<?php
/** Liefert lokal gespeicherte Vorschaubilder von Links aus. */
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/linkpreview.php';
allow_guest();   // Login-Prüfung (Gast erlaubt: Vorschaubilder öffentlicher Pinnwände)
session_write_close();

$h = (string)($_GET['h'] ?? '');
if (!preg_match('/^[a-f0-9]{64}\.(jpg|png|gif|webp)$/', $h, $m) || !is_file(preview_dir() . '/' . $h)) {
    http_response_code(404);
    exit;
}
$mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'][$m[1]];
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=604800, immutable');
readfile(preview_dir() . '/' . $h);
