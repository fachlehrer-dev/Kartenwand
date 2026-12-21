<?php
declare(strict_types=1);

/* ------------------------------------------------------------------ *
 * Bot-Schutz beim Login
 *
 *  ALTCHA v3 (Proof-of-Work, datensparsam, ohne Drittanbieter):
 *  Der Server erzeugt eine signierte Aufgabe (PBKDF2/SHA-256 mit
 *  geheimem Zähler), der Browser sucht den Zähler, der Server prüft
 *  die Signatur des Ergebnisses. Kompatibel mit dem Widget altcha@3.
 * ------------------------------------------------------------------ */

/** 'altcha' (Standard) oder 'off'. Frühere Werte (both/math) gelten als 'altcha'. */
function captcha_mode(): string
{
    return setting('captcha_mode') === 'off' ? 'off' : 'altcha';
}

function captcha_uses_altcha(): bool
{
    return captcha_mode() === 'altcha';
}

/* ---------------- ALTCHA ---------------- */

function altcha_canonical_json(array $a): string
{
    $sort = function ($v) use (&$sort) {
        if (is_array($v) && !array_is_list($v)) {
            ksort($v, SORT_STRING);
            foreach ($v as $k => $x) {
                $v[$k] = $sort($x);
            }
        }
        return $v;
    };
    return json_encode($sort($a), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function altcha_challenge(): array
{
    [$cost, $min, $max] = match ((string)setting('altcha_difficulty')) {
        'leicht' => [1000, 500, 1500],
        'hoch' => [4000, 1500, 4000],
        default => [2000, 1000, 3000],
    };
    $counter = random_int($min, $max);
    $nonce = random_bytes(16);
    $salt = random_bytes(16);
    $key = hash_pbkdf2('sha256', $nonce . pack('N', $counter), $salt, $cost, 32, true);
    $params = [
        'algorithm' => 'PBKDF2/SHA-256',
        'cost' => $cost,
        'expiresAt' => time() + 600,
        'keyLength' => 32,
        'keyPrefix' => bin2hex(substr($key, 0, 16)),
        'keySignature' => hash_hmac('sha256', $key, (string)setting('altcha_key_sig_key')),
        'nonce' => bin2hex($nonce),
        'salt' => bin2hex($salt),
    ];
    ksort($params);
    return [
        'parameters' => $params,
        'signature' => hash_hmac('sha256', altcha_canonical_json($params), (string)setting('altcha_hmac_key')),
    ];
}

function altcha_verify(string $payload): bool
{
    $raw = base64_decode($payload, true);
    $p = $raw !== false ? json_decode($raw, true) : null;
    if (!is_array($p) || !is_array($p['challenge']['parameters'] ?? null) || !is_array($p['solution'] ?? null)) {
        return false;
    }
    $params = $p['challenge']['parameters'];
    $sig = (string)($p['challenge']['signature'] ?? '');
    $sol = $p['solution'];

    if (($params['algorithm'] ?? '') !== 'PBKDF2/SHA-256') {
        return false;
    }
    if ((int)($params['expiresAt'] ?? 0) < time()) {
        return false;
    }
    $check = hash_hmac('sha256', altcha_canonical_json($params), (string)setting('altcha_hmac_key'));
    if (!preg_match('/^[0-9a-f]{64}$/', $sig) || !hash_equals($check, $sig)) {
        return false;
    }
    $dk = (string)($sol['derivedKey'] ?? '');
    if (!preg_match('/^(?:[0-9a-f]{2}){16,64}$/', $dk)) {
        return false;
    }
    $keySig = hash_hmac('sha256', (string)hex2bin($dk), (string)setting('altcha_key_sig_key'));
    if (!hash_equals((string)($params['keySignature'] ?? ''), $keySig)) {
        return false;
    }
    // Jede Lösung nur einmal
    q('DELETE FROM altcha_used WHERE expires_at < ?', [time()]);
    if (one('SELECT sig FROM altcha_used WHERE sig = ?', [$sig])) {
        return false;
    }
    q('INSERT INTO altcha_used (sig, expires_at) VALUES (?, ?)', [$sig, (int)$params['expiresAt']]);
    return true;
}

/** Prüft den Bot-Schutz eines Login-Formulars. Rückgabe: Fehlermeldung oder null. */
function captcha_check(array $post): ?string
{
    if (captcha_uses_altcha() && !altcha_verify((string)($post['altcha'] ?? ''))) {
        return 'Bitte bestätige zuerst „Ich bin kein Roboter“.';
    }
    return null;
}
