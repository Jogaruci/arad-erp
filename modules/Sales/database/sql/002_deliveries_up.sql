-- =====================================================================
-- Delivery notes (11): goods leave the main warehouse to a customer.
-- Serial-tracked products get their serial numbers (scanned, typed, a whole WO batch).
-- =====================================================================
CREATE TABLE sal_deliveries (
    id            bigserial PRIMARY KEY,
    uuid          uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number        text        NOT NULL UNIQUE,                  -- DN/26-27/0001
    customer_id   bigint      NOT NULL REFERENCES sal_customers (id),
    address_id    bigint      REFERENCES sal_customer_addresses (id) ON DELETE SET NULL,
    warehouse_id  bigint      NOT NULL REFERENCES inv_warehouses (id),
    status        text        NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'shipped', 'cancelled')),
    delivery_date date        NOT NULL DEFAULT current_date,
    carrier       text,
    tracking_no   text,
    customer_ref  text,
    notes         text,
    shipped_by    bigint      REFERENCES users (id) ON DELETE SET NULL,
    shipped_at    timestamptz,
    created_by    bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now(),
    version       integer     NOT NULL DEFAULT 1
);
CREATE INDEX sal_deliveries_customer_idx ON sal_deliveries (customer_id, status);

CREATE TABLE sal_delivery_lines (
    id          bigserial PRIMARY KEY,
    delivery_id bigint        NOT NULL REFERENCES sal_deliveries (id) ON DELETE CASCADE,
    order_id    bigint        REFERENCES sal_orders (id) ON DELETE SET NULL,
    item_id     bigint        NOT NULL REFERENCES inv_items (id),
    quantity    numeric(18,4) NOT NULL CHECK (quantity > 0),
    note        text,
    sort        integer       NOT NULL DEFAULT 0
);
CREATE INDEX sal_delivery_lines_delivery_idx ON sal_delivery_lines (delivery_id, sort);
CREATE INDEX sal_delivery_lines_order_idx ON sal_delivery_lines (order_id);

CREATE TABLE sal_delivery_serials (
    line_id   bigint NOT NULL REFERENCES sal_delivery_lines (id) ON DELETE CASCADE,
    serial_id bigint NOT NULL REFERENCES prd_serials (id),
    PRIMARY KEY (line_id, serial_id)
);
CREATE INDEX sal_delivery_serials_serial_idx ON sal_delivery_serials (serial_id);

ALTER TABLE prd_serials
    ADD CONSTRAINT prd_serials_delivery_fk FOREIGN KEY (delivery_id) REFERENCES sal_deliveries (id) ON DELETE SET NULL,
    ADD CONSTRAINT prd_serials_customer_fk FOREIGN KEY (customer_id) REFERENCES sal_customers (id) ON DELETE SET NULL;

CREATE TRIGGER sal_deliveries_number  BEFORE INSERT ON sal_deliveries FOR EACH ROW EXECUTE FUNCTION pur_assign_number('DN');
CREATE TRIGGER sal_deliveries_version BEFORE UPDATE ON sal_deliveries FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER sal_deliveries_audit       AFTER INSERT OR UPDATE OR DELETE ON sal_deliveries       FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER sal_delivery_lines_audit   AFTER INSERT OR UPDATE OR DELETE ON sal_delivery_lines   FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER sal_delivery_serials_audit AFTER INSERT OR UPDATE OR DELETE ON sal_delivery_serials FOR EACH ROW EXECUTE FUNCTION erp_audit();
