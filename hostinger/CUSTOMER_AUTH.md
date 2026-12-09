# Hostinger customer accounts

Customers register with their name, email and password. Email is the sign-in identifier. Phone numbers are delivery details. The Hostinger API hashes passwords and stores sessions in the store database. Normal sessions expire after 12 hours. Remember me extends the session to 30 days.

Under **Profile → Change password**, enter the current password and the new password. The change signs out every device and invalidates any saved recovery code.

Under **Profile → Create recovery code**, enter the current password and save the displayed code in a password manager. A new code replaces the previous one. If locked out, choose **Use a saved recovery code** on the sign-in page. Enter the account email, saved code and new password. The code works once. After signing back in, generate another if desired. A customer who loses both the password and the code cannot recover the account through self-service. Existing customer records without a password need owner-assisted enrollment after the owner establishes identity. Registering the same email preserves the existing record.

## Install on staging

1. Back up the staging database. Before migration 003, check for duplicate normalized emails with the query below. Resolve any collisions while retaining customer IDs and order references.

   ```sql
   SELECT LOWER(TRIM(email)), COUNT(*) FROM store_customers
   WHERE NULLIF(TRIM(email),'') IS NOT NULL
   GROUP BY LOWER(TRIM(email)) HAVING COUNT(*) > 1;
   ```

2. Check installed migrations. The staging storefront uses Hostinger migrations 001 through 006 in numeric order. Apply only missing migrations from `migration/hostinger`. Migration 005 adds a nullable recovery-code hash to existing customers. Migration 006 adds categories and the stock-change history. Tables created by 003 for older email recovery can remain in place.
3. Set `APP_BASE_URL="https://staging.aishufoods.com"` in the private staging INI above the site's public folder. Preserve the staging DSN, database login and staff settings. Enable PHP 8.1+, PDO MySQL and mbstring. The frontend and PHP API must share the configured HTTPS origin.
4. Disable any previous mail-worker cron before switching versions. Deploy the matching PHP files in `hostinger/server` (excluding the example configuration) to the staging site's `api/`, together with the frontend built with `VITE_HOSTINGER_STORE=true` and `VITE_APP_ENV=staging`. Replace any existing `reset-worker.php` with this version. It can be run periodically via PHP CLI with the private INI path to prune expired sessions, tokens and rate-limit entries. Remove obsolete mail-worker credentials. Customer authentication requires no mail provider or DNS change.
5. Register two staging test accounts. Verify that a password change signs out both sessions of the affected account while the second account stays signed in. Verify that a saved recovery code works once and that orders and addresses are still associated with the original customer ID after signing back in.

Run the local PHP/MySQL integration check with `python test/hostinger_customer_auth.py`. Executable paths can be supplied via `PHP_BIN`, `MYSQL_BIN` and `MYSQLD_BIN`.
