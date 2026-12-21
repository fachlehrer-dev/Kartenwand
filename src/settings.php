<?php
declare(strict_types=1);

/* ------------------------------------------------------------------ *
 * Einstellungen (in der Datenbank, im Admin-Bereich änderbar)
 * ------------------------------------------------------------------ */

/** Standardwerte und Typen aller Einstellungen. */
function settings_schema(): array
{
    return [
        // Allgemein
        'app_name' => ['string', 'Kartenwand'],
        'base_url' => ['string', ''],
        'imprint_url' => ['string', ''],     // Link zum Impressum (Login-Seite, Gäste)
        'privacy_url' => ['string', ''],     // Link zur Datenschutzerklärung
        'role_names' => ['json', [0 => 'Studierende', 1 => 'Dozenten', 2 => 'Verwaltung']],
        'create_roles' => ['json', [1, 2]],
        'public_write_roles' => ['json', [1, 2]],   // Rollen, die öffentliche Schreib-Links anlegen dürfen
        'admins_manage_all_boards' => ['bool', false],

        // Anmeldung
        'auth_local_enabled' => ['bool', true],     // lokale Konten (Passwort in der DB)
        'auth_imap_enabled' => ['bool', false],
        'auth_m365_enabled' => ['bool', false],
        'allow_unknown_users' => ['bool', false],
        'default_role' => ['int', 0],
        'login_max_attempts' => ['int', 3],     // Fehlversuche pro Konto bis zur Sperre
        'login_lock_minutes' => ['int', 1],     // erste Sperre; jede weitere ×5 (max. 60 min)
        'min_password_length' => ['int', 8],

        'imap_label' => ['string', 'Schul-E-Mail'],
        'imap_host' => ['string', ''],
        'imap_port' => ['int', 993],
        'imap_encryption' => ['string', 'ssl'],     // ssl | starttls | none
        'imap_verify_cert' => ['bool', true],
        'imap_login_format' => ['string', '%s'],

        'm365_label' => ['string', 'Microsoft 365'],
        'm365_tenant' => ['string', ''],
        'm365_client_id' => ['string', ''],
        'm365_client_secret' => ['secret', ''],
        'm365_identity_claim' => ['string', 'preferred_username'],

        // Bot-Schutz beim Login
        'captcha_mode' => ['string', 'altcha'],     // altcha | off
        'altcha_difficulty' => ['string', 'mittel'], // leicht | mittel | hoch
        'altcha_hmac_key' => ['secret', ''],
        'altcha_key_sig_key' => ['secret', ''],

        // Dateien
        'upload_max_mb' => ['int', 20],
        'upload_ext' => ['string', 'jpg,jpeg,png,gif,webp,heic,pdf,doc,docx,dot,dotx,xls,xlsx,xlsm,csv,ppt,pptx,pps,ppsx,odt,ods,odp,odg,rtf,txt,md,zip,mp3,m4a,wav,mp4,mov,ggb'],
        'link_previews' => ['bool', true],

        // Nutzerabgleich
        'sync_deactivate_missing' => ['bool', true],
        'sync_overwrite_passwords' => ['bool', false],
        'cron_key' => ['secret', ''],
    ];
}

function settings_all(): array
{
    static $cache = null;
    if ($cache !== null && empty($GLOBALS['__settings_dirty'])) {
        return $cache;
    }
    $GLOBALS['__settings_dirty'] = false;
    $raw = [];
    try {
        foreach (all('SELECT k, v FROM settings') as $r) {
            $raw[$r['k']] = $r['v'];
        }
    } catch (mysqli_sql_exception $e) {
        // Tabelle existiert noch nicht (Setup)
    }
    $cache = [];
    foreach (settings_schema() as $k => [$type, $default]) {
        $cache[$k] = array_key_exists($k, $raw) ? settings_decode($type, $raw[$k], $default) : $default;
    }
    return $cache;
}

function setting(string $key)
{
    $all = settings_all();
    if (!array_key_exists($key, $all)) {
        throw new InvalidArgumentException("Unbekannte Einstellung: $key");
    }
    return $all[$key];
}

function settings_decode(string $type, string $v, $default)
{
    switch ($type) {
        case 'bool': return $v === '1';
        case 'int': return (int)$v;
        case 'json':
            $d = json_decode($v, true);
            return is_array($d) ? $d : $default;
        default: return $v;
    }
}

/** Speichert Werte (nur bekannte Schlüssel). Leere 'secret'-Werte überschreiben nichts. */
function settings_save(array $values): void
{
    $schema = settings_schema();
    tx(function () use ($values, $schema) {
        foreach ($values as $k => $v) {
            if (!isset($schema[$k])) {
                continue;
            }
            $type = $schema[$k][0];
            if ($type === 'secret' && ($v === null || $v === '')) {
                continue;
            }
            $enc = match ($type) {
                'bool' => $v ? '1' : '0',
                'int' => (string)(int)$v,
                'json' => json_encode($v, JSON_UNESCAPED_UNICODE),
                'secret' => (string)$v,                       // Geheimnisse unverändert
                default => clean_text($v, 2000, false),       // Texte entschärfen
            };
            if (one('SELECT k FROM settings WHERE k = ?', [$k])) {
                q('UPDATE settings SET v = ? WHERE k = ?', [$enc, $k]);
            } else {
                q('INSERT INTO settings (k, v) VALUES (?, ?)', [$k, $enc]);
            }
        }
    });
    $GLOBALS['__settings_dirty'] = true;
}

/** Für den Admin-Bereich: alle Werte, Geheimnisse nur als „gesetzt ja/nein“. */
function settings_public(): array
{
    $out = [];
    foreach (settings_schema() as $k => [$type]) {
        if (in_array($k, ['altcha_hmac_key', 'altcha_key_sig_key'], true)) {
            continue;
        }
        $v = setting($k);
        $out[$k] = $type === 'secret' ? ['set' => $v !== ''] : $v;
    }
    return $out;
}

/** Erzeugt fehlende Schlüssel (ALTCHA, Cron). */
function settings_ensure_secrets(): void
{
    $new = [];
    foreach (['altcha_hmac_key', 'altcha_key_sig_key', 'cron_key'] as $k) {
        if (setting($k) === '') {
            $new[$k] = bin2hex(random_bytes(24));
        }
    }
    if ($new) {
        settings_save($new);
    }
}

function role_names(): array
{
    $r = setting('role_names');
    $out = [];
    foreach ([0, 1, 2] as $i) {
        $out[$i] = (string)($r[$i] ?? $r[(string)$i] ?? ['Studierende', 'Dozenten', 'Verwaltung'][$i]);
    }
    return $out;
}

function role_name(int $role): string
{
    return role_names()[$role] ?? ('Rolle ' . $role);
}

function allowed_upload_ext(): array
{
    return array_values(array_filter(array_map(
        fn($e) => strtolower(trim($e, " .\t")),
        explode(',', (string)setting('upload_ext'))
    )));
}
