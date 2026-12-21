<?php
/**
 * Nutzerabgleich per URL – für All-Inkl-Cronjobs (KAS → Tools → Cronjobs).
 *   https://wand.meine-schule.de/cron.php?key=GEHEIMER_SCHLUESSEL
 * Liest storage/import/nutzer.csv (z. B. per SFTP dort abgelegt).
 * Statt Login-Prüfung: geheimer Schlüssel (cron_key) in der URL.
 */
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
$key = (string)setting('cron_key');
if ($key === '' || !hash_equals($key, (string)($_GET['key'] ?? ''))) {
    http_response_code(403);
    exit("Verboten\n");
}
$file = APP_ROOT . '/storage/import/nutzer.csv';
if (!is_readable($file)) {
    http_response_code(500);
    exit("CSV nicht gefunden: storage/import/nutzer.csv\n");
}
try {
    $r = sync_from_csv((string)file_get_contents($file), [
        'deactivate_missing' => (bool)setting('sync_deactivate_missing'),
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    exit('Fehler: ' . $e->getMessage() . "\n");
}
if (!$r['ok']) {
    http_response_code(500);
    exit(implode("\n", $r['errors']) . "\n");
}
printf(
    "OK %s | neu %d, geändert %d, deaktiviert %d, reaktiviert %d, Klassen +%d/-%d\n",
    date('Y-m-d H:i'), $r['created'], $r['updated'], $r['deactivated'], $r['reactivated'],
    $r['classes_created'], $r['classes_removed']
);
foreach ($r['errors'] as $e) {
    echo "Warnung: $e\n";
}
