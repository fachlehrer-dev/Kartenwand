-- Kartenwand – Datenbankschema (MySQL / MariaDB)
-- Wird von setup.php bzw. bin/migrate.php ausgeführt; alle Befehle sind wiederholbar.
-- Alternativ im KAS über phpMyAdmin importierbar.

CREATE TABLE IF NOT EXISTS meta (
    k VARCHAR(50) NOT NULL PRIMARY KEY,
    v VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
    k VARCHAR(64) NOT NULL PRIMARY KEY,
    v TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    login VARCHAR(190) NOT NULL UNIQUE,
    first_name VARCHAR(100) NOT NULL DEFAULT '',
    last_name VARCHAR(100) NOT NULL DEFAULT '',
    email VARCHAR(190) NOT NULL DEFAULT '',
    role TINYINT NOT NULL DEFAULT 0,            -- 0 Studierende, 1 Dozenten, 2 Verwaltung
    active TINYINT NOT NULL DEFAULT 1,
    is_admin TINYINT NOT NULL DEFAULT 0,
    source VARCHAR(10) NOT NULL DEFAULT 'sync', -- sync | local | auto
    password_hash VARCHAR(255) NULL,            -- nur für lokale Konten, password_hash()
    must_change_pw TINYINT NOT NULL DEFAULT 0,
    pw_import_fp CHAR(64) NULL,
    pw_changed_at INT NULL,
    created_at INT NOT NULL DEFAULT 0,
    synced_at INT NULL,
    last_login INT NULL,
    INDEX idx_users_name (last_name, first_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS classes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS class_members (
    class_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (class_id, user_id),
    INDEX idx_members_user (user_id),
    FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS boards (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(64) NOT NULL UNIQUE,
    owner_id INT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    color VARCHAR(20) NOT NULL DEFAULT 'sand',
    public_mode TINYINT NOT NULL DEFAULT 0,     -- allgemeiner Link: 0 nur nach Anmeldung, 1 öffentlich lesen
    write_token VARCHAR(64) NULL UNIQUE,        -- öffentlicher Schreib-Link (NULL = aus)
    guest_uploads TINYINT NOT NULL DEFAULT 0,   -- Gäste mit Schreib-Link dürfen Bilder anhängen
    own_cards_only TINYINT NOT NULL DEFAULT 0,
    writers_manage_columns TINYINT NOT NULL DEFAULT 0,
    intro_open TINYINT NOT NULL DEFAULT 0,      -- Hinweis „Über + legst du Spalten und Karten an“ für den Eigentümer (bis „Verstanden“)
    version INT NOT NULL DEFAULT 1,
    created_at INT NOT NULL DEFAULT 0,
    updated_at INT NOT NULL DEFAULT 0,
    INDEX idx_boards_owner (owner_id),
    FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS board_columns (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    board_id INT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    position INT NOT NULL DEFAULT 0,
    INDEX idx_columns_board (board_id, position),
    FOREIGN KEY (board_id) REFERENCES boards(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cards (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    board_id INT UNSIGNED NOT NULL,
    column_id INT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL DEFAULT '',
    body MEDIUMTEXT NULL,                       -- Text als geprüftes JSON (siehe src/richtext.php)
    color VARCHAR(20) NOT NULL DEFAULT 'white',
    link VARCHAR(1000) NOT NULL DEFAULT '',
    link_meta TEXT NULL,
    position INT NOT NULL DEFAULT 0,
    created_by INT UNSIGNED NULL,
    author_name VARCHAR(190) NOT NULL DEFAULT '',
    guest_key CHAR(64) NULL,                    -- Gäste: SHA-256 der Kennung aus dem Cookie kw_guest
    created_at INT NOT NULL DEFAULT 0,
    updated_at INT NOT NULL DEFAULT 0,
    INDEX idx_cards_board (board_id),
    INDEX idx_cards_column (column_id, position),
    FOREIGN KEY (board_id) REFERENCES boards(id) ON DELETE CASCADE,
    FOREIGN KEY (column_id) REFERENCES board_columns(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS card_files (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    card_id INT UNSIGNED NOT NULL,
    board_id INT UNSIGNED NOT NULL,
    name VARCHAR(255) NOT NULL,
    path VARCHAR(100) NOT NULL,
    mime VARCHAR(150) NOT NULL,
    size INT NOT NULL DEFAULT 0,
    position INT NOT NULL DEFAULT 0,
    created_at INT NOT NULL DEFAULT 0,
    INDEX idx_files_card (card_id, position),
    FOREIGN KEY (card_id) REFERENCES cards(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS board_shares (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    board_id INT UNSIGNED NOT NULL,
    target_type VARCHAR(10) NOT NULL,           -- user | class | role
    target_id INT UNSIGNED NOT NULL,
    can_write TINYINT NOT NULL DEFAULT 0,
    created_at INT NOT NULL DEFAULT 0,
    UNIQUE KEY uq_share (board_id, target_type, target_id),
    INDEX idx_shares_target (target_type, target_id),
    FOREIGN KEY (board_id) REFERENCES boards(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Sperre nach Fehlversuchen pro Benutzername (Schlüssel: 'a:' + Kennung)
CREATE TABLE IF NOT EXISTS login_locks (
    k VARCHAR(191) NOT NULL PRIMARY KEY,
    fails INT NOT NULL DEFAULT 0,
    level INT NOT NULL DEFAULT 0,
    locked_until INT NOT NULL DEFAULT 0,
    last_fail INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS altcha_used (
    sig CHAR(64) NOT NULL PRIMARY KEY,
    expires_at INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS link_cache (
    url_hash CHAR(64) NOT NULL PRIMARY KEY,
    data TEXT NOT NULL,
    fetched_at INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
