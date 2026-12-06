-- =====================================================================
-- Vendor invoices (7d): entered by purchase, matched with the PO (price) and the
-- receipt notes (quantity), payments. Later exported to Tally (tally_exported_at).
-- =====================================================================
CREATE TABLE pur_invoices (
    id                bigserial PRIMARY KEY,
    uuid              uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number            text          NOT NULL UNIQUE,             -- internal VI/26-27/0001
    supplier_id       bigint        NOT NULL REFERENCES inv_suppliers (id),
    po_id             bigint        REFERENCES pur_pos (id) ON DELETE SET NULL,
    vendor_invoice_no text          NOT NULL,                    -- number printed on the vendor's invoice
    invoice_date      date          NOT NULL,
    due_date          date,
    currency_code     char(3)       NOT NULL REFERENCES currencies (code),
    tax_mode          text          NOT NULL DEFAULT 'cgst_sgst' CHECK (tax_mode IN ('cgst_sgst', 'igst', 'none')),
    shipping_cost     numeric(18,2) NOT NULL DEFAULT 0 CHECK (shipping_cost >= 0),
    other_charges     numeric(18,2) NOT NULL DEFAULT 0,          -- e.g. bank charges, rounding (may be negative)
    other_label       text,
    subtotal          numeric(18,2) NOT NULL DEFAULT 0,          -- lines without tax (kept by the application)
    tax_amount        numeric(18,2) NOT NULL DEFAULT 0,
    total             numeric(18,2) NOT NULL DEFAULT 0,
    paid_amount       numeric(18,2) NOT NULL DEFAULT 0,
    status            text          NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'verified', 'paid', 'cancelled')),
    notes             text,
    created_by        bigint        REFERENCES users (id) ON DELETE SET NULL,
    verified_by       bigint        REFERENCES users (id) ON DELETE SET NULL,
    verified_at       timestamptz,
    tally_exported_at timestamptz,
    created_at        timestamptz   NOT NULL DEFAULT now(),
    updated_at        timestamptz   NOT NULL DEFAULT now(),
    version           integer       NOT NULL DEFAULT 1
);
-- the same vendor invoice cannot be entered twice
CREATE UNIQUE INDEX pur_invoices_vendor_no_uq ON pur_invoices (supplier_id, lower(trim(vendor_invoice_no))) WHERE status <> 'cancelled';
CREATE INDEX pur_invoices_po_idx ON pur_invoices (po_id);
CREATE INDEX pur_invoices_status_idx ON pur_invoices (status, due_date);

CREATE TABLE pur_invoice_lines (
    id          bigserial PRIMARY KEY,
    invoice_id  bigint        NOT NULL REFERENCES pur_invoices (id) ON DELETE CASCADE,
    po_line_id  bigint        REFERENCES pur_po_lines (id) ON DELETE SET NULL,
    item_id     bigint        REFERENCES inv_items (id),
    description text,                                            -- for lines without an item (service, tooling, ...)
    quantity    numeric(18,4) NOT NULL CHECK (quantity > 0),
    unit_price  numeric(18,6) NOT NULL CHECK (unit_price >= 0),
    tax_rate    numeric(5,2)  NOT NULL DEFAULT 0 CHECK (tax_rate >= 0 AND tax_rate <= 100),   -- GST % (whole rate; split into CGST+SGST when needed)
    sort        integer       NOT NULL DEFAULT 0,
    CHECK (item_id IS NOT NULL OR description IS NOT NULL)
);
CREATE INDEX pur_invoice_lines_invoice_idx ON pur_invoice_lines (invoice_id, sort);
CREATE INDEX pur_invoice_lines_po_line_idx ON pur_invoice_lines (po_line_id);

CREATE TABLE pur_invoice_payments (
    id         bigserial PRIMARY KEY,
    invoice_id bigint        NOT NULL REFERENCES pur_invoices (id) ON DELETE CASCADE,
    paid_on    date          NOT NULL,
    amount     numeric(18,2) NOT NULL CHECK (amount <> 0),
    reference  text,                                             -- bank reference / UTR / SWIFT
    note       text,
    created_by bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at timestamptz   NOT NULL DEFAULT now()
);
CREATE INDEX pur_invoice_payments_invoice_idx ON pur_invoice_payments (invoice_id);

CREATE TABLE pur_invoice_files (
    invoice_id bigint  NOT NULL REFERENCES pur_invoices (id) ON DELETE CASCADE,
    file_id    bigint  NOT NULL REFERENCES files (id),
    sort       integer NOT NULL DEFAULT 0,
    PRIMARY KEY (invoice_id, file_id)
);

CREATE TRIGGER pur_invoices_number  BEFORE INSERT ON pur_invoices FOR EACH ROW EXECUTE FUNCTION pur_assign_number('VI');
CREATE TRIGGER pur_invoices_version BEFORE UPDATE ON pur_invoices FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER pur_invoices_audit         AFTER INSERT OR UPDATE OR DELETE ON pur_invoices         FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER pur_invoice_lines_audit    AFTER INSERT OR UPDATE OR DELETE ON pur_invoice_lines    FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER pur_invoice_payments_audit AFTER INSERT OR UPDATE OR DELETE ON pur_invoice_payments FOR EACH ROW EXECUTE FUNCTION erp_audit();
-- payments are a ledger: no changes, a wrong payment is reversed with a negative one
CREATE TRIGGER pur_invoice_payments_append_only BEFORE UPDATE OR DELETE ON pur_invoice_payments FOR EACH ROW EXECUTE FUNCTION erp_forbid_change();
