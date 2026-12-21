<?php
/**
 * Einrichtungs-Assistent
 *  1. Setup-Code eingeben (steht in storage/setup-code.txt – nur wer per
 *     SFTP/SSH Zugriff hat, kann die Installation übernehmen)
 *  2. Datenbank-Zugang → config/config.php wird geschrieben
 *  3. Tabellen anlegen, lokales Admin-Konto mit Passwort anlegen
 * Danach ist setup.php gesperrt.
 */
declare(strict_types=1);
define('KW_SETUP', true);
require __DIR__ . '/../src/bootstrap.php';

html_headers("default-src 'self'; style-src 'self'; script-src 'none'; frame-ancestors 'none'; form-action 'self'");

$codeFile = APP_ROOT . '/storage/setup-code.txt';
$hasConfig = $GLOBALS['__CONFIG'] !== null;
$error = '';
$info = '';

// Schon eingerichtet? (mind. ein Admin mit lokalem Passwort)
$done = false;
if ($hasConfig) {
    try {
        $done = (bool)val("SELECT COUNT(*) FROM users WHERE is_admin = 1 AND password_hash IS NOT NULL");
    } catch (Throwable $e) {
        $done = false;
    }
}
if ($done) {
    @unlink($codeFile);
    setup_page('Einrichtung abgeschlossen', '<p>Kartenwand ist bereits eingerichtet.</p><a class="btn btn-primary" href="login.php">Zur Anmeldung</a>');
    exit;
}

// Session ohne DB-abhängige Einstellungen
session_name('KWSETUP');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => is_https()]);
session_start();
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$csrfOk = fn() => hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''));

if (!is_file($codeFile)) {
    @mkdir(dirname($codeFile), 0750, true);
    if (@file_put_contents($codeFile, strtoupper(bin2hex(random_bytes(4))) . "\n") === false) {
        setup_page('Einrichtung', '<p class="alert">Der Ordner <code>storage/</code> ist nicht beschreibbar. Bitte Schreibrechte für PHP setzen (z. B. 755) und neu laden.</p>');
        exit;
    }
}
$code = trim((string)file_get_contents($codeFile));

/* ---------- Schritt 1: Setup-Code ---------- */
if (empty($_SESSION['code_ok'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrfOk()) {
        if (hash_equals($code, strtoupper(trim((string)($_POST['code'] ?? ''))))) {
            session_regenerate_id(true);
            $_SESSION['code_ok'] = true;
            header('Location: setup.php');
            exit;
        }
        $error = 'Der Code stimmt nicht.';
    }
    setup_page('Einrichtung – Schritt 1 von 3', setup_alert($error) . '
      <p>Zum Schutz vor Fremden musst du bestätigen, dass du Zugriff auf den Server hast.
      Öffne per SFTP oder SSH die Datei <code>storage/setup-code.txt</code> und gib den Code ein.</p>
      <p class="hint">SSH: <code>cat storage/setup-code.txt</code></p>
      <form method="post">
        <input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">
        <label>Setup-Code <input name="code" required autocomplete="off" autofocus></label>
        <button class="btn btn-primary" type="submit">Weiter</button>
      </form>');
    exit;
}

/* ---------- Schritt 2: Datenbank ---------- */
if (!$hasConfig) {
    $f = [
        'host' => trim((string)($_POST['host'] ?? 'localhost')),
        'name' => trim((string)($_POST['name'] ?? '')),
        'user' => trim((string)($_POST['user'] ?? '')),
        'pass' => (string)($_POST['pass'] ?? ''),
    ];
    $manual = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrfOk()) {
        $cfg = ['host' => $f['host'], 'name' => $f['name'], 'user' => $f['user'], 'password' => $f['pass']];
        try {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $test = new mysqli($cfg['host'], $cfg['user'], $cfg['password'], $cfg['name']);
            $test->query('SELECT 1');
            $test->close();
            $php = "<?php\n// Kartenwand – Datenbankzugang (vom Setup erzeugt). Alle anderen Einstellungen: Admin-Bereich.\nreturn " .
                var_export(['db' => $cfg, 'timezone' => 'Europe/Berlin', 'session_hours' => 10], true) . ";\n";
            if (@file_put_contents(config_file(), $php, LOCK_EX) !== false) {
                @chmod(config_file(), 0640);
                header('Location: setup.php');
                exit;
            }
            $manual = $php;
            $error = 'Die Verbindung klappt, aber config/config.php konnte nicht geschrieben werden. Bitte den Inhalt unten selbst als config/config.php hochladen und die Seite neu laden.';
        } catch (mysqli_sql_exception $e) {
            $error = 'Keine Verbindung zur Datenbank: ' . $e->getMessage();
        }
    }
    setup_page('Einrichtung – Schritt 2 von 3: Datenbank', setup_alert($error) .
        ($manual ? '<pre class="report">' . e($manual) . '</pre>' : '') . '
      <p>All-Inkl: Datenbank im KAS unter <b>Datenbanken</b> anlegen. Host ist meist <code>localhost</code>.</p>
      <form method="post">
        <input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">
        <label>Host <input name="host" value="' . e($f['host']) . '"></label>
        <label>Datenbankname <input name="name" value="' . e($f['name']) . '" placeholder="d0xxxxxx"></label>
        <label>Benutzer <input name="user" value="' . e($f['user']) . '" autocomplete="off"></label>
        <label>Passwort <input name="pass" type="password" autocomplete="new-password"></label>
        <button class="btn btn-primary" type="submit">Verbindung prüfen und speichern</button>
      </form>');
    exit;
}

/* ---------- Schritt 3: Tabellen + Admin ---------- */
try {
    $info = run_migrations();
} catch (Throwable $e) {
    setup_page('Einrichtung – Fehler', setup_alert('Tabellen konnten nicht angelegt werden: ' . $e->getMessage()));
    exit;
}

$v = [
    'login' => normalize_login((string)($_POST['login'] ?? 'admin')),
    'first' => clean_text($_POST['first'] ?? '', 100, false),
    'last' => clean_text($_POST['last'] ?? '', 100, false),
    'email' => normalize_login((string)($_POST['email'] ?? '')),
    'app' => clean_text($_POST['app'] ?? 'Kartenwand', 100, false),
];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $csrfOk()) {
    $pw = (string)($_POST['pw'] ?? '');
    $pw2 = (string)($_POST['pw2'] ?? '');
    if (!preg_match('/^[a-z0-9._@-]{3,190}$/', $v['login'])) {
        $error = 'Benutzername: 3–190 Zeichen, nur Buchstaben, Ziffern und . _ @ -';
    } elseif ($v['first'] === '' || $v['last'] === '') {
        $error = 'Bitte Vor- und Nachname angeben.';
    } elseif (mb_strlen($pw) < 12) {
        $error = 'Das Admin-Passwort muss mindestens 12 Zeichen lang sein.';
    } elseif ($pw !== $pw2) {
        $error = 'Die Passwörter stimmen nicht überein.';
    } elseif (one('SELECT id FROM users WHERE login = ?', [$v['login']])) {
        $error = 'Diesen Benutzernamen gibt es schon.';
    } else {
        q(
            'INSERT INTO users (login, first_name, last_name, email, role, active, is_admin, source, password_hash, created_at, pw_changed_at)
             VALUES (?, ?, ?, ?, 2, 1, 1, ?, ?, ?, ?)',
            [$v['login'], $v['first'], $v['last'], $v['email'], 'local', password_hash($pw, PASSWORD_DEFAULT), time(), time()]
        );
        settings_save([
            'app_name' => $v['app'] !== '' ? $v['app'] : 'Kartenwand',
            'base_url' => preg_replace('~/setup\.php.*$~', '', base_url()),
            'auth_local_enabled' => true,
        ]);
        @unlink($codeFile);
        $_SESSION = [];
        session_destroy();
        setup_page('Fertig!', '
          <p>Kartenwand ist eingerichtet. Melde dich jetzt mit <b>' . e($v['login']) . '</b> an und lege im
          Admin-Bereich unter <b>Einstellungen</b> fest, ob zusätzlich IMAP und/oder Microsoft 365 genutzt werden.</p>
          <a class="btn btn-primary" href="login.php">Zur Anmeldung</a>');
        exit;
    }
}
setup_page('Einrichtung – Schritt 3 von 3: Admin-Konto', setup_alert($error) . '
  <p class="hint">' . e($info) . '</p>
  <p>Dieses <b>lokale</b> Konto funktioniert immer – auch wenn IMAP oder Microsoft 365 einmal nicht erreichbar sind.</p>
  <form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">
    <label>Name der Plattform <input name="app" value="' . e($v['app']) . '"></label>
    <div class="row">
      <label>Vorname <input name="first" required value="' . e($v['first']) . '"></label>
      <label>Nachname <input name="last" required value="' . e($v['last']) . '"></label>
    </div>
    <label>Benutzername <input name="login" required value="' . e($v['login']) . '"></label>
    <label>E-Mail (optional) <input name="email" type="email" value="' . e($v['email']) . '"></label>
    <label>Passwort (mind. 12 Zeichen) <input name="pw" type="password" required minlength="12" autocomplete="new-password"></label>
    <label>Passwort wiederholen <input name="pw2" type="password" required minlength="12" autocomplete="new-password"></label>
    <button class="btn btn-primary" type="submit">Admin anlegen und abschließen</button>
  </form>');

/* ------------------------------------------------------------------ */

function setup_alert(string $msg): string
{
    return $msg !== '' ? '<p class="alert" role="alert">' . e($msg) . '</p>' : '';
}

function setup_page(string $title, string $body): void
{
    echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . e($title) . ' – Kartenwand</title>
<link rel="icon" href="favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="assets/app.css"></head>
<body class="login-page"><main class="login-box login-wide">
<div class="brand"><span class="logo" aria-hidden="true"></span>Kartenwand</div>
<h1>' . e($title) . '</h1>' . $body . '</main></body></html>';
}
