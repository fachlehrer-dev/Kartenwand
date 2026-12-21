<?php
/**
 * API: Karten anlegen, ändern, verschieben, löschen; Anhänge; Link-Vorschau.
 * Gäste erlaubt (öffentlich beschreibbare Pinnwände); Rechte über board_ctx()/editable_card().
 */
declare(strict_types=1);
require __DIR__ . '/../../src/api.php';
$user = allow_guest();   // Gäste erlaubt – Rechte je Pinnwand/Karte

api_run([], function (string $action, array $in) use ($user): array {
    switch ($action) {
        case 'link_preview': {
            board_ctx($in, ACCESS_WRITE);
            $url = clean_link(str_in($in, 'url', 1000));
            return ['preview' => $url !== '' ? link_meta_json(json_encode(link_preview($url) ?? [])) : null];
        }

        case 'card_create': {
            [$b, $acc, $u] = board_ctx($in, ACCESS_WRITE);
            $col = column_in_board(int_in($in, 'columnId'), $b);
            $f = card_fields($in, null);
            if ($f['title'] === '' && $f['body'] === null && $f['link'] === '' && !bool_in($in, 'withFiles')) {
                fail(400, 'Die Karte ist leer');
            }
            if (!$u && !anon_rate_ok()) {
                fail(429, 'Zu viele Karten in kurzer Zeit – bitte kurz warten');
            }
            $author = $u ? display_name($u) : (str_in($in, 'authorName', 40) ?: 'Gast');
            $gkey = $u ? null : guest_key(true);   // Gäste: Kennung aus dem Cookie kw_guest
            $pos = (int)val('SELECT COALESCE(MAX(position), 0) FROM cards WHERE column_id = ?', [$col['id']]) + 1;
            $now = time();
            q(
                'INSERT INTO cards (board_id, column_id, title, body, color, link, link_meta, position, created_by, author_name, guest_key, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$b['id'], $col['id'], $f['title'], $f['body'], $f['color'], $f['link'], $f['link_meta'], $pos, $u['id'] ?? null, $author, $gkey, $now, $now]
            );
            $id = insert_id();
            bump_board((int)$b['id']);
            return ['id' => $id];
        }

        case 'card_update': {
            [$b, , , $card] = editable_card($in);
            $f = card_fields($in, $card);
            q(
                'UPDATE cards SET title = ?, body = ?, color = ?, link = ?, link_meta = ?, updated_at = ? WHERE id = ?',
                [$f['title'], $f['body'], $f['color'], $f['link'], $f['link_meta'], time(), $card['id']]
            );
            bump_board((int)$b['id']);
            return ['ok' => true];
        }

        case 'card_delete': {
            [$b, , , $card] = editable_card($in);
            delete_files_where('card_id = ?', [$card['id']]);
            q('DELETE FROM card_files WHERE card_id = ?', [$card['id']]);
            q('DELETE FROM cards WHERE id = ?', [$card['id']]);
            bump_board((int)$b['id']);
            return ['ok' => true];
        }

        case 'card_move': {
            // Verschieben in eine andere Spalte und/oder innerhalb der Spalte.
            // order = vollständige Reihenfolge der Karten-IDs in der Zielspalte.
            [$b, , , $card] = editable_card($in);
            $col = column_in_board(int_in($in, 'columnId'), $b);
            tx(function () use ($card, $col, $in, $b) {
                q('UPDATE cards SET column_id = ? WHERE id = ?', [$col['id'], $card['id']]);
                $order = array_values(array_unique(array_map('intval', (array)($in['order'] ?? []))));
                if (!in_array((int)$card['id'], $order, true)) {
                    $order[] = (int)$card['id'];
                }
                // Karten der Spalte, die im order fehlen, hinten anhängen
                foreach (all('SELECT id FROM cards WHERE column_id = ? ORDER BY position, id', [$col['id']]) as $r) {
                    if (!in_array((int)$r['id'], $order, true)) {
                        $order[] = (int)$r['id'];
                    }
                }
                foreach ($order as $i => $id) {
                    q('UPDATE cards SET position = ? WHERE id = ? AND column_id = ? AND board_id = ?', [$i + 1, $id, $col['id'], $b['id']]);
                }
            });
            bump_board((int)$b['id']);
            return ['ok' => true];
        }

        case 'card_upload': {
            [$b, , $u, $card] = editable_card($in);
            // Gäste (Schreib-Link): nur wenn erlaubt, nur Bilder, kleinere Grenzen
            if (!$u && (int)$b['guest_uploads'] !== 1) {
                fail(403, 'Auf dieser Pinnwand können Gäste keine Dateien anhängen');
            }
            $maxFiles = $u ? MAX_FILES_PER_CARD : GUEST_MAX_FILES;
            if ((int)val('SELECT COUNT(*) FROM card_files WHERE card_id = ?', [$card['id']]) >= $maxFiles) {
                fail(400, 'Höchstens ' . $maxFiles . ' Dateien pro Karte');
            }
            $f = $_FILES['file'] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $code = $f['error'] ?? UPLOAD_ERR_NO_FILE;
                fail(400, in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? 'Datei ist zu groß (Server-Limit)' : 'Keine Datei empfangen');
            }
            $maxMb = $u ? (int)setting('upload_max_mb') : min(GUEST_MAX_MB, (int)setting('upload_max_mb'));
            if ($f['size'] > $maxMb * 1024 * 1024) fail(400, 'Datei ist größer als ' . $maxMb . ' MB');
            $name = clean_text(basename(str_replace('\\', '/', (string)$f['name'])), 200, false);
            $name = mb_substr(preg_replace('/[\x00-\x1F"\/\\\\<>:|?*]/u', '_', $name) ?? 'datei', 0, 200);
            if ($name === '' || $name[0] === '.') {
                $name = 'datei' . $name;
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($ext, allowed_upload_ext(), true)) {
                fail(400, "Dateityp .$ext ist nicht erlaubt");
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: 'application/octet-stream';
            if (!$u && (!in_array($ext, GUEST_IMAGE_EXT, true) || !is_inline_image($mime))) {
                fail(400, 'Gäste können nur Bilder anhängen (JPG, PNG, GIF, WebP)');
            }
            $dir = upload_dir();
            if (!is_dir($dir)) @mkdir($dir, 0750, true);
            $path = bin2hex(random_bytes(16));
            if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $path)) fail(500, 'Datei konnte nicht gespeichert werden');
            $pos = (int)val('SELECT COALESCE(MAX(position), 0) FROM card_files WHERE card_id = ?', [$card['id']]) + 1;
            q(
                'INSERT INTO card_files (card_id, board_id, name, path, mime, size, position, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$card['id'], $b['id'], $name, $path, $mime, (int)$f['size'], $pos, time()]
            );
            $fid = insert_id();
            q('UPDATE cards SET updated_at = ? WHERE id = ?', [time(), $card['id']]);
            bump_board((int)$b['id']);
            return ['file' => file_json(one('SELECT * FROM card_files WHERE id = ?', [$fid]))];
        }

        case 'card_file_delete': {
            [$b, , , $card] = editable_card($in, 'cardId');
            $f = one('SELECT * FROM card_files WHERE id = ? AND card_id = ?', [int_in($in, 'id'), $card['id']]);
            if (!$f) fail(404, 'Datei nicht gefunden');
            delete_stored_file((string)$f['path']);
            q('DELETE FROM card_files WHERE id = ?', [$f['id']]);
            bump_board((int)$b['id']);
            return ['ok' => true];
        }
    }
    fail(404, 'Unbekannte Aktion');
});
