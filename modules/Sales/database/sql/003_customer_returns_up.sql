-- =====================================================================
-- Customer returns (RMA): goods (with serial numbers) come back from a customer.
-- Per line: back to stock, to repair (later to stock), or scrap.
-- =====================================================================
CREATE TABLE sal_returns (
    id           bigserial PRIMARY KEY,
    uuid         uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number       text        NOT NULL UNIQUE,                       -- RMA/26-27/0001
    customer_id  bigint      NOT NULL REFERENCES sal_customers (id),
    delivery_id  bigint      REFERENCES sal_deliveries (id) ON DELETE SET NULL,
    warehouse_id bigint      NOT NULL REFERENCES inv_warehouses (id),
    status       text        NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'open', 'closed', 'cancelled')),
    reason       text,
    customer_ref text,
    notes        text,
    received_at  timestamptz,
    received_by  bigint      REFERENCES users (id) ON DELETE SET NULL,
    closed_at    timestamptz,
    created_by   bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at   timestamptz NOT NULL DEFAULT now(),
    updated_at   timestamptz NOT NULL DEFAULT now(),
    version      integer     NOT NULL DEFAULT 1
);
CREATE INDEX sal_returns_customer_idx ON sal_returns (customer_id, status);

CREATE TABLE sal_return_lines (
    id          bigserial PRIMARY KEY,
    return_id   bigint        NOT NULL REFERENCES sal_returns (id) ON DELETE CASCADE,
    item_id     bigint        NOT NULL REFERENCES inv_items (id),
    serial_id   bigint        REFERENCES prd_serials (id),
    quantity    numeric(18,4) NOT NULL CHECK (quantity > 0),
    disposition text          NOT NULL DEFAULT 'stock' CHECK (disposition IN ('stock', 'repair', 'scrap')),
    repaired_at timestamptz,                                         -- repair finished -> back to stock
    fault       text,
    sort        integer       NOT NULL DEFAULT 0,
    CHECK (serial_id IS NULL OR quantity = 1)
);
CREATE INDEX sal_return_lines_return_idx ON sal_return_lines (return_id, sort);
CREATE INDEX sal_return_lines_serial_idx ON sal_return_lines (serial_id);

CREATE TRIGGER sal_returns_number  BEFORE INSERT ON sal_returns FOR EACH ROW EXECUTE FUNCTION pur_assign_number('RMA');
CREATE TRIGGER sal_returns_version BEFORE UPDATE ON sal_returns FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER sal_returns_audit      AFTER INSERT OR UPDATE OR DELETE ON sal_returns      FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER sal_return_lines_audit AFTER INSERT OR UPDATE OR DELETE ON sal_return_lines FOR EACH ROW EXECUTE FUNCTION erp_audit();
