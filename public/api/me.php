<?php
/**
 * API: Sitzungsinfo und Grundeinstellungen der Oberfläche.
 * Auch ohne Login erreichbar (öffentliche Pinnwände) – liefert dann user = null.
 */
declare(strict_types=1);
require __DIR__ . '/../../src/api.php';
$user = allow_guest(true);   // Gäste erlaubt; auch vor dem Pflicht-Passwortwechsel

api_run(['me'], function (string $action, array $in) use ($user): array {
    switch ($action) {
        case 'me': {
            $u = current_user();
            return [
                'user' => $u ? user_json($u) + [
                    'isAdmin' => is_admin($u),
                    'canCreate' => can_create_boards($u),
                    'canWriteLink' => can_create_boards($u) && may_create_write_links($u),
                    'hasLocalPassword' => !empty($u['password_hash']),
                    'mustChangePassword' => (int)$u['must_change_pw'] === 1,
                    'email' => $u['email'],
                    'via' => $_SESSION['via'] ?? '',
                ] : null,
                'csrf' => csrf_token(),
                'appName' => setting('app_name'),
                'legal' => legal_links(),
                'privacyNotes' => privacy_notes(),
                'about' => APP_ABOUT,
                'roles' => role_names(),
                'cardColors' => CARD_COLORS,
                'boardColors' => BOARD_COLORS,
                'guestMaxFiles' => GUEST_MAX_FILES,
                'guestMaxMb' => min(GUEST_MAX_MB, (int)setting('upload_max_mb')),
                'maxUploadMb' => (int)setting('upload_max_mb'),
                'uploadExt' => allowed_upload_ext(),
                'minPasswordLength' => max(6, (int)setting('min_password_length')),
            ];
        }
    }
    fail(404, 'Unbekannte Aktion');
});
