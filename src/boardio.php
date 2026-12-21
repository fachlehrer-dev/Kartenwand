<?php
declare(strict_types=1);

/* ------------------------------------------------------------------ *
 * Pinnwände kopieren, exportieren und einlesen; Datenauskunft
 *
 *  - Kopieren:  „alles“ oder „nur Struktur“ (Spalten + Karten des Eigentümers),
 *               Verfasser der Karten bleiben erhalten
 *  - CSV:       eine Zeile pro Karte (für Excel: UTF-8 mit BOM, Semikolon)
 *  - Anhänge:   ZIP mit einem Ordner je Spalte
 *  - Sicherung: ZIP mit pinnwand.json + dateien/…; wird als NEUE Pinnwand eingelesen
 *  - Auskunft:  alles, was zu einer Person gespeichert ist (Art. 15 DSGVO)
 *
 * Die Rechte prüfen die aufrufenden Dateien (public/export.php,
 * public/userdata.php, public/api/boards.php).
 * ------------------------------------------------------------------ */

const BACKUP_FORMAT = 'kartenwand-pinnwand';
const BACKUP_VERSION = 1;
const BACKUP_JSON = 'pinnwand.json';
const IMPORT_MAX_COLUMNS = 200;
const IMPORT_MAX_CARDS = 5000;
const IMPORT_MAX_FILES_MB = 2048;    // Summe aller Dateien einer Sicherung (Schutz vor ZIP-Bomben)

const NO_ZIP = 'Auf diesem Server fehlt die PHP-Erweiterung „zip“ – bitte beim Hoster einschalten.';

/** Spalten, Karten (je Spalte) und Anhänge (je Karte) einer Pinnwand. */
function board_rows(int $bid, bool $ownerOnly = false, int $ownerId = 0): array
{
    $cols = all('SELECT * FROM board_columns WHERE board_id = ? ORDER BY position, id', [$bid]);
    $cards = [];
    foreach (all('SELECT * FROM cards WHERE board_id = ? ORDER BY position, id', [$bid]) as $c) {
        if (!$ownerOnly || (int)$c['created_by'] === $ownerId) {
            $cards[(int)$c['column_id']][] = $c;
        }
    }
    $files = [];
    foreach (all('SELECT * FROM card_files WHERE board_id = ? ORDER BY position, id', [$bid]) as $f) {
        $files[(int)$f['card_id']][] = $f;
    }
    return [$cols, $cards, $files];
}

/* ---------------- Kopieren ---------------- */

/**
 * Legt eine Kopie von $src an, die $u gehört. $all = false: nur Spalten und die Karten des Eigentümers.
 * Freigaben und Links werden nicht übernommen. Liefert den slug der neuen Pinnwand.
 */
function board_copy(array $src, array $u, string $title, bool $all): string
{
    [$cols, $cards, $files] = board_rows((int)$src['id'], !$all, (int)$src['owner_id']);
    $slug = new_slug();
    $copied = [];
    try {
        tx(function () use ($src, $u, $title, $slug, $cols, $cards, $files, &$copied) {
            $now = time();
            q(
                'INSERT INTO boards (slug, owner_id, title, description, color, own_cards_only, writers_manage_columns, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$slug, $u['id'], $title, $src['description'], $src['color'],
                 $src['own_cards_only'], $src['writers_manage_columns'], $now, $now]
            );
            $nb = insert_id();
            foreach ($cols as $col) {
                q('INSERT INTO board_columns (board_id, title, position) VALUES (?, ?, ?)', [$nb, $col['title'], $col['position']]);
                $nc = insert_id();
                foreach ($cards[(int)$col['id']] ?? [] as $c) {
                    // Verfasser bleiben erhalten; Gast-Kennungen nicht (Gäste haben auf die Kopie keinen Zugriff)
                    q(
                        'INSERT INTO cards (board_id, column_id, title, body, color, link, link_meta, position, created_by, author_name, created_at, updated_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [$nb, $nc, $c['title'], $c['body'], $c['color'], $c['link'], $c['link_meta'], $c['position'],
                         $c['created_by'], $c['author_name'], (int)$c['created_at'], (int)$c['updated_at']]
                    );
                    $ncard = insert_id();
                    foreach ($files[(int)$c['id']] ?? [] as $f) {
                        $srcPath = upload_dir() . '/' . basename((string)$f['path']);
                        if (!is_file($srcPath)) {
                            continue;
                        }
                        $path = bin2hex(random_bytes(16));
                        if (!copy($srcPath, upload_dir() . '/' . $path)) {
                            throw new RuntimeException('Datei konnte nicht kopiert werden');
                        }
                        $copied[] = $path;
                        q(
                            'INSERT INTO card_files (card_id, board_id, name, path, mime, size, position, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                            [$ncard, $nb, $f['name'], $path, $f['mime'], $f['size'], $f['position'], (int)$f['created_at']]
                        );
                    }
                }
            }
        });
    } catch (Throwable $e) {
        array_map('delete_stored_file', $copied);   // halbe Kopie nicht liegen lassen
        throw $e;
    }
    return $slug;
}

/* ---------------- Hilfen für Downloads ---------------- */

/** Ordner für Zwischendateien (ZIPs); alte Reste (> 1 Stunde) werden dabei aufgeräumt. */
function tmp_dir(): string
{
    $dir = APP_ROOT . '/storage/tmp';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    foreach (glob($dir . '/kw-*') ?: [] as $old) {
        if (filemtime($old) < time() - 3600) {
            @unlink($old);
        }
    }
    return $dir;
}

function tmp_file(): string
{
    return tmp_dir() . '/kw-' . bin2hex(random_bytes(8));
}

/** Datei- bzw. Ordnername ohne Zeichen, die Windows, macOS oder ZIP-Programme stören. */
function safe_filename(string $s, int $max = 80, string $fallback = 'ohne Titel'): string
{
    $s = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', ' ', $s) ?? '';
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '', " .");
    $s = mb_substr($s, 0, $max);
    $s = rtrim($s, ' .');
    if ($s === '') {
        $s = $fallback;
    }
    if (preg_match('/^(con|prn|aux|nul|com\d|lpt\d)(\..*)?$/i', $s)) {
        $s = '_' . $s;
    }
    return $s;
}

/** Name im ZIP eindeutig machen: „bild.jpg“, „bild (2).jpg“, … */
function unique_entry(string $name, array &$used): string
{
    $base = $name;
    $ext = '';
    if (preg_match('/^(.+)(\.[A-Za-z0-9]{1,8})$/', $name, $m)) {
        [$base, $ext] = [$m[1], $m[2]];
    }
    $n = 1;
    $try = $name;
    while (isset($used[mb_strtolower($try)])) {
        $try = $base . ' (' . ++$n . ')' . $ext;
    }
    $used[mb_strtolower($try)] = true;
    return $try;
}

/** Schickt eine Datei als Download (und löscht sie danach, wenn $delete). */
function send_download(string $path, string $name, string $mime, bool $delete = true): never
{
    $ascii = preg_replace('/[^\x20-\x7e]/', '_', $name);
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Length: ' . filesize($path));
    header(sprintf('Content-Disposition: attachment; filename="%s"; filename*=UTF-8\'\'%s', str_replace('"', '', $ascii), rawurlencode($name)));
    readfile($path);
    if ($delete) {
        @unlink($path);
    }
    exit;
}

/** CSV-Zelle: Inhalte, die Excel als Formel ausführen würde (= + - @ …), mit ' entschärfen. */
function csv_cell($v): string
{
    $s = str_replace("\r\n", "\n", (string)$v);
    if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        $s = "'" . $s;
    }
    return '"' . str_replace('"', '""', $s) . '"';
}

function csv_line(array $cells): string
{
    return implode(';', array_map('csv_cell', $cells)) . "\r\n";
}

function fmt_ts(int $ts): string
{
    return $ts > 0 ? date('d.m.Y H:i', $ts) : '';
}

function card_text(array $c): string
{
    return rt_plain($c['body'] ? (json_decode((string)$c['body'], true) ?: null) : null);
}

/* ---------------- CSV ---------------- */

/** CSV aller Karten (für Excel/LibreOffice). */
function board_csv(array $b): string
{
    [$cols, $cards, $files] = board_rows((int)$b['id']);
    $out = "\xEF\xBB\xBF" . csv_line(['Spalte', 'Titel', 'Text', 'Link', 'Anhänge', 'Verfasser', 'Erstellt', 'Geändert']);
    foreach ($cols as $col) {
        foreach ($cards[(int)$col['id']] ?? [] as $c) {
            $out .= csv_line([
                $col['title'], $c['title'], card_text($c), $c['link'],
                implode(', ', array_map(fn($f) => $f['name'], $files[(int)$c['id']] ?? [])),
                $c['author_name'], fmt_ts((int)$c['created_at']), fmt_ts((int)$c['updated_at']),
            ]);
        }
    }
    return $out;
}

/* ---------------- ZIP mit allen Anhängen ---------------- */

/** ZIP mit allen Anhängen, ein Ordner je Spalte. Liefert den Pfad der Zwischendatei oder null (keine Anhänge). */
function board_files_zip(array $b): ?string
{
    [$cols, $cards, $files] = board_rows((int)$b['id']);
    $tmp = tmp_file();
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('ZIP konnte nicht angelegt werden');
    }
    $count = 0;
    $usedDirs = [];
    foreach ($cols as $i => $col) {
        $dir = unique_entry(sprintf('%02d %s', $i + 1, safe_filename((string)$col['title'], 60)), $usedDirs);
        $used = [];
        foreach ($cards[(int)$col['id']] ?? [] as $n => $c) {
            $label = safe_filename((string)$c['title'], 50, 'Karte ' . ($n + 1));
            $author = safe_filename((string)$c['author_name'], 40, '');
            foreach ($files[(int)$c['id']] ?? [] as $f) {
                $src = upload_dir() . '/' . basename((string)$f['path']);
                if (!is_file($src)) {
                    continue;
                }
                $name = $label . ($author !== '' ? ' (' . $author . ')' : '') . ' - ' . safe_filename((string)$f['name'], 100, 'datei');
                $entry = $dir . '/' . unique_entry($name, $used);
                $zip->addFile($src, $entry);
                $zip->setCompressionName($entry, ZipArchive::CM_STORE);   // Bilder/Office sind schon gepackt
                $count++;
            }
        }
    }
    if ($count === 0) {
        $zip->close();
        @unlink($tmp);
        return null;
    }
    $zip->close();
    return $tmp;
}

/* ---------------- Sicherung ---------------- */

/** Sicherung einer Pinnwand als ZIP (pinnwand.json + dateien/…). Liefert den Pfad der Zwischendatei. */
function board_backup_zip(array $b): string
{
    [$cols, $cards, $files] = board_rows((int)$b['id']);
    $tmp = tmp_file();
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('ZIP konnte nicht angelegt werden');
    }
    $n = 0;
    $outCols = [];
    foreach ($cols as $col) {
        $outCards = [];
        foreach ($cards[(int)$col['id']] ?? [] as $c) {
            $outFiles = [];
            foreach ($files[(int)$c['id']] ?? [] as $f) {
                $src = upload_dir() . '/' . basename((string)$f['path']);
                if (!is_file($src)) {
                    continue;
                }
                $entry = 'dateien/' . ++$n . '-' . safe_filename((string)$f['name'], 100, 'datei');
                $zip->addFile($src, $entry);
                $zip->setCompressionName($entry, ZipArchive::CM_STORE);
                $outFiles[] = ['name' => $f['name'], 'entry' => $entry, 'mime' => $f['mime'], 'size' => (int)$f['size']];
            }
            $meta = $c['link_meta'] ? json_decode((string)$c['link_meta'], true) : null;
            if (is_array($meta)) {
                unset($meta['image']);   // Vorschaubild liegt im Cache dieser Installation
            }
            $outCards[] = [
                'title' => $c['title'],
                'body' => $c['body'] ? json_decode((string)$c['body'], true) : null,
                'color' => $c['color'],
                'link' => $c['link'],
                'linkMeta' => $meta ?: null,
                'author' => $c['author_name'],
                'byOwner' => (int)$c['created_by'] === (int)$b['owner_id'],
                'createdAt' => (int)$c['created_at'],
                'updatedAt' => (int)$c['updated_at'],
                'files' => $outFiles,
            ];
        }
        $outCols[] = ['title' => $col['title'], 'cards' => $outCards];
    }
    $data = [
        'format' => BACKUP_FORMAT,
        'version' => BACKUP_VERSION,
        'app' => 'Kartenwand ' . APP_VERSION,
        'exportedAt' => time(),
        'board' => [
            'title' => $b['title'],
            'description' => (string)$b['description'],
            'color' => $b['color'],
            'ownCardsOnly' => (int)$b['own_cards_only'] === 1,
            'writersManageColumns' => (int)$b['writers_manage_columns'] === 1,
        ],
        'columns' => $outCols,
    ];
    $zip->addFromString(BACKUP_JSON, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    $zip->close();
    return $tmp;
}

/** Link-Vorschau aus einer Sicherung: nur bekannte Felder, entschärft, ohne Bild. */
function import_link_meta($m): ?string
{
    if (!is_array($m)) {
        return null;
    }
    $out = [
        'url' => '',
        'site' => clean_text($m['site'] ?? '', 200, false),
        'title' => clean_text($m['title'] ?? '', 300, false),
        'description' => clean_text($m['description'] ?? '', 600, false),
        'image' => null,
        'video' => null,
    ];
    $v = $m['video'] ?? null;
    if (is_array($v) && ($v['provider'] ?? '') === 'youtube' && preg_match('/^[\w-]{11}$/', (string)($v['id'] ?? ''))) {
        $out['video'] = ['provider' => 'youtube', 'id' => (string)$v['id']];
    }
    if ($out['title'] === '' && !$out['video']) {
        return null;
    }
    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Liest eine Sicherung als NEUE Pinnwand von $u ein.
 * $all = false: nur Spalten und die Karten des damaligen Eigentümers.
 * Liefert ['slug' => …, 'cards' => n, 'files' => n, 'skipped' => [Dateinamen]].
 */
function board_import(string $zipPath, array $u, bool $all, string $title): array
{
    if (!class_exists('ZipArchive')) {
        fail(500, NO_ZIP);
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
        fail(400, 'Die Datei ist kein gültiges ZIP-Archiv');
    }
    $st = $zip->statName(BACKUP_JSON);
    if (!$st || $st['size'] > 20 * 1024 * 1024) {
        fail(400, 'Das ist keine Kartenwand-Sicherung (pinnwand.json fehlt)');
    }
    $data = json_decode((string)$zip->getFromName(BACKUP_JSON), true);
    if (!is_array($data) || ($data['format'] ?? '') !== BACKUP_FORMAT) {
        fail(400, 'Das ist keine Kartenwand-Sicherung');
    }
    if ((int)($data['version'] ?? 0) > BACKUP_VERSION) {
        fail(400, 'Diese Sicherung stammt aus einer neueren Kartenwand-Version');
    }
    $board = is_array($data['board'] ?? null) ? $data['board'] : [];
    $cols = array_slice(array_values(array_filter((array)($data['columns'] ?? []), 'is_array')), 0, IMPORT_MAX_COLUMNS);
    $title = $title !== '' ? $title : (clean_text($board['title'] ?? '', 200, false) ?: 'Importierte Pinnwand');
    $exts = allowed_upload_ext();
    $maxBytes = (int)setting('upload_max_mb') * 1024 * 1024;
    $finfo = new finfo(FILEINFO_MIME_TYPE);

    $slug = new_slug();
    $stored = [];
    $skipped = [];
    $nCards = 0;
    $nFiles = 0;
    $total = 0;
    try {
        tx(function () use ($zip, $u, $all, $title, $board, $cols, $slug, $exts, $maxBytes, $finfo, &$stored, &$skipped, &$nCards, &$nFiles, &$total) {
            $now = time();
            q(
                'INSERT INTO boards (slug, owner_id, title, description, color, own_cards_only, writers_manage_columns, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$slug, $u['id'], $title, clean_text($board['description'] ?? '', 2000),
                 in_array($board['color'] ?? '', BOARD_COLORS, true) ? $board['color'] : 'sand',
                 !empty($board['ownCardsOnly']) ? 1 : 0, !empty($board['writersManageColumns']) ? 1 : 0, $now, $now]
            );
            $nb = insert_id();
            foreach ($cols as $ci => $col) {
                q('INSERT INTO board_columns (board_id, title, position) VALUES (?, ?, ?)',
                  [$nb, clean_text($col['title'] ?? '', 200, false) ?: 'Spalte ' . ($ci + 1), $ci + 1]);
                $nc = insert_id();
                $pos = 0;
                foreach ((array)($col['cards'] ?? []) as $c) {
                    if (!is_array($c) || (!$all && empty($c['byOwner']))) {
                        continue;
                    }
                    if (++$nCards > IMPORT_MAX_CARDS) {
                        fail(400, 'Die Sicherung enthält zu viele Karten (höchstens ' . IMPORT_MAX_CARDS . ')');
                    }
                    $doc = rt_sanitize($c['body'] ?? null);
                    $link = (string)($c['link'] ?? '');
                    if ($link !== '' && (!preg_match('~^https?://~i', $link) || !filter_var($link, FILTER_VALIDATE_URL) || strlen($link) > 1000)) {
                        $link = '';
                    }
                    $created = max(0, min($now, (int)($c['createdAt'] ?? $now)));
                    q(
                        'INSERT INTO cards (board_id, column_id, title, body, color, link, link_meta, position, created_by, author_name, created_at, updated_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                        [$nb, $nc, clean_text($c['title'] ?? '', 200, false),
                         $doc ? json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                         in_array($c['color'] ?? '', CARD_COLORS, true) ? $c['color'] : 'white',
                         $link, $link !== '' ? import_link_meta($c['linkMeta'] ?? null) : null, ++$pos,
                         !empty($c['byOwner']) ? $u['id'] : null,       // Karten des Eigentümers gehören jetzt dir
                         clean_text($c['author'] ?? '', 190, false),
                         $created, max($created, min($now, (int)($c['updatedAt'] ?? $created)))]
                    );
                    $ncard = insert_id();
                    $fpos = 0;
                    foreach (array_slice((array)($c['files'] ?? []), 0, MAX_FILES_PER_CARD) as $f) {
                        if (!is_array($f)) {
                            continue;
                        }
                        $name = clean_text(basename(str_replace('\\', '/', (string)($f['name'] ?? ''))), 200, false);
                        $name = mb_substr(preg_replace('/[\x00-\x1F"\/\\\\<>:|?*]/u', '_', $name) ?? '', 0, 200);
                        if ($name === '' || $name[0] === '.') {
                            $name = 'datei' . $name;
                        }
                        $entry = (string)($f['entry'] ?? '');
                        $es = $entry !== '' ? $zip->statName($entry) : false;
                        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                        if (!$es || !in_array($ext, $exts, true) || $es['size'] > $maxBytes) {
                            $skipped[] = $name;
                            continue;
                        }
                        $total += (int)$es['size'];
                        if ($total > IMPORT_MAX_FILES_MB * 1024 * 1024) {
                            fail(400, 'Die Dateien der Sicherung sind zusammen zu groß');
                        }
                        $in = $zip->getStream($entry);
                        $path = bin2hex(random_bytes(16));
                        $target = upload_dir() . '/' . $path;
                        $out = $in ? fopen($target, 'wb') : false;
                        if (!$out) {
                            $skipped[] = $name;
                            continue;
                        }
                        $stored[] = $path;
                        $size = stream_copy_to_stream($in, $out, $maxBytes + 1);
                        fclose($in);
                        fclose($out);
                        if ($size === false || $size > $maxBytes) {
                            $skipped[] = $name;
                            delete_stored_file($path);
                            continue;
                        }
                        $mime = $finfo->file($target) ?: 'application/octet-stream';
                        q(
                            'INSERT INTO card_files (card_id, board_id, name, path, mime, size, position, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                            [$ncard, $nb, $name, $path, $mime, (int)$size, ++$fpos, $created]
                        );
                        $nFiles++;
                    }
                }
            }
        });
    } catch (Throwable $e) {
        array_map('delete_stored_file', $stored);
        $zip->close();
        throw $e;
    }
    $zip->close();
    return ['slug' => $slug, 'cards' => min($nCards, IMPORT_MAX_CARDS), 'files' => $nFiles, 'skipped' => $skipped];
}

/* ---------------- Datenauskunft (Art. 15 DSGVO) ---------------- */

/** ZIP mit allem, was zu einer Person gespeichert ist. Liefert den Pfad der Zwischendatei. */
function user_data_zip(array $t): string
{
    $uid = (int)$t['id'];
    $classes = array_map(fn($r) => $r['name'], all(
        'SELECT c.name FROM classes c JOIN class_members m ON m.class_id = c.id WHERE m.user_id = ? ORDER BY c.name', [$uid]
    ));
    $own = all(
        'SELECT b.title, b.created_at, (SELECT COUNT(*) FROM cards c WHERE c.board_id = b.id) AS n
         FROM boards b WHERE b.owner_id = ? ORDER BY b.title', [$uid]
    );
    $shares = all(
        "SELECT b.title, s.can_write, u.first_name, u.last_name FROM board_shares s
         JOIN boards b ON b.id = s.board_id LEFT JOIN users u ON u.id = b.owner_id
         WHERE s.target_type = 'user' AND s.target_id = ? ORDER BY b.title", [$uid]
    );
    $cards = all(
        'SELECT c.*, b.title AS board_title, col.title AS col_title FROM cards c
         JOIN boards b ON b.id = c.board_id JOIN board_columns col ON col.id = c.column_id
         WHERE c.created_by = ? ORDER BY b.title, col.position, c.position', [$uid]
    );

    $tmp = tmp_file();
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('ZIP konnte nicht angelegt werden');
    }
    $csv = "\xEF\xBB\xBF" . csv_line(['Pinnwand', 'Spalte', 'Titel', 'Text', 'Link', 'Anhänge', 'Erstellt', 'Geändert']);
    $outCards = [];
    $used = [];
    foreach ($cards as $c) {
        $names = [];
        foreach (all('SELECT * FROM card_files WHERE card_id = ? ORDER BY position, id', [$c['id']]) as $f) {
            $src = upload_dir() . '/' . basename((string)$f['path']);
            if (is_file($src)) {
                $entry = 'anhaenge/' . safe_filename((string)$c['board_title'], 60) . '/' . safe_filename((string)$f['name'], 100, 'datei');
                $entry = unique_entry($entry, $used);
                $zip->addFile($src, $entry);
                $zip->setCompressionName($entry, ZipArchive::CM_STORE);
                $names[] = ['name' => $f['name'], 'datei' => $entry];
            }
        }
        $outCards[] = [
            'pinnwand' => $c['board_title'], 'spalte' => $c['col_title'], 'titel' => $c['title'],
            'text' => card_text($c), 'link' => $c['link'], 'verfasser' => $c['author_name'],
            'erstellt' => fmt_ts((int)$c['created_at']), 'geaendert' => fmt_ts((int)$c['updated_at']),
            'anhaenge' => $names,
        ];
        $csv .= csv_line([$c['board_title'], $c['col_title'], $c['title'], card_text($c), $c['link'],
            implode(', ', array_map(fn($x) => $x['name'], $names)), fmt_ts((int)$c['created_at']), fmt_ts((int)$c['updated_at'])]);
    }
    $data = [
        'erstellt' => date('d.m.Y H:i'),
        'konto' => [
            'benutzername' => $t['login'],
            'vorname' => $t['first_name'],
            'nachname' => $t['last_name'],
            'e-mail' => (string)$t['email'],
            'rolle' => role_name((int)$t['role']),
            'aktiv' => (int)$t['active'] === 1,
            'admin' => (int)$t['is_admin'] === 1,
            'herkunft' => ['sync' => 'CSV-Abgleich', 'local' => 'lokal angelegt', 'auto' => 'bei der ersten Anmeldung angelegt'][$t['source']] ?? $t['source'],
            'lokales_passwort' => !empty($t['password_hash']) ? 'ja (nur als Hash gespeichert)' : 'nein',
            'angelegt' => fmt_ts((int)$t['created_at']),
            'letzter_abgleich' => fmt_ts((int)$t['synced_at']),
            'letzte_anmeldung' => fmt_ts((int)$t['last_login']),
        ],
        'klassen' => $classes,
        'eigene_pinnwaende' => array_map(fn($b) => ['titel' => $b['title'], 'angelegt' => fmt_ts((int)$b['created_at']), 'karten' => (int)$b['n']], $own),
        'freigaben_fuer_die_person' => array_map(fn($s) => [
            'pinnwand' => $s['title'], 'eigentuemer' => trim($s['first_name'] . ' ' . $s['last_name']),
            'recht' => (int)$s['can_write'] === 1 ? 'lesen und schreiben' : 'lesen',
        ], $shares),
        'karten' => $outCards,
    ];
    $zip->addFromString('auskunft.json', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    $zip->addFromString('karten.csv', $csv);
    $zip->addFromString('LIESMICH.txt', implode("\r\n", [
        'Datenauskunft aus ' . setting('app_name') . ' für ' . display_name($t) . ' (' . $t['login'] . ')',
        'Erstellt am ' . date('d.m.Y \u\m H:i') . ' Uhr',
        '',
        'auskunft.json  Kontodaten, Klassen, eigene Pinnwände, Freigaben für die Person und alle ihre Karten',
        'karten.csv     alle Karten der Person als Tabelle (öffnet sich in Excel/LibreOffice)',
        'anhaenge/      alle Dateien, die die Person an ihre Karten gehängt hat (ein Ordner je Pinnwand)',
        '',
        'Nicht enthalten: Karten, die als Gast über einen öffentlichen Schreib-Link geschrieben wurden –',
        'sie sind keinem Konto zugeordnet. Passwörter werden nur als Hash gespeichert und sind nicht lesbar.',
        'Anmeldesitzungen werden nach Ablauf automatisch gelöscht.',
    ]) . "\r\n");
    $zip->close();
    return $tmp;
}
