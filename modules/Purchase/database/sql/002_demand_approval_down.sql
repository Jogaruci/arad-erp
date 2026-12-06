DROP VIEW IF EXISTS pur_min_stock;
CREATE OR REPLACE VIEW pur_demand AS
SELECT r.item_id, 'request'::text AS kind, r.uuid, r.number, NULL::text AS product, r.quantity,
       r.needed_by, 0::smallint AS priority, r.note, r.requested_by AS user_id
  FROM pur_requests r WHERE r.status = 'open'
UNION ALL
SELECT l.item_id, 'work_order', w.uuid, w.number, COALESCE(pi.part_number, pi.name), l.quantity_per * (w.quantity - w.started_quantity),
       w.due_date, w.priority, NULL, w.created_by
  FROM prd_wo_lines l JOIN prd_work_orders w ON w.id = l.wo_id JOIN inv_items pi ON pi.id = w.item_id
 WHERE w.status IN ('parts_ordered', 'in_production') AND NOT l.is_skipped AND w.quantity > w.started_quantity;
CREATE OR REPLACE VIEW pur_deficit AS
WITH demand AS (SELECT item_id, sum(quantity) AS quantity, count(*) AS requests, max(priority) AS priority FROM pur_demand GROUP BY item_id),
stock AS (SELECT item_id, sum(quantity) AS quantity FROM inv_stock_levels GROUP BY item_id),
needed AS (
    SELECT i.id AS item_id, COALESCE(d.quantity, 0) AS demand, COALESCE(d.requests, 0) AS requests, COALESCE(i.min_stock, 0) AS min_stock,
           COALESCE(s.quantity, 0) AS stock, COALESCE(o.quantity, 0) AS on_order, COALESCE(d.priority, 0) AS priority
      FROM inv_items i LEFT JOIN demand d ON d.item_id = i.id LEFT JOIN stock s ON s.item_id = i.id LEFT JOIN pur_on_order o ON o.item_id = i.id
     WHERE i.deleted_at IS NULL AND (d.item_id IS NOT NULL OR COALESCE(i.min_stock, 0) > 0))
SELECT item_id, demand, requests, min_stock, stock, on_order, demand + min_stock AS required,
       greatest(demand + min_stock - stock - on_order, 0) AS shortage, priority
  FROM needed WHERE demand + min_stock > stock;
DELETE FROM pur_requests WHERE source = 'min_stock';
ALTER TABLE pur_requests DROP CONSTRAINT pur_requests_source_check,
    ADD CONSTRAINT pur_requests_source_check CHECK (source IN ('manual', 'work_order')),
    DROP COLUMN IF EXISTS approved_by, DROP COLUMN IF EXISTS approved_at;
