DROP VIEW IF EXISTS pur_rfq_outdated;
ALTER TABLE pur_pos DROP COLUMN IF EXISTS ordered_online;
ALTER TABLE pur_rfq_lines DROP COLUMN IF EXISTS needed_quantity;
