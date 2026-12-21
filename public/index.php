<?php
/** Startseite der App (Single-Page). Gäste dürfen öffentliche Pinnwände sehen. */
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
$user = allow_guest(true);   // Login-Prüfung (Gast erlaubt; Passwortwechsel zeigt die App selbst)
csrf_token();
session_write_close();

header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-src https://www.youtube-nocookie.com; frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
$name = htmlspecialchars((string)setting('app_name'), ENT_QUOTES);
$v = (string)@filemtime(__DIR__ . '/assets/app.js');
?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $name ?></title>
<?= icon_tags() ?><link rel="stylesheet" href="assets/app.css?v=<?= $v ?>">
</head>
<body>
<div id="app"><div class="loading">Lädt …</div></div>
<script src="assets/icons.js?v=<?= $v ?>"></script>
<script src="assets/app.js?v=<?= $v ?>"></script>
</body>
</html>
