<?php
/** Abmelden (nur mit gültigem CSRF-Token). */
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();   // ohne Login-Pflicht: Abmelden geht immer
if (csrf_check($_GET['t'] ?? null)) {
    logout();
}
header('Location: login.php');
