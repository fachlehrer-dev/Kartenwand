<?php
/**
 * API: Verwaltung (Nutzer, CSV-Abgleich, Einstellungen, Sperren). Nur für Admins.
 */
declare(strict_types=1);
require __DIR__ . '/../../src/api.php';
$user = require_admin();

api_run(['admin_overview', 'admin_users', 'admin_settings_get', 'admin_locks', 'admin_user_search', 'admin_user_delete_info', 'admin_inactive_info'], function (string $action, array $in) use ($user): array {
    $me = $user;
    switch ($action) {
        case 'admin_overview': {
            $counts = [];
            foreach (all('SELECT role, COUNT(*) AS n FROM users WHERE active = 1 GROUP BY role') as $r) {
                $counts[(int)$r['role']] = (int)$r['n'];
            }
            $base = rtrim(base_url(), '/');
            return [
                'users' => (int)val('SELECT COUNT(*) FROM users WHERE active = 1'),
                'inactive' => (int)val('SELECT COUNT(*) FROM users WHERE active = 0'),
                'byRole' => $counts,
                'classes' => (int)val('SELECT COUNT(*) FROM classes'),
                'boards' => (int)val('SELECT COUNT(*) FROM boards'),
                'cards' => (int)val('SELECT COUNT(*) FROM cards'),
                'lastSync' => val('SELECT MAX(synced_at) FROM users') !== null ? (int)val('SELECT MAX(synced_at) FROM users') : null,
                'cronUrl' => $base . '/cron.php?key=' . rawurlencode((string)setting('cron_key')),
                'm365RedirectUri' => m365_redirect_uri(),
                'uploadLimitServer' => ini_get('upload_max_filesize') . ' / ' . ini_get('post_max_size'),
            ];
        }

        case 'admin_users': {
            $term = str_in($in, 'q', 100);
            $where = '1=1';
            $p = [];
            if ($term !== '') {
                $like = like_term($term);
                $where = "(LOWER(u.first_name) LIKE ? OR LOWER(u.last_name) LIKE ? OR u.login LIKE ?
                          OR u.id IN (SELECT m.user_id FROM class_members m JOIN classes c ON c.id = m.class_id WHERE LOWER(c.name) LIKE ?))";
                $p = [$like, $like, $like, $like];
            }
            if (isset($in['role']) && $in['role'] !== '') {
                $where .= ' AND u.role = ?';
                $p[] = (int)$in['role'];
            }
            $rows = all("SELECT u.* FROM users u WHERE $where ORDER BY u.active DESC, u.last_name, u.first_name LIMIT 300", $p);
            $ids = array_map(fn($r) => (int)$r['id'], $rows);
            $cls = [];
            if ($ids) {
                foreach (all(
                    'SELECT m.user_id, c.name FROM class_members m JOIN classes c ON c.id = m.class_id WHERE m.user_id IN (' . in_list($ids) . ') ORDER BY c.name',
                    $ids
                ) as $r) {
                    $cls[(int)$r['user_id']][] = $r['name'];
                }
            }
            return ['users' => array_map(function ($r) use ($cls) {
                $r['classes'] = implode(', ', $cls[(int)$r['id']] ?? []);
                return admin_user_json($r);
            }, $rows)];
        }

        case 'admin_user_save': {
            // Anlegen (id = 0) oder Bearbeiten eines Kontos
            $id = (int)($in['id'] ?? 0);
            $login = normalize_login(str_in($in, 'login', 190, true));
            $first = str_in($in, 'firstName', 100);
            $last = str_in($in, 'lastName', 100, true);
            $email = str_in($in, 'email', 190);
            $role = (int)($in['role'] ?? 0);
            if (!array_key_exists($role, role_names())) fail(400, 'Unbekannte Rolle');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail(400, 'E-Mail-Adresse ist ungültig');
            $clash = one('SELECT id FROM users WHERE login = ? AND id <> ?', [$login, $id]);
            if ($clash) fail(400, 'Dieser Benutzername ist schon vergeben');
            $isAdmin = bool_in($in, 'isAdmin') ? 1 : 0;

            if ($id === 0) {
                $pw = (string)($in['password'] ?? '');
                if ($pw !== '') admin_check_start_password($pw);
                q(
                    'INSERT INTO users (login, first_name, last_name, email, role, active, is_admin, source, password_hash, must_change_pw, created_at)
                     VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)',
                    [$login, $first, $last, $email, $role, $isAdmin, 'local',
                     $pw !== '' ? password_hash($pw, PASSWORD_DEFAULT) : null, $pw !== '' && bool_in($in, 'mustChange') ? 1 : 0, time()]
                );
                return ['id' => insert_id()];
            }
            $t = admin_target($in);
            if (!$isAdmin && (int)$t['id'] === (int)$me['id']) fail(400, 'Du kannst dir die Admin-Rechte nicht selbst entziehen');
            if (!$isAdmin && admin_is_last($t)) fail(400, 'Mindestens ein Admin mit lokalem Passwort muss bleiben');
            q(
                'UPDATE users SET login = ?, first_name = ?, last_name = ?, email = ?, role = ?, is_admin = ? WHERE id = ?',
                [$login, $first, $last, $email, $role, $isAdmin, $t['id']]
            );
            return ['ok' => true];
        }

        case 'admin_user_set_password': {
            $t = admin_target($in);
            $pw = (string)($in['password'] ?? '');
            admin_check_start_password($pw);
            $must = bool_in($in, 'mustChange') && (int)$t['id'] !== (int)$me['id'];
            set_password((int)$t['id'], $pw, $must);
            return ['ok' => true];
        }

        case 'admin_user_remove_password': {
            $t = admin_target($in);
            if ((int)$t['id'] === (int)$me['id']) fail(400, 'Du kannst dein eigenes Passwort hier nicht entfernen');
            if (admin_is_last($t)) fail(400, 'Mindestens ein Admin mit lokalem Passwort muss bleiben');
            q('UPDATE users SET password_hash = NULL, must_change_pw = 0, pw_import_fp = NULL WHERE id = ?', [$t['id']]);
            return ['ok' => true];
        }

        case 'admin_user_unlock': {
            $t = admin_target($in);
            login_unlock((string)$t['login']);
            return ['ok' => true];
        }

        case 'admin_locks': {
            $rows = all('SELECT * FROM login_locks WHERE k LIKE ? AND locked_until > ? ORDER BY locked_until DESC LIMIT 100', ['a:%', time()]);
            return ['locks' => array_map(fn($r) => [
                'key' => $r['k'], 'type' => 'konto',
                'who' => substr($r['k'], 2), 'until' => (int)$r['locked_until'], 'level' => (int)$r['level'],
            ], $rows)];
        }

        case 'admin_lock_remove': {
            q('DELETE FROM login_locks WHERE k = ?', [str_in($in, 'key', 200, true)]);
            return ['ok' => true];
        }

        case 'admin_user_set_active': {
            $t = admin_target($in);
            $active = bool_in($in, 'active') ? 1 : 0;
            if (!$active && (int)$t['id'] === (int)$me['id']) fail(400, 'Du kannst dich nicht selbst deaktivieren');
            if (!$active && admin_is_last($t)) fail(400, 'Mindestens ein Admin mit lokalem Passwort muss bleiben');
            q('UPDATE users SET active = ? WHERE id = ?', [$active, $t['id']]);
            return ['ok' => true];
        }

        case 'admin_user_search': {
            // Personenauswahl beim Löschen (nur aktive Konten, keine Klassen/Rollen)
            $term = str_in($in, 'q', 100);
            if (mb_strlen($term) < 2) return ['users' => []];
            $like = like_term($term);
            $not = array_map('intval', array_filter(explode(',', (string)($in['not'] ?? ''))));
            $rows = all(
                "SELECT * FROM users WHERE active = 1 AND (
                    LOWER(first_name) LIKE ? OR LOWER(last_name) LIKE ? OR LOWER(CONCAT(first_name, ' ', last_name)) LIKE ? OR LOWER(login) LIKE ?)
                 ORDER BY last_name, first_name LIMIT 20",
                [$like, $like, $like, $like]
            );
            $rows = array_filter($rows, fn($x) => !in_array((int)$x['id'], $not, true));
            return ['users' => array_values(array_map(fn($x) => [
                'id' => (int)$x['id'], 'label' => display_name($x), 'sub' => $x['login'] . ' · ' . role_name((int)$x['role']),
            ], $rows))];
        }

        case 'admin_user_delete_info': {
            $t = admin_target($in);
            return user_delete_info($t);
        }

        case 'admin_user_delete': {
            $t = admin_target($in);
            if ((int)$t['id'] === (int)$me['id']) fail(400, 'Du kannst dich nicht selbst löschen');
            if ((int)$t['active'] === 1) fail(400, 'Nur deaktivierte Konten können gelöscht werden');
            $boards = [];
            foreach ((array)($in['boards'] ?? []) as $k => $v) $boards[(int)$k] = (int)$v;
            $shares = [];
            foreach ((array)($in['shares'] ?? []) as $k => $v) $shares[(int)$k] = (int)$v;
            return ['report' => user_delete($t, int_in($in, 'owner'), $boards, $shares)];
        }

        case 'admin_inactive_info': {
            return [
                'users' => (int)val('SELECT COUNT(*) FROM users WHERE active = 0 AND id <> ?', [$me['id']]),
                'boards' => (int)val('SELECT COUNT(*) FROM boards b JOIN users u ON u.id = b.owner_id WHERE u.active = 0 AND u.id <> ?', [$me['id']]),
                'shares' => (int)val("SELECT COUNT(*) FROM board_shares s JOIN users u ON u.id = s.target_id WHERE s.target_type = 'user' AND u.active = 0"),
            ];
        }

        case 'admin_inactive_delete': {
            return ['report' => users_delete_inactive(int_in($in, 'owner'), (int)$me['id'])];
        }

        case 'admin_settings_get':
            return ['settings' => settings_public(), 'schema' => array_map(fn($s) => $s[0], settings_schema())];

        case 'admin_settings_save': {
            $v = (array)($in['settings'] ?? []);
            unset($v['altcha_hmac_key'], $v['altcha_key_sig_key']);
            if (isset($v['captcha_mode']) && !in_array($v['captcha_mode'], ['off', 'altcha'], true)) fail(400, 'Ungültiger Captcha-Modus');
            if (isset($v['altcha_difficulty']) && !in_array($v['altcha_difficulty'], ['leicht', 'mittel', 'hoch'], true)) fail(400, 'Ungültige Schwierigkeit');
            if (isset($v['imap_encryption']) && !in_array($v['imap_encryption'], ['ssl', 'starttls', 'none'], true)) fail(400, 'Ungültige Verschlüsselung');
            if (isset($v['imap_login_format']) && !str_contains((string)$v['imap_login_format'], '%s')) fail(400, 'Das Login-Format muss %s enthalten');
            if (isset($v['base_url']) && $v['base_url'] !== '' && !preg_match('~^https?://[^\s]+$~', (string)$v['base_url'])) fail(400, 'Basis-URL ist ungültig');
            foreach (['imprint_url' => 'Impressum', 'privacy_url' => 'Datenschutzerklärung'] as $k => $l) {
                if (isset($v[$k]) && $v[$k] !== '' && !preg_match('~^https?://[^\s<>"]+$~i', (string)$v[$k])) fail(400, "Link zu „{$l}“ muss mit https:// beginnen");
            }
            if (isset($v['m365_tenant']) && $v['m365_tenant'] !== '' && !preg_match('/^[A-Za-z0-9.\-]+$/', (string)$v['m365_tenant'])) fail(400, 'Tenant-ID ist ungültig');
            if (isset($v['role_names'])) {
                $r = [];
                foreach ([0, 1, 2] as $i) {
                    $n = trim((string)($v['role_names'][$i] ?? ''));
                    $r[$i] = $n !== '' ? mb_substr($n, 0, 50) : role_name($i);
                }
                $v['role_names'] = $r;
            }
            foreach (['create_roles', 'public_write_roles'] as $k) {
                if (isset($v[$k])) {
                    $v[$k] = array_values(array_intersect([0, 1, 2], array_map('intval', (array)$v[$k])));
                }
            }
            if (isset($v['upload_max_mb'])) $v['upload_max_mb'] = max(1, min(512, (int)$v['upload_max_mb']));
            if (isset($v['min_password_length'])) $v['min_password_length'] = max(6, min(64, (int)$v['min_password_length']));
            if (isset($v['login_max_attempts'])) $v['login_max_attempts'] = max(2, min(20, (int)$v['login_max_attempts']));
            if (isset($v['login_lock_minutes'])) $v['login_lock_minutes'] = max(1, min(60, (int)$v['login_lock_minutes']));
            if (isset($v['upload_ext'])) {
                $ext = array_filter(array_map(fn($e) => strtolower(trim($e, " .\t")), explode(',', (string)$v['upload_ext'])));
                $bad = array_intersect($ext, ['php', 'phtml', 'phar', 'php5', 'php7', 'pht', 'html', 'htm', 'svg', 'js', 'mjs', 'exe', 'bat', 'cmd', 'sh', 'htaccess', 'xhtml', 'shtml']);
                if ($bad) fail(400, 'Aus Sicherheitsgründen nicht erlaubt: ' . implode(', ', $bad));
                $v['upload_ext'] = implode(',', array_unique($ext));
            }
            // Aussperren verhindern: mindestens ein Weg muss bleiben (lokal gilt für Admins immer)
            if (!empty($v['auth_imap_enabled']) && trim((string)($v['imap_host'] ?? setting('imap_host'))) === '') {
                fail(400, 'Für die Anmeldung per E-Mail-Server fehlt der IMAP-Server');
            }
            if (!empty($v['auth_m365_enabled'])
                && (trim((string)($v['m365_client_id'] ?? setting('m365_client_id'))) === ''
                    || trim((string)($v['m365_tenant'] ?? setting('m365_tenant'))) === ''
                    || (($v['m365_client_secret'] ?? '') === '' && setting('m365_client_secret') === ''))) {
                fail(400, 'Für Microsoft 365 fehlen Tenant-ID, Client-ID oder Client-Secret');
            }
            if (!empty($v['regenerate_cron_key'])) {
                $v['cron_key'] = bin2hex(random_bytes(24));
            }
            unset($v['regenerate_cron_key']);
            settings_save($v);
            return ['settings' => settings_public()];
        }

        case 'admin_imap_test': {
            $host = str_in($in, 'host', 255, true);
            if (!preg_match('/^[A-Za-z0-9.\-]+$/', $host)) fail(400, 'Servername ist ungültig');
            $login = str_in($in, 'login', 190, true);
            $fmt = str_in($in, 'format', 190) ?: '%s';
            $identity = str_contains($login, '@') ? $login : sprintf($fmt, $login);
            try {
                $ok = imap_authenticate($identity, (string)($in['password'] ?? ''), [
                    'host' => $host, 'port' => int_in($in, 'port') ?: 993,
                    'encryption' => in_array($in['encryption'] ?? '', ['ssl', 'starttls', 'none'], true) ? $in['encryption'] : 'ssl',
                    'verify_cert' => bool_in($in, 'verifyCert'),
                ]);
            } catch (Throwable $e) {
                return ['ok' => false, 'message' => 'Verbindung fehlgeschlagen: ' . $e->getMessage()];
            }
            return $ok
                ? ['ok' => true, 'message' => "Anmeldung als „{$identity}“ erfolgreich."]
                : ['ok' => false, 'message' => "Server erreichbar, aber die Anmeldung als „{$identity}“ wurde abgelehnt."];
        }

        case 'admin_year_change': {
            return ['report' => year_change(bool_in($in, 'dryRun'))];
        }

        case 'admin_sync': {
            $content = '';
            if (!empty($_FILES['csv']['tmp_name']) && is_uploaded_file($_FILES['csv']['tmp_name'])) {
                if ($_FILES['csv']['size'] > 10 * 1024 * 1024) fail(400, 'CSV ist zu groß (max. 10 MB)');
                $content = (string)file_get_contents($_FILES['csv']['tmp_name']);
            } else {
                $content = (string)($in['csv'] ?? '');
            }
            if (trim($content) === '') fail(400, 'Keine CSV-Daten');
            $report = sync_from_csv($content, [
                'deactivate_missing' => bool_in($in, 'deactivateMissing'),
                'dry_run' => bool_in($in, 'dryRun'),
                'overwrite_passwords' => bool_in($in, 'overwritePasswords'),
            ]);
            return ['report' => $report];
        }
    }
    fail(404, 'Unbekannte Aktion');
});
