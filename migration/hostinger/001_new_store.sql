-- New store foundation. Import only into the dedicated staging database.
USE `u940862506_aishustg`;
SET NAMES utf8mb4;

CREATE TABLE store_customers (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  full_name VARCHAR(160) NOT NULL,
  email VARCHAR(254),
  phone VARCHAR(32),
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE store_addresses (
  id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  label VARCHAR(40) NOT NULL, address_line VARCHAR(500) NOT NULL,
  city VARCHAR(120) NOT NULL, pincode CHAR(6) NOT NULL,
  FOREIGN KEY(customer_id) REFERENCES store_customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE store_products (
  id VARCHAR(100) PRIMARY KEY, name VARCHAR(200) NOT NULL,
  category VARCHAR(120) NOT NULL, description TEXT NOT NULL,
  stock INT UNSIGNED NOT NULL, active BOOLEAN NOT NULL DEFAULT TRUE,
  details JSON NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE store_variants (
  product_id VARCHAR(100) NOT NULL, weight_label VARCHAR(80) NOT NULL,
  price_paise INT UNSIGNED NOT NULL CHECK(price_paise > 0),
  PRIMARY KEY(product_id,weight_label),
  FOREIGN KEY(product_id) REFERENCES store_products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE store_photos (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id VARCHAR(100) NOT NULL, file_path VARCHAR(512) NOT NULL,
  alt_text VARCHAR(255) NOT NULL, display_order INT UNSIGNED NOT NULL DEFAULT 0,
  FOREIGN KEY(product_id) REFERENCES store_products(id),
  UNIQUE(product_id,file_path)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE store_orders (
  id CHAR(32) CHARACTER SET ascii PRIMARY KEY,
  request_key CHAR(64) CHARACTER SET ascii NOT NULL UNIQUE,
  payload_hash CHAR(64) CHARACTER SET ascii NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin,
  customer_name VARCHAR(160) NOT NULL, customer_phone VARCHAR(32) NOT NULL,
  customer_email VARCHAR(254), delivery_address_json JSON NOT NULL,
  subtotal_paise BIGINT UNSIGNED NOT NULL, delivery_paise INT UNSIGNED NOT NULL,
  total_paise BIGINT UNSIGNED NOT NULL,
  order_status VARCHAR(30) NOT NULL DEFAULT 'placed',
  payment_method VARCHAR(20) NOT NULL DEFAULT 'COD',
  payment_status VARCHAR(30) NOT NULL DEFAULT 'pending',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CHECK(total_paise = subtotal_paise + delivery_paise),
  FOREIGN KEY(customer_id) REFERENCES store_customers(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE store_order_items (
  order_id CHAR(32) CHARACTER SET ascii NOT NULL, product_id VARCHAR(100) NOT NULL,
  product_name VARCHAR(200) NOT NULL, weight_label VARCHAR(80) NOT NULL,
  unit_paise INT UNSIGNED NOT NULL, quantity SMALLINT UNSIGNED NOT NULL CHECK(quantity BETWEEN 1 AND 50),
  PRIMARY KEY(order_id,product_id,weight_label),
  FOREIGN KEY(order_id) REFERENCES store_orders(id),
  FOREIGN KEY(product_id) REFERENCES store_products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE store_payments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id CHAR(32) CHARACTER SET ascii NOT NULL,
  provider VARCHAR(32) NOT NULL, provider_order_id VARCHAR(100) NOT NULL,
  provider_payment_id VARCHAR(100), amount_paise BIGINT UNSIGNED NOT NULL,
  status VARCHAR(32) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(provider,provider_order_id), UNIQUE(provider,provider_payment_id),
  FOREIGN KEY(order_id) REFERENCES store_orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE store_refunds (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, payment_id BIGINT UNSIGNED NOT NULL,
  provider_refund_id VARCHAR(100) NOT NULL UNIQUE, amount_paise BIGINT UNSIGNED NOT NULL CHECK(amount_paise>0),
  status VARCHAR(32) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(payment_id) REFERENCES store_payments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE store_shipments (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_id CHAR(32) CHARACTER SET ascii NOT NULL,
  provider VARCHAR(32) NOT NULL, awb VARCHAR(100), status VARCHAR(40) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE(provider,awb), FOREIGN KEY(order_id) REFERENCES store_orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
