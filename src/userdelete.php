<?php
declare(strict_types=1);

/* ------------------------------------------------------------------ *
 * Deaktivierte Nutzer löschen
 *
 *  - eigene Pinnwände: an eine andere (aktive) Person übertragen oder löschen
 *  - Einzelfreigaben auf fremden Pinnwänden: übertragen oder entfernen
 *    (Freigaben über Klasse/Rolle hängen nicht an der Person)
 *  - Karten auf fremden Pinnwänden bleiben, Verfasser: „ehemaliger Nutzer“
 * ------------------------------------------------------------------ */

const FORMER_USER = 'ehemaliger Nutzer';

/** Was hängt an diesem Konto? (für den Lösch-Dialog) */
function user_delete_info(array $t): array
{
    $boards = all(
        'SELECT b.id, b.title, (SELECT COUNT(*) FROM cards c WHERE c.board_id = b.id) AS n
         FROM boards b WHERE b.owner_id = ? ORDER BY b.title',
        [$t['id']]
    );
    $shares = all(
        "SELECT s.id, s.can_write, b.title, u.first_name, u.last_name
         FROM board_shares s JOIN boards b ON b.id = s.board_id LEFT JOIN users u ON u.id = b.owner_id
         WHERE s.target_type = 'user' AND s.target_id = ? ORDER BY b.title",
        [$t['id']]
    );
    return [
        'user' => ['id' => (int)$t['id'], 'name' => display_name($t), 'login' => $t['login'], 'active' => (int)$t['active'] === 1],
        'boards' => array_map(fn($b) => ['id' => (int)$b['id'], 'title' => $b['title'], 'cards' => (int)$b['n']], $boards),
        'shares' => array_map(fn($s) => [
            'id' => (int)$s['id'], 'title' => $s['title'], 'canWrite' => (int)$s['can_write'] === 1,
            'owner' => trim($s['first_name'] . ' ' . $s['last_name']),
        ], $shares),
        'foreignCards' => (int)val(
            'SELECT COUNT(*) FROM cards c JOIN boards b ON b.id = c.board_id WHERE c.created_by = ? AND b.owner_id <> ?',
            [$t['id'], $t['id']]
        ),
    ];
}

/** Ziel einer Übertragung prüfen: aktives Konto, nicht das zu löschende. 0 = löschen/entfernen. */
function delete_target(int $id, array $deleting): int
{
    if ($id === 0) {
        return 0;
    }
    if (in_array($id, $deleting, true) || !one('SELECT id FROM users WHERE id = ? AND active = 1', [$id])) {
        fail(400, 'Die gewählte Person gibt es nicht (mehr) oder sie ist deaktiviert');
    }
    return $id;
}

/**
 * Löscht ein deaktiviertes Konto.
 * $boardPlan: [boardId => neuer Eigentümer (0 = Pinnwand löschen)] – fehlende Pinnwände: $defaultOwner
 * $sharePlan: [shareId => Person (0 = entfernen)] – fehlende Freigaben werden entfernt
 */
function user_delete(array $t, int $defaultOwner, array $boardPlan, array $sharePlan): array
{
    $uid = (int)$t['id'];
    $deleting = [$uid];
    $defaultOwner = delete_target($defaultOwner, $deleting);
    $plan = [];
    foreach (all('SELECT id FROM boards WHERE owner_id = ?', [$uid]) as $b) {
        $bid = (int)$b['id'];
        $plan[$bid] = array_key_exists($bid, $boardPlan) ? delete_target((int)$boardPlan[$bid], $deleting) : $defaultOwner;
    }
    $shares = [];
    foreach (all("SELECT * FROM board_shares WHERE target_type = 'user' AND target_id = ?", [$uid]) as $s) {
        $shares[] = [$s, delete_target((int)($sharePlan[(int)$s['id']] ?? 0), $deleting)];
    }

    $paths = [];
    $report = ['transferred' => 0, 'deleted' => 0, 'shares_moved' => 0, 'shares_removed' => 0];
    tx(function () use ($uid, $plan, $shares, &$paths, &$report) {
        foreach ($plan as $bid => $to) {
            if ($to === 0) {
                foreach (all('SELECT path FROM card_files WHERE board_id = ?', [$bid]) as $f) {
                    $paths[] = (string)$f['path'];
                }
                delete_board_rows($bid);
                $report['deleted']++;
            } else {
                q('UPDATE boards SET owner_id = ? WHERE id = ?', [$to, $bid]);
                // neuer Eigentümer braucht keine Einzelfreigabe mehr
                q("DELETE FROM board_shares WHERE board_id = ? AND target_type = 'user' AND target_id = ?", [$bid, $to]);
                bump_board($bid);
                $report['transferred']++;
            }
        }
        foreach ($shares as [$s, $to]) {
            q('DELETE FROM board_shares WHERE id = ?', [$s['id']]);
            $bid = (int)$s['board_id'];
            $owner = (int)val('SELECT owner_id FROM boards WHERE id = ?', [$bid]);
            if ($to === 0 || $to === $owner) {
                $report['shares_removed']++;
                continue;
            }
            // Hat die Person schon ein Recht auf dieser Pinnwand, gilt das höhere.
            q(
                "INSERT INTO board_shares (board_id, target_type, target_id, can_write, created_at) VALUES (?, 'user', ?, ?, ?)
                 ON DUPLICATE KEY UPDATE can_write = GREATEST(can_write, VALUES(can_write))",
                [$bid, $to, (int)$s['can_write'], time()]
            );
            bump_board($bid);
            $report['shares_moved']++;
        }
        user_delete_rows($uid);
    });
    foreach ($paths as $p) {
        delete_stored_file($p);
    }
    return $report;
}

/** Alle deaktivierten Konten löschen: Pinnwände an eine Person (0 = löschen), Einzelfreigaben entfernen. */
function users_delete_inactive(int $owner, int $me): array
{
    $ids = array_map(fn($r) => (int)$r['id'], all('SELECT id FROM users WHERE active = 0 AND id <> ?', [$me]));
    $owner = delete_target($owner, $ids);
    $sum = ['users' => 0, 'transferred' => 0, 'deleted' => 0, 'shares_moved' => 0, 'shares_removed' => 0];
    foreach ($ids as $id) {
        $t = one('SELECT * FROM users WHERE id = ?', [$id]);
        if (!$t) {
            continue;
        }
        foreach (user_delete($t, $owner, [], []) as $k => $v) {
            $sum[$k] += $v;
        }
        $sum['users']++;
    }
    return $sum;
}

function delete_board_rows(int $bid): void
{
    q('DELETE FROM card_files WHERE board_id = ?', [$bid]);
    q('DELETE FROM board_shares WHERE board_id = ?', [$bid]);
    q('DELETE FROM cards WHERE board_id = ?', [$bid]);
    q('DELETE FROM board_columns WHERE board_id = ?', [$bid]);
    q('DELETE FROM boards WHERE id = ?', [$bid]);
}

function user_delete_rows(int $uid): void
{
    $login = (string)val('SELECT login FROM users WHERE id = ?', [$uid]);
    q('UPDATE cards SET author_name = ?, created_by = NULL WHERE created_by = ?', [FORMER_USER, $uid]);
    q("DELETE FROM board_shares WHERE target_type = 'user' AND target_id = ?", [$uid]);
    q('DELETE FROM class_members WHERE user_id = ?', [$uid]);
    q('DELETE FROM login_locks WHERE k = ?', [lock_key_account($login)]);
    q('DELETE FROM users WHERE id = ?', [$uid]);
}
