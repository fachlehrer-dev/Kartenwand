<?php
/** Liefert Kartenanhänge aus – nur mit Lesezugriff auf die Pinnwand. */
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
$user = allow_guest();   // Login-Prüfung (Gast erlaubt, Zugriff wird unten pro Pinnwand geprüft)
session_write_close();

$f = one('SELECT * FROM card_files WHERE id = ?', [(int)($_GET['f'] ?? 0)]);
$board = $f ? one('SELECT * FROM boards WHERE id = ?', [$f['board_id']]) : null;
if (!$f || !$board || board_access($board, $user) < ACCESS_READ) {
    http_response_code(404);
    exit('Nicht gefunden');
}
$path = upload_dir() . '/' . basename((string)$f['path']);
if (!is_file($path)) {
    http_response_code(404);
    exit('Datei fehlt');
}

$mime = (string)$f['mime'];
// Bilder und PDF im Browser zeigen, alles andere (Office, ZIP, …) als Download
$inline = (is_inline_image($mime) || $mime === 'application/pdf') && !isset($_GET['dl']);
$name = (string)$f['name'];
$ascii = preg_replace('/[^\x20-\x7e]/', '_', $name);

header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=86400');
header(sprintf(
    'Content-Disposition: %s; filename="%s"; filename*=UTF-8\'\'%s',
    $inline ? 'inline' : 'attachment',
    str_replace('"', '', $ascii),
    rawurlencode($name)
));
readfile($path);
