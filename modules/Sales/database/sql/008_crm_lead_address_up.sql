-- Full address and PIN code on leads (e.g. from HYPX); goes to the customer made from the lead.
ALTER TABLE crm_leads ADD COLUMN address text, ADD COLUMN postal_code text;
