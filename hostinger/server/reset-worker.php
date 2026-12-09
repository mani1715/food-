<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Retain the old cron entry point for session and rate-limit housekeeping only.
try {
    $cfg = parse_ini_file($argv[1] ?? '', false, INI_SCANNER_RAW);
    if (!$cfg) throw new RuntimeException();
    $db = new PDO($cfg['dsn'],$cfg['username'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
    foreach (['customer_auth_limits','customer_sessions','customer_password_resets'] as $table) {
        $db->exec("DELETE FROM $table WHERE expires_at<UTC_TIMESTAMP() LIMIT 500");
    }
} catch (Throwable $e) {
    error_log('Customer auth housekeeping failed. Check private configuration and database.');
    exit(1);
}
