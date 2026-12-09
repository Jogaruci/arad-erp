-- A saved BOM costing becomes the price of the assembly / product (its production cost): status 'costing'.
ALTER TABLE inv_items DROP CONSTRAINT IF EXISTS inv_items_cost_status_check;
ALTER TABLE inv_items ADD CONSTRAINT inv_items_cost_status_check CHECK (cost_status IN ('unverified', 'approved', 'manual', 'purchase', 'costing'));

-- items costed before: their newest costing becomes their price (unless a price was approved or came from a purchase)
UPDATE inv_items i
   SET cost_price = c.total_inr, cost_currency = 'INR', cost_status = 'costing', cost_updated_at = c.created_at,
       cost_approved_at = c.created_at, cost_approved_by = c.created_by,
       cost_note = 'Production cost from BOM costing, rev ' || COALESCE(c.revision, '?') || ', ' || to_char(c.created_at, 'DD.MM.YYYY')
           || CASE WHEN c.missing_count > 0 THEN ' – ' || c.missing_count || ' component price(s) missing' ELSE '' END
  FROM (SELECT DISTINCT ON (item_id) item_id, total_inr, created_at, created_by, revision, missing_count
          FROM fin_costings ORDER BY item_id, id DESC) c
 WHERE c.item_id = i.id
   AND (i.cost_price IS NULL OR i.cost_status IN ('unverified', 'manual'));
