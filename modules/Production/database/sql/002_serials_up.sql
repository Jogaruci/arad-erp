-- =====================================================================
-- Serial numbers of finished products (11).
-- Entered on the work order (scanned, typed, range) or sent by Aster Data through the API.
-- Unique in the whole company. Shipped with a delivery note (Sales).
-- =====================================================================
ALTER TABLE inv_items
    ADD COLUMN serial_tracking boolean NOT NULL DEFAULT false,
    ADD COLUMN serial_source   text    NOT NULL DEFAULT 'scan' CHECK (serial_source IN ('scan', 'aster')),
    ADD COLUMN serial_prefix   text,                              -- model part, e.g. AG-221-LT4-IN-
    ADD COLUMN serial_digits   smallint CHECK (serial_digits BETWEEN 1 AND 20);   -- running number, e.g. 10

-- this work order without our serial numbers (e.g. the customer's own numbers)
ALTER TABLE prd_work_orders
    ADD COLUMN serials_skipped boolean NOT NULL DEFAULT false,
    ADD COLUMN serials_note    text;

CREATE TABLE prd_serials (
    id           bigserial PRIMARY KEY,
    uuid         uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    serial       text        NOT NULL CHECK (serial = btrim(serial) AND serial <> ''),
    item_id      bigint      NOT NULL REFERENCES inv_items (id),
    wo_id        bigint      REFERENCES prd_work_orders (id) ON DELETE SET NULL,
    status       text        NOT NULL DEFAULT 'in_stock' CHECK (status IN ('in_stock', 'shipped', 'returned', 'scrapped')),
    source       text        NOT NULL DEFAULT 'scan' CHECK (source IN ('scan', 'manual', 'range', 'aster', 'import')),
    attributes   jsonb       NOT NULL DEFAULT '{}',              -- MAC, IMEI, firmware ... (from Aster Data)
    produced_at  timestamptz NOT NULL DEFAULT now(),
    delivery_id  bigint,                                         -- last delivery note (FK added by Sales)
    customer_id  bigint,                                         -- who has it now (FK added by Sales)
    shipped_at   timestamptz,
    note         text,
    created_by   bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at   timestamptz NOT NULL DEFAULT now(),
    updated_at   timestamptz NOT NULL DEFAULT now(),
    version      integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX prd_serials_serial_uq ON prd_serials (upper(serial));
CREATE INDEX prd_serials_wo_idx ON prd_serials (wo_id);
CREATE INDEX prd_serials_item_idx ON prd_serials (item_id, status);
CREATE TRIGGER prd_serials_version BEFORE UPDATE ON prd_serials FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER prd_serials_audit AFTER INSERT OR UPDATE OR DELETE ON prd_serials FOR EACH ROW EXECUTE FUNCTION erp_audit();
