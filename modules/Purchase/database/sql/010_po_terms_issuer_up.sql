-- "Issued by" (name, phone & e-mail of the person issuing it), printed under ATTN on RFQs and POs;
-- terms and conditions of a PO (templates in Purchase settings); HSN code of custom PO lines.
ALTER TABLE pur_rfqs ADD COLUMN issued_by text;
ALTER TABLE pur_pos ADD COLUMN issued_by text, ADD COLUMN conditions text;
ALTER TABLE pur_po_lines ADD COLUMN hsn_code text;

-- existing documents: the person who prepared / created them (name · phone · e-mail)
UPDATE pur_pos p SET issued_by = (
    SELECT concat_ws(' · ', NULLIF(trim(u.name), ''), NULLIF(trim(e.phone), ''), COALESCE(NULLIF(trim(e.email), ''), u.email))
    FROM users u LEFT JOIN hr_employees e ON e.user_id = u.id WHERE u.id = p.prepared_by LIMIT 1)
WHERE p.issued_by IS NULL;
UPDATE pur_rfqs r SET issued_by = (
    SELECT concat_ws(' · ', NULLIF(trim(u.name), ''), NULLIF(trim(e.phone), ''), COALESCE(NULLIF(trim(e.email), ''), u.email))
    FROM users u LEFT JOIN hr_employees e ON e.user_id = u.id WHERE u.id = r.created_by LIMIT 1)
WHERE r.issued_by IS NULL;
