<?php
declare(strict_types=1);

/**
 * Legt fehlende Tabellen aus sql/schema.sql an (wiederholbar).
 * Wird von setup.php und bin/migrate.php benutzt.
 */

const SCHEMA_VERSION = 6;

function run_migrations(): string
{
    $sql = (string)file_get_contents(APP_ROOT . '/sql/schema.sql');
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);          // Kommentarzeilen
    $sql = preg_replace('/\s--[^\n]*$/m', '', $sql);         // Kommentare am Zeilenende
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        db()->query($stmt);
    }

    // Spätere Änderungen am Schema hier als ALTER TABLE ergänzen und SCHEMA_VERSION erhöhen.
    // v4: IP-Sperre entfernt (Schulnetz hinter NAT)
    db()->query('DROP TABLE IF EXISTS login_attempts');
    q("DELETE FROM login_locks WHERE k LIKE 'i:%'");
    q("DELETE FROM settings WHERE k = 'max_failed_logins'");
    // v5: allgemeiner Link + getrennter Schreib-Link, Gast-Kennung auf Karten
    if (!column_exists('boards', 'write_token')) {
        db()->query('ALTER TABLE boards ADD COLUMN write_token VARCHAR(64) NULL UNIQUE AFTER public_mode');
    }
    if (!column_exists('boards', 'guest_uploads')) {
        db()->query('ALTER TABLE boards ADD COLUMN guest_uploads TINYINT NOT NULL DEFAULT 0 AFTER write_token');
    }
    if (!column_exists('cards', 'guest_key')) {
        db()->query('ALTER TABLE cards ADD COLUMN guest_key CHAR(64) NULL AFTER author_name');
    }
    // „öffentlich · schreiben“ (alt) → öffentlich lesen + eigener Schreib-Link
    foreach (all('SELECT id FROM boards WHERE public_mode = 2') as $b) {
        q('UPDATE boards SET public_mode = 1, write_token = ? WHERE id = ?', [new_write_token(), $b['id']]);
    }
    if (val("SELECT v FROM settings WHERE k = 'allow_public_write'") !== null) {
        if (val("SELECT v FROM settings WHERE k = 'allow_public_write'") === '0') {
            settings_save(['public_write_roles' => []]);
        }
        q("DELETE FROM settings WHERE k = 'allow_public_write'");
    }
    // v6: Hinweis auf „+“ bei neu angelegten Pinnwänden (bestehende bekommen ihn nicht)
    if (!column_exists('boards', 'intro_open')) {
        db()->query('ALTER TABLE boards ADD COLUMN intro_open TINYINT NOT NULL DEFAULT 0 AFTER writers_manage_columns');
    }
    q("INSERT INTO meta (k, v) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)", [(string)SCHEMA_VERSION]);
    settings_ensure_secrets();
    return 'Datenbank ist bereit (Schema v' . SCHEMA_VERSION . ').';
}

function column_exists(string $table, string $column): bool
{
    return val(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$table, $column]
    ) > 0;
}
