<?php
/**
 * API: eine Pinnwand lesen/ändern/löschen und ihre Spalten verwalten.
 * Gäste erlaubt (öffentliche Pinnwände); die Rechte prüft board_ctx() je Pinnwand.
 */
declare(strict_types=1);
require __DIR__ . '/../../src/api.php';
$user = allow_guest();   // Gäste erlaubt – Rechte je Pinnwand über board_ctx()

api_run(['board_get', 'board_version'], function (string $action, array $in) use ($user): array {
    switch ($action) {
        case 'board_get': {
            [$b, $acc, $u] = board_ctx($in, ACCESS_READ);
            $owner = one('SELECT * FROM users WHERE id = ?', [$b['owner_id']]);
            $cols = all('SELECT * FROM board_columns WHERE board_id = ? ORDER BY position, id', [$b['id']]);
            $cards = all('SELECT * FROM cards WHERE board_id = ? ORDER BY position, id', [$b['id']]);
            $files = [];
            foreach (all('SELECT * FROM card_files WHERE board_id = ? ORDER BY position, id', [$b['id']]) as $f) {
                $files[(int)$f['card_id']][] = $f;
            }
            return [
                'board' => [
                    'slug' => $b['slug'],
                    'title' => $b['title'],
                    'description' => (string)$b['description'],
                    'color' => $b['color'],
                    'publicMode' => (int)$b['public_mode'],
                    'writeLink' => write_link_active($b),
                    'guestUploads' => (int)$b['guest_uploads'] === 1,
                    'ownCardsOnly' => (int)$b['own_cards_only'] === 1,
                    'writersManageColumns' => (int)$b['writers_manage_columns'] === 1,
                    'owner' => $owner ? display_name($owner) : '',
                    'version' => (int)$b['version'],
                ],
                'access' => $acc,
                'canManageColumns' => can_manage_columns($b, $acc),
                'canCreateCards' => $acc >= ACCESS_WRITE,
                'columns' => array_map(fn($c) => ['id' => (int)$c['id'], 'title' => $c['title']], $cols),
                'cards' => array_map(fn($c) => card_json($c, $b, $acc, $u, $files[(int)$c['id']] ?? []), $cards),
                'shares' => $acc >= ACCESS_OWNER ? shares_json((int)$b['id']) : null,
                // Schreib-Link nur für Eigentümer (bzw. Admins mit Verwaltungsrecht)
                'writeToken' => $acc >= ACCESS_OWNER ? $b['write_token'] : null,
                'canWriteLink' => $acc >= ACCESS_OWNER && (may_create_write_links($u) || write_link_active($b)),
                'isGuest' => $u === null,
                // Hinweis auf „+“: nur für den Eigentümer selbst, bis er „Verstanden“ klickt
                'intro' => $u !== null && (int)$b['owner_id'] === (int)$u['id'] && (int)$b['intro_open'] === 1,
            ];
        }

        case 'board_version': {
            [$b] = board_ctx($in, ACCESS_READ);
            return ['version' => (int)$b['version']];
        }

        case 'board_intro_done': {
            [$b, , $u] = board_ctx($in, ACCESS_OWNER);
            if ((int)$b['owner_id'] === (int)$u['id']) {
                q('UPDATE boards SET intro_open = 0 WHERE id = ?', [$b['id']]);
            }
            return ['ok' => true];
        }

        case 'board_update': {
            [$b] = board_ctx($in, ACCESS_OWNER);
            $color = in_array($in['color'] ?? '', BOARD_COLORS, true) ? $in['color'] : $b['color'];
            q(
                'UPDATE boards SET title = ?, description = ?, color = ?, own_cards_only = ?, writers_manage_columns = ? WHERE id = ?',
                [str_in($in, 'title', 200, true), str_in($in, 'description', 2000), $color,
                 bool_in($in, 'ownCardsOnly') ? 1 : 0, bool_in($in, 'writersManageColumns') ? 1 : 0, $b['id']]
            );
            bump_board((int)$b['id']);
            return ['ok' => true];
        }

        case 'board_delete': {
            [$b] = board_ctx($in, ACCESS_OWNER);
            delete_files_where('board_id = ?', [$b['id']]);
            tx(function () use ($b) {
                q('DELETE FROM card_files WHERE board_id = ?', [$b['id']]);
                q('DELETE FROM board_shares WHERE board_id = ?', [$b['id']]);
                q('DELETE FROM cards WHERE board_id = ?', [$b['id']]);
                q('DELETE FROM board_columns WHERE board_id = ?', [$b['id']]);
                q('DELETE FROM boards WHERE id = ?', [$b['id']]);
            });
            return ['ok' => true];
        }

        case 'column_create': {
            [$b, $acc] = board_ctx($in, ACCESS_WRITE);
            if (!can_manage_columns($b, $acc)) fail(403, 'Keine Berechtigung für Spalten');
            $pos = (int)val('SELECT COALESCE(MAX(position), 0) FROM board_columns WHERE board_id = ?', [$b['id']]) + 1;
            q('INSERT INTO board_columns (board_id, title, position) VALUES (?, ?, ?)', [$b['id'], str_in($in, 'title', 200, true), $pos]);
            $id = insert_id();
            bump_board((int)$b['id']);
            return ['id' => $id];
        }

        case 'column_update': {
            [$b, $acc] = board_ctx($in, ACCESS_WRITE);
            if (!can_manage_columns($b, $acc)) fail(403, 'Keine Berechtigung für Spalten');
            $col = column_in_board(int_in($in, 'id'), $b);
            q('UPDATE board_columns SET title = ? WHERE id = ?', [str_in($in, 'title', 200, true), $col['id']]);
            bump_board((int)$b['id']);
            return ['ok' => true];
        }

        case 'column_delete': {
            [$b, $acc] = board_ctx($in, ACCESS_WRITE);
            if (!can_manage_columns($b, $acc)) fail(403, 'Keine Berechtigung für Spalten');
            $col = column_in_board(int_in($in, 'id'), $b);
            delete_files_where('card_id IN (SELECT id FROM cards WHERE column_id = ?)', [$col['id']]);
            tx(function () use ($col) {
                q('DELETE FROM card_files WHERE card_id IN (SELECT id FROM cards WHERE column_id = ?)', [$col['id']]);
                q('DELETE FROM cards WHERE column_id = ?', [$col['id']]);
                q('DELETE FROM board_columns WHERE id = ?', [$col['id']]);
            });
            bump_board((int)$b['id']);
            return ['ok' => true];
        }

        case 'column_order': {
            [$b, $acc] = board_ctx($in, ACCESS_WRITE);
            if (!can_manage_columns($b, $acc)) fail(403, 'Keine Berechtigung für Spalten');
            tx(function () use ($in, $b) {
                foreach (array_values((array)($in['order'] ?? [])) as $i => $id) {
                    q('UPDATE board_columns SET position = ? WHERE id = ? AND board_id = ?', [$i + 1, (int)$id, $b['id']]);
                }
            });
            bump_board((int)$b['id']);
            return ['ok' => true];
        }
    }
    fail(404, 'Unbekannte Aktion');
});
