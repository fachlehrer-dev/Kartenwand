<?php
declare(strict_types=1);

/* ------------------------------------------------------------------ *
 * Rechte auf Pinnwände
 *
 *  ACCESS_OWNER (3): Eigentümer – Einstellungen, Teilen, Löschen
 *  ACCESS_WRITE (2): Karten (und ggf. Spalten) anlegen/bearbeiten
 *  ACCESS_READ  (1): nur lesen
 *
 *  Quellen: Eigentümer, Freigaben an Nutzer / Klasse / Rolle,
 *  allgemeiner Link (public_mode 1 = öffentlich lesen, auch ohne Login)
 *  und öffentlicher Schreib-Link (#/w/<write_token>, auch ohne Login).
 *  Es gilt immer das höchste Recht.
 * ------------------------------------------------------------------ */

function board_by_slug(string $slug): ?array
{
    if (!preg_match('/^[a-f0-9]{8,64}$/', $slug)) {
        return null;
    }
    return one('SELECT * FROM boards WHERE slug = ?', [$slug]);
}

function board_access(array $board, ?array $user): int
{
    $level = ACCESS_NONE;
    if ($user) {
        if ((int)$board['owner_id'] === (int)$user['id']) {
            return ACCESS_OWNER;
        }
        if (is_admin($user) && setting('admins_manage_all_boards')) {
            return ACCESS_OWNER;
        }
        $w = val(
            "SELECT MAX(can_write) FROM board_shares
             WHERE board_id = ? AND (
                   (target_type = 'user'  AND target_id = ?)
                OR (target_type = 'role'  AND target_id = ?)
                OR (target_type = 'class' AND target_id IN (SELECT class_id FROM class_members WHERE user_id = ?))
             )",
            [(int)$board['id'], (int)$user['id'], (int)$user['role'], (int)$user['id']]
        );
        if ($w !== null) {
            $level = (int)$w === 1 ? ACCESS_WRITE : ACCESS_READ;
        }
    }
    $level = max($level, (int)$board['public_mode'] === 1 ? ACCESS_READ : ACCESS_NONE);
    if (write_link_unlocked($board)) {
        $level = max($level, ACCESS_WRITE);
    }
    return $level;
}

/* ------------------------------------------------------------------ *
 * Öffentlicher Schreib-Link
 *
 * Wer #/w/<token> öffnet, schickt den Token einmal mit (board_get);
 * danach merkt sich die Sitzung den Token für diese Pinnwand. Wird der
 * Link erneuert oder abgeschaltet, passt der gemerkte Token nicht mehr.
 * ------------------------------------------------------------------ */

function new_write_token(): string
{
    return bin2hex(random_bytes(16));
}

/** Gilt der Schreib-Link dieser Pinnwand (eingeschaltet und für die Rolle des Eigentümers erlaubt)? */
function write_link_active(array $board): bool
{
    if (empty($board['write_token'])) {
        return false;
    }
    $owner = one('SELECT role, is_admin FROM users WHERE id = ?', [$board['owner_id']]);
    return $owner && may_create_write_links($owner);
}

function may_create_write_links(?array $u): bool
{
    return $u !== null && in_array((int)$u['role'], array_map('intval', (array)setting('public_write_roles')), true);
}

function write_link_unlocked(array $board): bool
{
    $t = $_SESSION['wt'][(int)$board['id']] ?? '';
    return $t !== '' && !empty($board['write_token']) && hash_equals((string)$board['write_token'], (string)$t)
        && write_link_active($board);
}

function board_by_write_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        return null;
    }
    return one('SELECT * FROM boards WHERE write_token = ?', [$token]);
}

/* ------------------------------------------------------------------ *
 * Gäste: Kennung im Cookie kw_guest, damit sie ihre eigenen Karten
 * (im selben Browser) bearbeiten und löschen können. Gespeichert wird
 * auf der Karte nur der SHA-256-Wert, nie die Kennung selbst.
 * ------------------------------------------------------------------ */

const GUEST_COOKIE = 'kw_guest';
const GUEST_COOKIE_DAYS = 180;

function guest_key(bool $create): ?string
{
    $v = (string)($_COOKIE[GUEST_COOKIE] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $v)) {
        if (!$create) {
            return null;
        }
        $v = bin2hex(random_bytes(32));
        $p = session_get_cookie_params();
        setcookie(GUEST_COOKIE, $v, [
            'expires' => time() + GUEST_COOKIE_DAYS * 86400,
            'path' => $p['path'] ?: '/',
            'secure' => $p['secure'],
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[GUEST_COOKIE] = $v;
    }
    return hash('sha256', $v);
}

/** Dürfen Spalten angelegt/umbenannt/gelöscht werden? */
function can_manage_columns(array $board, int $access): bool
{
    if ($access >= ACCESS_OWNER) {
        return true;
    }
    return $access >= ACCESS_WRITE && (int)$board['own_cards_only'] === 0 && (int)$board['writers_manage_columns'] === 1;
}

function can_edit_card(array $board, int $access, array $card, ?array $user): bool
{
    if ($access >= ACCESS_OWNER) {
        return true;
    }
    if ($access < ACCESS_WRITE || $user === null) {
        // Gäste (öffentliches Schreiben) bearbeiten nur eigene Karten – siehe anon_owns()
        return false;
    }
    if ((int)$board['own_cards_only'] === 1) {
        return $user !== null && (int)$card['created_by'] === (int)$user['id'];
    }
    return true;
}

/** Version hochzählen, damit alle offenen Ansichten neu laden. */
function bump_board(int $boardId): void
{
    q('UPDATE boards SET version = version + 1, updated_at = ? WHERE id = ?', [time(), $boardId]);
}

function new_slug(): string
{
    return bin2hex(random_bytes(10));
}

/* ------------------------------------------------------------------ *
 * Dateien
 * ------------------------------------------------------------------ */

function upload_dir(): string
{
    return APP_ROOT . '/storage/uploads';
}

/** Löscht die gespeicherten Dateien (nicht die DB-Zeilen) aller Anhänge einer Karte, Spalte oder Pinnwand. */
function delete_files_where(string $where, array $params): void
{
    foreach (all("SELECT path FROM card_files WHERE $where", $params) as $f) {
        delete_stored_file((string)$f['path']);
    }
}

function delete_stored_file(string $path): void
{
    $p = upload_dir() . '/' . basename($path);
    if ($path !== '' && is_file($p)) {
        @unlink($p);
    }
}

function is_inline_image(string $mime): bool
{
    return in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
}


/** IDs aller Pinnwände, die in der Übersicht erscheinen: eigene und mit mir geteilte (Person, Rolle, Klasse). */
function visible_board_ids(array $u): array
{
    $rows = all(
        "SELECT id FROM boards WHERE owner_id = ?
         UNION
         SELECT s.board_id FROM board_shares s
         WHERE (s.target_type = 'user' AND s.target_id = ?)
            OR (s.target_type = 'role' AND s.target_id = ?)
            OR (s.target_type = 'class' AND s.target_id IN (SELECT class_id FROM class_members WHERE user_id = ?))",
        [$u['id'], $u['id'], $u['role'], $u['id']]
    );
    return array_map(fn ($r) => (int)$r['id'], $rows);
}
