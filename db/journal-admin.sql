-- Apply after journal-auth.sql. Single-administrator reviewer access (email code + authenticator code).
CREATE TABLE IF NOT EXISTS journal_admin_sessions (
 token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 expires_at DATETIME NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Last accepted authenticator time step: a code works once.
CREATE TABLE IF NOT EXISTS journal_admin_totp (
 id TINYINT UNSIGNED PRIMARY KEY,
 last_step BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO journal_admin_totp (id,last_step) VALUES (1,0);
