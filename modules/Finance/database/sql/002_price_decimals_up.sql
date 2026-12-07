-- Prices with up to 6 decimals (e.g. 0.000008 per piece). Triggers that name the column are recreated.
DROP TRIGGER IF EXISTS inv_items_cost_status ON inv_items;
DROP TRIGGER IF EXISTS inv_items_price_log ON inv_items;
ALTER TABLE inv_items ALTER COLUMN cost_price TYPE numeric(18,6);
CREATE TRIGGER inv_items_cost_status BEFORE UPDATE OF cost_price, cost_status ON inv_items FOR EACH ROW EXECUTE FUNCTION fin_cost_status();
CREATE TRIGGER inv_items_price_log AFTER INSERT OR UPDATE OF cost_price, cost_currency, cost_status ON inv_items FOR EACH ROW EXECUTE FUNCTION fin_log_price();
ALTER TABLE fin_price_log ALTER COLUMN price TYPE numeric(18,6);
ALTER TABLE sal_list_prices ALTER COLUMN price TYPE numeric(18,6);
ALTER TABLE sal_orders ALTER COLUMN unit_price TYPE numeric(18,6);
