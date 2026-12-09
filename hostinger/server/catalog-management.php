<?php
declare(strict_types=1);

function catalogManagement(PDO $db, array $cfg, string $action, string $method): array {
    if ($action==='categories' && $method==='GET') {
        $rows = query($db,'SELECT id,name,content FROM store_categories ORDER BY name')->fetchAll();
        return array_map(function($r) {
            $data=json_decode($r['content'],true,512,JSON_THROW_ON_ERROR);
            return array_merge(['slug'=>trim(strtolower(preg_replace('/[^a-z0-9]+/i','-',$r['name'])),'-'),
                'image'=>'/aishu-logo.png','description'=>'','itemCount'=>0],$data,['name'=>$r['name'],'id'=>$r['id']]);
        },$rows);
    }
    $inventory = in_array($action,['stock-history','adjust-stock'],true);
    $permission = $inventory ? ($action==='stock-history' ? 'inventory.read' : 'inventory.write') : 'products.write';
    $user = identity($cfg,true,$permission);
    if (!$user || !in_array($user['id'],$cfg['catalog_admin_ids'] ?? [],true)) failRequest(403,'Catalog staff access required.');
    if ($action==='stock-history' && $method==='GET') {
        return query($db,"SELECT CAST(id AS CHAR) AS id,product_id AS productId,product_name AS productName,
            IF(new_stock>=old_stock,'restock','destock') AS type,ABS(CAST(new_stock AS SIGNED)-CAST(old_stock AS SIGNED)) AS quantity,
            old_stock AS previousStock,new_stock AS newStock,note,DATE(created_at) AS date,TIME(created_at) AS time
            FROM store_stock_changes ORDER BY id DESC LIMIT 500")->fetchAll();
    }
    if ($method!=='POST') failRequest(405,'Use POST.');
    $raw=file_get_contents('php://input',false,null,0,131073);
    if (strlen($raw)>131072) failRequest(413,'Request too large.');
    $body=json_decode($raw,true);
    if (!is_array($body)) failRequest(422,'Invalid catalog request.');
    $id=field($body,'id',100);
    $db->beginTransaction();
    if ($action==='adjust-stock') {
        $row=query($db,'SELECT name,stock FROM store_products WHERE active=1 AND id=? FOR UPDATE',[$id])->fetch();
        if (!$row) failRequest(404,'Product unavailable.');
        $quantity=$body['quantity'] ?? null;
        if (!is_int($quantity) || $quantity<0 || $quantity>10000000) failRequest(422,'Check stock quantity.');
        $old=(int)$row['stock'];
        $new=match($body['mode'] ?? '') {
            'add'=>$old+$quantity,'remove'=>max(0,$old-$quantity),'set'=>$quantity,default=>-1
        };
        if ($new<0 || $new>10000000) failRequest(422,'Invalid stock adjustment.');
        query($db,"UPDATE store_products SET stock=?,details=JSON_REMOVE(details,'$.outOfStock','$.inStock') WHERE id=?",[$new,$id]);
        query($db,'INSERT INTO store_stock_changes(product_id,product_name,old_stock,new_stock,note,staff_id) VALUES(?,?,?,?,?,?)',
            [$id,$row['name'],$old,$new,field($body,'note',500),$user['id']]);
        $db->commit();
        return ['stock'=>$new];
    }
    $old=query($db,'SELECT name,content FROM store_categories WHERE id=? FOR UPDATE',[$id])->fetch();
    if ($action==='category-create' && $old) failRequest(409,'This category exists.');
    if ($action!=='category-create' && !$old) failRequest(404,'Category unavailable.');
    if ($action==='category-delete') {
        if (query($db,'SELECT id FROM store_products WHERE category=? AND active=1 LIMIT 1 FOR UPDATE',[$old['name']])->fetchColumn()) {
            failRequest(409,'Move the active products to another category first.');
        }
        query($db,'DELETE FROM store_categories WHERE id=?',[$id]);
    } else {
        $data=array_replace($old ? json_decode($old['content'],true) : [],$body);
        $name=field($data,'name',120);
        $data['slug']=trim(strtolower(preg_replace('/[^a-z0-9]+/i','-',$name)),'-');
        try {
            if ($old) {
                query($db,'UPDATE store_categories SET name=?,content=? WHERE id=?',[$name,json_encode($data,JSON_THROW_ON_ERROR),$id]);
                if ($name!==$old['name']) query($db,'UPDATE store_products SET category=? WHERE category=?',[$name,$old['name']]);
            } else query($db,'INSERT INTO store_categories(name,content,id) VALUES(?,?,?)',[$name,json_encode($data,JSON_THROW_ON_ERROR),$id]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null)===1062) failRequest(409,'This category name is already in use.');
            throw $e;
        }
    }
    $db->commit();
    return ['success'=>true];
}
