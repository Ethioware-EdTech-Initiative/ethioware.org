-- Apply after reliability-auth.sql and journal.sql.
CREATE TABLE IF NOT EXISTS journal_signin_codes (
 code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 email VARCHAR(190) NOT NULL,
 expires_at DATETIME NOT NULL,
 KEY expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS journal_sessions (
 token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 email VARCHAR(190) NOT NULL,
 expires_at DATETIME NOT NULL,
 KEY expiry (expires_at),
 KEY owner (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
