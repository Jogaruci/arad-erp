-- =====================================================================
-- Purchase: vendors (= inv_suppliers), purchase requests, deficit,
-- requests for quotation (RFQ) and purchase orders (PO).
-- =====================================================================

-- Vendor details (the supplier table belongs to Inventory: item <-> supplier links)
ALTER TABLE inv_suppliers
    ADD COLUMN country        char(2) NOT NULL DEFAULT 'IN' CHECK (country ~ '^[A-Z]{2}$'),
    ADD COLUMN address        text,
    ADD COLUMN city           text,
    ADD COLUMN state          text,
    ADD COLUMN postal_code    text,
    ADD COLUMN tax_id         text,      -- GSTIN / VAT / Tax ID
    ADD COLUMN payment_terms  text,
    ADD COLUMN shipping_mode  text,      -- FEDEX, DHL, courier, ...
    ADD COLUMN freight_by     text,      -- who pays the freight
    ADD COLUMN lead_time_days integer CHECK (lead_time_days >= 0);

CREATE TABLE pur_vendor_contacts (
    id          bigserial PRIMARY KEY,
    supplier_id bigint      NOT NULL REFERENCES inv_suppliers (id) ON DELETE CASCADE,
    name        text        NOT NULL,
    role        text,
    email       text        CHECK (email IS NULL OR email ~ '^[^@\s]+@[^@\s]+$'),
    phone       text,
    is_primary  boolean     NOT NULL DEFAULT false,
    sort        integer     NOT NULL DEFAULT 0,
    created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX pur_vendor_contacts_supplier_idx ON pur_vendor_contacts (supplier_id);
CREATE TRIGGER pur_vendor_contacts_audit AFTER INSERT OR UPDATE OR DELETE ON pur_vendor_contacts FOR EACH ROW EXECUTE FUNCTION erp_audit();

-- ---------------------------------------------------------------------
-- Purchase requests: what has to be bought (manual now, work orders later)
-- ---------------------------------------------------------------------
CREATE TABLE pur_requests (
    id           bigserial PRIMARY KEY,
    uuid         uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number       text          NOT NULL UNIQUE,
    item_id      bigint        NOT NULL REFERENCES inv_items (id),
    quantity     numeric(18,4) NOT NULL CHECK (quantity > 0),
    needed_by    date,
    source       text          NOT NULL DEFAULT 'manual' CHECK (source IN ('manual', 'work_order')),
    source_ref   text,
    note         text,
    status       text          NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'closed', 'cancelled')),
    requested_by bigint        REFERENCES users (id) ON DELETE SET NULL,
    closed_by    bigint        REFERENCES users (id) ON DELETE SET NULL,
    closed_at    timestamptz,
    created_at   timestamptz   NOT NULL DEFAULT now(),
    updated_at   timestamptz   NOT NULL DEFAULT now(),
    version      integer       NOT NULL DEFAULT 1
);
CREATE INDEX pur_requests_open_idx ON pur_requests (item_id) WHERE status = 'open';

-- ---------------------------------------------------------------------
-- Requests for quotation: one RFQ per vendor
-- ---------------------------------------------------------------------
CREATE TABLE pur_rfqs (
    id            bigserial PRIMARY KEY,
    uuid          uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number        text        NOT NULL UNIQUE,
    supplier_id   bigint      NOT NULL REFERENCES inv_suppliers (id),
    status        text        NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'sent', 'quoted', 'converted', 'cancelled')),
    currency_code char(3)     NOT NULL REFERENCES currencies (code),
    notes         text,
    sent_at       timestamptz,
    created_by    bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now(),
    version       integer     NOT NULL DEFAULT 1
);
CREATE INDEX pur_rfqs_supplier_idx ON pur_rfqs (supplier_id, status);

CREATE TABLE pur_rfq_lines (
    id          bigserial PRIMARY KEY,
    rfq_id      bigint        NOT NULL REFERENCES pur_rfqs (id) ON DELETE CASCADE,
    item_id     bigint        NOT NULL REFERENCES inv_items (id),
    quantity    numeric(18,4) NOT NULL CHECK (quantity > 0),
    unit_price  numeric(18,6) CHECK (unit_price >= 0),
    is_selected boolean       NOT NULL DEFAULT true,    -- goes to the PO
    note        text,
    sort        integer       NOT NULL DEFAULT 0,
    created_at  timestamptz   NOT NULL DEFAULT now(),
    updated_at  timestamptz   NOT NULL DEFAULT now(),
    UNIQUE (rfq_id, item_id)
);
CREATE INDEX pur_rfq_lines_item_idx ON pur_rfq_lines (item_id);

-- ---------------------------------------------------------------------
-- Purchase orders
-- ---------------------------------------------------------------------
CREATE TABLE pur_pos (
    id             bigserial PRIMARY KEY,
    uuid           uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number         text          NOT NULL UNIQUE,
    supplier_id    bigint        NOT NULL REFERENCES inv_suppliers (id),
    rfq_id         bigint        REFERENCES pur_rfqs (id) ON DELETE SET NULL,
    status         text          NOT NULL DEFAULT 'draft'
                   CHECK (status IN ('draft', 'pending_approval', 'approved', 'sent', 'partial', 'received', 'closed', 'cancelled')),
    currency_code  char(3)       NOT NULL REFERENCES currencies (code),
    order_date     date          NOT NULL DEFAULT current_date,
    due_date       date,
    shipping_mode  text,
    freight_by     text,
    tax_note       text          NOT NULL DEFAULT 'Exclusive',
    payment_terms  text,
    notes          text,                                   -- extra text printed on the PO
    shipping_cost  numeric(18,2) NOT NULL DEFAULT 0 CHECK (shipping_cost >= 0),
    prepared_by    bigint        REFERENCES users (id) ON DELETE SET NULL,
    approved_by    bigint        REFERENCES users (id) ON DELETE SET NULL,
    approved_at    timestamptz,
    created_at     timestamptz   NOT NULL DEFAULT now(),
    updated_at     timestamptz   NOT NULL DEFAULT now(),
    version        integer       NOT NULL DEFAULT 1
);
CREATE INDEX pur_pos_supplier_idx ON pur_pos (supplier_id, status);

CREATE TABLE pur_po_lines (
    id                bigserial PRIMARY KEY,
    po_id             bigint        NOT NULL REFERENCES pur_pos (id) ON DELETE CASCADE,
    item_id           bigint        NOT NULL REFERENCES inv_items (id),
    rfq_line_id       bigint        REFERENCES pur_rfq_lines (id) ON DELETE SET NULL,
    quantity          numeric(18,4) NOT NULL CHECK (quantity > 0),
    unit_price        numeric(18,6) NOT NULL CHECK (unit_price >= 0),
    received_quantity numeric(18,4) NOT NULL DEFAULT 0 CHECK (received_quantity >= 0),
    note              text,
    sort              integer       NOT NULL DEFAULT 0,
    created_at        timestamptz   NOT NULL DEFAULT now(),
    updated_at        timestamptz   NOT NULL DEFAULT now()
);
CREATE INDEX pur_po_lines_item_idx ON pur_po_lines (item_id);

-- numbers PR/26-27/0001, RFQ/26-27/0001, PO/26-27/0001
CREATE OR REPLACE FUNCTION pur_assign_number() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.number IS NULL OR NEW.number = '' THEN
        NEW.number := erp_next_doc_number(TG_ARGV[0]);
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER pur_requests_number BEFORE INSERT ON pur_requests FOR EACH ROW EXECUTE FUNCTION pur_assign_number('PR');
CREATE TRIGGER pur_rfqs_number     BEFORE INSERT ON pur_rfqs     FOR EACH ROW EXECUTE FUNCTION pur_assign_number('RFQ');
CREATE TRIGGER pur_pos_number      BEFORE INSERT ON pur_pos      FOR EACH ROW EXECUTE FUNCTION pur_assign_number('PO');

CREATE TRIGGER pur_requests_version BEFORE UPDATE ON pur_requests FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER pur_rfqs_version     BEFORE UPDATE ON pur_rfqs     FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER pur_pos_version      BEFORE UPDATE ON pur_pos      FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER pur_requests_audit  AFTER INSERT OR UPDATE OR DELETE ON pur_requests  FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER pur_rfqs_audit      AFTER INSERT OR UPDATE OR DELETE ON pur_rfqs      FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER pur_rfq_lines_audit AFTER INSERT OR UPDATE OR DELETE ON pur_rfq_lines FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER pur_pos_audit       AFTER INSERT OR UPDATE OR DELETE ON pur_pos       FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER pur_po_lines_audit  AFTER INSERT OR UPDATE OR DELETE ON pur_po_lines  FOR EACH ROW EXECUTE FUNCTION erp_audit();

-- ---------------------------------------------------------------------
-- Deficit: demand (open requests) + minimum stock - stock, minus what is on order
-- ---------------------------------------------------------------------
CREATE VIEW pur_on_order AS
SELECT l.item_id, sum(greatest(l.quantity - l.received_quantity, 0)) AS quantity
  FROM pur_po_lines l
  JOIN pur_pos p ON p.id = l.po_id
 WHERE p.status NOT IN ('cancelled', 'closed', 'received')
 GROUP BY l.item_id;

CREATE VIEW pur_deficit AS
WITH demand AS (
    SELECT item_id, sum(quantity) AS quantity, count(*) AS requests
      FROM pur_requests WHERE status = 'open' GROUP BY item_id
), stock AS (
    SELECT item_id, sum(quantity) AS quantity FROM inv_stock_levels GROUP BY item_id
), needed AS (
    SELECT i.id AS item_id,
           COALESCE(d.quantity, 0)   AS demand,
           COALESCE(d.requests, 0)   AS requests,
           COALESCE(i.min_stock, 0)  AS min_stock,
           COALESCE(s.quantity, 0)   AS stock,
           COALESCE(o.quantity, 0)   AS on_order
      FROM inv_items i
      LEFT JOIN demand d       ON d.item_id = i.id
      LEFT JOIN stock s        ON s.item_id = i.id
      LEFT JOIN pur_on_order o ON o.item_id = i.id
     WHERE i.deleted_at IS NULL
       AND (d.item_id IS NOT NULL OR COALESCE(i.min_stock, 0) > 0)
)
SELECT item_id, demand, requests, min_stock, stock, on_order,
       demand + min_stock                                       AS required,
       greatest(demand + min_stock - stock - on_order, 0)       AS shortage
  FROM needed
 WHERE demand + min_stock > stock;
