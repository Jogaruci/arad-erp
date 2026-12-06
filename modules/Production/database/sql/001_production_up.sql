-- =====================================================================
-- Production: bills of material (BOM) with revisions, work orders (WO).
-- =====================================================================

-- One BOM per assembly product; its revisions hold the lines.
CREATE TABLE prd_boms (
    id           bigserial PRIMARY KEY,
    uuid         uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    item_id      bigint      NOT NULL UNIQUE REFERENCES inv_items (id),
    is_eol       boolean     NOT NULL DEFAULT false,      -- end of life: hidden unless "Show EOL"
    instructions text,                                    -- shared by every WO of this product
    created_by   bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at   timestamptz NOT NULL DEFAULT now(),
    updated_at   timestamptz NOT NULL DEFAULT now(),
    version      integer     NOT NULL DEFAULT 1
);

CREATE TABLE prd_bom_revisions (
    id          bigserial PRIMARY KEY,
    bom_id      bigint      NOT NULL REFERENCES prd_boms (id) ON DELETE CASCADE,
    revision    text        NOT NULL CHECK (revision ~ '^[A-Za-z0-9._-]{1,20}$'),
    is_current  boolean     NOT NULL DEFAULT true,
    note        text,
    created_by  bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    version     integer     NOT NULL DEFAULT 1,
    UNIQUE (bom_id, revision)
);
CREATE UNIQUE INDEX prd_bom_revisions_one_current ON prd_bom_revisions (bom_id) WHERE is_current;

CREATE TABLE prd_bom_lines (
    id          bigserial PRIMARY KEY,
    revision_id bigint        NOT NULL REFERENCES prd_bom_revisions (id) ON DELETE CASCADE,
    item_id     bigint        NOT NULL REFERENCES inv_items (id),
    designators text,                                     -- "R1, R2, R5-R8" (information only)
    quantity    numeric(18,4) NOT NULL CHECK (quantity > 0),   -- per one product
    is_optional boolean       NOT NULL DEFAULT false,     -- may be skipped in a WO
    note        text,
    sort        integer       NOT NULL DEFAULT 0,
    created_at  timestamptz   NOT NULL DEFAULT now(),
    updated_at  timestamptz   NOT NULL DEFAULT now()
);
CREATE INDEX prd_bom_lines_revision_idx ON prd_bom_lines (revision_id, sort);
CREATE INDEX prd_bom_lines_item_idx ON prd_bom_lines (item_id);

-- the BOM product must be an assembly and cannot contain itself
CREATE OR REPLACE FUNCTION prd_check_bom_line() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.item_id = (SELECT b.item_id FROM prd_bom_revisions r JOIN prd_boms b ON b.id = r.bom_id WHERE r.id = NEW.revision_id) THEN
        RAISE EXCEPTION 'A product cannot be a part of its own BOM' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER prd_bom_lines_check BEFORE INSERT OR UPDATE ON prd_bom_lines FOR EACH ROW EXECUTE FUNCTION prd_check_bom_line();

CREATE TABLE prd_bom_files (
    bom_id  bigint  NOT NULL REFERENCES prd_boms (id) ON DELETE CASCADE,
    file_id bigint  NOT NULL REFERENCES files (id),
    sort    integer NOT NULL DEFAULT 0,
    PRIMARY KEY (bom_id, file_id)
);

-- ---------------------------------------------------------------------
-- Production stages (settings): KITTING, PROGRAMMING, TESTING, ...
-- ---------------------------------------------------------------------
CREATE TABLE prd_stages (
    id         bigserial PRIMARY KEY,
    name       text        NOT NULL,
    sort       integer     NOT NULL DEFAULT 0,
    is_active  boolean     NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    version    integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX prd_stages_name_uq ON prd_stages (lower(name));
INSERT INTO prd_stages (name, sort) VALUES ('Kitting', 10), ('Sent to production', 20), ('Programming', 30), ('Testing', 40), ('Packing', 50);

-- ---------------------------------------------------------------------
-- Work orders
-- ---------------------------------------------------------------------
CREATE TABLE prd_work_orders (
    id                 bigserial PRIMARY KEY,
    uuid               uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number             text          NOT NULL UNIQUE,
    item_id            bigint        NOT NULL REFERENCES inv_items (id),
    bom_revision_id    bigint        NOT NULL REFERENCES prd_bom_revisions (id),
    quantity           numeric(18,4) NOT NULL CHECK (quantity > 0),
    started_quantity   numeric(18,4) NOT NULL DEFAULT 0 CHECK (started_quantity >= 0),   -- parts taken from stock for
    completed_quantity numeric(18,4) NOT NULL DEFAULT 0 CHECK (completed_quantity >= 0), -- products put into stock
    due_date           date,
    priority           smallint      NOT NULL DEFAULT 0 CHECK (priority IN (0, 1, 2)),   -- normal, urgent, super urgent
    status             text          NOT NULL DEFAULT 'draft'
                       CHECK (status IN ('draft', 'parts_ordered', 'in_production', 'done', 'cancelled')),
    stage_id           bigint        REFERENCES prd_stages (id),
    warehouse_id       bigint        NOT NULL REFERENCES inv_warehouses (id),
    instructions       text,                                    -- for this WO only
    source             text          NOT NULL DEFAULT 'manual' CHECK (source IN ('manual', 'sales_order')),
    source_ref         text,
    parts_ordered_at   timestamptz,
    started_at         timestamptz,
    closed_at          timestamptz,
    created_by         bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at         timestamptz   NOT NULL DEFAULT now(),
    updated_at         timestamptz   NOT NULL DEFAULT now(),
    version            integer       NOT NULL DEFAULT 1,
    CHECK (started_quantity <= quantity),
    CHECK (completed_quantity <= started_quantity)
);
CREATE INDEX prd_work_orders_status_idx ON prd_work_orders (status);
CREATE INDEX prd_work_orders_item_idx ON prd_work_orders (item_id);

-- lines: a copy of the BOM, kept in step with it until production starts
CREATE TABLE prd_wo_lines (
    id                bigserial PRIMARY KEY,
    wo_id             bigint        NOT NULL REFERENCES prd_work_orders (id) ON DELETE CASCADE,
    bom_line_id       bigint        REFERENCES prd_bom_lines (id) ON DELETE SET NULL,
    bom_item_id       bigint        NOT NULL REFERENCES inv_items (id),   -- the part in the BOM
    item_id           bigint        NOT NULL REFERENCES inv_items (id),   -- the part used (BOM part or a substitute)
    designators       text,
    quantity_per      numeric(18,4) NOT NULL CHECK (quantity_per > 0),
    is_optional       boolean       NOT NULL DEFAULT false,
    is_skipped        boolean       NOT NULL DEFAULT false,
    consumed_quantity numeric(18,4) NOT NULL DEFAULT 0,                   -- taken from stock
    returned_quantity numeric(18,4) NOT NULL DEFAULT 0,                   -- given back to stock
    sort              integer       NOT NULL DEFAULT 0,
    created_at        timestamptz   NOT NULL DEFAULT now(),
    updated_at        timestamptz   NOT NULL DEFAULT now(),
    CHECK (NOT is_skipped OR is_optional)
);
CREATE INDEX prd_wo_lines_wo_idx ON prd_wo_lines (wo_id, sort);
CREATE INDEX prd_wo_lines_item_idx ON prd_wo_lines (item_id);

CREATE TABLE prd_wo_files (
    wo_id   bigint  NOT NULL REFERENCES prd_work_orders (id) ON DELETE CASCADE,
    file_id bigint  NOT NULL REFERENCES files (id),
    sort    integer NOT NULL DEFAULT 0,
    PRIMARY KEY (wo_id, file_id)
);

-- history: who did what and when (append-only)
CREATE TABLE prd_wo_events (
    id         bigserial PRIMARY KEY,
    wo_id      bigint        NOT NULL REFERENCES prd_work_orders (id) ON DELETE CASCADE,
    event      text          NOT NULL CHECK (event IN ('created', 'edited', 'parts_ordered', 'started', 'stage', 'completed_partial',
                                                       'completed', 'cancelled', 'reopened')),
    quantity   numeric(18,4),
    stage_id   bigint        REFERENCES prd_stages (id),
    note       text,
    user_id    bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at timestamptz   NOT NULL DEFAULT now()
);
CREATE INDEX prd_wo_events_wo_idx ON prd_wo_events (wo_id, id);
CREATE TRIGGER prd_wo_events_append_only BEFORE UPDATE ON prd_wo_events FOR EACH ROW EXECUTE FUNCTION erp_forbid_change();

CREATE TRIGGER prd_work_orders_number BEFORE INSERT ON prd_work_orders FOR EACH ROW EXECUTE FUNCTION pur_assign_number('WO');

CREATE TRIGGER prd_boms_version          BEFORE UPDATE ON prd_boms          FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER prd_bom_revisions_version BEFORE UPDATE ON prd_bom_revisions FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER prd_stages_version        BEFORE UPDATE ON prd_stages        FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER prd_work_orders_version   BEFORE UPDATE ON prd_work_orders   FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER prd_boms_audit          AFTER INSERT OR UPDATE OR DELETE ON prd_boms          FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER prd_bom_revisions_audit AFTER INSERT OR UPDATE OR DELETE ON prd_bom_revisions FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER prd_bom_lines_audit     AFTER INSERT OR UPDATE OR DELETE ON prd_bom_lines     FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER prd_stages_audit        AFTER INSERT OR UPDATE OR DELETE ON prd_stages        FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER prd_work_orders_audit   AFTER INSERT OR UPDATE OR DELETE ON prd_work_orders   FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER prd_wo_lines_audit      AFTER INSERT OR UPDATE OR DELETE ON prd_wo_lines      FOR EACH ROW EXECUTE FUNCTION erp_audit();

-- ---------------------------------------------------------------------
-- Demand for Purchase: open requests + work orders with "Order parts"
-- (parts still to be taken from stock), with priority for sorting.
-- ---------------------------------------------------------------------
CREATE OR REPLACE VIEW pur_demand AS
SELECT r.item_id, 'request'::text AS kind, r.uuid, r.number, NULL::text AS product, r.quantity,
       r.needed_by, 0::smallint AS priority, r.note, r.requested_by AS user_id
  FROM pur_requests r
 WHERE r.status = 'open'
UNION ALL
SELECT l.item_id, 'work_order', w.uuid, w.number, COALESCE(pi.part_number, pi.name),
       l.quantity_per * (w.quantity - w.started_quantity),
       w.due_date, w.priority, NULL, w.created_by
  FROM prd_wo_lines l
  JOIN prd_work_orders w ON w.id = l.wo_id
  JOIN inv_items pi ON pi.id = w.item_id
 WHERE w.status IN ('parts_ordered', 'in_production')
   AND NOT l.is_skipped
   AND w.quantity > w.started_quantity;

DROP VIEW pur_deficit;
CREATE VIEW pur_deficit AS
WITH demand AS (
    SELECT item_id, sum(quantity) AS quantity, count(*) AS requests, max(priority) AS priority
      FROM pur_demand GROUP BY item_id
), stock AS (
    SELECT item_id, sum(quantity) AS quantity FROM inv_stock_levels GROUP BY item_id
), needed AS (
    SELECT i.id AS item_id,
           COALESCE(d.quantity, 0)   AS demand,
           COALESCE(d.requests, 0)   AS requests,
           COALESCE(i.min_stock, 0)  AS min_stock,
           COALESCE(s.quantity, 0)   AS stock,
           COALESCE(o.quantity, 0)   AS on_order,
           COALESCE(d.priority, 0)   AS priority
      FROM inv_items i
      LEFT JOIN demand d       ON d.item_id = i.id
      LEFT JOIN stock s        ON s.item_id = i.id
      LEFT JOIN pur_on_order o ON o.item_id = i.id
     WHERE i.deleted_at IS NULL
       AND (d.item_id IS NOT NULL OR COALESCE(i.min_stock, 0) > 0)
)
SELECT item_id, demand, requests, min_stock, stock, on_order,
       demand + min_stock                                       AS required,
       greatest(demand + min_stock - stock - on_order, 0)       AS shortage,
       priority
  FROM needed
 WHERE demand + min_stock > stock;
