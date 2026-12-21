<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

// Projektangaben (Info-Dialog, Login-Seite)
const APP_VERSION = '1.0.0';
const APP_ABOUT = [
    'name' => 'Kartenwand',
    'version' => APP_VERSION,
    'license' => 'MIT',
    'download' => 'https://github.com/fachlehrer-dev/Kartenwand',
    'website' => 'https://fachlehrer.dev/Kartenwand',
    'author' => 'Fred Maier',
    'publisher' => 'IFL Bayreuth',
    'contact' => 'fred@fachlehrer.dev',
];

const ACCESS_NONE = 0;
const ACCESS_READ = 1;
const ACCESS_WRITE = 2;
const ACCESS_OWNER = 3;

/** Pfad der config.php (Datenbankzugang) – für Tests per Umgebungsvariable änderbar. */
function config_file(): string
{
    return getenv('KARTENWAND_CONFIG') ?: APP_ROOT . '/config/config.php';
}

$GLOBALS['__CONFIG'] = is_file(config_file()) ? require config_file() : null;

if ($GLOBALS['__CONFIG'] === null && !defined('KW_SETUP')) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "config/config.php fehlt – bitte zuerst setup.php im Browser aufrufen.\n");
        exit(1);
    }
    header('Location: setup.php');
    exit;
}

/** Wert aus config.php per Punkt-Pfad, z. B. cfg('db.dsn'). */
function cfg(string $path, $default = null)
{
    $v = $GLOBALS['__CONFIG'];
    foreach (explode('.', $path) as $k) {
        if (!is_array($v) || !array_key_exists($k, $v)) {
            return $default;
        }
        $v = $v[$k];
    }
    return $v;
}

date_default_timezone_set((string)cfg('timezone', 'Europe/Berlin'));
mb_internal_encoding('UTF-8');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/captcha.php';
require_once __DIR__ . '/access.php';
require_once __DIR__ . '/richtext.php';
require_once __DIR__ . '/sync.php';
require_once __DIR__ . '/userdelete.php';
require_once __DIR__ . '/boardio.php';

/** Anzeigename aus Vor- und Nachname. */
function display_name(array $u): string
{
    $n = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
    return $n !== '' ? $n : (string)($u['login'] ?? '');
}

/** Gemeinsame Sicherheits-Header für HTML-Seiten. */
/** Impressum und Datenschutzerklärung (in der Verwaltung eingetragen). Rückgabe: [[Bezeichnung, URL], …] */
function legal_links(): array
{
    $out = [];
    foreach (['imprint_url' => 'Impressum', 'privacy_url' => 'Datenschutz'] as $key => $label) {
        $url = (string)setting($key);
        if (preg_match('~^https?://~i', $url)) {
            $out[] = ['label' => $label, 'url' => $url];
        }
    }
    return $out;
}

/**
 * Ergänzende Hinweise zu Cookies und Speicher – erscheinen beim Klick auf „Datenschutz“
 * (Login-Seite und Gäste), zusammen mit dem Link zur Datenschutzerklärung der Schule.
 * Reiner Text; die Ausgabe wird überall entschärft.
 */
function privacy_notes(): array
{
    $hours = (int)cfg('session_hours', 10);
    return [
        'intro' => 'Diese Plattform setzt keine Tracking- oder Werbe-Cookies und bindet keine Dienste Dritter ein. '
            . 'Verwendet werden nur technisch notwendige Speicher (§ 25 Abs. 2 Nr. 2 TDDDG) – dafür ist keine Einwilligung nötig.',
        'items' => [
            ['KWSESS (Sitzungscookie)', 'Hält die Anmeldung bzw. den Zugang zu einer Pinnwand und schützt Formulare vor Missbrauch (CSRF). '
                . "Wird beim Schließen des Browsers gelöscht, spätestens nach {$hours} Stunden ohne Aktivität ungültig."],
            ['kw_guest (Cookie, nur bei Schreib-Links)', 'Wird erst gesetzt, wenn du ohne Konto über einen öffentlichen Schreib-Link eine Karte anlegst. '
                . 'Enthält eine Zufallskennung, damit du deine eigenen Karten in diesem Browser bearbeiten und löschen kannst. '
                . 'Auf dem Server wird nur ein daraus berechneter Prüfwert gespeichert. Läuft nach ' . GUEST_COOKIE_DAYS . ' Tagen ab.'],
            ['Name (sessionStorage, kein Cookie)', 'Ein freiwillig angegebener Name bleibt nur in diesem Browser-Tab gespeichert, bis du ihn schließt. '
                . 'Auf den Karten erscheint er als Verfasser.'],
            ['Druckeinstellungen (localStorage, kein Cookie)', 'Wenn du eine Pinnwand druckst, merkt sich der Browser deine Auswahl '
                . '(z. B. „Titel und Text“, „untereinander“) für das nächste Mal. Sie wird nicht an den Server übertragen; '
                . 'löschen lässt sie sich über die Website-Daten des Browsers.'],
            ['Bot-Schutz bei der Anmeldung', 'ALTCHA rechnet eine kleine Aufgabe im Browser – ohne Cookies und ohne externe Dienste.'],
        ],
    ];
}

/** Info-Block (Name, Version, Lizenz, Links, Autor) als HTML – für die Login-Seite. */
function about_html(): string
{
    $a = APP_ABOUT;
    $link = fn(string $url, string $text = '') => '<a href="' . e($url) . '" target="_blank" rel="noopener">' . e($text ?: $url) . '</a>';
    return '<div class="about">'
        . '<div class="about-logo" aria-hidden="true"></div>'
        . '<h3>' . e($a['name']) . '</h3><p class="about-ver">Version ' . e($a['version']) . '</p>'
        . '<p>Dieses Projekt wurde unter der ' . e($a['license']) . '-Lizenz auf GitHub veröffentlicht.</p>'
        . '<dl><dt>Download</dt><dd>' . $link($a['download']) . '</dd>'
        . '<dt>Weitere Informationen</dt><dd>' . $link($a['website']) . '</dd></dl>'
        . '<hr><p>Entwickelt von ' . e($a['author']) . '</p><p>Herausgegeben von ' . e($a['publisher']) . '</p>'
        . '<p>Kontakt: ' . $link('mailto:' . $a['contact'], $a['contact']) . '</p></div>';
}

/** Favicon, Homescreen-Icons und Web-App-Manifest – für den <head> jeder Seite. */
function icon_tags(): string
{
    return '<link rel="icon" href="favicon.ico" sizes="48x48">' . "\n"
        . '<link rel="icon" href="favicon.svg" type="image/svg+xml">' . "\n"
        . '<link rel="apple-touch-icon" href="apple-touch-icon.png">' . "\n"
        . '<link rel="manifest" href="manifest.php">' . "\n"
        . '<meta name="theme-color" content="#2f6f5e">' . "\n"
        . '<meta name="apple-mobile-web-app-title" content="' . e((string)setting('app_name')) . '">' . "\n";
}

function html_headers(string $csp): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Content-Security-Policy: ' . $csp);
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: SAMEORIGIN');
}

/* ------------------------------------------------------------------ *
 * Schutz vor XSS – zwei Regeln:
 *  1. Eingaben entschärfen: clean_text() für jeden Text, der gespeichert wird.
 *  2. Ausgaben maskieren: e() in PHP-Seiten, textContent in JavaScript
 *     (nie innerHTML), JSON mit JSON_HEX_TAG.
 * ------------------------------------------------------------------ */

/** HTML-Ausgabe maskieren: <?= e($text) ?> */
function e($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Texteingabe entschärfen:
 *  - ungültiges UTF-8 ersetzen, Steuerzeichen und unsichtbare Richtungszeichen entfernen
 *  - HTML-Tags und Kommentare entfernen (<script>, <img onerror=…>, <!-- … --> …)
 *  - Leerraum am Rand entfernen, auf $max Zeichen kürzen
 * „3 < 5“ oder „a & b“ bleiben erhalten – die Ausgabe wird ohnehin maskiert.
 */
function clean_text($v, int $max = 10000, bool $multiline = true, bool $trim = true): string
{
    if (!is_scalar($v)) {
        return '';
    }
    $s = mb_convert_encoding((string)$v, 'UTF-8', 'UTF-8');
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $s) ?? '';
    if (!$multiline) {
        $s = str_replace(["\n", "\t"], ' ', $s);
    }
    $s = preg_replace('/<!--.*?(-->|$)/s', '', $s) ?? '';
    // HTML-Tags entfernen: <b>, </b>, <br/>, <img src=…>, <!DOCTYPE>, PHP-Tags.
    // Normaler Text wie „3 < 5“ oder „a<b dann c>d“ bleibt erhalten.
    $s = preg_replace('#<\s*/?\s*[a-z][a-z0-9-]*(\s*/?\s*>|[\s/][^<>]*=[^<>]*>?)#i', '', $s) ?? '';
    $s = preg_replace('#<[!?][^<>]*>#', '', $s) ?? '';
    if ($trim) {
        $s = trim($s);
    }
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
}
