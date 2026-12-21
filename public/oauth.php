<?php
/** Rücksprung von Microsoft 365 – bewusst ohne Login-Prüfung (hier wird angemeldet). */
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();

$return = (string)($_SESSION['return'] ?? '');
unset($_SESSION['return']);

if (!setting('auth_m365_enabled')) {
    http_response_code(404);
    exit('Microsoft-Anmeldung ist nicht aktiviert.');
}

try {
    $r = m365_handle_callback($_GET);
    [$ok, $msg] = complete_login($r['identity'], $r['first'], $r['last'], 'm365');
    if ($ok) {
        header('Location: index.php' . $return);
        exit;
    }
    $_SESSION['login_error'] = $msg;
} catch (RuntimeException $e) {
    error_log('[kartenwand] M365: ' . $e->getMessage());
    $_SESSION['login_error'] = $e->getMessage();
}
header('Location: login.php');
