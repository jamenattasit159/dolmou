-- DOL MOU initial empty schema + temporary admin account
-- Temporary admin login: username = admin, password = DolMou@2026! (forced change on first login)

CREATE TABLE IF NOT EXISTS agency_types (
  code VARCHAR(20) PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO agency_types VALUES
  ('land','สำนักงานที่ดิน'),
  ('district','ที่ว่าการอำเภอ'),
  ('municipality','เทศบาล'),
  ('sao','องค์การบริหารส่วนตำบล'),
  ('other','หน่วยงานอื่น');

CREATE TABLE IF NOT EXISTS districts (
  code CHAR(4) PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO districts VALUES
  ('1501','เมืองอ่างทอง'),
  ('1502','ไชโย'),
  ('1503','ป่าโมก'),
  ('1504','โพธิ์ทอง'),
  ('1505','แสวงหา'),
  ('1506','วิเศษชัยชาญ'),
  ('1507','สามโก้');

CREATE TABLE IF NOT EXISTS agencies (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(64) COLLATE utf8mb4_bin NOT NULL UNIQUE,
  name VARCHAR(255) NOT NULL,
  agency_role ENUM('sender','receiver') NOT NULL,
  type VARCHAR(20) NOT NULL,
  district VARCHAR(80) NULL,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  email VARCHAR(254),
  email_verified BOOLEAN NOT NULL DEFAULT FALSE,
  merged_into INT UNSIGNED NULL,
  FOREIGN KEY(type) REFERENCES agency_types(code),
  FOREIGN KEY(district) REFERENCES districts(name),
  FOREIGN KEY(merged_into) REFERENCES agencies(id),
  CHECK (email_verified=0 OR (email IS NOT NULL AND email <> '')),
  INDEX (district,type,active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(100) NOT NULL UNIQUE,
  display_name VARCHAR(150) NOT NULL,
  email VARCHAR(254) NULL,
  email_verified BOOLEAN NOT NULL DEFAULT FALSE,
  account_type ENUM('admin','staff') NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  must_change BOOLEAN NOT NULL DEFAULT TRUE,
  active BOOLEAN NOT NULL DEFAULT TRUE,
  session_version INT UNSIGNED NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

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
  issued_by INT UNSIGNED NOT NULL,
  used_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  used_at DATETIME NULL,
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

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(100) NOT NULL,
  ip VARCHAR(45) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (username,created_at),
  INDEX (ip,created_at),
  INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS audit_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  action VARCHAR(64) NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tickets (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL UNIQUE,
  sender_id INT UNSIGNED NOT NULL,
  receiver_id INT UNSIGNED NOT NULL,
  created_by INT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NULL,
  applicant VARCHAR(200) NOT NULL,
  subject VARCHAR(500) NOT NULL,
  note TEXT,
  visit_date DATE NOT NULL,
  status ENUM('pending','processing','blocked','closed') NOT NULL DEFAULT 'pending',
  version INT UNSIGNED NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  closed_at DATETIME,
  FOREIGN KEY (sender_id) REFERENCES agencies(id),
  FOREIGN KEY (receiver_id) REFERENCES agencies(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  FOREIGN KEY (membership_id) REFERENCES memberships(id),
  CHECK (sender_id <> receiver_id),
  INDEX (sender_id,visit_date,status),
  INDEX (receiver_id,visit_date,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS commands (
  user_id INT UNSIGNED NOT NULL,
  request_id VARCHAR(100) COLLATE utf8mb4_bin NOT NULL,
  action VARCHAR(40) NOT NULL,
  ticket_id BIGINT UNSIGNED NOT NULL,
  result_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id,request_id),
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (ticket_id) REFERENCES tickets(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS messages (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ticket_id BIGINT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NULL,
  body TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (ticket_id) REFERENCES tickets(id),
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (membership_id) REFERENCES memberships(id),
  UNIQUE (ticket_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ticket_reads (
  ticket_id BIGINT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  message_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (ticket_id,user_id),
  FOREIGN KEY (ticket_id,message_id) REFERENCES messages(ticket_id,id),
  FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS status_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ticket_id BIGINT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NULL,
  status ENUM('pending','processing','blocked','closed') NOT NULL,
  received BOOLEAN NOT NULL DEFAULT FALSE,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CHECK ((status='closed') = received),
  FOREIGN KEY (ticket_id) REFERENCES tickets(id),
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (membership_id) REFERENCES memberships(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ratings (
  ticket_id BIGINT UNSIGNED PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NULL,
  score TINYINT UNSIGNED NOT NULL CHECK (score BETWEEN 1 AND 5),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (ticket_id) REFERENCES tickets(id),
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (membership_id) REFERENCES memberships(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Lock this row before inserting events until commit to serialize publication.
CREATE TABLE IF NOT EXISTS event_lock (
  id TINYINT PRIMARY KEY
) ENGINE=InnoDB;
INSERT IGNORE INTO event_lock (id) VALUES (1);

CREATE TABLE IF NOT EXISTS events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ticket_id BIGINT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  membership_id BIGINT UNSIGNED NULL,
  kind VARCHAR(40) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (ticket_id) REFERENCES tickets(id),
  FOREIGN KEY (user_id) REFERENCES users(id),
  FOREIGN KEY (membership_id) REFERENCES memberships(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS settings (
  k VARCHAR(64) PRIMARY KEY,
  v VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS push_subscriptions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  endpoint VARCHAR(500) COLLATE utf8mb4_bin NOT NULL UNIQUE,
  p256dh VARCHAR(255) NOT NULL,
  auth VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mail_queue (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event_id BIGINT UNSIGNED NOT NULL UNIQUE,
  agency_id INT UNSIGNED NOT NULL,
  state ENUM('pending','sending','sent','retry','failed') NOT NULL DEFAULT 'pending',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  locked_at DATETIME,
  lock_token VARCHAR(64),
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (event_id) REFERENCES events(id),
  FOREIGN KEY (agency_id) REFERENCES agencies(id),
  INDEX (state,available_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE OR REPLACE VIEW account_access AS
  SELECT u.id,u.username,u.display_name,u.email,u.email_verified,u.active,u.must_change,u.session_version,u.account_type,
  m.id membership_id,m.agency_id,IF(u.account_type='admin','admin',a.agency_role) role
  FROM users u LEFT JOIN memberships m ON m.current_user_id=u.id
  LEFT JOIN agencies a ON a.id=m.agency_id;

INSERT IGNORE INTO users (username,display_name,account_type,password_hash,must_change,active,session_version)
VALUES ('admin','ผู้ดูแลระบบ','admin','$2y$10$.6ENMl4M5SqjMsqc9m/aDe/fKtWwghcYuL/M9hvM72DkhWkPYDGpS',1,1,1);
