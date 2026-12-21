<?php
declare(strict_types=1);

/* ------------------------------------------------------------------ *
 * Session, CSRF, aktueller Nutzer
 * ------------------------------------------------------------------ */

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    return strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

function base_url(): string
{
    $b = '';
    try {
        $b = (string)setting('base_url');
    } catch (Throwable $e) {
    }
    if ($b !== '') {
        return rtrim($b, '/');
    }
    $scheme = is_https() ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $scheme . '://' . $host . $dir;
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $dir = APP_ROOT . '/storage/sessions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    session_save_path($dir);
    $life = (int)cfg('session_hours', 10) * 3600;
    ini_set('session.gc_maxlifetime', (string)$life);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $path = parse_url(base_url(), PHP_URL_PATH) ?: '/';
    session_name('KWSESS');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => rtrim($path, '/') . '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_check(?string $token): bool
{
    return is_string($token) && $token !== '' && hash_equals(csrf_token(), $token);
}

function current_user(): ?array
{
    static $loaded = false, $user = null;
    if ($loaded) {
        return $user;
    }
    $loaded = true;
    if (!empty($_SESSION['uid'])) {
        $u = one('SELECT * FROM users WHERE id = ?', [(int)$_SESSION['uid']]);
        if ($u && (int)$u['active'] === 1) {
            $user = $u;
        } else {
            unset($_SESSION['uid']);
        }
    }
    return $user;
}

/* ------------------------------------------------------------------ *
 * Login-Prüfung – steht als ERSTE Anweisung nach dem require in jeder
 * Einstiegsdatei (public/*.php, public/api/*.php):
 *
 *   $user = require_login();   nur angemeldet
 *   $user = require_admin();   nur Admins
 *   $user = allow_guest();     ausdrücklich auch ohne Login (öffentliche Pinnwände);
 *                              die Rechte werden dann pro Pinnwand geprüft
 * ------------------------------------------------------------------ */

/** Nur für angemeldete, aktive Konten. $allowPwChange: auch vor dem Pflicht-Passwortwechsel. */
function require_login(bool $allowPwChange = false): array
{
    start_session();
    $u = current_user();
    if (!$u) {
        deny(401, 'Bitte anmelden');
    }
    if (!$allowPwChange && (int)$u['must_change_pw'] === 1) {
        deny(403, 'Bitte zuerst ein eigenes Passwort festlegen.');
    }
    return $u;
}

/** Nur für Admins. */
function require_admin(): array
{
    $u = require_login();
    if (!is_admin($u)) {
        deny(403, 'Nur für Admins');
    }
    return $u;
}

/** Auch ohne Login erlaubt. Liefert das Konto oder null (Gast). */
function allow_guest(bool $allowPwChange = false): ?array
{
    start_session();
    $u = current_user();
    if ($u && !$allowPwChange && (int)$u['must_change_pw'] === 1) {
        deny(403, 'Bitte zuerst ein eigenes Passwort festlegen.');
    }
    return $u;
}

/** Zugriff verweigern: API → JSON-Fehler, Seite → zur Anmeldung. */
function deny(int $status, string $msg): never
{
    if (defined('KW_API')) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
        exit;
    }
    if ($status === 401) {
        header('Location: login.php');
        exit;
    }
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    exit($msg);
}

function is_admin(?array $u): bool
{
    return $u !== null && (int)$u['is_admin'] === 1;
}

function can_create_boards(?array $u): bool
{
    if (!$u) {
        return false;
    }
    if (is_admin($u)) {
        return true;
    }
    $roles = array_map('intval', (array)setting('create_roles'));
    return in_array((int)$u['role'], $roles, true);
}

function normalize_login(string $s): string
{
    return mb_strtolower(clean_text($s, 190, false));
}

function find_user_by_identity(string $identity): ?array
{
    return one(
        "SELECT * FROM users WHERE login = ? OR (email <> '' AND email = ?) ORDER BY id LIMIT 1",
        [$identity, $identity]
    );
}

/**
 * Nach erfolgreicher Authentifizierung (IMAP/M365): Nutzer suchen bzw. anlegen
 * und Session setzen. Rückgabe: [bool ok, string fehlermeldung]
 */
function complete_login(string $identity, string $first, string $last, string $via): array
{
    $identity = normalize_login($identity);
    $first = clean_text($first, 100, false);
    $last = clean_text($last, 100, false);
    if ($identity === '') {
        return [false, 'Anmeldung lieferte keine Kennung.'];
    }
    $u = find_user_by_identity($identity);
    if (!$u && $via === 'imap') {
        // CSV-Login „lisa.lehr“ passt zur IMAP-Kennung „lisa.lehr@schule.de“ (Login-Format „%s@schule.de“)
        $fmt = mb_strtolower((string)setting('imap_login_format'));
        $suffix = str_starts_with($fmt, '%s') ? substr($fmt, 2) : '';
        if ($suffix !== '' && str_ends_with($identity, $suffix)) {
            $u = find_user_by_identity(substr($identity, 0, -strlen($suffix)));
        }
    }
    if (!$u) {
        if (!setting('allow_unknown_users')) {
            return [false, 'Dein Konto ist nicht im Nutzerverzeichnis hinterlegt. Bitte wende dich an die Verwaltung.'];
        }
        q(
            'INSERT INTO users (login, first_name, last_name, email, role, active, source, created_at) VALUES (?, ?, ?, ?, ?, 1, ?, ?)',
            [$identity, $first, $last, str_contains($identity, '@') ? $identity : '', (int)setting('default_role'), 'auto', time()]
        );
        $u = one('SELECT * FROM users WHERE id = ?', [insert_id()]);
    }
    if ((int)$u['active'] !== 1) {
        return [false, 'Dein Konto ist deaktiviert.'];
    }
    if ($u['source'] === 'auto' && ($first !== '' || $last !== '')
        && ($u['first_name'] !== $first || $u['last_name'] !== $last)) {
        q('UPDATE users SET first_name = ?, last_name = ? WHERE id = ?', [$first, $last, $u['id']]);
    }
    // Anmeldung über IMAP/Microsoft 365 hat geklappt: Ein noch unbenutztes Startpasswort
    // aus der CSV (z. B. Geburtsdatum) wird nicht gebraucht und ist leicht zu erraten → löschen.
    // pw_import_fp bleibt, damit der nächste CSV-Abgleich es nicht wieder anlegt.
    if ($via !== 'local' && (int)$u['must_change_pw'] === 1) {
        q('UPDATE users SET password_hash = NULL, must_change_pw = 0 WHERE id = ? AND must_change_pw = 1', [$u['id']]);
    }
    login_session($u, $via);
    return [true, ''];
}

/** Setzt die Sitzung für einen erfolgreich angemeldeten Nutzer. */
function login_session(array $u, string $via): void
{
    q('UPDATE users SET last_login = ? WHERE id = ?', [time(), $u['id']]);
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['via'] = $via;
    unset($_SESSION['csrf']);
}

function logout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'],
            'httponly' => true, 'samesite' => 'Lax',
        ]);
    }
    session_destroy();
}

/* ------------------------------------------------------------------ *
 * Brute-Force-Bremse
 * ------------------------------------------------------------------ */

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? 'cli';
}

/* ------------------------------------------------------------------ *
 * Schutz gegen Passwort-Raten (gilt für lokal, IMAP und Passwortwechsel)
 *
 *  - pro Konto: nach login_max_attempts Fehlversuchen (Standard 3) kurze
 *    Sperre; jede weitere Sperre ist 5× so lang (1 → 5 → 25 → 60 min).
 *    Die Stufe verfällt nach 24 h ohne Fehlversuch.
 *  - Bewusst KEINE Sperre pro IP: In der Schule sitzen alle hinter einer
 *    gemeinsamen IP (NAT) – sonst würden ein paar Tippfehler alle aussperren.
 *  - Während einer Sperre wird das Passwort gar nicht erst geprüft –
 *    der IMAP-Server bekommt also keine Anfragen mehr.
 *  - Jeder Fehlversuch kostet ca. 1 Sekunde.
 * ------------------------------------------------------------------ */

/** Einheitlicher Sperrschlüssel für eine Eingabe („max“ und „max@schule.de“ zählen gemeinsam). */
function lock_key_account(string $input): string
{
    $id = normalize_login($input);
    if ($id !== '' && !str_contains($id, '@') && setting('auth_imap_enabled')) {
        $id = normalize_login(imap_identity($id));
    }
    return 'a:' . mb_substr($id, 0, 180);
}

/** Restliche Sperrzeit in Sekunden (0 = frei). */
function lock_remaining(string $key): int
{
    $until = (int)val('SELECT locked_until FROM login_locks WHERE k = ?', [$key]);
    return max(0, $until - time());
}

/** Ist der Benutzername gesperrt? Rückgabe: restliche Sekunden oder 0. */
function login_blocked(string $input): int
{
    q('DELETE FROM login_locks WHERE locked_until < ? AND last_fail < ?', [time(), time() - 86400]);
    return $input === '' ? 0 : lock_remaining(lock_key_account($input));
}

/** Fehlversuch verbuchen. Rückgabe: neu verhängte Sperre in Sekunden (0 = keine). */
function login_failed(string $input): int
{
    $now = time();
    $lock = 0;

    // Konto: nach N Fehlversuchen kurze, dann immer längere Sperre
    if ($input !== '') {
        $key = lock_key_account($input);
        $r = one('SELECT * FROM login_locks WHERE k = ?', [$key]);
        $fails = $r ? (int)$r['fails'] : 0;
        $level = $r ? (int)$r['level'] : 0;
        if ($r && (int)$r['last_fail'] < $now - 86400) {
            $fails = 0;
            $level = 0;
        } elseif ($r && (int)$r['last_fail'] < $now - 900) {
            $fails = 0; // Fehlversuche verjähren nach 15 Minuten
        }
        $fails++;
        $until = $r ? (int)$r['locked_until'] : 0;
        if ($fails >= max(2, (int)setting('login_max_attempts'))) {
            $level++;
            $minutes = min(60, max(1, (int)setting('login_lock_minutes')) * 5 ** ($level - 1));
            $until = $now + $minutes * 60;
            $fails = 0;
            $lock = $minutes * 60;
            error_log("[kartenwand] Login-Sperre {$minutes} min für „" . substr($key, 2) . '“ (IP ' . client_ip() . ')');
        }
        lock_set($key, $fails, $level, $until, $now);
    }

    // Bremse: jeder Fehlversuch dauert ungefähr eine Sekunde
    usleep(random_int(800000, 1200000));
    return $lock;
}

function login_succeeded(string $input): void
{
    q('DELETE FROM login_locks WHERE k = ?', [lock_key_account($input)]);
}

function lock_set(string $key, int $fails, int $level, int $until, int $last): void
{
    if (one('SELECT k FROM login_locks WHERE k = ?', [$key])) {
        q('UPDATE login_locks SET fails = ?, level = ?, locked_until = ?, last_fail = ? WHERE k = ?', [$fails, $level, $until, $last, $key]);
    } else {
        q('INSERT INTO login_locks (k, fails, level, locked_until, last_fail) VALUES (?, ?, ?, ?, ?)', [$key, $fails, $level, $until, $last]);
    }
}

/** Sperre eines Kontos aufheben (Admin, CLI). */
function login_unlock(string $login): void
{
    $keys = ['a:' . normalize_login($login), lock_key_account($login)];
    q('DELETE FROM login_locks WHERE k IN (?, ?)', $keys);
}

/** „3 Minuten“, „45 Sekunden“ … */
function wait_text(int $sec): string
{
    if ($sec < 60) {
        return $sec . ' Sekunden';
    }
    $m = (int)ceil($sec / 60);
    return $m === 1 ? '1 Minute' : "$m Minuten";
}

/* ------------------------------------------------------------------ *
 * IMAP-Login (ohne php-imap-Erweiterung, direkt über Socket)
 * ------------------------------------------------------------------ */

/** Formatiert die Eingabe gemäß auth.imap.login_format (z. B. "%s@schule.de"). */
function imap_identity(string $input): string
{
    $input = trim($input);
    $fmt = (string)setting('imap_login_format');
    if (!str_contains($input, '@') && str_contains($fmt, '%s')) {
        return sprintf($fmt, $input);
    }
    return $input;
}

/**
 * Prüft Benutzer/Passwort gegen den konfigurierten IMAP-Server.
 * @throws RuntimeException bei Verbindungsproblemen
 */
function imap_authenticate(string $user, string $password, ?array $override = null): bool
{
    $c = $override ?? [
        'host' => setting('imap_host'), 'port' => setting('imap_port'),
        'encryption' => setting('imap_encryption'), 'verify_cert' => setting('imap_verify_cert'),
    ];
    $host = (string)($c['host'] ?? '');
    $port = (int)($c['port'] ?? 993);
    $enc = (string)($c['encryption'] ?? 'ssl'); // ssl | starttls | none
    $verify = (bool)($c['verify_cert'] ?? true);
    if ($host === '' || $password === '' || $user === '') {
        return false;
    }
    if (preg_match('/[\r\n\0]/', $user . $password)) {
        return false;
    }

    $ctx = stream_context_create(['ssl' => [
        'verify_peer' => $verify,
        'verify_peer_name' => $verify,
        'allow_self_signed' => !$verify,
        'peer_name' => $host,
        'SNI_enabled' => true,
    ]]);
    $scheme = $enc === 'ssl' ? 'ssl' : 'tcp';
    $fp = @stream_socket_client("$scheme://$host:$port", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        throw new RuntimeException("IMAP-Server nicht erreichbar ($errstr)");
    }
    stream_set_timeout($fp, 15);

    try {
        $greeting = (string)fgets($fp, 8192);
        if (!str_starts_with($greeting, '* OK') && !str_starts_with($greeting, '* PREAUTH')) {
            throw new RuntimeException('Unerwartete IMAP-Begrüßung');
        }
        if ($enc === 'starttls') {
            fwrite($fp, "A0 STARTTLS\r\n");
            $r = imap_read_tagged($fp, 'A0');
            if (!preg_match('/^A0 OK/i', $r)) {
                throw new RuntimeException('STARTTLS wird nicht unterstützt');
            }
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('TLS-Aufbau fehlgeschlagen');
            }
        }

        // LOGIN mit quoted strings bzw. Literals für Nicht-ASCII-Zeichen
        $parts = [imap_astring($user), imap_astring($password)];
        $line = 'A1 LOGIN';
        foreach ($parts as $p) {
            if ($p['literal']) {
                fwrite($fp, $line . ' {' . strlen($p['value']) . "}\r\n");
                $cont = (string)fgets($fp, 8192);
                if (!str_starts_with($cont, '+')) {
                    return false;
                }
                $line = $p['value'];
            } else {
                $line .= ' ' . $p['value'];
            }
        }
        fwrite($fp, $line . "\r\n");
        $r = imap_read_tagged($fp, 'A1');
        $ok = (bool)preg_match('/^A1 OK/i', $r);
        @fwrite($fp, "A2 LOGOUT\r\n");
        return $ok;
    } finally {
        fclose($fp);
    }
}

function imap_astring(string $s): array
{
    if (preg_match('/^[\x20-\x7e]*$/', $s)) {
        return ['literal' => false, 'value' => '"' . addcslashes($s, '"\\') . '"'];
    }
    return ['literal' => true, 'value' => $s];
}

function imap_read_tagged($fp, string $tag): string
{
    while (($line = fgets($fp, 8192)) !== false) {
        if (str_starts_with($line, $tag . ' ')) {
            return rtrim($line);
        }
    }
    $meta = stream_get_meta_data($fp);
    throw new RuntimeException($meta['timed_out'] ? 'IMAP-Zeitüberschreitung' : 'IMAP-Verbindung abgebrochen');
}

/* ------------------------------------------------------------------ *
 * Microsoft 365 (Entra ID, OpenID Connect, Authorization Code + PKCE)
 * ------------------------------------------------------------------ */

function b64url(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

function b64url_decode(string $s): string
{
    return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
}

function m365_redirect_uri(): string
{
    return base_url() . '/oauth.php';
}

function m365_authorize_url(): string
{
    $c = m365_conf();
    $state = b64url(random_bytes(16));
    $nonce = b64url(random_bytes(16));
    $verifier = b64url(random_bytes(32));
    $_SESSION['m365'] = ['state' => $state, 'nonce' => $nonce, 'verifier' => $verifier, 'ts' => time()];
    $tenant = rawurlencode((string)$c['tenant']);
    return "https://login.microsoftonline.com/$tenant/oauth2/v2.0/authorize?" . http_build_query([
        'client_id' => $c['client_id'],
        'response_type' => 'code',
        'redirect_uri' => m365_redirect_uri(),
        'response_mode' => 'query',
        'scope' => 'openid profile email',
        'state' => $state,
        'nonce' => $nonce,
        'code_challenge' => b64url(hash('sha256', $verifier, true)),
        'code_challenge_method' => 'S256',
        'prompt' => 'select_account',
    ]);
}

/**
 * Verarbeitet den Rücksprung von Microsoft. Rückgabe: ['identity'=>..., 'name'=>...]
 * @throws RuntimeException
 */
function m365_handle_callback(array $get): array
{
    $c = m365_conf();
    $sess = $_SESSION['m365'] ?? null;
    unset($_SESSION['m365']);
    if (!empty($get['error'])) {
        throw new RuntimeException('Microsoft-Anmeldung abgebrochen: ' . ($get['error_description'] ?? $get['error']));
    }
    if (!$sess || empty($get['state']) || !hash_equals($sess['state'], (string)$get['state']) || time() - $sess['ts'] > 900) {
        throw new RuntimeException('Ungültiger oder abgelaufener Anmeldevorgang. Bitte erneut versuchen.');
    }
    if (empty($get['code'])) {
        throw new RuntimeException('Kein Autorisierungscode erhalten.');
    }

    $tenant = rawurlencode((string)$c['tenant']);
    $ch = curl_init("https://login.microsoftonline.com/$tenant/oauth2/v2.0/token");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_POSTFIELDS => http_build_query([
            'client_id' => $c['client_id'],
            'client_secret' => $c['client_secret'],
            'grant_type' => 'authorization_code',
            'code' => $get['code'],
            'redirect_uri' => m365_redirect_uri(),
            'code_verifier' => $sess['verifier'],
            'scope' => 'openid profile email',
        ]),
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('Token-Abruf fehlgeschlagen: ' . $err);
    }
    $tok = json_decode((string)$raw, true);
    if ($status !== 200 || empty($tok['id_token'])) {
        throw new RuntimeException('Token-Abruf fehlgeschlagen: ' . ($tok['error_description'] ?? ('HTTP ' . $status)));
    }

    // Das ID-Token kommt direkt per TLS vom Token-Endpunkt (OIDC Core 3.1.3.7):
    // Claims werden geprüft, die Signaturprüfung ist dadurch nicht erforderlich.
    $parts = explode('.', $tok['id_token']);
    $claims = json_decode(b64url_decode($parts[1] ?? ''), true);
    if (!is_array($claims)) {
        throw new RuntimeException('ID-Token unlesbar.');
    }
    if (($claims['aud'] ?? '') !== $c['client_id']) {
        throw new RuntimeException('ID-Token: falsche Zielgruppe.');
    }
    if (!hash_equals($sess['nonce'], (string)($claims['nonce'] ?? ''))) {
        throw new RuntimeException('ID-Token: Nonce stimmt nicht.');
    }
    if ((int)($claims['exp'] ?? 0) < time() - 60) {
        throw new RuntimeException('ID-Token abgelaufen.');
    }
    $t = strtolower((string)$c['tenant']);
    if (!in_array($t, ['common', 'organizations'], true) && preg_match('/^[0-9a-f-]{36}$/', $t)
        && strtolower((string)($claims['tid'] ?? '')) !== $t) {
        throw new RuntimeException('Konto gehört nicht zum Schul-Tenant.');
    }

    $claimName = (string)($c['identity_claim'] ?? 'preferred_username');
    $identity = $claims[$claimName] ?? $claims['preferred_username'] ?? $claims['email'] ?? $claims['upn'] ?? '';
    $first = (string)($claims['given_name'] ?? '');
    $last = (string)($claims['family_name'] ?? '');
    if ($first === '' && $last === '' && !empty($claims['name'])) {
        [$first, $last] = split_name((string)$claims['name']);
    }
    return ['identity' => (string)$identity, 'first' => $first, 'last' => $last];
}

function m365_conf(): array
{
    return [
        'tenant' => setting('m365_tenant'),
        'client_id' => setting('m365_client_id'),
        'client_secret' => setting('m365_client_secret'),
        'identity_claim' => setting('m365_identity_claim'),
    ];
}

/** "Max Muster" → ['Max', 'Muster']; "Muster, Max" → ['Max', 'Muster'] */
function split_name(string $name): array
{
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    if (str_contains($name, ',')) {
        [$l, $f] = array_map('trim', explode(',', $name, 2));
        return [$f, $l];
    }
    $p = strrpos($name, ' ');
    return $p === false ? ['', $name] : [substr($name, 0, $p), substr($name, $p + 1)];
}

/* ------------------------------------------------------------------ *
 * Lokale Konten
 * ------------------------------------------------------------------ */

/** Prüft ein lokales Passwort. Rückgabe: Nutzerzeile oder null. */
function local_authenticate(string $login, string $password): ?array
{
    $u = find_user_by_identity(normalize_login($login));
    if (!$u || empty($u['password_hash']) || $password === '') {
        // gleiche Laufzeit wie ein echter Vergleich
        password_verify($password, '$2y$10$2N3h3O/cnt./tt.e89t0rOnF3nm7Glb8PuLPiVLkFiVE.rKAMGP4W');
        return null;
    }
    if (!password_verify($password, $u['password_hash'])) {
        return null;
    }
    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
    }
    return $u;
}

/** Fehlermeldung oder null, wenn das neue Passwort in Ordnung ist. */
function password_problem(string $pw, array $u): ?string
{
    $min = max(6, (int)setting('min_password_length'));
    if (mb_strlen($pw) < $min) {
        return "Das Passwort muss mindestens $min Zeichen lang sein.";
    }
    if (mb_strtolower($pw) === mb_strtolower((string)$u['login']) || mb_strtolower($pw) === mb_strtolower((string)$u['last_name'])) {
        return 'Das Passwort darf nicht dem Benutzernamen oder Namen entsprechen.';
    }
    if (preg_match('/^\d{1,2}\.\d{1,2}\.\d{2,4}$/', $pw) || preg_match('/^\d+$/', $pw)) {
        return 'Bitte kein Datum und keine reine Zahlenfolge verwenden.';
    }
    return null;
}

function set_password(int $uid, string $pw, bool $mustChange): void
{
    q(
        'UPDATE users SET password_hash = ?, must_change_pw = ?, pw_changed_at = ? WHERE id = ?',
        [password_hash($pw, PASSWORD_DEFAULT), $mustChange ? 1 : 0, $mustChange ? null : time(), $uid]
    );
}
