-- Label layout per category: three lines, each a list of tokens
--   {"t":"field","k":"part_number"} | {"t":"attr","k":"<attribute code>"} | {"t":"text","v":"..."}
-- Line 1 small, line 2 big, line 3 small; QR code (part number) on the right
-- when the part number is used in one of the lines.
-- Subcategories use the layout of the nearest category up the tree.
CREATE TABLE inv_category_labels (
    id          bigserial PRIMARY KEY,
    category_id bigint      NOT NULL UNIQUE REFERENCES inv_categories (id) ON DELETE CASCADE,
    lines       jsonb       NOT NULL CHECK (jsonb_typeof(lines) = 'array' AND jsonb_array_length(lines) = 3),
    updated_by  bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    version     integer     NOT NULL DEFAULT 1
);
CREATE TRIGGER inv_category_labels_version BEFORE UPDATE ON inv_category_labels FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER inv_category_labels_audit AFTER INSERT OR UPDATE OR DELETE ON inv_category_labels FOR EACH ROW EXECUTE FUNCTION erp_audit();
