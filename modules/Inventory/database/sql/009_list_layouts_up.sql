-- Columns of the item list per section or category, separately for the normal view ("list")
-- and the "Edit" view (parameters to fill in, editable in the cell).
-- columns: ["part_number", "category", "a_12", "manufacturer", "image", ...]
--   a_<id> = technical attribute, other keys = item fields (see Modules\Inventory\Support\ListLayouts).
-- No row = inherited: category -> parent category -> ... -> section -> built-in default.
-- Code and Name are always shown and are not stored here.
CREATE TABLE inv_list_layouts (
    id          bigserial PRIMARY KEY,
    section_id  bigint      REFERENCES inv_sections (id) ON DELETE CASCADE,
    category_id bigint      REFERENCES inv_categories (id) ON DELETE CASCADE,
    view        text        NOT NULL CHECK (view IN ('list', 'edit')),
    columns     jsonb       NOT NULL CHECK (jsonb_typeof(columns) = 'array' AND jsonb_array_length(columns) <= 30),
    updated_by  bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    version     integer     NOT NULL DEFAULT 1,
    CHECK ((section_id IS NULL) <> (category_id IS NULL))
);
CREATE UNIQUE INDEX inv_list_layouts_section ON inv_list_layouts (section_id, view) WHERE section_id IS NOT NULL;
CREATE UNIQUE INDEX inv_list_layouts_category ON inv_list_layouts (category_id, view) WHERE category_id IS NOT NULL;
CREATE TRIGGER inv_list_layouts_version BEFORE UPDATE ON inv_list_layouts FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER inv_list_layouts_audit AFTER INSERT OR UPDATE OR DELETE ON inv_list_layouts FOR EACH ROW EXECUTE FUNCTION erp_audit();
