-- Default photo per package (footprint) and category, e.g. "0402" in "Resistors".
-- Items without their own photo show the default of their package in their
-- category or the nearest parent category that has one.
CREATE TABLE inv_package_images (
    id          bigserial PRIMARY KEY,
    package_id  bigint      NOT NULL REFERENCES inv_packages (id) ON DELETE CASCADE,
    category_id bigint      NOT NULL REFERENCES inv_categories (id) ON DELETE CASCADE,
    file_id     bigint      NOT NULL REFERENCES files (id),
    created_by  bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    version     integer     NOT NULL DEFAULT 1,
    UNIQUE (package_id, category_id)
);
CREATE TRIGGER inv_package_images_version BEFORE UPDATE ON inv_package_images FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER inv_package_images_audit AFTER INSERT OR UPDATE OR DELETE ON inv_package_images FOR EACH ROW EXECUTE FUNCTION erp_audit();

-- uuid of the default photo for a package in a category (nearest category up the tree)
CREATE OR REPLACE FUNCTION inv_default_image_uuid(p_package_id bigint, p_category_id bigint) RETURNS uuid
LANGUAGE sql STABLE AS $$
    SELECT f.uuid
      FROM inv_package_images pi
      JOIN files f           ON f.id = pi.file_id
      JOIN inv_categories pc ON pc.id = pi.category_id
     WHERE pi.package_id = p_package_id
       AND (SELECT path FROM inv_categories WHERE id = p_category_id) <@ pc.path
     ORDER BY pc.depth DESC
     LIMIT 1
$$;
