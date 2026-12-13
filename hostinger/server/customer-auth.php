<?php
declare(strict_types=1);

const CUSTOMER_COOKIE = '__Host-aishu_customer';

function authSetting(array $cfg, string $name): string {
    $value = getenv($name);
    return (string) ($value === false ? ($cfg[$name] ?? '') : $value);
}

function authOrigin(array $cfg): string {
    $origin = rtrim(authSetting($cfg, 'APP_BASE_URL'), '/');
    if (!in_array($origin, ['https://aishufoods.com','https://staging.aishufoods.com'], true)) {
        throw new RuntimeException('Configure APP_BASE_URL.');
    }
    return $origin;
}

function checkCustomerTransport(array $cfg, bool $mutation): void {
    $origin = authOrigin($cfg);
    if (($_SERVER['HTTPS'] ?? '') !== 'on' || strtolower($_SERVER['HTTP_HOST'] ?? '') !== parse_url($origin, PHP_URL_HOST)) {
        failRequest(403, 'Use the secure storefront.');
    }
    if ($mutation && ($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin) failRequest(403, 'Invalid request origin.');
}

function customerCookie(string $value, int $expires): void {
    setcookie(CUSTOMER_COOKIE, $value, ['expires'=>$expires,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
}

function cookieCustomer(PDO $db): ?array {
    $token = $_COOKIE[CUSTOMER_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) return null;
    $row = query($db, 'SELECT c.id,c.email,c.full_name,c.phone FROM customer_sessions s
        JOIN store_customers c ON c.id=s.customer_id WHERE s.token_hash=UNHEX(SHA2(?,256)) AND s.expires_at>UTC_TIMESTAMP()',
        [$token])->fetch();
    if (!$row) return null;
    $row['user_metadata'] = ['full_name'=>$row['full_name']];
    return $row;
}

function authLimit(PDO $db, string $key, int $maximum): void {
    $bucket = hash('sha256', $key);
    $db->beginTransaction();
    query($db, 'INSERT INTO customer_auth_limits VALUES(UNHEX(?),1,UTC_TIMESTAMP()+INTERVAL 15 MINUTE)
        ON DUPLICATE KEY UPDATE hits=IF(expires_at<=UTC_TIMESTAMP(),1,hits+1),
        expires_at=IF(expires_at<=UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 15 MINUTE,expires_at)', [$bucket]);
    $hits = query($db, 'SELECT hits FROM customer_auth_limits WHERE bucket=UNHEX(?)', [$bucket])->fetchColumn();
    $db->commit();
    if ((int)$hits > $maximum) failRequest(429, 'Too many requests. Try again later.');
}

function newPasswordHash(array $body): string {
    $password = $body['password'] ?? null;
    if (!is_string($password) || mb_strlen($password)<12 || strlen($password)>72 || str_contains($password, "\0")
        || $password !== ($body['confirm'] ?? null)) failRequest(422, 'Use matching passwords of 12 to 72 bytes.');
    return password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
}

function customerAuth(PDO $db, array $cfg, string $action): array {
    $method = $_SERVER['REQUEST_METHOD'];
    checkCustomerTransport($cfg, $method !== 'GET');
    if ($action === 'auth-session' && $method === 'GET') return ['user'=>cookieCustomer($db)];
    if ($method !== 'POST') failRequest(405, 'Use POST.');
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') failRequest(415,'Use JSON.');
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if (strlen($raw)>8192) failRequest(413,'Request too large.');
    $body = json_decode($raw, true);
    if (!is_array($body)) failRequest(400,'Invalid request.');
    if ($action === 'auth-logout') {
        query($db,'DELETE FROM customer_sessions WHERE token_hash=UNHEX(SHA2(?,256))', [$_COOKIE[CUSTOMER_COOKIE] ?? '']);
        customerCookie('', 1);
        return ['success'=>true];
    }
    if (!in_array($action, ['auth-register','auth-login','auth-change-password','auth-recovery-code','auth-recover'], true)) {
        failRequest(404, 'Unknown operation.');
    }
    authLimit($db, $action.'|ip|'.($_SERVER['REMOTE_ADDR'] ?? ''), 40);
    if ($action === 'auth-change-password' || $action === 'auth-recovery-code') {
        $customer = cookieCustomer($db);
        if (!$customer) failRequest(401, 'Please sign in again.');
        $id = $customer['id'];
        authLimit($db, 'password-settings|'.$id, 10);
        $password = $body['currentPassword'] ?? null;
        $oldHash = query($db, 'SELECT password_hash FROM store_customers WHERE id=?', [$id])->fetchColumn();
        if (!is_string($password) || strlen($password)>72 || str_contains($password,"\0")
            || !$oldHash || !password_verify($password, $oldHash)) failRequest(403, 'Check your current password.');
        $generateCode = $action === 'auth-recovery-code';
        if (!$generateCode && $password === ($body['password'] ?? null)) failRequest(422, 'Choose a different password.');
        $code = $generateCode ? bin2hex(random_bytes(16)) : null;
        $newHash = $generateCode ? null : newPasswordHash($body);
        $db->beginTransaction();
        $locked = query($db,'SELECT password_hash FROM store_customers WHERE id=? FOR UPDATE',[$id])->fetchColumn();
        $session = query($db, 'SELECT customer_id FROM customer_sessions WHERE token_hash=UNHEX(SHA2(?,256))
            AND expires_at>UTC_TIMESTAMP() FOR UPDATE', [$_COOKIE[CUSTOMER_COOKIE]])->fetchColumn();
        if ($locked !== $oldHash || $session !== $id) { $db->rollBack(); failRequest(401, 'Please sign in again.'); }
        if ($generateCode) {
            query($db,'UPDATE store_customers SET recovery_code_hash=UNHEX(SHA2(?,256)) WHERE id=?',[$code,$id]);
            $db->commit();
            return ['recoveryCode'=>implode('-', str_split($code, 8))];
        }
        query($db,'UPDATE store_customers SET password_hash=?, recovery_code_hash=NULL WHERE id=?',[$newHash,$id]);
        query($db,'DELETE FROM customer_sessions WHERE customer_id=?',[$id]);
        $db->commit();
        customerCookie('', 1);
        return ['success'=>true];
    }
    $email = strtolower(field($body,'email',254));
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)) failRequest(422,'Enter a valid email address.');
    authLimit($db, $action.'|email|'.$email, $action === 'auth-login' ? 10 : 5);
    if ($action === 'auth-register') {
        $name = field($body,'name',160);
        $hash = newPasswordHash($body);
        try {
            query($db,'INSERT INTO store_customers (id,email,full_name,password_hash) VALUES(UUID(),?,?,?)',[$email,$name,$hash]);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? 0) !== 1062) throw $e;
        }
        return ['success'=>true];
    }
    if ($action === 'auth-recover') {
        $invalid = 'Check the email address and saved recovery code.';
        $input = $body['recoveryCode'] ?? null;
        $code = is_string($input) ? strtolower(str_replace('-', '', trim($input))) : '';
        if (!preg_match('/^[a-f0-9]{32}$/D', $code)) failRequest(400, $invalid);
        $id = query($db, 'SELECT id FROM store_customers WHERE login_email=? AND recovery_code_hash=UNHEX(SHA2(?,256))',
            [$email,$code])->fetchColumn();
        if (!$id) failRequest(400, $invalid);
        $hash = newPasswordHash($body);
        $db->beginTransaction();
        $updated = query($db,'UPDATE store_customers SET password_hash=?, recovery_code_hash=NULL
            WHERE id=? AND login_email=? AND recovery_code_hash=UNHEX(SHA2(?,256))', [$hash,$id,$email,$code]);
        if (!$updated->rowCount()) { $db->rollBack(); failRequest(400, $invalid); }
        query($db,'DELETE FROM customer_sessions WHERE customer_id=?',[$id]);
        $db->commit();
        return ['success'=>true];
    }
    $password = $body['password'] ?? '';
    if (!is_string($password) || strlen($password)>72 || str_contains($password,"\0")) failRequest(401,'Invalid email or password.');
    $row = query($db,'SELECT id,password_hash FROM store_customers WHERE login_email=?',[$email])->fetch();
    // Perform a password check even for unknown accounts.
    $dummy = authSetting($cfg,'AUTH_DUMMY_HASH');
    if (!$dummy && defined('PASSWORD_ARGON2ID')) $dummy = '$argon2id$v=19$m=65536,t=4,p=1$NlhyQlhDbTN1RnNPdFRhdQ$/2NWpKbPAdIaZ9CCUF7lS2zmtcb+KhKH0dBadjqcuRk';
    if (!$dummy) $dummy = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    if (!password_verify($password,$row['password_hash'] ?? $dummy) || empty($row['password_hash'])) failRequest(401,'Invalid email or password.');
    $token = bin2hex(random_bytes(32));
    $remember = ($body['remember'] ?? false) === true;
    $seconds = $remember ? 2592000 : 43200;
    $db->beginTransaction();
    $current = query($db,'SELECT password_hash FROM store_customers WHERE id=? FOR UPDATE',[$row['id']])->fetchColumn();
    if ($current !== $row['password_hash']) { $db->rollBack(); failRequest(401,'Invalid email or password.'); }
    query($db,'DELETE FROM customer_sessions WHERE token_hash=UNHEX(SHA2(?,256))',[$_COOKIE[CUSTOMER_COOKIE] ?? '']);
    query($db,'INSERT INTO customer_sessions VALUES(UNHEX(SHA2(?,256)),?,TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP()))',[$token,$row['id'],$seconds]);
    $db->commit();
    customerCookie($token,$remember ? time()+$seconds : 0);
    return ['success'=>true];
}
