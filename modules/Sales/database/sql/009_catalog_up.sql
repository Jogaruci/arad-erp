-- Products Catalog: products selected for sale. Sales can offer only these.
-- A category (and all its subcategories) must allow the catalog; the product must be added to it.
ALTER TABLE inv_categories ADD COLUMN catalog_allowed boolean NOT NULL DEFAULT false;
ALTER TABLE inv_items ADD COLUMN in_catalog boolean NOT NULL DEFAULT false;
CREATE INDEX inv_items_in_catalog ON inv_items (category_id) WHERE in_catalog;

-- categories where products may be in the catalog (allowed on the category itself or on a parent)
CREATE VIEW sal_catalog_categories AS
SELECT c.id AS category_id, (a.id = c.id) AS own
  FROM inv_categories c
  JOIN LATERAL (SELECT p.id FROM inv_categories p
                 WHERE p.catalog_allowed AND p.deleted_at IS NULL AND p.path @> c.path
                 ORDER BY p.depth DESC LIMIT 1) a ON true
 WHERE c.deleted_at IS NULL;

-- products in the catalog now
CREATE VIEW sal_catalog AS
SELECT i.id AS item_id
  FROM inv_items i
  JOIN sal_catalog_categories cc ON cc.category_id = i.category_id
 WHERE i.in_catalog AND i.deleted_at IS NULL;
