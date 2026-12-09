UPDATE inv_items SET cost_status = 'manual' WHERE cost_status = 'costing';
ALTER TABLE inv_items DROP CONSTRAINT IF EXISTS inv_items_cost_status_check;
ALTER TABLE inv_items ADD CONSTRAINT inv_items_cost_status_check CHECK (cost_status IN ('unverified', 'approved', 'manual', 'purchase'));
