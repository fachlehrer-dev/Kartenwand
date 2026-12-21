<?php
/**
 * API: Pinnwand teilen (Personen, Klassen, Rollen suchen und freigeben). Nur angemeldet.
 */
declare(strict_types=1);
require __DIR__ . '/../../src/api.php';
$user = require_login();

api_run(['share_search'], function (string $action, array $in) use ($user): array {
    switch ($action) {
        case 'share_search': {
            $u = $user;
            if (!can_create_boards($u)) fail(403, 'Keine Berechtigung');
            $term = str_in($in, 'q', 100);
            $like = like_term($term);
            $roles = [];
            foreach (role_names() as $id => $name) {
                if ($term === '' || str_contains(mb_strtolower($name), mb_strtolower($term))) {
                    $roles[] = ['type' => 'role', 'id' => (int)$id, 'label' => 'Alle ' . $name, 'sub' => 'Rolle'];
                }
            }
            $classes = [];
            foreach (all(
                "SELECT c.id, c.name, (SELECT COUNT(*) FROM class_members m WHERE m.class_id = c.id) AS n
                 FROM classes c WHERE LOWER(c.name) LIKE ? ORDER BY c.name LIMIT 30",
                [$like]
            ) as $c) {
                $classes[] = ['type' => 'class', 'id' => (int)$c['id'], 'label' => $c['name'], 'sub' => 'Klasse · ' . (int)$c['n'] . ' Personen'];
            }
            $users = [];
            if (mb_strlen($term) >= 2) {
                foreach (all(
                    "SELECT * FROM users
                     WHERE active = 1 AND id <> ? AND (
                        LOWER(first_name) LIKE ? OR LOWER(last_name) LIKE ?
                        OR CONCAT(first_name, ' ', last_name) LIKE ? OR login LIKE ?)
                     ORDER BY last_name, first_name LIMIT 30",
                    [$u['id'], $like, $like, $like, $like]
                ) as $x) {
                    $users[] = ['type' => 'user', 'id' => (int)$x['id'], 'label' => display_name($x), 'sub' => $x['login'] . ' · ' . role_name((int)$x['role'])];
                }
            }
            return ['results' => array_merge($roles, $classes, $users)];
        }

        case 'share_set': {
            [$b] = board_ctx($in, ACCESS_OWNER);
            $type = (string)($in['type'] ?? '');
            $tid = int_in($in, 'targetId');
            $write = bool_in($in, 'canWrite') ? 1 : 0;
            if ($type === 'user') {
                if (!one('SELECT id FROM users WHERE id = ?', [$tid])) fail(404, 'Person nicht gefunden');
                if ($tid === (int)$b['owner_id']) fail(400, 'Das ist die Eigentümerin / der Eigentümer');
            } elseif ($type === 'class') {
                if (!one('SELECT id FROM classes WHERE id = ?', [$tid])) fail(404, 'Klasse nicht gefunden');
            } elseif ($type === 'role') {
                if (!array_key_exists($tid, role_names())) fail(404, 'Rolle nicht gefunden');
            } else {
                fail(400, 'Unbekannter Freigabetyp');
            }
            $ex = one('SELECT id FROM board_shares WHERE board_id = ? AND target_type = ? AND target_id = ?', [$b['id'], $type, $tid]);
            if ($ex) {
                q('UPDATE board_shares SET can_write = ? WHERE id = ?', [$write, $ex['id']]);
            } else {
                q('INSERT INTO board_shares (board_id, target_type, target_id, can_write, created_at) VALUES (?, ?, ?, ?, ?)', [$b['id'], $type, $tid, $write, time()]);
            }
            bump_board((int)$b['id']);
            return ['shares' => shares_json((int)$b['id'])];
        }

        case 'share_public': {
            // Allgemeiner Link: 0 = nur nach Anmeldung, 1 = öffentlich lesen
            [$b] = board_ctx($in, ACCESS_OWNER);
            q('UPDATE boards SET public_mode = ? WHERE id = ?', [int_in($in, 'mode') === 1 ? 1 : 0, $b['id']]);
            bump_board((int)$b['id']);
            return ['ok' => true];
        }

        case 'share_write_link': {
            // Öffentlicher Schreib-Link: an / aus / erneuern; Bilder für Gäste erlauben
            [$b] = board_ctx($in, ACCESS_OWNER);
            $op = (string)($in['op'] ?? '');
            if (in_array($op, ['on', 'renew'], true) && !may_create_write_links($user)) {
                fail(403, 'Öffentliche Schreib-Links sind für deine Rolle nicht freigeschaltet');
            }
            if ($op === 'on' && empty($b['write_token']) || $op === 'renew') {
                q('UPDATE boards SET write_token = ? WHERE id = ?', [new_write_token(), $b['id']]);
            } elseif ($op === 'off') {
                q('UPDATE boards SET write_token = NULL, guest_uploads = 0 WHERE id = ?', [$b['id']]);
            } elseif ($op === 'uploads') {
                q('UPDATE boards SET guest_uploads = ? WHERE id = ?', [bool_in($in, 'on') ? 1 : 0, $b['id']]);
            } elseif ($op !== 'on') {
                fail(400, 'Unbekannte Aktion');
            }
            bump_board((int)$b['id']);
            $nb = one('SELECT write_token, guest_uploads FROM boards WHERE id = ?', [$b['id']]);
            return ['writeToken' => $nb['write_token'], 'guestUploads' => (int)$nb['guest_uploads'] === 1];
        }

        case 'share_remove': {
            [$b] = board_ctx($in, ACCESS_OWNER);
            q('DELETE FROM board_shares WHERE id = ? AND board_id = ?', [int_in($in, 'id'), $b['id']]);
            bump_board((int)$b['id']);
            return ['shares' => shares_json((int)$b['id'])];
        }
    }
    fail(404, 'Unbekannte Aktion');
});
