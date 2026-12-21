<?php
/**
 * API: eigene und geteilte Pinnwände auflisten, anlegen, kopieren. Nur angemeldet.
 */
declare(strict_types=1);
require __DIR__ . '/../../src/api.php';
$user = require_login();

api_run(['boards', 'boards_search'], function (string $action, array $in) use ($user): array {
    switch ($action) {
        case 'boards': {
            $u = $user;
            $own = all(
                'SELECT b.*, (SELECT COUNT(*) FROM cards c WHERE c.board_id = b.id) AS card_count
                 FROM boards b WHERE b.owner_id = ? ORDER BY b.updated_at DESC',
                [$u['id']]
            );
            $shared = all(
                "SELECT b.*, u.first_name AS o_first, u.last_name AS o_last, x.w
                 FROM (
                    SELECT s.board_id, MAX(s.can_write) AS w FROM board_shares s
                    WHERE (s.target_type = 'user' AND s.target_id = ?)
                       OR (s.target_type = 'role' AND s.target_id = ?)
                       OR (s.target_type = 'class' AND s.target_id IN (SELECT class_id FROM class_members WHERE user_id = ?))
                    GROUP BY s.board_id
                 ) x
                 JOIN boards b ON b.id = x.board_id
                 JOIN users u ON u.id = b.owner_id
                 WHERE b.owner_id <> ?
                 ORDER BY b.updated_at DESC",
                [$u['id'], $u['role'], $u['id'], $u['id']]
            );
            return [
                'own' => array_map('board_list_json', $own),
                'shared' => array_map('board_list_json', $shared),
            ];
        }

        case 'boards_search': {
            // Suche über alle eigenen und geteilten Pinnwände: Titel, Beschreibung und Karten
            // (Titel, Text, Link, Dateinamen). Liefert je Pinnwand, ob sie passt und wie viele Karten.
            $term = str_in($in, 'q', 100);
            if (mb_strlen($term) < 2) {
                return ['boards' => []];
            }
            $ids = visible_board_ids($user);
            if (!$ids) {
                return ['boards' => []];
            }
            $in_ids = implode(',', array_map('intval', $ids));   // nur Ganzzahlen, daher sicher
            $like = like_term($term);
            $hits = [];
            foreach (all("SELECT slug FROM boards WHERE id IN ($in_ids) AND (LOWER(title) LIKE ? OR LOWER(description) LIKE ?)", [$like, $like]) as $r) {
                $hits[$r['slug']] = ['slug' => $r['slug'], 'title' => true, 'cards' => 0];
            }
            $rows = all(
                "SELECT b.slug, c.id, c.title, c.body, c.link,
                        (SELECT COUNT(*) FROM card_files f WHERE f.card_id = c.id AND LOWER(f.name) LIKE ?) AS fhit
                 FROM cards c JOIN boards b ON b.id = c.board_id
                 WHERE c.board_id IN ($in_ids)
                   AND (LOWER(c.title) LIKE ? OR LOWER(c.body) LIKE ? OR LOWER(c.link) LIKE ?
                        OR EXISTS (SELECT 1 FROM card_files f WHERE f.card_id = c.id AND LOWER(f.name) LIKE ?))",
                [$like, $like, $like, $like, $like]
            );
            foreach ($rows as $r) {
                // Treffer im gespeicherten JSON nur zählen, wenn er im sichtbaren Text steht (nicht in "type", "bold" …)
                $ok = (int)$r['fhit'] > 0
                    || mb_stripos((string)$r['title'], $term) !== false
                    || mb_stripos((string)$r['link'], $term) !== false
                    || mb_stripos(rt_plain(json_decode((string)$r['body'], true) ?: null), $term) !== false;
                if ($ok) {
                    $hits[$r['slug']] ??= ['slug' => $r['slug'], 'title' => false, 'cards' => 0];
                    $hits[$r['slug']]['cards']++;
                }
            }
            return ['boards' => array_values($hits)];
        }

        case 'board_create': {
            $u = $user;
            if (!can_create_boards($u)) {
                fail(403, 'Deine Rolle darf keine Pinnwände anlegen');
            }
            $title = str_in($in, 'title', 200, true);
            $slug = new_slug();
            tx(function () use ($u, $title, $slug, $in) {
                $now = time();
                q(
                    'INSERT INTO boards (slug, owner_id, title, description, color, intro_open, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, ?, ?)',
                    [$slug, $u['id'], $title, str_in($in, 'description', 2000), 'sand', $now, $now]
                );
                $bid = insert_id();
                $cols = $in['columns'] ?? ['Sammeln', 'In Arbeit', 'Erledigt'];
                foreach (array_slice((array)$cols, 0, 20) as $i => $t) {
                    $t = mb_substr(trim((string)$t), 0, 200);
                    if ($t !== '') {
                        q('INSERT INTO board_columns (board_id, title, position) VALUES (?, ?, ?)', [$bid, $t, $i + 1]);
                    }
                }
            });
            return ['slug' => $slug];
        }

        case 'board_duplicate': {
            // Kopieren: „nur Struktur“ (Spalten + Karten des Eigentümers) reicht Lesezugriff,
            // „alles“ (mit allen Karten und Anhängen) nur Eigentümer und Personen mit Schreibrecht
            if (!can_create_boards($user)) {
                fail(403, 'Deine Rolle darf keine Pinnwände anlegen');
            }
            [$b, $acc] = board_ctx($in, ACCESS_READ);
            $all = ($in['mode'] ?? '') === 'all';
            if ($all && $acc < ACCESS_WRITE) {
                fail(403, 'Alles kopieren dürfen nur der Eigentümer und Personen mit Schreibrecht');
            }
            $title = str_in($in, 'title', 200) ?: mb_substr('Kopie von ' . $b['title'], 0, 200);
            return ['slug' => board_copy($b, $user, $title, $all)];
        }

        case 'board_import': {
            // Sicherung (ZIP) als neue Pinnwand einlesen
            if (!can_create_boards($user)) {
                fail(403, 'Deine Rolle darf keine Pinnwände anlegen');
            }
            $f = $_FILES['file'] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                // Über post_max_size kommt gar nichts an ($_FILES leer), obwohl Daten geschickt wurden
                $code = $f['error'] ?? ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 ? UPLOAD_ERR_INI_SIZE : UPLOAD_ERR_NO_FILE);
                fail(400, in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? 'Die Sicherung ist größer, als der Server annimmt (upload_max_filesize / post_max_size)' : 'Keine Datei empfangen');
            }
            @set_time_limit(300);
            return board_import($f['tmp_name'], $user, ($in['mode'] ?? '') === 'all', str_in($in, 'title', 200));
        }
    }
    fail(404, 'Unbekannte Aktion');
});
