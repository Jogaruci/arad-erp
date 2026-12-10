-- Parts reserved by work orders: from "Order parts" until the parts are taken from stock (start of production)
-- or the work order goes back to draft / is cancelled. Quantity = per product × products not started yet.
CREATE VIEW prd_reservations AS
SELECT l.item_id, w.id AS wo_id, l.id AS line_id,
       l.quantity_per * (w.quantity - w.started_quantity) AS quantity
  FROM prd_wo_lines l
  JOIN prd_work_orders w ON w.id = l.wo_id
 WHERE w.status IN ('parts_ordered', 'in_production')
   AND NOT l.is_skipped
   AND w.quantity > w.started_quantity;
