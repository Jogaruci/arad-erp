ALTER TABLE prd_serials DROP CONSTRAINT IF EXISTS prd_serials_delivery_fk, DROP CONSTRAINT IF EXISTS prd_serials_customer_fk;
DROP TABLE IF EXISTS sal_delivery_serials, sal_delivery_lines, sal_deliveries;
