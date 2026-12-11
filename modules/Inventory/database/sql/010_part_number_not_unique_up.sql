-- Part numbers are no longer unique: different manufacturers often use the same part number.
-- Items are identified by the ARAD code; same part numbers are linked as substitutes (when confirmed).
DROP INDEX IF EXISTS inv_items_part_number_uq;
CREATE INDEX IF NOT EXISTS inv_items_part_number_key_idx ON inv_items (lower(trim(part_number))) WHERE deleted_at IS NULL;
