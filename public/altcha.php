<?php
/** Liefert eine neue ALTCHA-Aufgabe (JSON) für das Login-Widget – öffentlich (vor dem Login). */
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo json_encode(altcha_challenge(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
