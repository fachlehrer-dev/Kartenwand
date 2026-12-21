<?php
/**
 * Hebt eine Login-Sperre auf (z. B. wenn der einzige Admin gesperrt ist).
 *   php bin/unlock.php admin          – Sperre für ein Konto aufheben
 *   php bin/unlock.php --all          – alle Sperren aufheben
 */
declare(strict_types=1);

// Vor allem anderen: Die Kommandozeile nutzt beim Hoster oft eine ältere PHP-Version als die Webseite.
if (PHP_VERSION_ID < 80200) {
    fwrite(STDERR, 'Kartenwand braucht PHP 8.2 oder neuer – diese Kommandozeile nutzt PHP ' . PHP_VERSION . ".\n"
        . "Bitte die passende Version direkt aufrufen, z. B. bei All-Inkl:  php82 " . 'bin/' . basename(__FILE__) . "\n"
        . "Welche Versionen es gibt:  compgen -c php | sort -u\n");
    exit(1);
}
require __DIR__ . '/../src/bootstrap.php';

$arg = $argv[1] ?? '';
if ($arg === '') {
    fwrite(STDERR, "Aufruf: php bin/unlock.php <login> | --all\n");
    exit(1);
}
if ($arg === '--all') {
    q('DELETE FROM login_locks');
    echo "Alle Sperren aufgehoben.\n";
} else {
    login_unlock($arg);
    echo "Sperre für „{$arg}“ aufgehoben.\n";
}
