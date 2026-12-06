-- =====================================================================
-- Sales: customers, customer categories (suggested price %), list prices,
-- sales orders (one product each) sent to production.
-- =====================================================================

CREATE TABLE sal_customer_categories (
    id            bigserial PRIMARY KEY,
    name          text          NOT NULL,
    price_percent numeric(7,2)  NOT NULL DEFAULT 100 CHECK (price_percent > 0 AND price_percent <= 1000), -- % of the list price
    sort          integer       NOT NULL DEFAULT 0,
    is_active     boolean       NOT NULL DEFAULT true,
    created_at    timestamptz   NOT NULL DEFAULT now(),
    updated_at    timestamptz   NOT NULL DEFAULT now(),
    version       integer       NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX sal_customer_categories_name_uq ON sal_customer_categories (lower(name));

CREATE TABLE sal_customers (
    id            bigserial PRIMARY KEY,
    uuid          uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    code          text,
    name          text        NOT NULL,
    category_id   bigint      REFERENCES sal_customer_categories (id),
    gstin         text,
    country       char(2)     NOT NULL DEFAULT 'IN' CHECK (country ~ '^[A-Z]{2}$'),
    state         text,
    address       text,                     -- billing address
    city          text,
    postal_code   text,
    email         text,
    phone         text,
    website       text,
    currency_code char(3)     NOT NULL DEFAULT 'INR' REFERENCES currencies (code),
    payment_terms text,
    notes         text,
    is_active     boolean     NOT NULL DEFAULT true,
    created_by    bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now(),
    version       integer     NOT NULL DEFAULT 1
);
CREATE INDEX sal_customers_name_idx ON sal_customers (lower(name));

CREATE TABLE sal_customer_addresses (   -- delivery addresses
    id          bigserial PRIMARY KEY,
    customer_id bigint      NOT NULL REFERENCES sal_customers (id) ON DELETE CASCADE,
    label       text        NOT NULL,
    address     text        NOT NULL,
    city        text,
    state       text,
    postal_code text,
    country     char(2)     NOT NULL DEFAULT 'IN',
    gstin       text,
    contact     text,
    phone       text,
    is_default  boolean     NOT NULL DEFAULT false,
    sort        integer     NOT NULL DEFAULT 0
);
CREATE INDEX sal_customer_addresses_customer_idx ON sal_customer_addresses (customer_id);

CREATE TABLE sal_customer_contacts (
    id          bigserial PRIMARY KEY,
    customer_id bigint  NOT NULL REFERENCES sal_customers (id) ON DELETE CASCADE,
    name        text    NOT NULL,
    role        text,
    email       text,
    phone       text,
    is_primary  boolean NOT NULL DEFAULT false,
    sort        integer NOT NULL DEFAULT 0
);
CREATE INDEX sal_customer_contacts_customer_idx ON sal_customer_contacts (customer_id);

-- list (catalogue) price of products
CREATE TABLE sal_list_prices (
    item_id       bigint        PRIMARY KEY REFERENCES inv_items (id) ON DELETE CASCADE,
    price         numeric(18,4) NOT NULL CHECK (price >= 0),
    currency_code char(3)       NOT NULL REFERENCES currencies (code),
    updated_by    bigint        REFERENCES users (id) ON DELETE SET NULL,
    updated_at    timestamptz   NOT NULL DEFAULT now()
);

-- sales orders: one product per order
CREATE TABLE sal_orders (
    id                  bigserial PRIMARY KEY,
    uuid                uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number              text          NOT NULL UNIQUE,
    customer_id         bigint        NOT NULL REFERENCES sal_customers (id),
    address_id          bigint        REFERENCES sal_customer_addresses (id) ON DELETE SET NULL,
    item_id             bigint        NOT NULL REFERENCES inv_items (id),
    quantity            numeric(18,4) NOT NULL CHECK (quantity > 0),
    unit_price          numeric(18,4) CHECK (unit_price >= 0),
    suggested_price     numeric(18,4),
    currency_code       char(3)       NOT NULL REFERENCES currencies (code),
    due_date            date,
    priority            smallint      NOT NULL DEFAULT 0 CHECK (priority IN (0, 1, 2)),
    customer_ref        text,                                  -- customer's PO number
    production_note     text,                                  -- visible to production
    internal_note       text,                                  -- sales only
    status              text          NOT NULL DEFAULT 'draft'
                        CHECK (status IN ('draft', 'sent', 'approved', 'converted', 'cancelled')),
    production_quantity numeric(18,4) CHECK (production_quantity > 0),  -- set by production (MOQ)
    work_order_id       bigint        REFERENCES prd_work_orders (id) ON DELETE SET NULL,
    sent_at             timestamptz,
    approved_by         bigint        REFERENCES users (id) ON DELETE SET NULL,
    approved_at         timestamptz,
    converted_by        bigint        REFERENCES users (id) ON DELETE SET NULL,
    converted_at        timestamptz,
    cancelled_at        timestamptz,
    created_by          bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at          timestamptz   NOT NULL DEFAULT now(),
    updated_at          timestamptz   NOT NULL DEFAULT now(),
    version             integer       NOT NULL DEFAULT 1
);
CREATE INDEX sal_orders_status_idx ON sal_orders (status);
CREATE INDEX sal_orders_customer_idx ON sal_orders (customer_id);

CREATE TRIGGER sal_orders_number BEFORE INSERT ON sal_orders FOR EACH ROW EXECUTE FUNCTION pur_assign_number('SO');

CREATE TRIGGER sal_customer_categories_version BEFORE UPDATE ON sal_customer_categories FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER sal_customers_version           BEFORE UPDATE ON sal_customers           FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER sal_orders_version              BEFORE UPDATE ON sal_orders              FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER sal_customer_categories_audit AFTER INSERT OR UPDATE OR DELETE ON sal_customer_categories FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER sal_customers_audit           AFTER INSERT OR UPDATE OR DELETE ON sal_customers           FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER sal_customer_addresses_audit  AFTER INSERT OR UPDATE OR DELETE ON sal_customer_addresses  FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER sal_customer_contacts_audit   AFTER INSERT OR UPDATE OR DELETE ON sal_customer_contacts   FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER sal_list_prices_audit         AFTER INSERT OR UPDATE OR DELETE ON sal_list_prices         FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER sal_orders_audit              AFTER INSERT OR UPDATE OR DELETE ON sal_orders              FOR EACH ROW EXECUTE FUNCTION erp_audit();

INSERT INTO sal_customer_categories (name, price_percent, sort) VALUES ('Retail', 100, 10), ('Distributor', 80, 20);
