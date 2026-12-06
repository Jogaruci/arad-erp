-- =====================================================================
-- Receipt notes (RN) and returns to vendor (7c).
-- RN: purchase prepares it from a PO (after payment) -> production counts and confirms
--     -> good quantity goes into the main warehouse; bad quantity goes on a return.
-- =====================================================================
CREATE TABLE pur_receipts (
    id            bigserial PRIMARY KEY,
    uuid          uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number        text        NOT NULL UNIQUE,
    po_id         bigint      NOT NULL REFERENCES pur_pos (id),
    supplier_id   bigint      NOT NULL REFERENCES inv_suppliers (id),
    warehouse_id  bigint      NOT NULL REFERENCES inv_warehouses (id),
    status        text        NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'checking', 'confirmed', 'cancelled')),
    vendor_ref    text,        -- vendor's invoice / delivery note / AWB
    notes         text,        -- purchase -> production
    check_note    text,        -- production's remark when confirming
    created_by    bigint      REFERENCES users (id) ON DELETE SET NULL,
    sent_at       timestamptz, -- handed to production for checking
    confirmed_by  bigint      REFERENCES users (id) ON DELETE SET NULL,
    confirmed_at  timestamptz,
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now(),
    version       integer     NOT NULL DEFAULT 1
);
CREATE INDEX pur_receipts_po_idx ON pur_receipts (po_id);
CREATE INDEX pur_receipts_status_idx ON pur_receipts (status);

CREATE TABLE pur_receipt_lines (
    id                bigserial PRIMARY KEY,
    receipt_id        bigint        NOT NULL REFERENCES pur_receipts (id) ON DELETE CASCADE,
    po_line_id        bigint        REFERENCES pur_po_lines (id) ON DELETE SET NULL,
    item_id           bigint        NOT NULL REFERENCES inv_items (id),
    expected_quantity numeric(18,4) NOT NULL CHECK (expected_quantity >= 0),   -- what purchase says was sent / paid
    counted_quantity  numeric(18,4) CHECK (counted_quantity >= 0),            -- what production counted (all)
    rejected_quantity numeric(18,4) NOT NULL DEFAULT 0 CHECK (rejected_quantity >= 0),   -- bad ones (-> return)
    note              text,
    sort              integer       NOT NULL DEFAULT 0,
    CHECK (counted_quantity IS NULL OR rejected_quantity <= counted_quantity)
);
CREATE INDEX pur_receipt_lines_receipt_idx ON pur_receipt_lines (receipt_id, sort);

CREATE TABLE pur_returns (
    id           bigserial PRIMARY KEY,
    uuid         uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number       text        NOT NULL UNIQUE,
    receipt_id   bigint      REFERENCES pur_receipts (id) ON DELETE SET NULL,
    po_id        bigint      REFERENCES pur_pos (id) ON DELETE SET NULL,
    supplier_id  bigint      NOT NULL REFERENCES inv_suppliers (id),
    status       text        NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'sent', 'closed', 'cancelled')),
    resolution   text        CHECK (resolution IN ('replacement', 'credit_note', 'refund', 'none')),
    notes        text,
    created_by   bigint      REFERENCES users (id) ON DELETE SET NULL,
    sent_at      timestamptz,
    closed_at    timestamptz,
    created_at   timestamptz NOT NULL DEFAULT now(),
    updated_at   timestamptz NOT NULL DEFAULT now(),
    version      integer     NOT NULL DEFAULT 1
);
CREATE INDEX pur_returns_status_idx ON pur_returns (status);

CREATE TABLE pur_return_lines (
    id              bigserial PRIMARY KEY,
    return_id       bigint        NOT NULL REFERENCES pur_returns (id) ON DELETE CASCADE,
    receipt_line_id bigint        REFERENCES pur_receipt_lines (id) ON DELETE SET NULL,
    item_id         bigint        NOT NULL REFERENCES inv_items (id),
    quantity        numeric(18,4) NOT NULL CHECK (quantity > 0),
    reason          text,
    sort            integer       NOT NULL DEFAULT 0
);
CREATE INDEX pur_return_lines_return_idx ON pur_return_lines (return_id, sort);

CREATE TRIGGER pur_receipts_number BEFORE INSERT ON pur_receipts FOR EACH ROW EXECUTE FUNCTION pur_assign_number('RN');
CREATE TRIGGER pur_returns_number  BEFORE INSERT ON pur_returns  FOR EACH ROW EXECUTE FUNCTION pur_assign_number('RET');
CREATE TRIGGER pur_receipts_version BEFORE UPDATE ON pur_receipts FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER pur_returns_version  BEFORE UPDATE ON pur_returns  FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER pur_receipts_audit      AFTER INSERT OR UPDATE OR DELETE ON pur_receipts      FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER pur_receipt_lines_audit AFTER INSERT OR UPDATE OR DELETE ON pur_receipt_lines FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER pur_returns_audit       AFTER INSERT OR UPDATE OR DELETE ON pur_returns       FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER pur_return_lines_audit  AFTER INSERT OR UPDATE OR DELETE ON pur_return_lines  FOR EACH ROW EXECUTE FUNCTION erp_audit();
