-- Quantity in one package (e.g. 5000 pcs on a reel) and default packing for SMD per category.
ALTER TABLE inv_items
    ADD COLUMN pack_quantity numeric(18,4) CHECK (pack_quantity > 0);

ALTER TABLE inv_categories
    ADD COLUMN smd_packing_type_id bigint REFERENCES inv_packing_types (id);

-- Resistors and capacitors: SMD parts come on a reel by default.
UPDATE inv_categories
   SET smd_packing_type_id = (SELECT id FROM inv_packing_types WHERE lower(name) = 'reel' LIMIT 1)
 WHERE lower(name) IN ('resistors', 'capacitors') AND deleted_at IS NULL;
