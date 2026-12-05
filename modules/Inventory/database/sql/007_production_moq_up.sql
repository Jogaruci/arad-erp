-- Minimum quantity that production can put into the machine (pick & place feeder etc.).
-- The supplier MOQ is per supplier (inv_item_suppliers.moq).
ALTER TABLE inv_items ADD COLUMN production_moq numeric(18,4) CHECK (production_moq > 0);
