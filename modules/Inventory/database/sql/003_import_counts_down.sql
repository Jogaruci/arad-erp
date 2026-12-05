DROP TABLE IF EXISTS inv_stock_counts, inv_import_batches;
DROP INDEX IF EXISTS inv_manufacturers_legacy_id;
ALTER TABLE inv_manufacturers DROP COLUMN IF EXISTS legacy_id;
ALTER TABLE inv_items
    DROP COLUMN IF EXISTS cost_price,
    DROP COLUMN IF EXISTS cost_currency,
    DROP COLUMN IF EXISTS cost_updated_at,
    DROP COLUMN IF EXISTS import_batch_id;
CREATE OR REPLACE FUNCTION inv_item_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'UPDATE' AND (NEW.code IS DISTINCT FROM OLD.code OR NEW.code_number IS DISTINCT FROM OLD.code_number) THEN
        RAISE EXCEPTION 'Item code cannot be changed (%)', OLD.code USING ERRCODE = 'check_violation';
    END IF;
    SELECT section_id INTO NEW.section_id FROM inv_categories WHERE id = NEW.category_id;
    IF NEW.section_id IS NULL THEN
        RAISE EXCEPTION 'Category % does not exist', NEW.category_id USING ERRCODE = 'foreign_key_violation';
    END IF;
    RETURN NEW;
END;
$$;
DELETE FROM inv_units WHERE code = 'SET' AND NOT EXISTS (SELECT 1 FROM inv_items WHERE unit_code = 'SET');
