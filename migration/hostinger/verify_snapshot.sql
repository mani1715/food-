-- Run on Hostinger after a successful staging import. Every result count must be zero.
SELECT COUNT(*) AS tables_with_missing_or_extra_rows
FROM u940862506_aishustg.migration_manifest m
WHERE m.expected_rows <> (SELECT COUNT(*) FROM u940862506_aishustg.migration_rows r
                          WHERE r.source_table = m.source_table);

SELECT COUNT(*) AS damaged_or_unlisted_rows
FROM u940862506_aishustg.migration_rows r
LEFT JOIN u940862506_aishustg.migration_manifest m ON m.source_table = r.source_table
WHERE m.source_table IS NULL OR UNHEX(SHA2(r.payload,256)) <> r.sha256;

SELECT COUNT(*) AS missing_required_manifests
FROM (SELECT 'public.orders' AS label UNION ALL SELECT 'public.order_items'
      UNION ALL SELECT 'public.profiles' UNION ALL SELECT 'public.payments'
      UNION ALL SELECT 'auth.users' UNION ALL SELECT 'auth.identities'
      UNION ALL SELECT 'storage.buckets' UNION ALL SELECT 'storage.objects') required
LEFT JOIN u940862506_aishustg.migration_manifest m ON m.source_table = required.label
WHERE m.source_table IS NULL;
