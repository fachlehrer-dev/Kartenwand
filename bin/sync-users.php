<?php
/**
 * Nutzerabgleich per Kommandozeile.
 *
 *   php bin/sync-users.php nutzer.csv [--deactivate-missing] [--overwrite-passwords] [--dry-run] [--verbose]
 *
 * Ohne Dateiname wird storage/import/nutzer.csv gelesen.
 *
 * CSV-Format: siehe README.md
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

$args = array_slice($argv, 1);
$file = null;
$opts = ['deactivate_missing' => false, 'dry_run' => false, 'overwrite_passwords' => false];
$verbose = false;
foreach ($args as $a) {
    if ($a === '--deactivate-missing') $opts['deactivate_missing'] = true;
    elseif ($a === '--dry-run') $opts['dry_run'] = true;
    elseif ($a === '--overwrite-passwords') $opts['overwrite_passwords'] = true;
    elseif ($a === '--verbose' || $a === '-v') $verbose = true;
    elseif ($file === null) $file = $a;
}
if ($file === null) {
    $file = APP_ROOT . '/storage/import/nutzer.csv';
}
if ($file === '' || !is_readable($file)) {
    fwrite(STDERR, "Aufruf: php bin/sync-users.php datei.csv [--deactivate-missing] [--overwrite-passwords] [--dry-run] [--verbose]\n");
    exit(2);
}

try {
    $r = sync_from_csv((string)file_get_contents($file), $opts);
} catch (Throwable $e) {
    fwrite(STDERR, 'Fehler: ' . $e->getMessage() . "\n");
    exit(1);
}
if (!$r['ok']) {
    fwrite(STDERR, implode("\n", $r['errors']) . "\n");
    exit(1);
}
printf(
    "%sZeilen: %d | neu: %d | geändert: %d | unverändert: %d | reaktiviert: %d | deaktiviert: %d\n" .
    "Klassen neu: %d, entfernt: %d | Zuordnungen +%d / -%d | Startpasswörter gesetzt: %d\n",
    $r['dry_run'] ? "[PROBELAUF – nichts gespeichert]\n" : '',
    $r['rows'], $r['created'], $r['updated'], $r['unchanged'], $r['reactivated'], $r['deactivated'],
    $r['classes_created'], $r['classes_removed'], $r['memberships_added'], $r['memberships_removed'], $r['passwords_set']
);
if ($verbose) {
    foreach ($r['details'] as $d) echo "  $d\n";
}
foreach ($r['errors'] as $e) {
    fwrite(STDERR, "Warnung: $e\n");
}
