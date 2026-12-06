DROP TABLE IF EXISTS pur_po_events;
DROP INDEX IF EXISTS pur_po_lines_po_idx;
ALTER TABLE pur_pos DROP COLUMN IF EXISTS submitted_by, DROP COLUMN IF EXISTS submitted_at, DROP COLUMN IF EXISTS sent_at, DROP COLUMN IF EXISTS cancel_reason;
