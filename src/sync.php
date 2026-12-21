<?php
declare(strict_types=1);

/* ------------------------------------------------------------------ *
 * Nutzerabgleich per CSV
 *
 *  Spalten (Kopfzeile, Reihenfolge egal, Trennzeichen ; , oder Tab):
 *    login     – Kennung für die Anmeldung (E-Mail, UPN oder Benutzername)
 *    vorname   – Vorname
 *    nachname  – Nachname   (alternativ: name = "Vorname Nachname")
 *    email     – optional
 *    rolle     – 0 = Studierende, 1 = Dozenten, 2 = Verwaltung (oder Wort)
 *    klassen   – optional, mehrere mit | oder , getrennt
 *    passwort  – optional: Startpasswort für ein LOKALES Konto
 *                (z. B. Geburtsdatum). Wird nur gehasht gespeichert,
 *                beim ersten Login muss es geändert werden.
 * ------------------------------------------------------------------ */

const SYNC_HEADER_ALIASES = [
    'login' => ['login', 'benutzer', 'benutzername', 'username', 'user', 'kennung', 'upn', 'account', 'anmeldename'],
    'vorname' => ['vorname', 'firstname', 'first_name', 'givenname', 'rufname'],
    'nachname' => ['nachname', 'lastname', 'last_name', 'surname', 'familienname'],
    'name' => ['name', 'anzeigename', 'displayname', 'vollname'],
    'email' => ['email', 'e-mail', 'mail'],
    'rolle' => ['rolle', 'role', 'typ', 'type'],
    'klassen' => ['klassen', 'klasse', 'classes', 'class', 'gruppen', 'gruppe', 'kurse', 'kurs'],
    'passwort' => ['passwort', 'password', 'kennwort', 'startpasswort', 'initialpasswort', 'geburtsdatum', 'gebdatum', 'geburtstag'],
];

function sync_role_from(string $v): ?int
{
    $v = mb_strtolower(trim($v));
    if (in_array($v, ['0', '1', '2'], true)) {
        return (int)$v;
    }
    $map = [
        0 => ['studierende', 'student', 'studentin', 'schüler', 'schueler', 'schülerin', 'sus', 'azubi', 'teilnehmende'],
        1 => ['dozenten', 'dozent', 'dozentin', 'lehrer', 'lehrerin', 'lehrkraft', 'lehrkräfte', 'teacher', 'lul'],
        2 => ['verwaltung', 'sekretariat', 'admin', 'staff', 'mitarbeitende'],
    ];
    foreach ($map as $role => $words) {
        if (in_array($v, $words, true)) {
            return $role;
        }
    }
    foreach (role_names() as $role => $name) {
        if (mb_strtolower($name) === $v) {
            return (int)$role;
        }
    }
    return null;
}

/** Liest CSV-Text ein. Rückgabe: [rows, errors] */
function sync_parse_csv(string $content): array
{
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? '';
    if (!mb_check_encoding($content, 'UTF-8')) {
        $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }
    $first = strtok($content, "\n") ?: '';
    $delims = [';' => substr_count($first, ';'), ',' => substr_count($first, ','), "\t" => substr_count($first, "\t")];
    arsort($delims);
    $delim = (string)array_key_first($delims);

    $fh = fopen('php://temp', 'r+');
    fwrite($fh, $content);
    rewind($fh);

    $header = fgetcsv($fh, 0, $delim, '"', '');
    if (!$header) {
        return [[], ['Datei ist leer.']];
    }
    $cols = [];
    foreach ($header as $i => $h) {
        $h = mb_strtolower(trim((string)$h));
        foreach (SYNC_HEADER_ALIASES as $key => $aliases) {
            if (in_array($h, $aliases, true) && !isset($cols[$key])) {
                $cols[$key] = $i;
            }
        }
    }
    if (!isset($cols['login']) && isset($cols['email'])) {
        $cols['login'] = $cols['email'];
    }
    if (!isset($cols['login']) || !isset($cols['rolle'])) {
        return [[], ['Kopfzeile braucht mindestens die Spalten "login" (oder "email") und "rolle".']];
    }

    $rows = [];
    $errors = [];
    $seen = [];
    $lineNo = 1;
    while (($r = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
        $lineNo++;
        if ($r === [null] || implode('', array_map('strval', $r)) === '') {
            continue;
        }
        $get = fn(string $k) => isset($cols[$k]) ? ($k === 'passwort' ? trim((string)($r[$cols[$k]] ?? '')) : clean_text($r[$cols[$k]] ?? '', 200, false)) : '';
        $login = normalize_login($get('login'));
        if ($login === '') {
            $errors[] = "Zeile $lineNo: login fehlt";
            continue;
        }
        if (isset($seen[$login])) {
            $errors[] = "Zeile $lineNo: $login doppelt (Zeile {$seen[$login]}) – übersprungen";
            continue;
        }
        $role = sync_role_from($get('rolle'));
        if ($role === null) {
            $errors[] = "Zeile $lineNo: unbekannte Rolle \"" . $get('rolle') . "\" bei $login";
            continue;
        }
        $first = $get('vorname');
        $last = $get('nachname');
        if ($first === '' && $last === '' && $get('name') !== '') {
            [$first, $last] = split_name($get('name'));
        }
        $classes = array_values(array_unique(array_filter(array_map(
            'trim',
            preg_split('/[|,]/', $get('klassen')) ?: []
        ), fn($c) => $c !== '')));
        $seen[$login] = $lineNo;
        $rows[] = [
            'login' => $login,
            'first_name' => mb_substr($first, 0, 100),
            'last_name' => mb_substr($last, 0, 100),
            'email' => normalize_login($get('email')),
            'role' => $role,
            'classes' => $classes,
            'password' => $get('passwort'),
        ];
    }
    fclose($fh);
    return [$rows, $errors];
}

/** Fingerabdruck eines Import-Passworts (erkennt Änderungen ohne teures bcrypt). */
function sync_pw_fp(string $login, string $pw): string
{
    return hash_hmac('sha256', $login . "\0" . $pw, (string)setting('altcha_key_sig_key'));
}

/**
 * Gleicht Nutzer, Rollen, Klassen und ggf. Startpasswörter ab.
 * $opts: deactivate_missing, dry_run, cleanup_classes, overwrite_passwords
 */
function sync_users(array $rows, array $opts = []): array
{
    $deactivate = !empty($opts['deactivate_missing']);
    $dry = !empty($opts['dry_run']);
    $cleanup = $opts['cleanup_classes'] ?? true;
    $overwritePw = $opts['overwrite_passwords'] ?? (bool)setting('sync_overwrite_passwords');
    // Startpasswörter nur, wenn lokale Konten eingeschaltet sind (sonst Anmeldung per IMAP/M365)
    $usePw = (bool)setting('auth_local_enabled');
    $pwSkipped = 0;
    $report = [
        'rows' => count($rows), 'created' => 0, 'updated' => 0, 'unchanged' => 0,
        'reactivated' => 0, 'deactivated' => 0, 'classes_created' => 0, 'classes_removed' => 0,
        'memberships_added' => 0, 'memberships_removed' => 0, 'passwords_set' => 0,
        'dry_run' => $dry, 'details' => [],
    ];
    if ($deactivate && count($rows) === 0) {
        throw new RuntimeException('Leere Liste mit „Fehlende deaktivieren“ – abgebrochen, sonst würden alle Konten deaktiviert.');
    }
    @set_time_limit(600);

    $db = db();
    $db->begin_transaction();
    try {
        $classIds = [];
        foreach (all('SELECT id, name FROM classes') as $c) {
            $classIds[mb_strtolower($c['name'])] = (int)$c['id'];
        }
        $classId = function (string $name) use (&$classIds, &$report): int {
            $k = mb_strtolower($name);
            if (!isset($classIds[$k])) {
                q('INSERT INTO classes (name) VALUES (?)', [$name]);
                $classIds[$k] = insert_id();
                $report['classes_created']++;
            }
            return $classIds[$k];
        };

        $now = time();
        $syncedIds = [];
        foreach ($rows as $r) {
            $u = one('SELECT * FROM users WHERE login = ?', [$r['login']]);
            if (!$u && $r['email'] !== '') {
                $u = one('SELECT * FROM users WHERE login = ? OR email = ?', [$r['email'], $r['email']]);
            }
            $label = trim($r['first_name'] . ' ' . $r['last_name']) ?: $r['login'];
            if (!$u) {
                q(
                    'INSERT INTO users (login, first_name, last_name, email, role, active, source, created_at, synced_at)
                     VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)',
                    [$r['login'], $r['first_name'], $r['last_name'], $r['email'], $r['role'], 'sync', $now, $now]
                );
                $uid = insert_id();
                $u = one('SELECT * FROM users WHERE id = ?', [$uid]);
                $report['created']++;
                $report['details'][] = "+ {$r['login']} – $label (" . role_name($r['role']) . ')';
            } else {
                $uid = (int)$u['id'];
                $changes = [];
                if ($u['login'] !== $r['login']) $changes[] = 'Login';
                if ($u['first_name'] !== $r['first_name'] || $u['last_name'] !== $r['last_name']) $changes[] = 'Name';
                if ((string)$u['email'] !== $r['email']) $changes[] = 'E-Mail';
                if ((int)$u['role'] !== $r['role']) $changes[] = 'Rolle ' . role_name((int)$u['role']) . ' → ' . role_name($r['role']);
                if ((int)$u['active'] !== 1) {
                    $report['reactivated']++;
                    $changes[] = 'reaktiviert';
                }
                $clash = one('SELECT id FROM users WHERE login = ? AND id <> ?', [$r['login'], $uid]);
                if ($clash) {
                    $report['details'][] = "⚠ {$r['login']}: Login gehört schon einem anderen Konto – übersprungen";
                    continue;
                }
                q(
                    'UPDATE users SET login = ?, first_name = ?, last_name = ?, email = ?, role = ?, active = 1,
                                      source = CASE WHEN source = ? THEN source ELSE ? END, synced_at = ? WHERE id = ?',
                    [$r['login'], $r['first_name'], $r['last_name'], $r['email'], $r['role'], 'local', 'sync', $now, $uid]
                );
                if ($changes) {
                    $report['updated']++;
                    $report['details'][] = "~ {$r['login']}: " . implode(', ', $changes);
                } else {
                    $report['unchanged']++;
                }
            }
            $syncedIds[$uid] = true;

            // Startpasswort (lokales Konto)
            if ($r['password'] !== '' && !$usePw) {
                $pwSkipped++;
            } elseif ($r['password'] !== '') {
                $fp = sync_pw_fp($r['login'], $r['password']);
                $neverChanged = empty($u['password_hash']) || (int)$u['must_change_pw'] === 1;
                if (($neverChanged && $u['pw_import_fp'] !== $fp) || ($overwritePw && $u['pw_import_fp'] !== $fp)) {
                    if (!$dry) {
                        q(
                            'UPDATE users SET password_hash = ?, must_change_pw = 1, pw_import_fp = ? WHERE id = ?',
                            [password_hash($r['password'], PASSWORD_DEFAULT, ['cost' => 9]), $fp, $uid]
                        );
                    }
                    $report['passwords_set']++;
                }
            }

            // Klassen exakt setzen
            $want = [];
            foreach ($r['classes'] as $cn) {
                $want[$classId($cn)] = true;
            }
            $have = [];
            foreach (all('SELECT class_id FROM class_members WHERE user_id = ?', [$uid]) as $m) {
                $have[(int)$m['class_id']] = true;
            }
            foreach (array_diff_key($want, $have) as $cid => $_) {
                q('INSERT INTO class_members (class_id, user_id) VALUES (?, ?)', [$cid, $uid]);
                $report['memberships_added']++;
            }
            foreach (array_diff_key($have, $want) as $cid => $_) {
                q('DELETE FROM class_members WHERE class_id = ? AND user_id = ?', [$cid, $uid]);
                $report['memberships_removed']++;
            }
        }

        if ($deactivate) {
            // Nur Konten aus dem Abgleich – lokal angelegte Konten und Admins bleiben
            foreach (all("SELECT id, login FROM users WHERE active = 1 AND source = 'sync' AND is_admin = 0") as $u) {
                if (!isset($syncedIds[(int)$u['id']])) {
                    q('UPDATE users SET active = 0 WHERE id = ?', [$u['id']]);
                    q('DELETE FROM class_members WHERE user_id = ?', [$u['id']]);
                    $report['deactivated']++;
                    $report['details'][] = "- {$u['login']} deaktiviert";
                }
            }
        }

        if ($cleanup) {
            $empty = all(
                "SELECT c.id FROM classes c
                 WHERE NOT EXISTS (SELECT 1 FROM class_members m WHERE m.class_id = c.id)
                   AND NOT EXISTS (SELECT 1 FROM board_shares s WHERE s.target_type = 'class' AND s.target_id = c.id)"
            );
            foreach ($empty as $c) {
                q('DELETE FROM classes WHERE id = ?', [$c['id']]);
                $report['classes_removed']++;
            }
        }

        $dry ? $db->rollback() : $db->commit();   // Probelauf: alles zurückrollen
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
    if ($pwSkipped > 0) {
        array_unshift($report['details'], "Hinweis: Passwortspalte bei {$pwSkipped} Konten ignoriert – lokale Konten sind ausgeschaltet, die Anmeldung läuft über IMAP/Microsoft 365.");
    }
    return $report;
}

/** Bequemer Einstieg: CSV-Text → Bericht (inkl. Parserfehler). */
function sync_from_csv(string $content, array $opts = []): array
{
    [$rows, $errors] = sync_parse_csv($content);
    if (!$rows && $errors) {
        return ['ok' => false, 'errors' => $errors];
    }
    $report = sync_users($rows, $opts);
    $report['ok'] = true;
    $report['errors'] = $errors;
    return $report;
}

/* ------------------------------------------------------------------ *
 * Schuljahreswechsel – VOR dem Import der neuen Klassenliste ausführen
 *
 * Klassen werden beim Abgleich über den Namen erkannt. Ohne diesen Schritt
 * würde die neue „10a“ alle Pinnwände erben, die für die alte „10a“
 * freigegeben waren. Deshalb wird jede Klassenfreigabe in Einzelfreigaben
 * für die Personen umgewandelt, die JETZT in der Klasse sind (mit demselben
 * Recht), und danach gelöscht.
 *   → Die alte Klasse behält ihren Zugriff, die neue erbt nichts.
 * ------------------------------------------------------------------ */
function year_change(bool $dry = false): array
{
    $report = ['dry_run' => $dry, 'class_shares' => 0, 'boards' => 0, 'user_shares' => 0, 'details' => []];
    $shares = all(
        "SELECT s.board_id, s.target_id AS class_id, s.can_write, b.title, b.owner_id, c.name AS class_name
         FROM board_shares s
         JOIN boards b ON b.id = s.board_id
         JOIN classes c ON c.id = s.target_id
         WHERE s.target_type = 'class'
         ORDER BY b.title, c.name"
    );
    $db = db();
    $db->begin_transaction();
    try {
        $boards = [];
        $now = time();
        foreach ($shares as $s) {
            $members = all(
                'SELECT u.id FROM class_members m JOIN users u ON u.id = m.user_id
                 WHERE m.class_id = ? AND u.active = 1 AND u.id <> ?',
                [$s['class_id'], $s['owner_id']]
            );
            foreach ($members as $m) {
                // Hat die Person schon eine Einzelfreigabe, gilt das höhere Recht.
                q(
                    "INSERT INTO board_shares (board_id, target_type, target_id, can_write, created_at)
                     VALUES (?, 'user', ?, ?, ?)
                     ON DUPLICATE KEY UPDATE can_write = GREATEST(can_write, VALUES(can_write))",
                    [$s['board_id'], $m['id'], (int)$s['can_write'], $now]
                );
            }
            q("DELETE FROM board_shares WHERE board_id = ? AND target_type = 'class' AND target_id = ?", [$s['board_id'], $s['class_id']]);
            $report['class_shares']++;
            $report['user_shares'] += count($members);
            $boards[(int)$s['board_id']] = true;
            $report['details'][] = "„{$s['title']}“: Klasse {$s['class_name']} → " . count($members) . ' Personen ('
                . ((int)$s['can_write'] ? 'schreiben' : 'lesen') . ')';
        }
        $report['boards'] = count($boards);
        $dry ? $db->rollback() : $db->commit();   // Probelauf: alles zurückrollen
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
    return $report;
}
