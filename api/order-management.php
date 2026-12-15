<?php
declare(strict_types=1);

function orderStaff(array $config, string $permission = 'orders.read'): void {
    $staff = identity($config, true, $permission);
    if (!$staff || !in_array($staff['id'], $config['order_admin_ids'] ?? [], true)) {
        failRequest(403, 'Order administrator access required.');
    }
}

function manageCodOrder(PDO $db, array $config, string $action): array {
    $staff = $action !== 'cancel-own-order';
    $owner = null;
    if ($staff) {
        orderStaff($config, 'orders.update');
    } else {
        $owner = identity($config);
        if (!$owner) failRequest(401, 'Please sign in to cancel your order.');
    }
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if (strlen($raw) > 8192) failRequest(413, 'Request too large.');
    $body = json_decode($raw, true);
    if (!is_array($body)) failRequest(400, 'Invalid order request.');
    $id = field($body, 'id', 32);
    $db->beginTransaction();
    $where = $staff ? 'id=?' : 'id=? AND customer_id=?';
    $order = query($db, "SELECT order_status,payment_status,payment_method FROM store_orders WHERE $where FOR UPDATE",
        $staff ? [$id] : [$id,$owner['id']])->fetch();
    if (!$order) { $db->rollBack(); failRequest(404, 'Order unavailable.'); }
    if ($order['payment_method'] !== 'COD') { $db->rollBack(); failRequest(409, 'This operation requires a COD order.'); }
    $cancel = $action !== 'staff-edit-order' || ($body['status'] ?? null) === 'cancelled';
    if ($cancel) {
        $reason = field($body, 'reason', 500);
        if ($order['order_status'] !== 'cancelled') {
            if (!in_array($order['order_status'], ['placed','pending','confirmed','processing','ready_to_ship'], true)
                || !in_array($order['payment_status'], ['pending','cod_pending','cod'], true)) {
                $db->rollBack(); failRequest(409, 'Please contact support for this order.');
            }
            $items = query($db,'SELECT product_id,SUM(quantity) AS qty FROM store_order_items WHERE order_id=? GROUP BY product_id ORDER BY product_id',[$id]);
            foreach ($items as $item) query($db,'UPDATE store_products SET stock=stock+? WHERE id=?',[$item['qty'],$item['product_id']]);
            query($db,"UPDATE store_orders SET order_status='cancelled',cancel_reason=? WHERE id=?",[$reason,$id]);
        }
    } else {
        if ($order['order_status'] === 'cancelled') { $db->rollBack(); failRequest(409,'Cancelled order is closed.'); }
        $status = $body['status'] ?? $order['order_status'];
        $payment = $body['payment'] ?? $order['payment_status'];
        if (!in_array($status,['placed','pending','confirmed','processing','ready_to_ship','shipped','out for delivery','delivered'],true)
            || !in_array($payment,['pending','cod','cod_pending','completed','cod_collected'],true)) failRequest(422,'Invalid COD status.');
        $notes = $body['notes'] ?? null;
        $days = $body['days'] ?? null;
        if (($days !== null && (!is_int($days) || $days<0 || $days>365)) ||
            ($notes !== null && (!is_string($notes) || mb_strlen($notes)>1000))) failRequest(422,'Check the order details.');
        query($db,'UPDATE store_orders SET order_status=?,payment_status=?,admin_notes=COALESCE(?,admin_notes),delivery_days=COALESCE(?,delivery_days) WHERE id=?',
            [$status,$payment,$notes,$days,$id]);
    }
    $db->commit();
    return ['success'=>true];
}
