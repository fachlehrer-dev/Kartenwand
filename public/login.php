<?php
/** Anmeldeseite – bewusst ohne Login-Prüfung (öffentlich). */
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
start_session();

html_headers("default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; worker-src 'self'; connect-src 'self'; frame-ancestors 'self'; form-action 'self' https://login.microsoftonline.com");

$localOn = (bool)setting('auth_local_enabled');
$imapOn = (bool)setting('auth_imap_enabled') && setting('imap_host') !== '';
$m365On = (bool)setting('auth_m365_enabled') && setting('m365_client_id') !== '';
$error = '';

// Rücksprungziel (nur lokale App-Links)
$return = (string)($_GET['r'] ?? $_POST['r'] ?? '');
if (!preg_match('~^#/[a-z0-9/]*$~i', $return)) {
    $return = '';
}

if (current_user()) {
    header('Location: index.php' . $return);
    exit;
}

if (isset($_GET['m365']) && $m365On) {
    $_SESSION['return'] = $return;
    header('Location: ' . m365_authorize_url());
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = trim((string)($_POST['user'] ?? ''));
    $pw = (string)($_POST['password'] ?? '');
    if (!csrf_check($_POST['csrf'] ?? null)) {
        $error = 'Sitzung abgelaufen, bitte erneut versuchen.';
    } elseif (($wait = login_blocked($input)) > 0) {
        $error = 'Zu viele Fehlversuche. Die Anmeldung ist für ' . wait_text($wait) . ' gesperrt.';
    } elseif (($cErr = captcha_check($_POST)) !== null) {
        $error = $cErr;
    } elseif ($input === '' || $pw === '') {
        $error = 'Bitte Benutzername und Passwort eingeben.';
    } else {
        $ok = false;
        // 1. Lokales Konto (Passwort in der Datenbank). Admins dürfen immer lokal.
        $u = local_authenticate($input, $pw);
        if (!$u && $imapOn && !str_contains($input, '@')) {
            $u = local_authenticate(imap_identity($input), $pw);
        }
        if ($u && ($localOn || (int)$u['is_admin'] === 1)) {
            if ((int)$u['active'] !== 1) {
                $error = 'Dein Konto ist deaktiviert.';
            } else {
                login_session($u, 'local');
                $ok = true;
            }
        } elseif ($imapOn) {
            // 2. IMAP
            $identity = imap_identity($input);
            try {
                if (imap_authenticate($identity, $pw)) {
                    [$ok, $msg] = complete_login($identity, '', '', 'imap');
                    if (!$ok) {
                        $error = $msg;
                    }
                }
            } catch (RuntimeException $e) {
                error_log('[kartenwand] IMAP: ' . $e->getMessage());
                $error = 'Der Mailserver ist gerade nicht erreichbar.';
            }
        }
        if ($ok) {
            login_succeeded($input);
            header('Location: index.php' . $return);
            exit;
        }
        if ($error === '') {
            $lock = login_failed($input);
            $error = $lock > 0
                ? 'Benutzername oder Passwort ist falsch. Zu viele Fehlversuche – die Anmeldung ist jetzt für ' . wait_text($lock) . ' gesperrt.'
                : 'Benutzername oder Passwort ist falsch.';
        }
    }
}
if (isset($_SESSION['login_error'])) {
    $error = $_SESSION['login_error'];
    unset($_SESSION['login_error']);
}

$app = e(setting('app_name'));
?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Anmelden – <?= $app ?></title>
<?= icon_tags() ?><script src="assets/about.js" defer></script>
<link rel="stylesheet" href="assets/app.css">
<?php if (captcha_uses_altcha()): ?>
<link rel="stylesheet" href="assets/altcha/altcha.css">
<script type="module" src="assets/login.js"></script>
<?php endif; ?>
</head>
<body class="login-page">
<main class="login-box">
  <div class="brand"><span class="logo" aria-hidden="true"></span><?= $app ?></div>
  <h1>Anmelden</h1>
  <?php if ($error): ?><p class="alert" role="alert"><?= e($error) ?></p><?php endif; ?>

  <?php if ($m365On): ?>
    <a class="btn btn-ms" href="login.php?m365=1<?= $return ? '&amp;r=' . rawurlencode($return) : '' ?>">
      <span class="ms-logo" aria-hidden="true"></span> Mit <?= e(setting('m365_label')) ?> anmelden
    </a>
    <div class="or"><span>oder</span></div>
  <?php endif; ?>

  <form method="post" action="login.php" autocomplete="on" class="login-form">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="r" value="<?= e($return) ?>">
    <label>Benutzername oder E-Mail
      <input name="user" required autocomplete="username" autofocus value="<?= e($_POST['user'] ?? '') ?>">
    </label>
    <label>Passwort
      <input name="password" type="password" required autocomplete="current-password">
    </label>
    <?php if (captcha_uses_altcha()): ?>
    <altcha-widget challenge="altcha.php" language="de" name="altcha" auto="onfocus"></altcha-widget>
    <?php endif; ?>
    <button class="btn btn-primary" type="submit">Anmelden</button>
  </form>
</main>
<footer class="login-foot">
  <?php if (preg_match('~^https?://~i', (string)setting('imprint_url'))): ?>
    <a href="<?= e(setting('imprint_url')) ?>" target="_blank" rel="noopener">Impressum</a>
  <?php endif; ?>
  <?php if (preg_match('~^https?://~i', (string)setting('privacy_url'))): ?>
    <a href="<?= e(setting('privacy_url')) ?>" target="_blank" rel="noopener">Datenschutz</a>
  <?php else: /* kein Link eingetragen: wenigstens die Hinweise zu Cookies zeigen */ ?>
    <button type="button" class="textbtn" data-dialog="privacy-dlg">Datenschutz</button>
  <?php endif; ?>
  <details class="about-mini">
    <summary>Info</summary>
    <?= about_html() ?>
  </details>
</footer>
<?php if (!preg_match('~^https?://~i', (string)setting('privacy_url'))): $pn = privacy_notes(); ?>
<dialog id="privacy-dlg" class="plain-dialog" aria-labelledby="privacy-h">
  <div class="modal-head"><h2 id="privacy-h">Datenschutz</h2>
    <button type="button" class="icon-btn" data-close title="Schließen" aria-label="Schließen">✕</button></div>
  <div class="modal-body privacy-notes">
    <p><?= e($pn['intro']) ?></p>
    <dl>
    <?php foreach ($pn['items'] as [$t, $d]): ?>
      <dt><?= e($t) ?></dt><dd><?= e($d) ?></dd>
    <?php endforeach; ?>
    </dl>
  </div>
</dialog>
<?php endif; ?>
</body>
</html>
