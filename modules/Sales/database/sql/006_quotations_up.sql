-- =====================================================================
-- Quotations and proforma invoices (PI) for customers.
-- A quotation has revisions (same number, R1, R2 ...); a PI is made from a quotation (or alone).
-- Lines can become sales orders (one product per SO).
-- =====================================================================

CREATE TABLE sal_quotations (
    id               bigserial PRIMARY KEY,
    uuid             uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    kind             text          NOT NULL DEFAULT 'quotation' CHECK (kind IN ('quotation', 'pi')),
    number           text          NOT NULL,
    revision         smallint      NOT NULL DEFAULT 1 CHECK (revision > 0),
    status           text          NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'sent', 'accepted', 'rejected', 'superseded', 'cancelled')),
    lead_id          bigint        REFERENCES crm_leads (id) ON DELETE SET NULL,
    customer_id      bigint        REFERENCES sal_customers (id) ON DELETE SET NULL,
    source_id        bigint        REFERENCES sal_quotations (id) ON DELETE SET NULL,    -- PI made from this quotation
    bill_name        text          NOT NULL CHECK (btrim(bill_name) <> ''),
    bill_address     text,
    bill_city        text,
    bill_state       text,
    bill_postal_code text,
    bill_country     char(2)       NOT NULL DEFAULT 'IN' CHECK (bill_country ~ '^[A-Z]{2}$'),
    bill_gstin       text,
    contact_name     text,
    contact_email    text,
    contact_phone    text,
    ship_name        text,                                   -- empty = same as the billing address
    ship_address     text,
    ship_gstin       text,
    quote_date       date          NOT NULL DEFAULT CURRENT_DATE,
    valid_until      date,
    currency_code    char(3)       NOT NULL DEFAULT 'INR' REFERENCES currencies (code),
    tax_mode         text          NOT NULL DEFAULT 'intra' CHECK (tax_mode IN ('intra', 'inter', 'export', 'none')),
    customer_ref     text,                                   -- customer's enquiry / PO number
    payment_terms    text,
    delivery_terms   text,
    lead_time        text,
    notes            text,
    terms            text,
    bank_details     text,
    subtotal         numeric(18,2) NOT NULL DEFAULT 0,
    discount_total   numeric(18,2) NOT NULL DEFAULT 0,
    tax_total        numeric(18,2) NOT NULL DEFAULT 0,
    total            numeric(18,2) NOT NULL DEFAULT 0,
    sent_at          timestamptz,
    decided_at       timestamptz,                            -- accepted / rejected
    created_by       bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at       timestamptz   NOT NULL DEFAULT now(),
    updated_at       timestamptz   NOT NULL DEFAULT now(),
    version          integer       NOT NULL DEFAULT 1,
    UNIQUE (number, revision)
);
CREATE INDEX sal_quotations_lead_idx     ON sal_quotations (lead_id);
CREATE INDEX sal_quotations_customer_idx ON sal_quotations (customer_id);
CREATE INDEX sal_quotations_status_idx   ON sal_quotations (status);

CREATE TABLE sal_quotation_lines (
    id               bigserial PRIMARY KEY,
    quotation_id     bigint        NOT NULL REFERENCES sal_quotations (id) ON DELETE CASCADE,
    item_id          bigint        REFERENCES inv_items (id) ON DELETE SET NULL,
    description      text          NOT NULL CHECK (btrim(description) <> ''),
    detail           text,                                   -- second line under the product (part number, specification)
    hsn              text,
    quantity         numeric(18,4) NOT NULL CHECK (quantity > 0),
    unit             text          NOT NULL DEFAULT 'PCS',
    unit_price       numeric(18,4) NOT NULL DEFAULT 0 CHECK (unit_price >= 0),
    discount_percent numeric(5,2)  NOT NULL DEFAULT 0 CHECK (discount_percent BETWEEN 0 AND 100),
    tax_percent      numeric(5,2)  NOT NULL DEFAULT 0 CHECK (tax_percent BETWEEN 0 AND 100),
    order_id         bigint        REFERENCES sal_orders (id) ON DELETE SET NULL,   -- SO made from this line
    sort             integer       NOT NULL DEFAULT 0
);
CREATE INDEX sal_quotation_lines_quote_idx ON sal_quotation_lines (quotation_id);
CREATE INDEX sal_quotation_lines_order_idx ON sal_quotation_lines (order_id);

CREATE TRIGGER sal_quotations_version BEFORE UPDATE ON sal_quotations FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER sal_quotations_audit      AFTER INSERT OR UPDATE OR DELETE ON sal_quotations      FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER sal_quotation_lines_audit AFTER INSERT OR UPDATE OR DELETE ON sal_quotation_lines FOR EACH ROW EXECUTE FUNCTION erp_audit();
