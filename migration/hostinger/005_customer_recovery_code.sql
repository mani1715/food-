-- Optional offline recovery. Existing accounts enroll from their signed-in profile.
ALTER TABLE store_customers ADD COLUMN recovery_code_hash BINARY(32) NULL;
