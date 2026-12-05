DROP VIEW IF EXISTS pur_deficit;
DROP VIEW IF EXISTS pur_on_order;
DROP TABLE IF EXISTS pur_po_lines, pur_pos, pur_rfq_lines, pur_rfqs, pur_requests, pur_vendor_contacts;
DROP FUNCTION IF EXISTS pur_assign_number();
ALTER TABLE inv_suppliers
    DROP COLUMN IF EXISTS country, DROP COLUMN IF EXISTS address, DROP COLUMN IF EXISTS city, DROP COLUMN IF EXISTS state,
    DROP COLUMN IF EXISTS postal_code, DROP COLUMN IF EXISTS tax_id, DROP COLUMN IF EXISTS payment_terms,
    DROP COLUMN IF EXISTS shipping_mode, DROP COLUMN IF EXISTS freight_by, DROP COLUMN IF EXISTS lead_time_days;
