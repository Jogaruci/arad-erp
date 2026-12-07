-- Linked work orders ("WO set"): a product WO and the WOs of its sub-assemblies (e.g. the board),
-- created together from a sales order or a BOM. parent_wo_id = the WO that uses this one's product,
-- set_id = the top WO of the set (also on the top WO itself). NULL = a single WO.
ALTER TABLE prd_work_orders
    ADD COLUMN parent_wo_id bigint REFERENCES prd_work_orders (id) ON DELETE SET NULL,
    ADD COLUMN set_id       bigint;
CREATE INDEX prd_work_orders_set_idx ON prd_work_orders (set_id) WHERE set_id IS NOT NULL;
CREATE INDEX prd_work_orders_parent_idx ON prd_work_orders (parent_wo_id) WHERE parent_wo_id IS NOT NULL;

-- products being made: open work orders, not yet put into stock
CREATE VIEW prd_in_production AS
SELECT item_id, sum(quantity - completed_quantity) AS quantity
  FROM prd_work_orders
 WHERE status IN ('draft', 'parts_ordered', 'in_production')
 GROUP BY item_id;

-- Deficit: what a work order is producing (e.g. the board for the product WO) is not bought.
-- Added column in_production (at the end); shortage = demand - stock - on order - in production.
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
           COALESCE(d.priority, 0)   AS priority,
           COALESCE(p.quantity, 0)   AS in_production
      FROM demand d
      JOIN inv_items i              ON i.id = d.item_id AND i.deleted_at IS NULL
      LEFT JOIN stock s             ON s.item_id = i.id
      LEFT JOIN pur_on_order o      ON o.item_id = i.id
      LEFT JOIN prd_in_production p ON p.item_id = i.id
)
SELECT item_id, demand, requests, min_stock, stock, on_order,
       demand                                                    AS required,
       greatest(demand - stock - on_order - in_production, 0)   AS shortage,
       priority,
       in_production
  FROM needed
 WHERE demand > stock + in_production;
