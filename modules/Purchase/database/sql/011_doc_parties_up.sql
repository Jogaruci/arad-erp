-- Printed RFQ / PO: ATTN of the recipient (vendor) and of "Ship to" (the person issuing it) as name, phone and e-mail;
-- the "Ship to" block itself can be changed (default: delivery address; a service: the company's main address).
ALTER TABLE pur_rfqs
    ADD COLUMN attn_name text, ADD COLUMN attn_phone text, ADD COLUMN attn_email text,
    ADD COLUMN ship_to text,
    ADD COLUMN ship_attn_name text, ADD COLUMN ship_attn_phone text, ADD COLUMN ship_attn_email text;
ALTER TABLE pur_pos
    ADD COLUMN attn_name text, ADD COLUMN attn_phone text, ADD COLUMN attn_email text,
    ADD COLUMN ship_to text,
    ADD COLUMN ship_attn_name text, ADD COLUMN ship_attn_phone text, ADD COLUMN ship_attn_email text;

-- "Issued by" (update 62: "name · phone · e-mail") becomes the ATTN of "Ship to"
UPDATE pur_rfqs SET ship_attn_name = NULLIF(split_part(issued_by, ' · ', 1), ''),
    ship_attn_phone = CASE WHEN issued_by LIKE '%·%·%' THEN NULLIF(split_part(issued_by, ' · ', 2), '') END,
    ship_attn_email = NULLIF(CASE WHEN issued_by LIKE '%·%·%' THEN split_part(issued_by, ' · ', 3) ELSE split_part(issued_by, ' · ', 2) END, '')
WHERE issued_by IS NOT NULL;
UPDATE pur_pos SET ship_attn_name = NULLIF(split_part(issued_by, ' · ', 1), ''),
    ship_attn_phone = CASE WHEN issued_by LIKE '%·%·%' THEN NULLIF(split_part(issued_by, ' · ', 2), '') END,
    ship_attn_email = NULLIF(CASE WHEN issued_by LIKE '%·%·%' THEN split_part(issued_by, ' · ', 3) ELSE split_part(issued_by, ' · ', 2) END, '')
WHERE issued_by IS NOT NULL;
ALTER TABLE pur_rfqs DROP COLUMN issued_by;
ALTER TABLE pur_pos DROP COLUMN issued_by;
