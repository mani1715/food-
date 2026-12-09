CREATE TABLE store_categories (
  id VARCHAR(100) PRIMARY KEY,
  name VARCHAR(120) NOT NULL UNIQUE,
  content JSON NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO store_categories(id,name,content)
SELECT CONCAT('cat-',LEFT(SHA2(category,256),32)),category,JSON_OBJECT()
FROM store_products GROUP BY category;

CREATE TABLE store_stock_changes (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id VARCHAR(100) NOT NULL,
  product_name VARCHAR(200) NOT NULL,
  old_stock INT UNSIGNED NOT NULL,
  new_stock INT UNSIGNED NOT NULL,
  note VARCHAR(500) NOT NULL,
  staff_id CHAR(36) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX(product_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
