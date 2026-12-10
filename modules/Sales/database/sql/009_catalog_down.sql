DROP VIEW IF EXISTS sal_catalog;
DROP VIEW IF EXISTS sal_catalog_categories;
ALTER TABLE inv_items DROP COLUMN IF EXISTS in_catalog;
ALTER TABLE inv_categories DROP COLUMN IF EXISTS catalog_allowed;
