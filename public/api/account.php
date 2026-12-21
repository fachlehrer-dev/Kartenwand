<?php
/**
 * API: eigenes Konto (Passwort ändern). Nur angemeldet.
 */
declare(strict_types=1);
require __DIR__ . '/../../src/api.php';
$user = require_login(true);   // auch vor dem Pflicht-Passwortwechsel erlaubt

api_run([], function (string $action, array $in) use ($user): array {
    switch ($action) {
        case 'account_password': {
            $u = $user;
            if (empty($u['password_hash'])) {
                fail(400, 'Dein Konto nutzt die Anmeldung über ' . (($_SESSION['via'] ?? '') === 'm365' ? 'Microsoft 365' : 'den Mailserver') . ' – das Passwort änderst du dort.');
            }
            if (($wait = login_blocked((string)$u['login'])) > 0) {
                fail(429, 'Zu viele Fehlversuche. Bitte in ' . wait_text($wait) . ' erneut versuchen.');
            }
            if (!password_verify((string)($in['current'] ?? ''), $u['password_hash'])) {
                $lock = login_failed((string)$u['login']);
                fail(400, 'Das aktuelle Passwort stimmt nicht.' . ($lock ? ' Zu viele Fehlversuche – gesperrt für ' . wait_text($lock) . '.' : ''));
            }
            login_succeeded((string)$u['login']);
            $new = (string)($in['new'] ?? '');
            if ($new !== (string)($in['repeat'] ?? '')) {
                fail(400, 'Die neuen Passwörter stimmen nicht überein.');
            }
            if (password_verify($new, $u['password_hash'])) {
                fail(400, 'Das neue Passwort muss sich vom bisherigen unterscheiden.');
            }
            if ($p = password_problem($new, $u)) {
                fail(400, $p);
            }
            set_password((int)$u['id'], $new, false);
            session_regenerate_id(true);
            return ['ok' => true];
        }
    }
    fail(404, 'Unbekannte Aktion');
});
