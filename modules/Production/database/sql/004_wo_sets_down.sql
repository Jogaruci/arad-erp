DROP VIEW pur_deficit;
CREATE VIEW pur_deficit AS
WITH demand AS (
    SELECT item_id, sum(quantity) AS quantity, count(*) AS requests, max(priority) AS priority
      FROM pur_demand GROUP BY item_id
), stock AS (
    SELECT item_id, sum(quantity) AS quantity FROM inv_stock_levels GROUP BY item_id
), needed AS (
    SELECT i.id AS item_id, d.quantity AS demand, d.requests AS requests, COALESCE(i.min_stock, 0) AS min_stock,
           COALESCE(s.quantity, 0) AS stock, COALESCE(o.quantity, 0) AS on_order, COALESCE(d.priority, 0) AS priority
      FROM demand d
      JOIN inv_items i         ON i.id = d.item_id AND i.deleted_at IS NULL
      LEFT JOIN stock s        ON s.item_id = i.id
      LEFT JOIN pur_on_order o ON o.item_id = i.id
)
SELECT item_id, demand, requests, min_stock, stock, on_order, demand AS required,
       greatest(demand - stock - on_order, 0) AS shortage, priority
  FROM needed
 WHERE demand > stock;
DROP VIEW IF EXISTS prd_in_production;
ALTER TABLE prd_work_orders DROP COLUMN IF EXISTS parent_wo_id, DROP COLUMN IF EXISTS set_id;
