-- =====================================================================
-- ARAD ERP - Inventory module schema
-- Requires: core schema (001_core).
-- {{app_role}} is replaced with the application DB role before execution.
-- =====================================================================

-- ---------------------------------------------------------------------
-- Dictionaries (editable in Inventory > Settings)
-- ---------------------------------------------------------------------
CREATE TABLE inv_manufacturers (
    id         bigserial PRIMARY KEY,
    name       text        NOT NULL,
    website    text,
    is_active  boolean     NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    version    integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX inv_manufacturers_name_ci ON inv_manufacturers (lower(name));

CREATE TABLE inv_packages (           -- "Package" (case size): 0402, SOT-23, ...
    id         bigserial PRIMARY KEY,
    name       text        NOT NULL,
    sort       integer     NOT NULL DEFAULT 0,
    is_active  boolean     NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    version    integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX inv_packages_name_ci ON inv_packages (lower(name));

CREATE TABLE inv_mounting_types (     -- TH, SMD, Cable, Other
    id         bigserial PRIMARY KEY,
    name       text        NOT NULL,
    sort       integer     NOT NULL DEFAULT 0,
    is_active  boolean     NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    version    integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX inv_mounting_types_name_ci ON inv_mounting_types (lower(name));

CREATE TABLE inv_packing_types (      -- Reel, Cut Tape, Tube, Tray, ...
    id         bigserial PRIMARY KEY,
    name       text        NOT NULL,
    sort       integer     NOT NULL DEFAULT 0,
    is_active  boolean     NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    version    integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX inv_packing_types_name_ci ON inv_packing_types (lower(name));

CREATE TABLE inv_units (              -- PCS, MM, M, KG
    code      text     PRIMARY KEY CHECK (code ~ '^[A-Z]{1,8}$'),
    name      text     NOT NULL,
    decimals  smallint NOT NULL DEFAULT 0 CHECK (decimals BETWEEN 0 AND 4),
    is_active boolean  NOT NULL DEFAULT true,
    sort      integer  NOT NULL DEFAULT 0
);

CREATE TABLE inv_label_templates (
    id               bigserial PRIMARY KEY,
    name             text        NOT NULL UNIQUE,
    width_mm         numeric(6,2) NOT NULL DEFAULT 100 CHECK (width_mm  > 0),
    height_mm        numeric(6,2) NOT NULL DEFAULT 25  CHECK (height_mm > 0),
    dpi              integer     NOT NULL DEFAULT 203 CHECK (dpi IN (203, 300, 600)),
    printer_language text        NOT NULL DEFAULT 'tspl' CHECK (printer_language IN ('tspl', 'zpl', 'pdf')),
    layout           jsonb       NOT NULL DEFAULT '{}'::jsonb,  -- fields, fonts, positions, emphasis
    is_default       boolean     NOT NULL DEFAULT false,
    created_at       timestamptz NOT NULL DEFAULT now(),
    updated_at       timestamptz NOT NULL DEFAULT now(),
    version          integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX inv_label_templates_one_default ON inv_label_templates (is_default) WHERE is_default;

-- ---------------------------------------------------------------------
-- Structure: Section (level 1) -> Category tree (any depth)
-- ---------------------------------------------------------------------
CREATE TABLE inv_sections (
    id         bigserial PRIMARY KEY,
    uuid       uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    code       text        NOT NULL UNIQUE CHECK (code ~ '^[a-z][a-z0-9_]*$'),
    name       text        NOT NULL,
    icon_svg   text,                    -- sanitized SVG markup
    sort       integer     NOT NULL DEFAULT 0,
    is_active  boolean     NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    deleted_at timestamptz,
    version    integer     NOT NULL DEFAULT 1
);

CREATE TABLE inv_categories (
    id                bigserial PRIMARY KEY,
    uuid              uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    section_id        bigint      NOT NULL REFERENCES inv_sections (id),
    parent_id         bigint      REFERENCES inv_categories (id),
    name              text        NOT NULL,
    path              ltree       NOT NULL,   -- maintained by trigger: ids of ancestors + self
    depth             smallint    NOT NULL,
    sort              integer     NOT NULL DEFAULT 0,
    name_template     text,                   -- e.g. 'Resistor {resistance} {tolerance} {power} {package}'
    label_template_id bigint      REFERENCES inv_label_templates (id),
    is_active         boolean     NOT NULL DEFAULT true,
    created_at        timestamptz NOT NULL DEFAULT now(),
    updated_at        timestamptz NOT NULL DEFAULT now(),
    deleted_at        timestamptz,
    version           integer     NOT NULL DEFAULT 1,
    CHECK (parent_id IS DISTINCT FROM id)
);
CREATE UNIQUE INDEX inv_categories_sibling_name ON inv_categories (section_id, COALESCE(parent_id, 0), lower(name)) WHERE deleted_at IS NULL;
CREATE INDEX inv_categories_path_gist ON inv_categories USING gist (path);
CREATE INDEX inv_categories_parent_idx ON inv_categories (parent_id);

CREATE OR REPLACE FUNCTION inv_category_set_path() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    p inv_categories%ROWTYPE;
BEGIN
    IF NEW.parent_id IS NULL THEN
        NEW.path := text2ltree(NEW.id::text);
    ELSE
        SELECT * INTO p FROM inv_categories WHERE id = NEW.parent_id;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'Parent category % does not exist', NEW.parent_id USING ERRCODE = 'foreign_key_violation';
        END IF;
        IF TG_OP = 'UPDATE' AND p.path <@ OLD.path THEN
            RAISE EXCEPTION 'A category cannot be moved into its own subtree' USING ERRCODE = 'check_violation';
        END IF;
        NEW.section_id := p.section_id;          -- children always live in the parent's section
        NEW.path := p.path || text2ltree(NEW.id::text);
    END IF;
    NEW.depth := nlevel(NEW.path);
    RETURN NEW;
END;
$$;

CREATE TRIGGER inv_categories_path
    BEFORE INSERT OR UPDATE OF parent_id, section_id ON inv_categories
    FOR EACH ROW EXECUTE FUNCTION inv_category_set_path();

-- When a category moves, re-evaluate its direct children (cascades down the tree).
CREATE OR REPLACE FUNCTION inv_category_cascade_path() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.path IS DISTINCT FROM OLD.path OR NEW.section_id IS DISTINCT FROM OLD.section_id THEN
        UPDATE inv_categories SET parent_id = parent_id, section_id = NEW.section_id WHERE parent_id = NEW.id;
        UPDATE inv_items SET category_id = category_id WHERE category_id = NEW.id;
    END IF;
    RETURN NULL;
END;
$$;

-- ---------------------------------------------------------------------
-- Attributes: definitions, options and assignment to sections/categories
-- Assignments are inherited down the tree (section -> category -> subcategory).
-- ---------------------------------------------------------------------
CREATE TABLE inv_attribute_definitions (
    id                bigserial PRIMARY KEY,
    code              text        NOT NULL UNIQUE CHECK (code ~ '^[a-z][a-z0-9_]*$'),
    name              text        NOT NULL,
    data_type         text        NOT NULL CHECK (data_type IN
                          ('text', 'integer', 'decimal', 'quantity', 'boolean', 'tristate', 'option', 'date', 'url')),
    unit              text,                   -- 'Ω', 'F', 'W', 'V', 'A', '%', ...
    show_unit_in_name boolean     NOT NULL DEFAULT true,  -- false for resistance: "10k" instead of "10kΩ"
    description       text        NOT NULL DEFAULT '',
    validation        jsonb       NOT NULL DEFAULT '{}'::jsonb,  -- {"min":0,"max":...,"regex":...}
    is_active         boolean     NOT NULL DEFAULT true,
    created_at        timestamptz NOT NULL DEFAULT now(),
    updated_at        timestamptz NOT NULL DEFAULT now(),
    version           integer     NOT NULL DEFAULT 1,
    CHECK (data_type <> 'quantity' OR unit IS NOT NULL)
);

CREATE TABLE inv_attribute_options (
    id           bigserial PRIMARY KEY,
    attribute_id bigint  NOT NULL REFERENCES inv_attribute_definitions (id) ON DELETE CASCADE,
    value        text    NOT NULL,
    sort         integer NOT NULL DEFAULT 0,
    is_active    boolean NOT NULL DEFAULT true
);
CREATE UNIQUE INDEX inv_attribute_options_value ON inv_attribute_options (attribute_id, lower(value));

CREATE TABLE inv_attribute_assignments (
    id           bigserial PRIMARY KEY,
    section_id   bigint  REFERENCES inv_sections (id)   ON DELETE CASCADE,
    category_id  bigint  REFERENCES inv_categories (id) ON DELETE CASCADE,
    attribute_id bigint  NOT NULL REFERENCES inv_attribute_definitions (id),
    is_required  boolean NOT NULL DEFAULT false,
    show_in_list boolean NOT NULL DEFAULT false,   -- extra column in the item list
    is_filter    boolean NOT NULL DEFAULT false,   -- offered as a search filter
    sort         integer NOT NULL DEFAULT 0,
    CHECK ((section_id IS NULL) <> (category_id IS NULL))
);
CREATE UNIQUE INDEX inv_attr_assign_section  ON inv_attribute_assignments (section_id, attribute_id)  WHERE section_id  IS NOT NULL;
CREATE UNIQUE INDEX inv_attr_assign_category ON inv_attribute_assignments (category_id, attribute_id) WHERE category_id IS NOT NULL;

-- Core (built-in) fields can be switched on/off per section or category,
-- so e.g. "Assets" does not show RoHS / Package / MSL.
CREATE TABLE inv_field_layouts (
    id          bigserial PRIMARY KEY,
    section_id  bigint REFERENCES inv_sections (id)   ON DELETE CASCADE,
    category_id bigint REFERENCES inv_categories (id) ON DELETE CASCADE,
    fields      jsonb  NOT NULL,  -- {"rohs":{"visible":true,"required":false,"sort":10}, ...}
    updated_at  timestamptz NOT NULL DEFAULT now(),
    version     integer     NOT NULL DEFAULT 1,
    CHECK ((section_id IS NULL) <> (category_id IS NULL))
);
CREATE UNIQUE INDEX inv_field_layouts_section  ON inv_field_layouts (section_id)  WHERE section_id  IS NOT NULL;
CREATE UNIQUE INDEX inv_field_layouts_category ON inv_field_layouts (category_id) WHERE category_id IS NOT NULL;

-- ---------------------------------------------------------------------
-- Items
-- ---------------------------------------------------------------------
CREATE SEQUENCE inv_item_code_seq AS bigint MINVALUE 1 START 1;

CREATE TABLE inv_items (
    id                 bigserial PRIMARY KEY,
    uuid               uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    code               text          NOT NULL UNIQUE CHECK (code ~ '^[A-Z]{1,10}-[0-9]{4,12}$'),
    code_number        bigint        NOT NULL UNIQUE,
    section_id         bigint        NOT NULL REFERENCES inv_sections (id),
    category_id        bigint        NOT NULL REFERENCES inv_categories (id),
    name               text          NOT NULL CHECK (length(btrim(name)) > 0),
    name_is_auto       boolean       NOT NULL DEFAULT true,   -- name generated from the category template
    description        text,
    manufacturer_id    bigint        REFERENCES inv_manufacturers (id),
    part_number        text,
    part_number_norm   text GENERATED ALWAYS AS (upper(regexp_replace(part_number, '[^A-Za-z0-9]', '', 'g'))) STORED,
    rohs               text          NOT NULL DEFAULT 'unknown' CHECK (rohs IN ('yes', 'no', 'unknown')),
    package_id         bigint        REFERENCES inv_packages (id),
    mounting_type_id   bigint        REFERENCES inv_mounting_types (id),
    packing_type_id    bigint        REFERENCES inv_packing_types (id),
    image_file_id      bigint        REFERENCES files (id),
    datasheet_file_id  bigint        REFERENCES files (id),
    datasheet_url      text          CHECK (datasheet_url IS NULL OR datasheet_url ~* '^https?://'),
    comment            text,
    status             text          NOT NULL DEFAULT 'active'  CHECK (status IN ('active', 'inactive')),
    lifecycle          text          NOT NULL DEFAULT 'unknown' CHECK (lifecycle IN ('active', 'nrnd', 'eol', 'obsolete', 'unknown')),
    msl                text          CHECK (msl IN ('1', '2', '2a', '3', '4', '5', '5a', '6')),
    is_esd_sensitive   boolean       NOT NULL DEFAULT false,
    unit_code          text          NOT NULL DEFAULT 'PCS' REFERENCES inv_units (code) ON UPDATE CASCADE,
    min_stock          numeric(18,4) NOT NULL DEFAULT 0 CHECK (min_stock >= 0),
    reorder_qty        numeric(18,4) CHECK (reorder_qty > 0),
    lead_time_days     integer       CHECK (lead_time_days >= 0),
    hs_code            text          CHECK (hs_code ~ '^[0-9.]{4,14}$'),
    country_of_origin  char(2)       CHECK (country_of_origin ~ '^[A-Z]{2}$'),
    weight_g           numeric(12,3) CHECK (weight_g >= 0),
    barcode            text,
    is_assembly        boolean       NOT NULL DEFAULT false,  -- "Enable Assembly": has a BOM (Manufacturing)
    is_preferred       boolean       NOT NULL DEFAULT false,  -- preferred among substitutes
    label_template_id  bigint        REFERENCES inv_label_templates (id), -- override of the category template
    created_by         bigint        REFERENCES users (id) ON DELETE SET NULL,
    updated_by         bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at         timestamptz   NOT NULL DEFAULT now(),
    updated_at         timestamptz   NOT NULL DEFAULT now(),
    deleted_at         timestamptz,                           -- archived ("Delete" in the UI)
    version            integer       NOT NULL DEFAULT 1
);
CREATE INDEX inv_items_section_idx      ON inv_items (section_id, code_number) WHERE deleted_at IS NULL;
CREATE INDEX inv_items_category_idx     ON inv_items (category_id) WHERE deleted_at IS NULL;
CREATE INDEX inv_items_manufacturer_idx ON inv_items (manufacturer_id);
CREATE INDEX inv_items_package_idx      ON inv_items (package_id);
CREATE INDEX inv_items_name_idx         ON inv_items (lower(name) text_pattern_ops);
CREATE INDEX inv_items_pn_norm_idx      ON inv_items (part_number_norm);
CREATE UNIQUE INDEX inv_items_barcode_unique ON inv_items (barcode) WHERE barcode IS NOT NULL;

-- Code: generated as PREFIX-00000001 (prefix & digits from settings),
-- or taken from an import (ARAD00003667 and ARAD-00003667 are both accepted).
CREATE OR REPLACE FUNCTION inv_item_assign_code() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    v_prefix text;
    v_digits int;
    v_last   bigint;
BEGIN
    SELECT value #>> '{}' INTO v_prefix FROM settings WHERE module_code = 'inventory' AND key = 'item_code.prefix';
    SELECT (value #>> '{}')::int INTO v_digits FROM settings WHERE module_code = 'inventory' AND key = 'item_code.digits';
    v_prefix := upper(COALESCE(v_prefix, 'ARAD'));
    v_digits := COALESCE(v_digits, 8);

    IF NEW.code IS NULL OR btrim(NEW.code) = '' THEN
        NEW.code_number := nextval('inv_item_code_seq');
        NEW.code := v_prefix || '-' || lpad(NEW.code_number::text, v_digits, '0');
    ELSE
        NEW.code := upper(regexp_replace(btrim(NEW.code), '^([A-Za-z]+)-?([0-9]+)$', '\1-\2'));
        IF NEW.code !~ '^[A-Z]{1,10}-[0-9]{4,12}$' THEN
            RAISE EXCEPTION 'Invalid item code "%"', NEW.code USING ERRCODE = 'check_violation';
        END IF;
        NEW.code_number := substring(NEW.code FROM '[0-9]+$')::bigint;
        -- keep the sequence ahead of imported codes
        SELECT CASE WHEN is_called THEN last_value ELSE 0 END INTO v_last FROM inv_item_code_seq;
        IF NEW.code_number > v_last THEN
            PERFORM setval('inv_item_code_seq', NEW.code_number, true);
        END IF;
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER inv_items_assign_code
    BEFORE INSERT ON inv_items
    FOR EACH ROW EXECUTE FUNCTION inv_item_assign_code();

-- Code is immutable; section always follows the category.
CREATE OR REPLACE FUNCTION inv_item_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'UPDATE' AND (NEW.code IS DISTINCT FROM OLD.code OR NEW.code_number IS DISTINCT FROM OLD.code_number) THEN
        RAISE EXCEPTION 'Item code cannot be changed (%)', OLD.code USING ERRCODE = 'check_violation';
    END IF;
    SELECT section_id INTO NEW.section_id FROM inv_categories WHERE id = NEW.category_id;
    IF NEW.section_id IS NULL THEN
        RAISE EXCEPTION 'Category % does not exist', NEW.category_id USING ERRCODE = 'foreign_key_violation';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER inv_items_guard
    BEFORE INSERT OR UPDATE ON inv_items
    FOR EACH ROW EXECUTE FUNCTION inv_item_guard();

CREATE TRIGGER inv_categories_cascade_path
    AFTER UPDATE OF path, section_id ON inv_categories
    FOR EACH ROW EXECUTE FUNCTION inv_category_cascade_path();

-- Technical attribute values (typed). value_text keeps what the user typed ("10k"),
-- value_num keeps the SI base value (10000) for range filters and sorting.
CREATE TABLE inv_item_attribute_values (
    item_id      bigint        NOT NULL REFERENCES inv_items (id) ON DELETE CASCADE,
    attribute_id bigint        NOT NULL REFERENCES inv_attribute_definitions (id),
    value_text   text,
    value_num    numeric(38,18),
    value_bool   boolean,
    value_date   date,
    option_id    bigint        REFERENCES inv_attribute_options (id),
    updated_at   timestamptz   NOT NULL DEFAULT now(),
    PRIMARY KEY (item_id, attribute_id),
    CHECK (num_nonnulls(value_text, value_num, value_bool, value_date, option_id) > 0)
);
CREATE INDEX inv_iav_num_idx    ON inv_item_attribute_values (attribute_id, value_num)  WHERE value_num IS NOT NULL;
CREATE INDEX inv_iav_option_idx ON inv_item_attribute_values (attribute_id, option_id)  WHERE option_id IS NOT NULL;

-- Substitutes: one row per pair. direction 'both' = A<->B, 'forward' = item can be replaced by substitute.
CREATE TABLE inv_item_substitutes (
    id            bigserial PRIMARY KEY,
    item_id       bigint      NOT NULL REFERENCES inv_items (id) ON DELETE CASCADE,
    substitute_id bigint      NOT NULL REFERENCES inv_items (id) ON DELETE CASCADE,
    direction     text        NOT NULL DEFAULT 'both' CHECK (direction IN ('both', 'forward')),
    note          text,
    created_by    bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at    timestamptz NOT NULL DEFAULT now(),
    CHECK (item_id <> substitute_id)
);
CREATE UNIQUE INDEX inv_item_substitutes_pair ON inv_item_substitutes (LEAST(item_id, substitute_id), GREATEST(item_id, substitute_id));
CREATE INDEX inv_item_substitutes_sub_idx ON inv_item_substitutes (substitute_id);

-- All substitutes of an item, in both directions where allowed.
CREATE VIEW inv_item_substitutes_resolved AS
SELECT id AS link_id, item_id, substitute_id, direction FROM inv_item_substitutes
UNION ALL
SELECT id, substitute_id, item_id, direction FROM inv_item_substitutes WHERE direction = 'both';

CREATE TABLE inv_item_files (
    item_id bigint  NOT NULL REFERENCES inv_items (id) ON DELETE CASCADE,
    file_id bigint  NOT NULL REFERENCES files (id),
    kind    text    NOT NULL CHECK (kind IN ('photo', 'datasheet', 'drawing', 'other')),
    sort    integer NOT NULL DEFAULT 0,
    PRIMARY KEY (item_id, file_id)
);

-- ---------------------------------------------------------------------
-- Suppliers, supplier part numbers, price history
-- ---------------------------------------------------------------------
CREATE TABLE inv_suppliers (
    id            bigserial PRIMARY KEY,
    uuid          uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    name          text        NOT NULL,
    code          text,
    website       text,
    email         text,
    phone         text,
    currency_code char(3)     REFERENCES currencies (code),
    notes         text,
    is_active     boolean     NOT NULL DEFAULT true,
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now(),
    deleted_at    timestamptz,
    version       integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX inv_suppliers_name_ci ON inv_suppliers (lower(name)) WHERE deleted_at IS NULL;

CREATE TABLE inv_item_suppliers (
    id                   bigserial PRIMARY KEY,
    item_id              bigint        NOT NULL REFERENCES inv_items (id) ON DELETE CASCADE,
    supplier_id          bigint        NOT NULL REFERENCES inv_suppliers (id),
    supplier_part_number text,
    product_url          text          CHECK (product_url IS NULL OR product_url ~* '^https?://'),
    is_preferred         boolean       NOT NULL DEFAULT false,   -- several preferred suppliers allowed
    moq                  numeric(18,4) CHECK (moq > 0),
    lead_time_days       integer       CHECK (lead_time_days >= 0),
    created_at           timestamptz   NOT NULL DEFAULT now(),
    updated_at           timestamptz   NOT NULL DEFAULT now(),
    version              integer       NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX inv_item_suppliers_unique ON inv_item_suppliers (item_id, supplier_id, COALESCE(supplier_part_number, ''));
CREATE INDEX inv_item_suppliers_supplier_idx ON inv_item_suppliers (supplier_id);

-- Append-only price history. "Last price" = newest row per item_supplier.
CREATE TABLE inv_supplier_prices (
    id               bigserial PRIMARY KEY,
    item_supplier_id bigint        NOT NULL REFERENCES inv_item_suppliers (id) ON DELETE CASCADE,
    price            numeric(18,6) NOT NULL CHECK (price >= 0),
    currency_code    char(3)       NOT NULL REFERENCES currencies (code),
    quantity_break   numeric(18,4) NOT NULL DEFAULT 1 CHECK (quantity_break > 0),
    price_date       date          NOT NULL DEFAULT current_date,
    source           text          NOT NULL DEFAULT 'manual' CHECK (source IN ('manual', 'purchase_order', 'import', 'quote')),
    source_ref       text,
    created_by       bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at       timestamptz   NOT NULL DEFAULT now()
);
CREATE INDEX inv_supplier_prices_last_idx ON inv_supplier_prices (item_supplier_id, price_date DESC, id DESC);
CREATE TRIGGER inv_supplier_prices_append_only
    BEFORE UPDATE ON inv_supplier_prices
    FOR EACH ROW EXECUTE FUNCTION erp_forbid_change();

CREATE VIEW inv_item_supplier_last_price AS
SELECT DISTINCT ON (sp.item_supplier_id)
       isup.item_id, isup.supplier_id, sp.item_supplier_id,
       sp.price, sp.currency_code, sp.quantity_break, sp.price_date, sp.source
  FROM inv_supplier_prices sp
  JOIN inv_item_suppliers isup ON isup.id = sp.item_supplier_id
 ORDER BY sp.item_supplier_id, sp.price_date DESC, sp.id DESC;

-- ---------------------------------------------------------------------
-- Warehouses, optional storage locations, stock ledger
-- ---------------------------------------------------------------------
CREATE TABLE inv_warehouses (
    id         bigserial PRIMARY KEY,
    code       text        NOT NULL UNIQUE CHECK (code ~ '^[A-Z0-9][A-Z0-9_-]*$'),
    name       text        NOT NULL,
    address    text,
    is_default boolean     NOT NULL DEFAULT false,
    is_active  boolean     NOT NULL DEFAULT true,
    sort       integer     NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    version    integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX inv_warehouses_one_default ON inv_warehouses (is_default) WHERE is_default;

-- Rack / shelf / bin. Optional: stock may be kept per warehouse only.
CREATE TABLE inv_storage_locations (
    id           bigserial PRIMARY KEY,
    warehouse_id bigint      NOT NULL REFERENCES inv_warehouses (id),
    code         text        NOT NULL,           -- e.g. R01-S02-B05
    name         text,
    is_active    boolean     NOT NULL DEFAULT true,
    created_at   timestamptz NOT NULL DEFAULT now(),
    updated_at   timestamptz NOT NULL DEFAULT now(),
    version      integer     NOT NULL DEFAULT 1,
    UNIQUE (warehouse_id, code),
    UNIQUE (id, warehouse_id)
);

-- Current stock. Written ONLY by the movement trigger.
CREATE TABLE inv_stock_levels (
    id           bigserial PRIMARY KEY,
    item_id      bigint        NOT NULL REFERENCES inv_items (id),
    warehouse_id bigint        NOT NULL REFERENCES inv_warehouses (id),
    location_id  bigint,
    quantity     numeric(18,4) NOT NULL DEFAULT 0 CHECK (quantity >= 0),
    updated_at   timestamptz   NOT NULL DEFAULT now(),
    FOREIGN KEY (location_id, warehouse_id) REFERENCES inv_storage_locations (id, warehouse_id),
    UNIQUE NULLS NOT DISTINCT (item_id, warehouse_id, location_id)
);
CREATE INDEX inv_stock_levels_warehouse_idx ON inv_stock_levels (warehouse_id);

-- Stock ledger: every change of quantity is a row here (append-only).
CREATE TABLE inv_stock_movements (
    id             bigserial PRIMARY KEY,
    item_id        bigint        NOT NULL REFERENCES inv_items (id),
    warehouse_id   bigint        NOT NULL REFERENCES inv_warehouses (id),
    location_id    bigint,
    quantity       numeric(18,4) NOT NULL CHECK (quantity <> 0),  -- signed: + in, - out
    movement_type  text          NOT NULL CHECK (movement_type IN
                       ('initial', 'receipt', 'issue', 'adjustment', 'transfer_in', 'transfer_out',
                        'production_in', 'production_out', 'return')),
    transfer_group uuid,                     -- links the two rows of a transfer
    reference_type text,                     -- e.g. 'purchase_order', 'work_order'
    reference_id   bigint,
    note           text,
    user_id        bigint        REFERENCES users (id) ON DELETE SET NULL,
    occurred_at    timestamptz   NOT NULL DEFAULT now(),
    created_at     timestamptz   NOT NULL DEFAULT now(),
    FOREIGN KEY (location_id, warehouse_id) REFERENCES inv_storage_locations (id, warehouse_id),
    CHECK (movement_type NOT IN ('receipt', 'transfer_in', 'production_in', 'return', 'initial') OR quantity > 0),
    CHECK (movement_type NOT IN ('issue', 'transfer_out', 'production_out') OR quantity < 0)
);
CREATE INDEX inv_stock_movements_item_idx ON inv_stock_movements (item_id, occurred_at DESC);
CREATE INDEX inv_stock_movements_ref_idx  ON inv_stock_movements (reference_type, reference_id) WHERE reference_type IS NOT NULL;

CREATE TRIGGER inv_stock_movements_append_only
    BEFORE UPDATE OR DELETE ON inv_stock_movements
    FOR EACH ROW EXECUTE FUNCTION erp_forbid_change();

CREATE OR REPLACE FUNCTION inv_apply_stock_movement() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
BEGIN
    IF NEW.user_id IS NULL THEN
        NEW.user_id := erp_current_user_id();
    END IF;

    -- Atomic update; the row lock serialises concurrent movements of the same item.
    UPDATE inv_stock_levels
       SET quantity = quantity + NEW.quantity, updated_at = now()
     WHERE item_id = NEW.item_id AND warehouse_id = NEW.warehouse_id
       AND location_id IS NOT DISTINCT FROM NEW.location_id;

    IF NOT FOUND THEN
        BEGIN
            INSERT INTO inv_stock_levels (item_id, warehouse_id, location_id, quantity)
            VALUES (NEW.item_id, NEW.warehouse_id, NEW.location_id, NEW.quantity);
        EXCEPTION WHEN unique_violation THEN
            -- another transaction created the row in the meantime
            UPDATE inv_stock_levels
               SET quantity = quantity + NEW.quantity, updated_at = now()
             WHERE item_id = NEW.item_id AND warehouse_id = NEW.warehouse_id
               AND location_id IS NOT DISTINCT FROM NEW.location_id;
        END;
    END IF;

    RETURN NEW;
EXCEPTION WHEN check_violation THEN
    RAISE EXCEPTION 'Not enough stock of item % in warehouse % (movement %)',
        NEW.item_id, NEW.warehouse_id, NEW.quantity USING ERRCODE = 'check_violation';
END;
$$;

CREATE TRIGGER inv_stock_movements_apply
    BEFORE INSERT ON inv_stock_movements
    FOR EACH ROW EXECUTE FUNCTION inv_apply_stock_movement();

CREATE VIEW inv_item_stock AS
SELECT i.id AS item_id,
       COALESCE(SUM(sl.quantity), 0) AS quantity,
       i.min_stock,
       COALESCE(SUM(sl.quantity), 0) < i.min_stock AS below_min
  FROM inv_items i
  LEFT JOIN inv_stock_levels sl ON sl.item_id = i.id
 GROUP BY i.id, i.min_stock;

-- ---------------------------------------------------------------------
-- Search index (separate table, so updating it never bumps item.version)
-- ---------------------------------------------------------------------
CREATE TABLE inv_item_search (
    item_id     bigint      PRIMARY KEY REFERENCES inv_items (id) ON DELETE CASCADE,
    search_text text        NOT NULL,
    updated_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX inv_item_search_trgm ON inv_item_search USING gin (search_text gin_trgm_ops);

-- Normalise text for searching: lower case, no accents.
CREATE OR REPLACE FUNCTION erp_search_normalize(t text) RETURNS text
LANGUAGE sql STABLE AS $$
    SELECT lower(unaccent(COALESCE(t, '')))
$$;

CREATE OR REPLACE FUNCTION inv_refresh_item_search(p_item_id bigint) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    v_text text;
BEGIN
    SELECT concat_ws(' ',
               i.code, replace(i.code, '-', ''), i.name, i.description,
               i.part_number, i.part_number_norm, i.barcode, i.comment,
               m.name, p.name, mt.name, pt.name,
               (SELECT string_agg(concat_ws(' ', v.value_text, o.value), ' ')
                  FROM inv_item_attribute_values v
                  LEFT JOIN inv_attribute_options o ON o.id = v.option_id
                 WHERE v.item_id = i.id),
               (SELECT string_agg(concat_ws(' ', s.name, isup.supplier_part_number,
                                    upper(regexp_replace(isup.supplier_part_number, '[^A-Za-z0-9]', '', 'g'))), ' ')
                  FROM inv_item_suppliers isup
                  JOIN inv_suppliers s ON s.id = isup.supplier_id
                 WHERE isup.item_id = i.id))
      INTO v_text
      FROM inv_items i
      LEFT JOIN inv_manufacturers  m  ON m.id  = i.manufacturer_id
      LEFT JOIN inv_packages       p  ON p.id  = i.package_id
      LEFT JOIN inv_mounting_types mt ON mt.id = i.mounting_type_id
      LEFT JOIN inv_packing_types  pt ON pt.id = i.packing_type_id
     WHERE i.id = p_item_id;

    IF NOT FOUND THEN
        RETURN;
    END IF;

    INSERT INTO inv_item_search (item_id, search_text, updated_at)
    VALUES (p_item_id, erp_search_normalize(v_text), now())
    ON CONFLICT (item_id) DO UPDATE SET search_text = EXCLUDED.search_text, updated_at = now();
END;
$$;

CREATE OR REPLACE FUNCTION inv_search_trigger() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
DECLARE
    v_id bigint;
BEGIN
    IF TG_TABLE_NAME = 'inv_items' THEN
        PERFORM inv_refresh_item_search(NEW.id);
    ELSIF TG_TABLE_NAME IN ('inv_item_attribute_values', 'inv_item_suppliers') THEN
        v_id := COALESCE((to_jsonb(NEW) ->> 'item_id')::bigint, (to_jsonb(OLD) ->> 'item_id')::bigint);
        PERFORM inv_refresh_item_search(v_id);
    ELSIF TG_TABLE_NAME = 'inv_manufacturers' THEN
        PERFORM inv_refresh_item_search(id) FROM inv_items WHERE manufacturer_id = NEW.id;
    ELSIF TG_TABLE_NAME = 'inv_packages' THEN
        PERFORM inv_refresh_item_search(id) FROM inv_items WHERE package_id = NEW.id;
    ELSIF TG_TABLE_NAME = 'inv_suppliers' THEN
        PERFORM inv_refresh_item_search(item_id) FROM inv_item_suppliers WHERE supplier_id = NEW.id;
    END IF;
    RETURN NULL;
END;
$$;

CREATE TRIGGER inv_items_search AFTER INSERT OR UPDATE ON inv_items
    FOR EACH ROW EXECUTE FUNCTION inv_search_trigger();
CREATE TRIGGER inv_iav_search AFTER INSERT OR UPDATE OR DELETE ON inv_item_attribute_values
    FOR EACH ROW EXECUTE FUNCTION inv_search_trigger();
CREATE TRIGGER inv_item_suppliers_search AFTER INSERT OR UPDATE OR DELETE ON inv_item_suppliers
    FOR EACH ROW EXECUTE FUNCTION inv_search_trigger();
CREATE TRIGGER inv_manufacturers_search AFTER UPDATE OF name ON inv_manufacturers
    FOR EACH ROW EXECUTE FUNCTION inv_search_trigger();
CREATE TRIGGER inv_packages_search AFTER UPDATE OF name ON inv_packages
    FOR EACH ROW EXECUTE FUNCTION inv_search_trigger();
CREATE TRIGGER inv_suppliers_search AFTER UPDATE OF name ON inv_suppliers
    FOR EACH ROW EXECUTE FUNCTION inv_search_trigger();

-- ---------------------------------------------------------------------
-- Version + audit triggers
-- ---------------------------------------------------------------------
DO $$
DECLARE
    t text;
BEGIN
    FOREACH t IN ARRAY ARRAY[
        'inv_manufacturers', 'inv_packages', 'inv_mounting_types', 'inv_packing_types',
        'inv_label_templates', 'inv_sections', 'inv_categories', 'inv_attribute_definitions',
        'inv_field_layouts', 'inv_items', 'inv_suppliers', 'inv_item_suppliers',
        'inv_warehouses', 'inv_storage_locations']
    LOOP
        EXECUTE format('CREATE TRIGGER %I BEFORE UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION erp_bump_version()',
                       t || '_version', t);
    END LOOP;

    FOREACH t IN ARRAY ARRAY[
        'inv_manufacturers', 'inv_packages', 'inv_mounting_types', 'inv_packing_types', 'inv_units',
        'inv_label_templates', 'inv_sections', 'inv_categories', 'inv_attribute_definitions',
        'inv_attribute_options', 'inv_attribute_assignments', 'inv_field_layouts',
        'inv_items', 'inv_item_attribute_values', 'inv_item_substitutes', 'inv_item_files',
        'inv_suppliers', 'inv_item_suppliers', 'inv_supplier_prices',
        'inv_warehouses', 'inv_storage_locations']
    LOOP
        EXECUTE format('CREATE TRIGGER %I AFTER INSERT OR UPDATE OR DELETE ON %I FOR EACH ROW EXECUTE FUNCTION erp_audit()',
                       t || '_audit', t);
    END LOOP;
END;
$$;

-- ---------------------------------------------------------------------
-- Privileges for the application role
-- ---------------------------------------------------------------------
REVOKE INSERT, UPDATE, DELETE ON inv_stock_levels, inv_item_search FROM {{app_role}};
REVOKE UPDATE, DELETE ON inv_stock_movements FROM {{app_role}};
REVOKE UPDATE ON inv_supplier_prices FROM {{app_role}};
REVOKE TRUNCATE ON ALL TABLES IN SCHEMA public FROM {{app_role}};
REVOKE EXECUTE ON FUNCTION inv_refresh_item_search(bigint) FROM PUBLIC;
GRANT  EXECUTE ON FUNCTION inv_refresh_item_search(bigint) TO {{app_role}};
