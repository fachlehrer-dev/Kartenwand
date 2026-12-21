<?php
/** Web-App-Manifest („Zum Startbildschirm hinzufügen“) – öffentlich, ohne Login-Prüfung (enthält nur Name und Icons). */
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$name = (string)setting('app_name');
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');
header('X-Content-Type-Options: nosniff');
echo json_encode([
    'name' => $name,
    'short_name' => mb_substr($name, 0, 12),
    'lang' => 'de',
    'start_url' => './',
    'scope' => './',
    'display' => 'standalone',
    'background_color' => '#f6f4ef',
    'theme_color' => '#2f6f5e',
    'icons' => [
        ['src' => 'assets/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => 'assets/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
        ['src' => 'assets/icons/maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ['src' => 'favicon.svg', 'sizes' => 'any', 'type' => 'image/svg+xml'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_PRETTY_PRINT);
