DROP VIEW IF EXISTS pur_deficit;
DROP VIEW IF EXISTS pur_demand;
CREATE VIEW pur_deficit AS
WITH demand AS (
    SELECT item_id, sum(quantity) AS quantity, count(*) AS requests
      FROM pur_requests WHERE status = 'open' GROUP BY item_id
), stock AS (
    SELECT item_id, sum(quantity) AS quantity FROM inv_stock_levels GROUP BY item_id
), needed AS (
    SELECT i.id AS item_id, COALESCE(d.quantity, 0) AS demand, COALESCE(d.requests, 0) AS requests,
           COALESCE(i.min_stock, 0) AS min_stock, COALESCE(s.quantity, 0) AS stock, COALESCE(o.quantity, 0) AS on_order
      FROM inv_items i
      LEFT JOIN demand d ON d.item_id = i.id
      LEFT JOIN stock s ON s.item_id = i.id
      LEFT JOIN pur_on_order o ON o.item_id = i.id
     WHERE i.deleted_at IS NULL AND (d.item_id IS NOT NULL OR COALESCE(i.min_stock, 0) > 0)
)
SELECT item_id, demand, requests, min_stock, stock, on_order, demand + min_stock AS required,
       greatest(demand + min_stock - stock - on_order, 0) AS shortage
  FROM needed WHERE demand + min_stock > stock;
DROP TABLE IF EXISTS prd_wo_events, prd_wo_files, prd_wo_lines, prd_work_orders, prd_stages, prd_bom_files, prd_bom_lines, prd_bom_revisions, prd_boms;
DROP FUNCTION IF EXISTS prd_check_bom_line();
