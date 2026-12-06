-- =====================================================================
-- Finance: status of component prices, BOM costings, production calculations.
-- =====================================================================

-- Price status: imported prices are "unverified" (shown grey) until a finance
-- manager approves them or a newer price (manual / purchase) replaces them.
ALTER TABLE inv_items
    ADD COLUMN cost_status      text CHECK (cost_status IN ('unverified', 'approved', 'manual', 'purchase')),
    ADD COLUMN cost_approved_by bigint REFERENCES users (id) ON DELETE SET NULL,
    ADD COLUMN cost_approved_at timestamptz,
    ADD COLUMN cost_note        text;

UPDATE inv_items SET cost_status = 'unverified' WHERE cost_price IS NOT NULL;

-- a price changed without setting the status (e.g. in the item form) counts as entered by hand
CREATE OR REPLACE FUNCTION fin_cost_status() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'INSERT' THEN
        IF NEW.cost_price IS NOT NULL AND NEW.cost_status IS NULL THEN
            NEW.cost_status := 'manual';
        END IF;
    ELSIF NEW.cost_price IS DISTINCT FROM OLD.cost_price AND NEW.cost_status IS NOT DISTINCT FROM OLD.cost_status THEN
        NEW.cost_status := CASE WHEN NEW.cost_price IS NULL THEN NULL ELSE 'manual' END;
    END IF;
    IF NEW.cost_price IS NULL THEN
        NEW.cost_status := NULL;
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER inv_items_cost_status BEFORE UPDATE OF cost_price, cost_status ON inv_items FOR EACH ROW EXECUTE FUNCTION fin_cost_status();
CREATE TRIGGER inv_items_cost_status_ins BEFORE INSERT ON inv_items FOR EACH ROW EXECUTE FUNCTION fin_cost_status();

-- Price history (every change of an item's cost price or its status)
CREATE TABLE fin_price_log (
    id            bigserial PRIMARY KEY,
    item_id       bigint        NOT NULL REFERENCES inv_items (id) ON DELETE CASCADE,
    price         numeric(18,4),
    currency_code char(3),
    status        text,
    note          text,
    user_id       bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at    timestamptz   NOT NULL DEFAULT now()
);
CREATE INDEX fin_price_log_item_idx ON fin_price_log (item_id, id DESC);

CREATE OR REPLACE FUNCTION fin_log_price() RETURNS trigger
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
BEGIN
    IF TG_OP = 'INSERT' AND NEW.cost_price IS NULL THEN
        RETURN NEW;
    END IF;
    IF TG_OP = 'UPDATE' AND NEW.cost_price IS NOT DISTINCT FROM OLD.cost_price AND NEW.cost_currency IS NOT DISTINCT FROM OLD.cost_currency
       AND NEW.cost_status IS NOT DISTINCT FROM OLD.cost_status THEN
        RETURN NEW;
    END IF;
    INSERT INTO fin_price_log (item_id, price, currency_code, status, note, user_id)
    VALUES (NEW.id, NEW.cost_price, NEW.cost_currency, NEW.cost_status, NEW.cost_note, (SELECT id FROM users WHERE id = erp_current_user_id()));
    RETURN NEW;
END;
$$;
CREATE TRIGGER inv_items_price_log AFTER INSERT OR UPDATE OF cost_price, cost_currency, cost_status ON inv_items FOR EACH ROW EXECUTE FUNCTION fin_log_price();

-- A purchase price (later: PO / receipt note, source 'purchase_order') replaces the item's cost price: it is approved by itself.
CREATE OR REPLACE FUNCTION fin_purchase_price() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.source = 'purchase_order' THEN
        UPDATE inv_items i SET cost_price = NEW.price, cost_currency = NEW.currency_code, cost_status = 'purchase',
               cost_updated_at = now(), cost_approved_at = now(), cost_approved_by = erp_current_user_id(),
               cost_note = COALESCE(NEW.source_ref, 'purchase')
          FROM inv_item_suppliers s
         WHERE s.id = NEW.item_supplier_id AND i.id = s.item_id;
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER inv_supplier_prices_to_cost AFTER INSERT ON inv_supplier_prices FOR EACH ROW EXECUTE FUNCTION fin_purchase_price();

-- INR per 1 unit (INR = 1)
CREATE OR REPLACE FUNCTION fin_rate(p_currency char(3)) RETURNS numeric
LANGUAGE sql STABLE AS $$
    SELECT CASE WHEN p_currency IS NULL OR p_currency = 'INR' THEN 1::numeric
                ELSE (SELECT rate FROM currency_rates_current WHERE currency_code = p_currency) END
$$;

-- ---------------------------------------------------------------------
-- BOM costing (saved; the newest one per product is the valid one)
-- ---------------------------------------------------------------------
CREATE TABLE fin_costings (
    id                   bigserial PRIMARY KEY,
    uuid                 uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    item_id              bigint        NOT NULL REFERENCES inv_items (id),
    bom_revision_id      bigint        REFERENCES prd_bom_revisions (id) ON DELETE SET NULL,
    revision             text,
    currency_code        char(3)       NOT NULL REFERENCES currencies (code),   -- currency of the inputs and the view
    assembly_cost        numeric(18,4) NOT NULL DEFAULT 0 CHECK (assembly_cost >= 0),   -- per unit, in currency_code
    price_change_percent numeric(7,2)  NOT NULL DEFAULT 0,                            -- buffer on component prices
    extra_costs          jsonb         NOT NULL DEFAULT '[]',                         -- [{name, amount}] per unit, in currency_code
    components_inr       numeric(18,4) NOT NULL,                                      -- components without the buffer
    total_inr            numeric(18,4) NOT NULL,                                      -- per unit, everything
    missing_count        integer       NOT NULL DEFAULT 0,
    snapshot             jsonb         NOT NULL,                                      -- lines, rates, warnings at that moment
    note                 text,
    created_by           bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at           timestamptz   NOT NULL DEFAULT now()
);
CREATE INDEX fin_costings_item_idx ON fin_costings (item_id, id DESC);
CREATE TRIGGER fin_costings_audit AFTER INSERT OR DELETE ON fin_costings FOR EACH ROW EXECUTE FUNCTION erp_audit();

-- ---------------------------------------------------------------------
-- Production calculation: several products x quantity (for information only)
-- ---------------------------------------------------------------------
CREATE TABLE fin_calculations (
    id            bigserial PRIMARY KEY,
    uuid          uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    name          text        NOT NULL,
    currency_code char(3)     NOT NULL REFERENCES currencies (code),
    lines         jsonb       NOT NULL DEFAULT '[]',   -- [{item_id, quantity}]
    note          text,
    created_by    bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now(),
    version       integer     NOT NULL DEFAULT 1
);
CREATE TRIGGER fin_calculations_version BEFORE UPDATE ON fin_calculations FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER fin_calculations_audit AFTER INSERT OR UPDATE OR DELETE ON fin_calculations FOR EACH ROW EXECUTE FUNCTION erp_audit();
