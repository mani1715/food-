USE `u940862506_aishustg`;
SELECT o.id, o.payment_method, o.payment_status, o.order_status,
       o.subtotal_paise, o.delivery_paise, o.total_paise,
       i.product_id, i.weight_label, i.quantity, i.unit_paise,
       p.stock AS current_stock
FROM store_orders AS o
JOIN store_order_items AS i ON i.order_id = o.id
JOIN store_products AS p ON p.id = i.product_id
WHERE o.id = '8ed42c1c0f9101f8cd16650312d24ee7'
  AND i.product_id = 'staging-cod-test-20261207';
