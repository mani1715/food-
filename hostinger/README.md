# Aishu Foods staging store

The empty-store schema is in `migration/hostinger/001_new_store.sql`. It targets the dedicated staging database. It has no seed customers, orders or payments. An existing-store data export is unnecessary for this setup.

1. In hPanel open phpMyAdmin for the staging database ending in `_aishustg`. Import the schema once. Each CREATE deliberately fails on an existing table. Check prior installations before retrying a partial import.
2. Install the matching PHP files and private configuration using [the customer authentication guide](CUSTOMER_AUTH.md). Set the staging database login, staging Auth URL and publishable key, and the catalog manager's verified Auth UUID. Limit config-file access to the hosting account.
3. Create `media/products` inside the staging document root and make it writable by PHP. Serve it as static images with directory listing and script execution disabled. Uploaded images get random filenames and a server-detected JPG, PNG or WebP extension. Back up this directory together with MariaDB.
4. Build the staging frontend with `VITE_HOSTINGER_STORE=true`, `VITE_APP_ENV=staging` and the matching staging Supabase browser settings. Serve the build and API on the same HTTPS origin. Hostinger supplies customer sign-in. Supabase supplies the existing staff identity check. Set the same catalog manager in both systems.
5. Add a product with a photo and weight/price, reload, save a customer profile and address, and place one COD order. Check the guest and signed-in cases. Reload the signed-in order history. Verify a repeated checkout key produces one order and one stock deduction, a stale price rolls the transaction back, and a second customer cannot read the first customer's addresses or orders.

This switch covers product and photo creation, catalog reads, profile and address storage, COD checkout and customer order history. Online payments, refunds, carrier dispatch, promotions, and other admin workflows still use their original integrations or require a MariaDB implementation. Payment/refund/shipment tables reserve their storage only. Keep the switch scoped to staging until those workflows and the installed backend are verified.

The deployed staging schema uses migrations 001–006. Storefront editors, catalog managers and order staff need their verified staging staff UUID in the appropriate private INI allowlist (`storefront_admin_ids[]`, `catalog_admin_ids[]`, or `order_admin_ids[]`). The API checks the active staff role and permission on each protected request.
