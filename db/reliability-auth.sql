-- Apply after the existing application/support/research schemas. Additive; MySQL 5.7+/MariaDB.
CREATE TABLE IF NOT EXISTS submission_requests (
 endpoint VARCHAR(96) NOT NULL, request_key CHAR(36) NOT NULL, payload_hash CHAR(64) NOT NULL,
 result_json MEDIUMTEXT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (endpoint, request_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS request_limits (
 bucket CHAR(64) PRIMARY KEY, attempts INT UNSIGNED NOT NULL, expires_at DATETIME NOT NULL,
 INDEX (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS user_profiles (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 clerk_issuer VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 clerk_user_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 email VARCHAR(190) NOT NULL, full_name VARCHAR(150) NOT NULL DEFAULT '',
 audience VARCHAR(32) NOT NULL DEFAULT '', education_stage VARCHAR(40) NOT NULL DEFAULT '',
 organization VARCHAR(150) NOT NULL DEFAULT '', telegram VARCHAR(100) NOT NULL DEFAULT '',
 contact_preference VARCHAR(16) NOT NULL DEFAULT 'email', completion_state VARCHAR(16) NOT NULL DEFAULT 'incomplete',
 landing_path VARCHAR(255) NOT NULL DEFAULT '/', campaign_json TEXT NULL,
 version INT UNSIGNED NOT NULL DEFAULT 1, identity_updated_at BIGINT NOT NULL DEFAULT 0,
 deleted_at DATETIME NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY identity_key (clerk_issuer, clerk_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS user_service_interests (
 profile_id BIGINT UNSIGNED NOT NULL, service_code VARCHAR(40) NOT NULL,
 PRIMARY KEY (profile_id, service_code), FOREIGN KEY (profile_id) REFERENCES user_profiles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS contact_consents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, profile_id BIGINT UNSIGNED NOT NULL,
 purpose VARCHAR(32) NOT NULL, channel VARCHAR(16) NOT NULL, granted TINYINT NOT NULL,
 policy_version VARCHAR(40) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX (profile_id), FOREIGN KEY (profile_id) REFERENCES user_profiles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS crm_outbox (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, event_id CHAR(64) NOT NULL UNIQUE,
 aggregate_type VARCHAR(32) NOT NULL, aggregate_id VARCHAR(100) NOT NULL, version INT UNSIGNED NOT NULL,
 payload MEDIUMTEXT NOT NULL, attempts INT UNSIGNED NOT NULL DEFAULT 0,
 next_attempt_at DATETIME NULL, locked_until DATETIME NULL, lock_token CHAR(32) NULL,
 delivered_at DATETIME NULL, dead_at DATETIME NULL, last_error VARCHAR(80) NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX due (delivered_at, dead_at, next_attempt_at), INDEX aggregate_version (aggregate_type, aggregate_id, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS webhook_events (
 event_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 event_type VARCHAR(40) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
