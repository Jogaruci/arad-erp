-- Categories of products a vendor supplies (e.g. Electronic components → all its subcategories).
-- Used to show "vendors of this category" when choosing vendors for an item (Production deficit).
CREATE TABLE pur_vendor_categories (
    supplier_id bigint      NOT NULL REFERENCES inv_suppliers (id) ON DELETE CASCADE,
    category_id bigint      NOT NULL REFERENCES inv_categories (id) ON DELETE CASCADE,
    created_at  timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (supplier_id, category_id)
);
CREATE INDEX pur_vendor_categories_category_idx ON pur_vendor_categories (category_id);
