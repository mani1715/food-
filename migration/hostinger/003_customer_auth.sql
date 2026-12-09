-- Run on the selected Hostinger database after checking duplicate normalized emails.
ALTER TABLE store_customers
  ADD COLUMN login_email VARCHAR(254) GENERATED ALWAYS AS (NULLIF(LOWER(TRIM(email)), '')) STORED,
  ADD UNIQUE INDEX uq_customer_login_email (login_email),
  ADD COLUMN password_hash VARCHAR(255) NULL;

CREATE TABLE customer_sessions (
  token_hash BINARY(32) PRIMARY KEY,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expires_at DATETIME NOT NULL,
  INDEX (expires_at), INDEX (customer_id),
  FOREIGN KEY (customer_id) REFERENCES store_customers(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE customer_password_resets (
  token_hash BINARY(32) PRIMARY KEY,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL, used_at DATETIME NULL,
  INDEX (customer_id), INDEX (expires_at),
  FOREIGN KEY (customer_id) REFERENCES store_customers(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE customer_reset_mail_queue (
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  INDEX (requested_at),
  FOREIGN KEY (customer_id) REFERENCES store_customers(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE customer_auth_limits (
  bucket BINARY(32) PRIMARY KEY,
  hits INT UNSIGNED NOT NULL,
  expires_at DATETIME NOT NULL, INDEX (expires_at)
) ENGINE=InnoDB;
