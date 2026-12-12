ALTER TABLE pur_rfqs ADD COLUMN issued_by text;
ALTER TABLE pur_pos ADD COLUMN issued_by text;
UPDATE pur_rfqs SET issued_by = NULLIF(concat_ws(' · ', ship_attn_name, ship_attn_phone, ship_attn_email), '');
UPDATE pur_pos SET issued_by = NULLIF(concat_ws(' · ', ship_attn_name, ship_attn_phone, ship_attn_email), '');
ALTER TABLE pur_rfqs DROP COLUMN attn_name, DROP COLUMN attn_phone, DROP COLUMN attn_email, DROP COLUMN ship_to,
    DROP COLUMN ship_attn_name, DROP COLUMN ship_attn_phone, DROP COLUMN ship_attn_email;
ALTER TABLE pur_pos DROP COLUMN attn_name, DROP COLUMN attn_phone, DROP COLUMN attn_email, DROP COLUMN ship_to,
    DROP COLUMN ship_attn_name, DROP COLUMN ship_attn_phone, DROP COLUMN ship_attn_email;
