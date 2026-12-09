<?php
// Save outside public_html as aishu-store-config.php. Populate on the server only.
return [
    'dsn' => 'mysql:host=localhost;dbname=u940862506_aishustg;charset=utf8mb4',
    'username' => 'u940862506_aishustg',
    'password' => '',
    'auth_url' => 'https://mjnktiyufvzkibrsdxug.supabase.co',
    'publishable_key' => '',
    'catalog_admin_ids' => [], // Verified Supabase user IDs allowed to manage this catalog
    'storefront_admin_ids' => [], // Verified staff IDs allowed to edit homepage content
    'order_admin_ids' => [], // Verified staff IDs allowed to read or manage COD orders
];
