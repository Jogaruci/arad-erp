DROP TABLE IF EXISTS prd_serials;
ALTER TABLE prd_work_orders DROP COLUMN IF EXISTS serials_skipped, DROP COLUMN IF EXISTS serials_note;
ALTER TABLE inv_items DROP COLUMN IF EXISTS serial_tracking, DROP COLUMN IF EXISTS serial_source, DROP COLUMN IF EXISTS serial_prefix, DROP COLUMN IF EXISTS serial_digits;
