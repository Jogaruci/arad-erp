-- The Production Deficit contains only demand someone decided to buy:
--   * work orders after "Order parts",
--   * purchase requests after "Add to Production Deficit" (Purchase),
--   * minimum stock items after "Add to Production Deficit" (a request with source 'min_stock').
ALTER TABLE pur_requests
    ADD COLUMN approved_at timestamptz,
    ADD COLUMN approved_by bigint REFERENCES users (id) ON DELETE SET NULL,
    DROP CONSTRAINT pur_requests_source_check,
    ADD CONSTRAINT pur_requests_source_check CHECK (source IN ('manual', 'work_order', 'min_stock'));

-- requests already entered stay in the deficit
UPDATE pur_requests SET approved_at = created_at WHERE status = 'open';

CREATE OR REPLACE VIEW pur_demand AS
SELECT r.item_id,
       CASE WHEN r.source = 'min_stock' THEN 'min_stock' ELSE 'request' END AS kind,
       r.uuid, r.number, NULL::text AS product, r.quantity,
       r.needed_by, 0::smallint AS priority, r.note, r.requested_by AS user_id
  FROM pur_requests r
 WHERE r.status = 'open' AND r.approved_at IS NOT NULL
UNION ALL
SELECT l.item_id, 'work_order', w.uuid, w.number, COALESCE(pi.part_number, pi.name),
       l.quantity_per * (w.quantity - w.started_quantity),
       w.due_date, w.priority, NULL, w.created_by
  FROM prd_wo_lines l
  JOIN prd_work_orders w ON w.id = l.wo_id
  JOIN inv_items pi ON pi.id = w.item_id
 WHERE w.status IN ('parts_ordered', 'in_production')
   AND NOT l.is_skipped
   AND w.quantity > w.started_quantity;

-- the minimum stock is no longer added automatically: it comes in as a 'min_stock' request
CREATE OR REPLACE VIEW pur_deficit AS
WITH demand AS (
    SELECT item_id, sum(quantity) AS quantity, count(*) AS requests, max(priority) AS priority
      FROM pur_demand GROUP BY item_id
), stock AS (
    SELECT item_id, sum(quantity) AS quantity FROM inv_stock_levels GROUP BY item_id
), needed AS (
    SELECT i.id AS item_id,
           d.quantity                AS demand,
           d.requests                AS requests,
           COALESCE(i.min_stock, 0)  AS min_stock,
           COALESCE(s.quantity, 0)   AS stock,
           COALESCE(o.quantity, 0)   AS on_order,
           COALESCE(d.priority, 0)   AS priority
      FROM demand d
      JOIN inv_items i         ON i.id = d.item_id AND i.deleted_at IS NULL
      LEFT JOIN stock s        ON s.item_id = i.id
      LEFT JOIN pur_on_order o ON o.item_id = i.id
)
SELECT item_id, demand, requests, min_stock, stock, on_order,
       demand                                         AS required,
       greatest(demand - stock - on_order, 0)         AS shortage,
       priority
  FROM needed
 WHERE demand > stock;

-- minimum stock list: items below their minimum (stock + on order)
CREATE VIEW pur_min_stock AS
SELECT i.id AS item_id, i.min_stock,
       COALESCE(s.quantity, 0) AS stock,
       COALESCE(o.quantity, 0) AS on_order,
       greatest(i.min_stock - COALESCE(s.quantity, 0) - COALESCE(o.quantity, 0), 0) AS suggested,
       (SELECT r.uuid FROM pur_requests r WHERE r.item_id = i.id AND r.source = 'min_stock' AND r.status = 'open' LIMIT 1) AS request_uuid
  FROM inv_items i
  LEFT JOIN (SELECT item_id, sum(quantity) AS quantity FROM inv_stock_levels GROUP BY item_id) s ON s.item_id = i.id
  LEFT JOIN pur_on_order o ON o.item_id = i.id
 WHERE i.deleted_at IS NULL AND i.status = 'active' AND i.min_stock > 0
   AND COALESCE(s.quantity, 0) < i.min_stock;
