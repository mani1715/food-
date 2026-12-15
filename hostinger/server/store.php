<?php
declare(strict_types=1);

// Deploy this file as /api/store.php; keep the config above public_html.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function failRequest(int $status, string $message): never {
    http_response_code($status);
    echo json_encode(['error' => $message]);
    exit;
}
function field(array $data, string $key, int $max): string {
    $v = $data[$key] ?? null;
    if (!is_string($v) || trim($v) === '' || mb_strlen($v) > $max) {
        failRequest(422, "Check the $key field.");
    }
    return trim($v);
}
function query(PDO $db, string $sql, array $args = []): PDOStatement {
    $s = $db->prepare($sql);
    $s->execute($args);
    return $s;
}
function identity(array $config, bool $staff = false, string $permission = ''): ?array {
    global $db;
    if (!$staff) {
        if (!isset($_COOKIE[CUSTOMER_COOKIE])) return null;
        checkCustomerTransport($config, $_SERVER['REQUEST_METHOD'] !== 'GET');
        $user = cookieCustomer($db);
        if (!$user) failRequest(401,'Please sign in again.');
        return $user;
    }
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($header === '') return null;
    if (!preg_match('/^Bearer [A-Za-z0-9._-]+$/D', $header)) failRequest(401, 'Please sign in again.');
    $ch = curl_init($config['auth_url'].'/rest/v1/rpc/get_current_admin_identity');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_POSTFIELDS => '{}', CURLOPT_HTTPHEADER => [
            'Content-Type: application/json','Authorization: '.$header, 'apikey: '.$config['publishable_key']]]);
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($status === 401 || $status === 403) failRequest(401, 'Please sign in again.');
    if ($status !== 200 || !is_string($raw)) failRequest(503, 'Account verification is unavailable.');
    $u = json_decode($raw, true);
    if (!is_array($u) || ($u['is_active'] ?? false) !== true || ($u['status'] ?? '') !== 'active'
        || !preg_match('/^[0-9a-f-]{36}$/D', $u['user_id'] ?? '')) failRequest(403,'Active staff access required.');
    $role = $u['role'] ?? '';
    $grants = $u['permissions'] ?? [];
    if (!in_array($role,['admin','super_admin'],true) && !($role==='sub_admin' && is_array($grants)
        && (in_array('*',$grants,true) || in_array($permission,$grants,true)))) failRequest(403,'Staff permission required.');
    return ['id'=>$u['user_id']];
}
function ensureCustomer(PDO $db, array $user): void {
    query($db,'INSERT INTO store_customers(id,full_name,email,phone) VALUES(?,?,?,?)
        ON DUPLICATE KEY UPDATE id=id', [$user['id'],
        mb_substr((string)($user['user_metadata']['full_name'] ?? 'Customer'),0,160),
        $user['email'] ?? null,$user['phone'] ?? null]);
}
// The customer row serializes saves across tabs, including checkout and profile.
function saveAddress(PDO $db, string $customerId, array $address): array {
    query($db, 'SELECT id FROM store_customers WHERE id=? FOR UPDATE', [$customerId]);
    $values = [$customerId, $address['address'], $address['city'], $address['pincode']];
    $existing = query($db, 'SELECT id,label,address_line AS address,city,pincode FROM store_addresses
        WHERE customer_id=? AND address_line=? AND city=? AND pincode=? LIMIT 1 FOR UPDATE', $values)->fetch();
    if ($existing) return $existing;
    $id = bin2hex(random_bytes(16));
    $label = $address['label'];
    query($db, 'INSERT INTO store_addresses(customer_id,address_line,city,pincode,id,label) VALUES(?,?,?,?,?,?)',
        [...$values, $id, $label]);
    return ['id'=>$id, 'label'=>$label, 'address'=>$address['address'], 'city'=>$address['city'], 'pincode'=>$address['pincode']];
}

function checkout(PDO $db, array $user, array $body): array {
    if (($body['payment_method'] ?? '') !== 'COD' || !empty($body['coupon_code']) || !empty($body['selected_offer_id'])) {
        failRequest(422, 'This checkout supports standard cash-on-delivery orders.');
    }
    $customer = $body['customer'] ?? [];
    $address = $body['delivery_address'] ?? [];
    if (!is_array($customer) || !is_array($address)) failRequest(422,'Check the delivery details.');
    $name = field($customer,'name',160);
    $phone = field($customer,'phone',32);
    $email = $customer['email'] ?? '';
    if (!preg_match('/^(?:91)?[6-9][0-9]{9}$/D', preg_replace('/[ +()-]/','',$phone)) ||
        !is_string($email) || strlen($email)>254 || ($email !== '' && !filter_var($email,FILTER_VALIDATE_EMAIL))) {
        failRequest(422,'Check the contact details.');
    }
    $notes = $address['deliveryNotes'] ?? '';
    if (!is_string($notes) || mb_strlen($notes)>500) failRequest(422,'Check the delivery notes.');
    $address = ['address'=>field($address,'address',500),'city'=>field($address,'city',120),
                'pincode'=>field($address,'pincode',6),'label'=>'Order Address'];
    if (trim($notes) !== '') $address['deliveryNotes'] = trim($notes);
    if (!preg_match('/^[1-9][0-9]{5}$/D',$address['pincode'])) failRequest(422,'Check the PIN code.');
    $items = $body['items'] ?? null;
    if (!is_array($items) || count($items)<1 || count($items)>50) failRequest(422,'Check your cart.');
    $lines = [];
    foreach ($items as $item) {
        if (!is_array($item)) failRequest(422,'Invalid cart item.');
        $product = field($item,'product_id',100);
        $weight = field($item,'selected_weight',80);
        $qty = $item['quantity'] ?? null;
        $key = json_encode([$product,$weight], JSON_THROW_ON_ERROR);
        if (!is_int($qty) || $qty<1 || $qty>50 || isset($lines[$key])) failRequest(422,'Invalid cart quantity or duplicate item.');
        $lines[$key] = [$product,$weight,$qty];
    }
    ksort($lines);
    $key = hash('sha256',$user['id'].':'.field($body,'idempotency_key',160));
    $expected = $body['expected_total_paise'] ?? null;
    if (!is_int($expected) || $expected<0) failRequest(422,'Refresh checkout and try again.');
    $hash = hash('sha256',json_encode([$name,$phone,$email,$address,$lines,$expected],JSON_THROW_ON_ERROR));
    $id = bin2hex(random_bytes(16));
    $db->beginTransaction();
    ensureCustomer($db,$user);
    query($db,'INSERT INTO store_orders(id,request_key,payload_hash,customer_id,customer_name,customer_phone,customer_email,delivery_address_json,subtotal_paise,delivery_paise,total_paise)
        VALUES(?,?,?,?,?,?,?,?,0,0,0) ON DUPLICATE KEY UPDATE request_key=request_key',
        [$id,$key,$hash,$user['id'],$name,$phone,$email,json_encode($address,JSON_THROW_ON_ERROR)]);
    $order = query($db,'SELECT * FROM store_orders WHERE request_key=? FOR UPDATE',[$key])->fetch();
    if ($order['payload_hash'] !== $hash) { $db->rollBack(); failRequest(409,'This checkout request has already been used.'); }
    $savedAddress = null;
    if ($order['id'] === $id) {
        $subtotal = 0;
        foreach ($lines as [$product,$weight,$qty]) {
            $v = query($db,'SELECT p.name,p.details,v.price_paise FROM store_products p JOIN store_variants v ON v.product_id=p.id
                WHERE p.active=1 AND p.id=? AND v.weight_label=? FOR UPDATE',[$product,$weight])->fetch();
            $details = $v ? json_decode($v['details'],true,512,JSON_THROW_ON_ERROR) : [];
            if (!$v || !empty($details['isHidden']) || !empty($details['outOfStock']) ||
                !query($db,'UPDATE store_products SET stock=stock-? WHERE id=? AND stock>=?',[$qty,$product,$qty])->rowCount()) {
                $db->rollBack(); failRequest(409,'A selected item is unavailable. Please review your cart.');
            }
            query($db,'INSERT INTO store_order_items(order_id,product_id,product_name,weight_label,unit_paise,quantity)
                VALUES(?,?,?,?,?,?)',[$id,$product,$v['name'],$weight,$v['price_paise'],$qty]);
            $subtotal += $v['price_paise']*$qty;
        }
        $settings = query($db,"SELECT content FROM store_home_settings WHERE setting_name='storeInfo'")->fetchColumn();
        $rules = $settings === false ? [] : json_decode($settings,true,512,JSON_THROW_ON_ERROR);
        if (($rules['orderAcceptanceStatus'] ?? 'open') === 'paused' || ($rules['codEnabled'] ?? true) !== true) {
            $db->rollBack(); failRequest(409,'The store is currently closed for COD orders.');
        }
        if ($subtotal < round(100*($rules['minOrderAmount'] ?? 0))) {
            $db->rollBack(); failRequest(422,'Your cart is below the store minimum.');
        }
        $fee = $subtotal > round(100*($rules['freeShippingThreshold'] ?? 499)) ? 0 : 4900;
        if ($expected !== $subtotal+$fee) { $db->rollBack(); failRequest(409,'Prices or offers have changed. Please review your cart.'); }
        if (($body['save_address'] ?? false) === true) {
            $savedAddress = saveAddress($db, $user['id'], $address);
        }
        query($db,'UPDATE store_orders SET subtotal_paise=?,delivery_paise=?,total_paise=? WHERE id=?',[$subtotal,$fee,$subtotal+$fee,$id]);
        $order = query($db,'SELECT * FROM store_orders WHERE id=?',[$id])->fetch();
    }
    $db->commit();
    return ['success'=>true,'saved_address'=>$savedAddress,'order_id'=>$order['id'],'order_number'=>'Aishu-'.$order['id'],
        'created_at'=>$order['created_at'],'order_status'=>$order['order_status'],'payment_status'=>$order['payment_status'],
        'payment_method'=>'COD','subtotal'=>$order['subtotal_paise']/100,'delivery_fee'=>$order['delivery_paise']/100,
        'grand_total'=>$order['total_paise']/100,'discount_amount'=>0];
}

require_once __DIR__.'/customer-auth.php';
require_once __DIR__.'/order-management.php';
require_once __DIR__.'/catalog-management.php';

try {
    // Hostinger nests this subdomain inside the main site's public_html.
    // Resolve from the script so accessing it via a different host cannot change the config.
    $siteRoot = dirname(__DIR__);
    if (basename(dirname($siteRoot)) === 'public_html') {
        if (strtolower($_SERVER['HTTP_HOST'] ?? '') !== 'staging.aishufoods.com') {
            failRequest(404, 'Unknown store.');
        }
        $configPath = dirname($siteRoot, 2).'/aishu-store-staging.ini';
        if (!is_readable($configPath)) failRequest(503, 'Staging store configuration is pending.');
        $cfg = parse_ini_file($configPath, false, INI_SCANNER_RAW);
        $cfg['APP_BASE_URL'] ??= 'https://staging.aishufoods.com';
    } else {
        $privateIni = dirname($siteRoot).'/aishu-store.ini';
        $cfg = is_readable($privateIni) ? parse_ini_file($privateIni, false, INI_SCANNER_RAW)
            : require dirname($siteRoot).'/aishu-store-config.php';
    }
    $db = new PDO($cfg['dsn'],$cfg['username'],$cfg['password'],[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false]);
    $action = $_GET['action'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'];
    if (in_array($action,['categories','category-create','category-edit','category-delete','adjust-stock','stock-history'],true)) {
        $result=catalogManagement($db,$cfg,$action,$method);
    } elseif (str_starts_with($action, 'auth-')) {
        $result = customerAuth($db, $cfg, $action);
    } elseif (in_array($action, ['home-sections', 'reorder-home-sections', 'remove-home-section', 'hero-banners', 'store-settings'], true)) {
        if ($method === 'GET' && $action === 'home-sections') {
            $sections = query($db, 'SELECT content FROM store_home_sections ORDER BY display_order, id')->fetchAll(PDO::FETCH_COLUMN);
            $result = array_map(fn($json) => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $sections);
        } elseif ($method === 'GET' && $action === 'hero-banners') {
            $json = query($db, 'SELECT content FROM store_home_settings WHERE setting_name=?', ['banners'])->fetchColumn();
            $result = $json === false ? [] : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } elseif ($method === 'GET' && $action === 'store-settings') {
            $result = ['logoUrl' => null, 'headerSettings' => null];
            foreach (query($db, "SELECT setting_name, content FROM store_home_settings WHERE setting_name IN ('logoUrl','headerSettings','weeklyHighlights','storeInfo','announcements')") as $row) {
                $result[$row['setting_name']] = json_decode($row['content'], true, 512, JSON_THROW_ON_ERROR);
            }
        } elseif ($method === 'POST') {
            $permission = $action==='store-settings' ? 'settings.write' : 'banners.write';
            $user = identity($cfg, true, $permission);
            if (!$user || !in_array($user['id'], $cfg['storefront_admin_ids'] ?? [], true)) failRequest(403, 'Storefront administrator access required.');
            $raw = file_get_contents('php://input', false, null, 0, 262145);
            if (strlen($raw) > 262144) failRequest(413, 'Storefront content too large.');
            $body = json_decode($raw, true);
            if (!is_array($body)) failRequest(422, 'Invalid storefront content.');
            if ($action === 'reorder-home-sections') {
                $ids = $body['ids'] ?? null;
                if (!is_array($ids) || !array_is_list($ids)) failRequest(422,'Invalid section order.');
                $db->beginTransaction();
                $current = query($db,'SELECT id FROM store_home_sections ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
                $sorted = $ids;
                sort($sorted,SORT_STRING);
                sort($current,SORT_STRING);
                if ($current !== $sorted) { $db->rollBack(); failRequest(409,'Sections changed. Reload before reordering.'); }
                foreach ($ids as $position=>$id) query($db,'UPDATE store_home_sections SET display_order=? WHERE id=?',[$position,$id]);
                $db->commit();
            } elseif ($action === 'remove-home-section') {
                query($db, 'DELETE FROM store_home_sections WHERE id=?', [field($body, 'id', 100)]);
            } elseif ($action === 'home-sections') {
                $section = $body['section'] ?? null;
                $position = $body['displayOrder'] ?? null;
                if (!is_array($section) || !is_int($position) || $position < 0 || !is_array($section['productIds'] ?? null)) failRequest(422, 'Invalid home section.');
                field($section, 'title', 200);
                query($db, 'INSERT INTO store_home_sections (id, display_order, content) VALUES (?,?,?)
                    ON DUPLICATE KEY UPDATE display_order=VALUES(display_order), content=VALUES(content)',
                    [field($section, 'id', 100), $position, json_encode($section, JSON_THROW_ON_ERROR)]);
            } else {
                if ($action === 'hero-banners' && (!is_array($body['banners'] ?? null) || !array_is_list($body['banners']))) failRequest(422, 'Invalid banners.');
                $keys = $action === 'hero-banners' ? ['banners'] : ['logoUrl','headerSettings','weeklyHighlights','storeInfo','announcements'];
                if (isset($body['storeInfo'])) {
                    $s = $body['storeInfo'];
                    if (!is_array($s) || !is_bool($s['codEnabled'] ?? null) ||
                        !in_array($s['orderAcceptanceStatus'] ?? '', ['open','paused','vacation'],true)) failRequest(422,'Invalid checkout rules.');
                    foreach (['minOrderAmount','freeShippingThreshold'] as $k) {
                        if (!is_numeric($s[$k] ?? null) || $s[$k]<0 || $s[$k]>1000000) failRequest(422,'Invalid checkout amount.');
                    }
                }
                $db->beginTransaction();
                foreach ($keys as $key) {
                    if (array_key_exists($key, $body)) {
                        query($db, 'INSERT INTO store_home_settings (setting_name, content) VALUES (?,?)
                            ON DUPLICATE KEY UPDATE content=VALUES(content)', [$key, json_encode($body[$key], JSON_THROW_ON_ERROR)]);
                    }
                }
                $db->commit();
            }
            $result = ['success' => true];
        } else failRequest(405, 'Unsupported storefront operation.');
    } elseif ($method === 'POST' && in_array($action,['photo','product-create','product-edit','product-archive'],true)) {
        $user=identity($cfg, true,'products.write');
        if (!$user || !in_array($user['id'],$cfg['catalog_admin_ids'] ?? [],true)) failRequest(403,'Catalog administrator access required.');
        if ($action==='photo') {
            $file=$_FILES['photo'] ?? [];
            if (($file['error'] ?? -1)!==UPLOAD_ERR_OK || $file['size']>5242880) failRequest(422,'Select an image up to 5 MB.');
            $info=getimagesize($file['tmp_name']);
            $types=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
            $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            if (!$info || $info['mime']!==$mime || !isset($types[$mime]) || $info[0]*$info[1]>40000000) failRequest(422,'Select a JPEG, PNG or WebP photo.');
            $path='/media/products/'.bin2hex(random_bytes(16)).'.'.$types[$mime];
            if (!move_uploaded_file($file['tmp_name'],$_SERVER['DOCUMENT_ROOT'].$path)) throw new RuntimeException('upload failed');
            $result=['url'=>$path];
        } else {
            $raw=file_get_contents('php://input',false,null,0,131073);
            if (strlen($raw)>131072) failRequest(413,'Product details too large.');
            $p=json_decode($raw,true);
            if (!is_array($p)) failRequest(422,'Invalid product.');
            $id=field($p,'id',100);
            $db->beginTransaction();
            if ($action==='product-archive') {
                query($db,'UPDATE store_products SET active=0 WHERE id=?',[$id]);
            } else {
                if ($action==='product-edit') {
                    $old=query($db,'SELECT details,stock,name,category,description FROM store_products WHERE id=? AND active=1 FOR UPDATE',[$id])->fetch();
                    if (!$old) failRequest(404,'Product unavailable.');
                    $hasWeights=array_key_exists('weightOptions',$p);
                    $hasPhotos=array_key_exists('gallery',$p) || array_key_exists('image',$p);
                    if (isset($p['image']) && !array_key_exists('gallery',$p)) $p['gallery']=[$p['image']];
                    $p=array_replace(json_decode($old['details'],true),
                        ['name'=>$old['name'],'category'=>$old['category'],'description'=>$old['description'],'inventoryCount'=>(int)$old['stock']],$p);
                }
                $stock=$p['inventoryCount'] ?? 0;
                if (!is_int($stock) || $stock<0) failRequest(422,'Invalid stock.');
                $args=[field($p,'name',200),field($p,'category',120),field($p,'description',8000),$stock,json_encode($p,JSON_THROW_ON_ERROR),$id];
                if ($action==='product-create') query($db,'INSERT INTO store_products(name,category,description,stock,details,id) VALUES(?,?,?,?,?,?)',$args);
                else query($db,'UPDATE store_products SET name=?,category=?,description=?,stock=?,details=? WHERE id=?',$args);
                if ($action==='product-create' || $hasWeights) {
                    query($db,'DELETE FROM store_variants WHERE product_id=?',[$id]);
                    if (empty($p['weightOptions']) || !is_array($p['weightOptions'])) failRequest(422,'Add at least one product weight.');
                    foreach ($p['weightOptions'] as $v) {
                        if (!is_array($v) || !is_numeric($v['price'] ?? null) || $v['price']<=0 || $v['price']>1000000) failRequest(422,'Check the variant price.');
                        query($db,'INSERT INTO store_variants VALUES(?,?,?)',[$id,field($v,'weight',80),(int)round(100*$v['price'])]);
                    }
                }
                if ($action==='product-create' || $hasPhotos) {
                    if (isset($p['gallery']) && (!is_array($p['gallery']) || !$p['gallery'])) failRequest(422,'Choose a main product photo.');
                    query($db,'DELETE FROM store_photos WHERE product_id=?',[$id]);
                    foreach (array_unique($p['gallery'] ?? [$p['image'] ?? '']) as $n=>$url) {
                        if (!is_string($url) || strlen($url)>512 || !preg_match('#^(?:/media/products/[0-9a-f]{32}\.(?:jpg|png|webp)$|https://)#D',$url)) failRequest(422,'Check the product photo.');
                        query($db,'INSERT INTO store_photos(product_id,file_path,alt_text,display_order) VALUES(?,?,?,?)',[$id,$url,$p['name'],$n]);
                    }
                }
            }
            $db->commit();
            $result=['success'=>true];
        }
    } elseif ($method === 'GET' && $action === 'catalog') {
        $rows = query($db,'SELECT id,name,category,description,stock AS inventory_count,details FROM store_products WHERE active=1 ORDER BY name,id')->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
        foreach ($rows as $id=>&$row) {
            $row['id']=(string)$id;
            $row['details']=json_decode($row['details'],true);
            $row['categories']=['name'=>$row['category']];
            $row['product_weight_options']=[]; $row['product_gallery']=[];
        }
        unset($row);
        foreach (query($db,'SELECT product_id,weight_label,price_paise/100 AS price FROM store_variants ORDER BY price_paise,weight_label') as $v)
            if (isset($rows[$v['product_id']])) $rows[$v['product_id']]['product_weight_options'][]=$v;
        foreach (query($db,'SELECT product_id,file_path AS image_url,display_order FROM store_photos ORDER BY display_order,id') as $photo)
            if (isset($rows[$photo['product_id']])) $rows[$photo['product_id']]['product_gallery'][]=$photo;
        $result = array_values(array_filter($rows,fn($r)=>count($r['product_weight_options'])>0));
    } elseif (in_array($action,['profile','addresses','add-address','remove-address'],true)) {
        $user=identity($cfg);
        if (!$user) failRequest(401,'Please sign in.');
        $uid=$user['id'];
        if ($method==='POST') {
            $raw=file_get_contents('php://input',false,null,0,8193);
            if (strlen($raw)>8192) failRequest(413,'Request too large.');
            $input=json_decode($raw,true);
            if (!is_array($input)) failRequest(400,'Invalid account details.');
        }
        ensureCustomer($db,$user);
        if ($action==='profile' && in_array($method,['GET','POST'],true)) {
            if ($method==='POST') {
                $phone=$input['phone'] ?? '';
                if (!is_string($phone) || strlen($phone)>32) failRequest(422,'Check the phone number.');
                query($db,'UPDATE store_customers SET full_name=?,phone=? WHERE id=?',[field($input,'name',160),$phone,$uid]);
            }
            $result=query($db,"SELECT id,full_name,phone AS phone_number,'customer' AS role,created_at,updated_at FROM store_customers WHERE id=?",[$uid])->fetch();
        } elseif ($action==='addresses' && $method==='GET') {
            $result=query($db,'SELECT id,label,address_line AS address,city,pincode FROM store_addresses WHERE customer_id=? ORDER BY id',[$uid])->fetchAll();
        } elseif ($action==='add-address' && $method==='POST') {
            $result=['label'=>field($input,'label',40),'address'=>field($input,'address',500),
                     'city'=>field($input,'city',120),'pincode'=>field($input,'pincode',6)];
            if (!preg_match('/^[1-9][0-9]{5}$/D',$result['pincode'])) failRequest(422,'Check the PIN code.');
            $db->beginTransaction();
            $result = saveAddress($db, $uid, $result);
            $db->commit();
        } elseif ($action==='remove-address' && $method==='POST') {
            query($db,'DELETE FROM store_addresses WHERE id=? AND customer_id=?',[field($input,'id',36),$uid]);
            $result=['success'=>true];
        } else failRequest(405,'Unsupported account operation.');
    } elseif ($method === 'POST' && in_array($action,['cancel-own-order','staff-cancel-order','staff-edit-order'],true)) {
        $result=manageCodOrder($db,$cfg,$action);
    } elseif ($method === 'GET' && in_array($action,['orders','staff-orders'],true)) {
        $orderWhere = '';
        $itemWhere = '';
        $args = [];
        if ($action === 'staff-orders') {
            orderStaff($cfg);
        } else {
            $user=identity($cfg);
            if (!$user) failRequest(401,'Please sign in.');
            $args = [$user['id']];
            $orderWhere = ' WHERE customer_id=?';
            $itemWhere = ' WHERE o.customer_id=?';
        }
        $result=query($db,'SELECT id,CONCAT("Aishu-",id) AS order_number,order_status,payment_status,payment_method,
            subtotal_paise/100 AS subtotal,delivery_paise/100 AS delivery_fee,total_paise/100 AS grand_total,
            customer_name,customer_phone,customer_email,delivery_address_json,created_at,cancel_reason,delivery_days'
            .($action==='staff-orders' ? ',admin_notes' : '').' FROM store_orders'.$orderWhere.' ORDER BY created_at DESC,id',$args)->fetchAll();
        $indices=[];
        foreach ($result as $i=>&$row) {
            $indices[$row['id']]=$i;
            $row['order_items']=[];
            $row['delivery_address_json']=json_decode($row['delivery_address_json'],true);
        }
        unset($row);
        foreach (query($db,'SELECT i.order_id,i.product_id,i.product_name AS product_name_snapshot,i.weight_label AS selected_weight,
            i.unit_paise/100 AS unit_price,i.quantity,p.category AS product_category,
            (SELECT ph.file_path FROM store_photos ph WHERE ph.product_id=i.product_id
             ORDER BY ph.display_order,ph.id LIMIT 1) AS image_url FROM store_order_items i JOIN store_orders o ON o.id=i.order_id LEFT JOIN store_products p ON p.id=i.product_id '.$itemWhere,$args) as $item) {
            if (isset($indices[$item['order_id']])) $result[$indices[$item['order_id']]]['order_items'][]=$item;
        }
    } elseif ($method === 'POST' && $action === 'checkout') {
        $user = identity($cfg);
        if (!$user) failRequest(401, 'Sign in to place your order.');
        $raw=file_get_contents('php://input',false,null,0,65537);
        if (strlen($raw)>65536) failRequest(413,'Cart is too large.');
        $body=json_decode($raw,true);
        if (!is_array($body)) failRequest(400,'Invalid checkout request.');
        if (isset($body['expected_customer_id']) && $body['expected_customer_id'] !== $user['id']) {
            failRequest(409, 'Your account changed. Reload checkout to review your order.');
        }
        $result=checkout($db,$user,$body);
    } else {
        failRequest(404,'Unknown store operation.');
    }
    echo json_encode($result,JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    failRequest(503,'The store database is unavailable. Please try again.');
}
