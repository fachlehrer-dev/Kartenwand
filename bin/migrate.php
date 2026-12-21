<?php
/**
 * Legt die Datenbanktabellen an bzw. aktualisiert sie (nach einem Update).
 * Aufruf (SSH):  php bin/migrate.php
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
echo run_migrations() . "\n";
