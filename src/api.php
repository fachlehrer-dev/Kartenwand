<?php
declare(strict_types=1);

/* ------------------------------------------------------------------ *
 * Gemeinsamer Rahmen für alle Dateien in public/api/
 *
 * Aufbau jeder API-Datei:
 *     require __DIR__ . '/../../src/api.php';
 *     $user = require_login();      // ← Login-Prüfung, immer ganz oben
 *     api_run([lesende Aktionen], function (string $action, array $in) use ($user): array { … });
 *
 * - Lesende Aktionen gehen per GET, alle anderen nur per POST mit CSRF-Token.
 * - Texteingaben immer über str_in() holen: Die Funktion entschärft sie (clean_text).
 * - Ausgabe ist JSON (mit \u003C statt <); die Oberfläche setzt Texte nur als textContent ein.
 * ------------------------------------------------------------------ */

define('KW_API', true);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/linkpreview.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const CARD_COLORS = ['white', 'yellow', 'green', 'blue', 'pink', 'purple', 'orange', 'grey'];
const BOARD_COLORS = ['sand', 'sky', 'mint', 'rose', 'slate', 'lilac', 'night'];
const MAX_FILES_PER_CARD = 20;
const GUEST_MAX_FILES = 3;          // Gäste mit Schreib-Link (wenn Anhänge erlaubt)
const GUEST_MAX_MB = 5;
const GUEST_IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

final class ApiError extends Exception
{
    public function __construct(public int $status, string $message)
    {
        parent::__construct($message);
    }
}

/** Bricht mit Fehlermeldung ab (wird als JSON {error: …} ausgeliefert). */
function fail(int $status, string $msg): never
{
    throw new ApiError($status, $msg);
}

function api_send(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_FLAGS);
    exit;
}

/**
 * Führt die Aktion ?action=… aus.
 * $readOnly: Aktionen, die per GET ohne CSRF-Token erlaubt sind; alle anderen brauchen POST + Token.
 */
function api_run(array $readOnly, callable $handler): never
{
    $action = (string)($_GET['action'] ?? '');
    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    $in = $_GET;
    if ($isPost) {
        if (str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            $body = json_decode((string)file_get_contents('php://input'), true);
            $in = array_merge($in, is_array($body) ? $body : []);
        } else {
            $in = array_merge($in, $_POST);
        }
    }
    try {
        if (!in_array($action, $readOnly, true)) {
            if (!$isPost) {
                fail(405, 'POST erforderlich');
            }
            if (!csrf_check($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
                fail(403, 'Sitzung abgelaufen – bitte Seite neu laden.');
            }
        }
        $result = $handler($action, $in);
        session_write_close();
        api_send(200, $result);
    } catch (ApiError $e) {
        api_send($e->status, ['error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('[kartenwand] ' . $e);
        api_send(500, ['error' => 'Interner Fehler']);
    }
}

/* ---------------- Eingaben ---------------- */

/** Text aus der Eingabe holen – entschärft (clean_text) und auf $max Zeichen gekürzt. */
function str_in(array $in, string $key, int $max, bool $required = false): string
{
    $v = clean_text($in[$key] ?? '', $max);
    if ($required && $v === '') {
        fail(400, "Feld „{$key}“ fehlt");
    }
    return $v;
}

/* ---------------- Hilfsfunktionen ---------------- */

function int_in(array $in, string $key): int
{
    return (int)($in[$key] ?? 0);
}

function bool_in(array $in, string $key): bool
{
    $v = $in[$key] ?? false;
    return $v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'on';
}

function like_term(string $term): string
{
    return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($term)) . '%';
}

/** Board + Zugriffsstufe laden und Mindestrecht prüfen. */
function board_ctx(array $in, int $min): array
{
    $wt = (string)($in['wt'] ?? '');
    $b = $wt !== '' ? board_by_write_token($wt) : board_by_slug((string)($in['slug'] ?? ''));
    $u = current_user();
    if (!$b) {
        fail(404, $wt !== '' ? 'Dieser Schreib-Link ist nicht (mehr) gültig' : 'Pinnwand nicht gefunden');
    }
    if ($wt !== '') {
        if (!write_link_active($b)) {
            fail(404, 'Dieser Schreib-Link ist nicht (mehr) gültig');
        }
        $_SESSION['wt'][(int)$b['id']] = $wt;   // Sitzung merkt sich den Schreib-Link
    }
    $acc = board_access($b, $u);
    if ($acc < $min) {
        fail($u ? 403 : 401, $acc === ACCESS_NONE ? 'Kein Zugriff auf diese Pinnwand' : 'Keine Berechtigung');
    }
    return [$b, $acc, $u];
}

function column_in_board(int $id, array $b): array
{
    $c = one('SELECT * FROM board_columns WHERE id = ? AND board_id = ?', [$id, $b['id']]);
    if (!$c) {
        fail(404, 'Spalte nicht gefunden');
    }
    return $c;
}

function card_in_board(int $id, array $b): array
{
    $c = one('SELECT * FROM cards WHERE id = ? AND board_id = ?', [$id, $b['id']]);
    if (!$c) {
        fail(404, 'Karte nicht gefunden');
    }
    return $c;
}

function editable_card(array $in, string $key = 'id'): array
{
    [$b, $acc, $u] = board_ctx($in, ACCESS_WRITE);
    $card = card_in_board(int_in($in, $key), $b);
    if (!can_edit_card($b, $acc, $card, $u) && !anon_owns($card, $u)) {
        fail(403, 'Diese Karte darfst du nicht bearbeiten');
    }
    return [$b, $acc, $u, $card];
}

function clean_link(string $url): string
{
    if ($url === '') {
        return '';
    }
    if (!preg_match('~^https?://~i', $url)) {
        $url = 'https://' . $url;
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        fail(400, 'Link ist keine gültige Adresse');
    }
    return $url;
}

function user_json(array $u): array
{
    return [
        'id' => (int)$u['id'],
        'login' => $u['login'],
        'firstName' => $u['first_name'],
        'lastName' => $u['last_name'],
        'name' => display_name($u),
        'role' => (int)$u['role'],
        'roleName' => role_name((int)$u['role']),
    ];
}

function board_list_json(array $b): array
{
    return [
        'slug' => $b['slug'],
        'title' => $b['title'],
        'description' => (string)$b['description'],
        'color' => $b['color'],
        'publicMode' => (int)$b['public_mode'],
        'updatedAt' => (int)$b['updated_at'],
        'cards' => isset($b['card_count']) ? (int)$b['card_count'] : null,
        'owner' => isset($b['o_last']) ? trim($b['o_first'] . ' ' . $b['o_last']) : null,
        'canWrite' => isset($b['w']) ? (int)$b['w'] === 1 : null,
    ];
}

function file_json(array $f): array
{
    return [
        'id' => (int)$f['id'],
        'name' => $f['name'],
        'size' => (int)$f['size'],
        'isImage' => is_inline_image((string)$f['mime']),
        'url' => 'file.php?f=' . (int)$f['id'],
    ];
}

function link_meta_json(?string $raw): ?array
{
    $m = $raw ? json_decode($raw, true) : null;
    if (!is_array($m) || !$m) {
        return null;
    }
    return [
        'title' => (string)($m['title'] ?? ''),
        'description' => (string)($m['description'] ?? ''),
        'site' => (string)($m['site'] ?? ''),
        'image' => !empty($m['image']) ? 'preview.php?h=' . rawurlencode((string)$m['image']) : null,
        'video' => $m['video'] ?? null,
    ];
}

function card_json(array $c, array $b, int $acc, ?array $u, array $files): array
{
    $body = $c['body'] ? json_decode((string)$c['body'], true) : null;
    return [
        'id' => (int)$c['id'],
        'columnId' => (int)$c['column_id'],
        'title' => $c['title'],
        'body' => is_array($body) ? $body : null,
        'color' => $c['color'],
        'link' => $c['link'],
        'linkMeta' => link_meta_json($c['link_meta']),
        'files' => array_map('file_json', $files),
        'author' => $c['author_name'],
        'createdAt' => (int)$c['created_at'],
        'updatedAt' => (int)$c['updated_at'],
        'canEdit' => can_edit_card($b, $acc, $c, $u) || anon_owns($c, $u),
    ];
}

function shares_json(int $boardId): array
{
    $out = [];
    foreach (all('SELECT * FROM board_shares WHERE board_id = ? ORDER BY target_type, id', [$boardId]) as $s) {
        $tid = (int)$s['target_id'];
        $label = '?';
        $sub = '';
        if ($s['target_type'] === 'user') {
            $t = one('SELECT * FROM users WHERE id = ?', [$tid]);
            $label = $t ? display_name($t) : '(gelöschtes Konto)';
            $sub = $t ? $t['login'] . ' · ' . role_name((int)$t['role']) . ((int)$t['active'] ? '' : ' · deaktiviert') : '';
        } elseif ($s['target_type'] === 'class') {
            $t = one('SELECT name FROM classes WHERE id = ?', [$tid]);
            $label = $t ? $t['name'] : '(gelöschte Klasse)';
            $sub = 'Klasse · ' . (int)val('SELECT COUNT(*) FROM class_members WHERE class_id = ?', [$tid]) . ' Personen';
        } elseif ($s['target_type'] === 'role') {
            $label = 'Alle ' . role_name($tid);
            $sub = 'Rolle';
        }
        $out[] = [
            'id' => (int)$s['id'], 'type' => $s['target_type'], 'targetId' => $tid,
            'label' => $label, 'sub' => $sub, 'canWrite' => (int)$s['can_write'] === 1,
        ];
    }
    return $out;
}

/** Speichert Text, Farbe, Link (+ Vorschau) einer Karte aus der Eingabe. */
function card_fields(array $in, ?array $card): array
{
    $doc = rt_sanitize($in['body'] ?? null);
    $link = clean_link(str_in($in, 'link', 1000));
    $meta = $card['link_meta'] ?? null;
    if (!$card || $link !== $card['link']) {
        $meta = $link !== '' ? json_encode(link_preview($link) ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    }
    return [
        'title' => str_in($in, 'title', 200),
        'body' => $doc ? json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        'color' => in_array($in['color'] ?? '', CARD_COLORS, true) ? $in['color'] : ($card['color'] ?? 'white'),
        'link' => $link,
        'link_meta' => $meta,
    ];
}

/** Gäste dürfen ihre eigenen Karten bearbeiten – erkannt am Cookie kw_guest (siehe guest_key()). */
function anon_owns(array $card, ?array $u): bool
{
    if ($u !== null || empty($card['guest_key'])) {
        return false;
    }
    $k = guest_key(false);
    return $k !== null && hash_equals((string)$card['guest_key'], $k);
}

function anon_rate_ok(): bool
{
    $now = time();
    $t = array_filter((array)($_SESSION['anon_ts'] ?? []), fn($x) => $x > $now - 600);
    if (count($t) >= 30) {
        return false;
    }
    $t[] = $now;
    $_SESSION['anon_ts'] = array_values($t);
    return true;
}

/* ---------------- Verwaltung ---------------- */

function admin_user_json(array $u): array
{
    return [
        'id' => (int)$u['id'],
        'login' => $u['login'],
        'firstName' => $u['first_name'],
        'lastName' => $u['last_name'],
        'email' => (string)$u['email'],
        'role' => (int)$u['role'],
        'active' => (int)$u['active'] === 1,
        'isAdmin' => (int)$u['is_admin'] === 1,
        'source' => $u['source'],
        'hasPassword' => !empty($u['password_hash']),
        'mustChange' => (int)$u['must_change_pw'] === 1,
        'classes' => $u['classes'] ?? '',
        'lastLogin' => $u['last_login'] !== null ? (int)$u['last_login'] : null,
        'lockedUntil' => ($l = lock_remaining(lock_key_account((string)$u['login']))) > 0 ? time() + $l : null,
    ];
}

function admin_target(array $in): array
{
    $t = one('SELECT * FROM users WHERE id = ?', [(int)($in['id'] ?? 0)]);
    if (!$t) {
        fail(404, 'Konto nicht gefunden');
    }
    return $t;
}

/** Ist dies der letzte aktive Admin mit lokalem Passwort? Dann darf er nicht entmachtet werden. */
function admin_is_last(array $t): bool
{
    return (int)$t['is_admin'] === 1 && (int)val(
        "SELECT COUNT(*) FROM users WHERE is_admin = 1 AND active = 1 AND id <> ? AND password_hash IS NOT NULL AND password_hash <> ''",
        [$t['id']]
    ) === 0;
}

function admin_check_start_password(string $pw): void
{
    if (mb_strlen($pw) < 6) {
        fail(400, 'Das Passwort muss mindestens 6 Zeichen lang sein.');
    }
}
