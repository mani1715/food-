USE `u940862506_aishustg`;

CREATE TABLE store_home_sections (
  id VARCHAR(100) PRIMARY KEY,
  display_order INT UNSIGNED NOT NULL,
  content JSON NOT NULL,
  INDEX (display_order, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE store_home_settings (
  setting_name VARCHAR(40) PRIMARY KEY,
  content JSON NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
