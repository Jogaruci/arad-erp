ALTER TABLE pur_po_lines DROP COLUMN hsn_code;
ALTER TABLE pur_pos DROP COLUMN conditions, DROP COLUMN issued_by;
ALTER TABLE pur_rfqs DROP COLUMN issued_by;
