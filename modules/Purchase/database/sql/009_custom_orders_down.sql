DELETE FROM pur_return_lines WHERE item_id IS NULL;
DELETE FROM pur_receipt_lines WHERE item_id IS NULL;
DELETE FROM pur_invoice_lines WHERE po_line_id IN (SELECT id FROM pur_po_lines WHERE item_id IS NULL);
DELETE FROM pur_po_lines WHERE item_id IS NULL;
DELETE FROM pur_rfq_lines WHERE item_id IS NULL;
DELETE FROM pur_requests WHERE item_id IS NULL;
UPDATE pur_pos SET rfq_id = NULL WHERE rfq_id IN (SELECT id FROM pur_rfqs WHERE supplier_id IS NULL);
DELETE FROM pur_rfqs WHERE supplier_id IS NULL;

ALTER TABLE pur_return_lines DROP CONSTRAINT pur_return_lines_what_check, DROP COLUMN description, DROP COLUMN unit, ALTER COLUMN item_id SET NOT NULL;
ALTER TABLE pur_receipt_lines DROP CONSTRAINT pur_receipt_lines_what_check, DROP COLUMN description, DROP COLUMN unit, ALTER COLUMN item_id SET NOT NULL;
ALTER TABLE pur_po_lines DROP CONSTRAINT pur_po_lines_what_check, DROP COLUMN description, DROP COLUMN unit, ALTER COLUMN item_id SET NOT NULL;
ALTER TABLE pur_rfq_lines DROP CONSTRAINT pur_rfq_lines_what_check, DROP COLUMN description, DROP COLUMN unit, ALTER COLUMN item_id SET NOT NULL;
ALTER TABLE pur_pos DROP COLUMN custom_kind;
ALTER TABLE pur_rfqs DROP CONSTRAINT pur_rfqs_vendor_check, DROP COLUMN custom_kind, ALTER COLUMN supplier_id SET NOT NULL;
ALTER TABLE pur_requests DROP CONSTRAINT pur_requests_custom_check, DROP COLUMN rfq_id, DROP COLUMN custom_kind, ALTER COLUMN item_id SET NOT NULL;
