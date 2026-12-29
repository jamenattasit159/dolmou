CREATE TABLE IF NOT EXISTS memberships (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  agency_id INT UNSIGNED NOT NULL,
  started_at DATETIME(6) NULL,
  ended_at DATETIME(6) NULL,
  current_user_id INT UNSIGNED GENERATED ALWAYS AS (IF(ended_at IS NULL,user_id,NULL)) STORED UNIQUE,
  FOREIGN KEY(user_id) REFERENCES users(id),
  FOREIGN KEY(agency_id) REFERENCES agencies(id),
  INDEX (agency_id,ended_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS agency_aliases (
  legacy_code VARCHAR(64) COLLATE utf8mb4_bin PRIMARY KEY,
  agency_id INT UNSIGNED NOT NULL,
  FOREIGN KEY(agency_id) REFERENCES agencies(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS invitations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agency_id INT UNSIGNED NULL,
  agency_type ENUM('land','municipality','sao') NOT NULL,
  token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
  issued_by INT UNSIGNED NOT NULL, used_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL, revoked_at DATETIME NULL, used_at DATETIME NULL,
  FOREIGN KEY(agency_id) REFERENCES agencies(id),
  FOREIGN KEY(issued_by) REFERENCES users(id),
  FOREIGN KEY(used_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS email_otps (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  purpose ENUM('register','email_change') NOT NULL,
  user_id INT UNSIGNED NULL,
  email VARCHAR(254) NOT NULL,
  code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX (purpose,email,created_at),
  INDEX (user_id,purpose,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
