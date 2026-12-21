<?php
/**
 * Schuljahreswechsel per Kommandozeile – VOR dem Import der neuen Klassenliste.
 * Wandelt alle Klassenfreigaben in Einzelfreigaben für die aktuellen Klassenmitglieder um.
 *
 *   php bin/year-change.php --dry-run     nur anzeigen
 *   php bin/year-change.php               ausführen
 */
declare(strict_types=1);

// Vor allem anderen: Die Kommandozeile nutzt beim Hoster oft eine ältere PHP-Version als die Webseite.
if (PHP_VERSION_ID < 80200) {
    fwrite(STDERR, 'Kartenwand braucht PHP 8.2 oder neuer – diese Kommandozeile nutzt PHP ' . PHP_VERSION . ".\n"
        . "Bitte die passende Version direkt aufrufen, z. B. bei All-Inkl:  php82 " . 'bin/' . basename(__FILE__) . "\n"
        . "Welche Versionen es gibt:  compgen -c php | sort -u\n");
    exit(1);
}

if (PHP_SAPI !== 'cli') {
    exit("Nur per Kommandozeile.\n");
}
require __DIR__ . '/../src/bootstrap.php';

$dry = in_array('--dry-run', $argv, true);
$r = year_change($dry);
foreach ($r['details'] as $d) {
    echo $d, "\n";
}
echo ($dry ? 'Probelauf: ' : ''), "{$r['class_shares']} Klassenfreigaben auf {$r['boards']} Pinnwänden → {$r['user_shares']} Einzelfreigaben.\n";
