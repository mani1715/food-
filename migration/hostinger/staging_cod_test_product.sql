-- Test stock for the Hostinger staging checkout. Re-importing preserves current stock.
USE `u940862506_aishustg`;
START TRANSACTION;
INSERT INTO store_products (id, name, category, description, stock, active, details)
VALUES ('staging-cod-test-20261207', 'Staging COD Test Pickle', 'Pickles',
        'Test product for staging checkout. Do not dispatch.', 5, 1, JSON_OBJECT())
ON DUPLICATE KEY UPDATE id = VALUES(id);
INSERT INTO store_variants (product_id, weight_label, price_paise)
VALUES ('staging-cod-test-20261207', '250g', 10000)
ON DUPLICATE KEY UPDATE product_id = VALUES(product_id);
COMMIT;
