-- RE-RFQ: the shortage when the item was put into the RFQ. When the shortage grows later
-- (e.g. a new work order) the RFQ line is out of date: shown red, "RE-RFQ".
ALTER TABLE pur_rfq_lines ADD COLUMN needed_quantity numeric(18,4);
UPDATE pur_rfq_lines SET needed_quantity = quantity;

-- PO ordered in the vendor's web shop (cart imported into the RFQ): not sent to the vendor.
ALTER TABLE pur_pos ADD COLUMN ordered_online boolean NOT NULL DEFAULT false;

-- open RFQ lines whose quantity no longer covers the shortage
CREATE VIEW pur_rfq_outdated AS
SELECT rl.id AS rfq_line_id, rl.rfq_id, rl.item_id, rl.quantity, rl.needed_quantity, d.shortage
  FROM pur_rfq_lines rl
  JOIN pur_rfqs r     ON r.id = rl.rfq_id AND r.status IN ('draft', 'sent', 'quoted')
  JOIN pur_deficit d  ON d.item_id = rl.item_id
 WHERE d.shortage > COALESCE(rl.needed_quantity, rl.quantity) + 0.00005;
