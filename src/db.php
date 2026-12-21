<?php
declare(strict_types=1);

/* ------------------------------------------------------------------ *
 * Datenbank (MySQL/MariaDB über mysqli)
 *
 * Alle Abfragen laufen über Prepared Statements – Werte NIE in den
 * SQL-Text einbauen, sondern immer als ? übergeben:
 *     $u = one('SELECT * FROM users WHERE id = ?', [$id]);
 * ------------------------------------------------------------------ */

function db(): mysqli
{
    static $db = null;
    if ($db instanceof mysqli) {
        return $db;
    }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT); // Fehler als Exception
    $c = cfg('db');
    $db = new mysqli($c['host'] ?? 'localhost', $c['user'], $c['password'], $c['name'], (int)($c['port'] ?? 3306));
    $db->set_charset('utf8mb4');
    $db->query("SET time_zone = '+00:00', sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
    return $db;
}

/** Führt eine Abfrage mit Platzhaltern aus. Liefert das Ergebnis (SELECT) oder null. */
function q(string $sql, array $params = []): ?mysqli_result
{
    $st = db()->prepare($sql);
    if ($params) {
        $types = '';
        foreach ($params as $p) {
            $types .= is_int($p) || is_bool($p) ? 'i' : (is_float($p) ? 'd' : 's');
        }
        $values = array_map(fn($p) => is_bool($p) ? (int)$p : $p, array_values($params));
        $st->bind_param($types, ...$values);
    }
    $st->execute();
    $res = $st->get_result();
    $GLOBALS['__insert_id'] = $st->insert_id;
    $st->close();
    return $res ?: null;
}

/** Erste Zeile als Array oder null. */
function one(string $sql, array $params = []): ?array
{
    $r = q($sql, $params);
    return $r ? ($r->fetch_assoc() ?: null) : null;
}

/** Alle Zeilen als Liste von Arrays. */
function all(string $sql, array $params = []): array
{
    $r = q($sql, $params);
    return $r ? $r->fetch_all(MYSQLI_ASSOC) : [];
}

/** Erster Wert der ersten Zeile oder null. */
function val(string $sql, array $params = [])
{
    $r = q($sql, $params);
    $row = $r ? $r->fetch_row() : null;
    return $row ? $row[0] : null;
}

/** ID des zuletzt eingefügten Datensatzes. */
function insert_id(): int
{
    return (int)($GLOBALS['__insert_id'] ?? 0);
}

/** Führt $fn in einer Transaktion aus (verschachtelt: läuft in der äußeren mit). */
function tx(callable $fn)
{
    static $depth = 0;
    if ($depth > 0) {
        return $fn();
    }
    db()->begin_transaction();
    $depth++;
    try {
        $r = $fn();
        db()->commit();
        return $r;
    } catch (Throwable $e) {
        db()->rollback();
        throw $e;
    } finally {
        $depth--;
    }
}

/** Platzhalter-Liste für IN (...): in_list([1,2,3]) → "?,?,?" */
function in_list(array $values): string
{
    return implode(',', array_fill(0, max(1, count($values)), '?'));
}
