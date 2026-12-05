-- =====================================================================
-- Import from the old system, cost price, stock counts (verification),
-- renumbering of item codes before go-live.
-- =====================================================================

-- Cost price per item (visible only with inventory.price.view).
-- Later updated automatically by Purchasing on every received purchase.
ALTER TABLE inv_items
    ADD COLUMN cost_price      numeric(18,4) CHECK (cost_price >= 0),
    ADD COLUMN cost_currency   char(3) REFERENCES currencies (code),
    ADD COLUMN cost_updated_at timestamptz,
    ADD COLUMN import_batch_id bigint;

-- Manufacturer number in the old system (the export has numbers only; names are filled in later).
ALTER TABLE inv_manufacturers ADD COLUMN legacy_id text;
CREATE UNIQUE INDEX inv_manufacturers_legacy_id ON inv_manufacturers (legacy_id) WHERE legacy_id IS NOT NULL;

-- Import batches (initial import with "replace previous", correction import of quantities).
CREATE TABLE inv_import_batches (
    id          bigserial PRIMARY KEY,
    kind        text        NOT NULL CHECK (kind IN ('initial', 'correction')),
    status      text        NOT NULL DEFAULT 'uploaded' CHECK (status IN ('uploaded', 'running', 'done', 'failed')),
    files       jsonb       NOT NULL DEFAULT '{}'::jsonb,   -- stored paths and original names
    mapping     jsonb       NOT NULL DEFAULT '{}'::jsonb,   -- legacy category -> category id
    options     jsonb       NOT NULL DEFAULT '{}'::jsonb,   -- warehouse, replace, ...
    stats       jsonb       NOT NULL DEFAULT '{}'::jsonb,   -- counts, progress
    report      jsonb       NOT NULL DEFAULT '[]'::jsonb,   -- warnings, unmatched rows
    created_by  bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    finished_at timestamptz,
    version     integer     NOT NULL DEFAULT 1
);
CREATE TRIGGER inv_import_batches_version BEFORE UPDATE ON inv_import_batches FOR EACH ROW EXECUTE FUNCTION erp_bump_version();

-- Stock counts ("Verify quantity"): who counted what, when, and the correction made.
CREATE TABLE inv_stock_counts (
    id           bigserial PRIMARY KEY,
    item_id      bigint        NOT NULL REFERENCES inv_items (id),
    warehouse_id bigint        NOT NULL REFERENCES inv_warehouses (id),
    location_id  bigint,
    system_qty   numeric(18,4) NOT NULL,
    counted_qty  numeric(18,4) NOT NULL CHECK (counted_qty >= 0),
    difference   numeric(18,4) GENERATED ALWAYS AS (counted_qty - system_qty) STORED,
    movement_id  bigint        REFERENCES inv_stock_movements (id),
    note         text,
    user_id      bigint        REFERENCES users (id) ON DELETE SET NULL,
    counted_at   timestamptz   NOT NULL DEFAULT now(),
    FOREIGN KEY (location_id, warehouse_id) REFERENCES inv_storage_locations (id, warehouse_id)
);
CREATE INDEX inv_stock_counts_item_idx ON inv_stock_counts (item_id, counted_at DESC);
CREATE TRIGGER inv_stock_counts_append_only BEFORE UPDATE OR DELETE ON inv_stock_counts
    FOR EACH ROW EXECUTE FUNCTION erp_forbid_change();
CREATE TRIGGER inv_stock_counts_audit AFTER INSERT ON inv_stock_counts
    FOR EACH ROW EXECUTE FUNCTION erp_audit();

-- Item codes: immutable, except during the one-time renumbering before go-live
-- (php artisan erp:inventory-renumber, connected as the owner role, sets erp.allow_code_change = on).
CREATE OR REPLACE FUNCTION inv_item_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'UPDATE'
       AND (NEW.code IS DISTINCT FROM OLD.code OR NEW.code_number IS DISTINCT FROM OLD.code_number)
       AND NOT (COALESCE(current_setting('erp.allow_code_change', true), '') = 'on'
                AND session_user::text <> '{{app_role_name}}') THEN
        RAISE EXCEPTION 'Item code cannot be changed (%)', OLD.code USING ERRCODE = 'check_violation';
    END IF;
    SELECT section_id INTO NEW.section_id FROM inv_categories WHERE id = NEW.category_id;
    IF NEW.section_id IS NULL THEN
        RAISE EXCEPTION 'Category % does not exist', NEW.category_id USING ERRCODE = 'foreign_key_violation';
    END IF;
    RETURN NEW;
END;
$$;

INSERT INTO inv_units (code, name, decimals, sort) VALUES ('SET', 'Sets', 0, 5)
ON CONFLICT (code) DO NOTHING;

REVOKE UPDATE, DELETE ON inv_stock_counts FROM {{app_role}};
