-- One active item per part number (case and spaces ignored); items without a part number are allowed.
-- If duplicates exist already, the index is not created yet (the item form still refuses new duplicates);
-- the list of duplicates is in inv_part_number_duplicates.
CREATE VIEW inv_part_number_duplicates AS
SELECT lower(trim(part_number)) AS part_number_key, count(*) AS items, string_agg(code, ', ' ORDER BY code_number) AS codes
  FROM inv_items
 WHERE deleted_at IS NULL AND part_number IS NOT NULL AND trim(part_number) <> ''
 GROUP BY lower(trim(part_number))
HAVING count(*) > 1;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM inv_part_number_duplicates) THEN
        CREATE UNIQUE INDEX inv_items_part_number_uq ON inv_items (lower(trim(part_number)))
         WHERE deleted_at IS NULL AND part_number IS NOT NULL AND trim(part_number) <> '';
    ELSE
        RAISE NOTICE 'Duplicate part numbers exist - unique index not created. See inv_part_number_duplicates.';
    END IF;
END
$$;
