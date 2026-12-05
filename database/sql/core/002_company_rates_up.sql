-- Exchange rates for internal calculations (INR per 1 unit of the currency).
-- Append-only: a new rate is a new row; the newest valid_from wins.
CREATE TABLE currency_rates (
    id            bigserial PRIMARY KEY,
    currency_code char(3)       NOT NULL REFERENCES currencies (code),
    rate          numeric(18,6) NOT NULL CHECK (rate > 0),
    valid_from    date          NOT NULL DEFAULT current_date,
    created_by    bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at    timestamptz   NOT NULL DEFAULT now()
);
CREATE INDEX currency_rates_current_idx ON currency_rates (currency_code, valid_from DESC, id DESC);
CREATE TRIGGER currency_rates_append_only BEFORE UPDATE ON currency_rates FOR EACH ROW EXECUTE FUNCTION erp_forbid_change();
CREATE TRIGGER currency_rates_audit AFTER INSERT OR DELETE ON currency_rates FOR EACH ROW EXECUTE FUNCTION erp_audit();

CREATE VIEW currency_rates_current AS
SELECT DISTINCT ON (currency_code) currency_code, rate, valid_from
  FROM currency_rates
 WHERE valid_from <= current_date
 ORDER BY currency_code, valid_from DESC, id DESC;

-- Document numbers per Indian financial year (April - March): PO/26-27/0001
CREATE TABLE doc_sequences (
    code        text    NOT NULL CHECK (code ~ '^[A-Z]{1,6}$'),
    fy          text    NOT NULL,
    last_number integer NOT NULL DEFAULT 0,
    PRIMARY KEY (code, fy)
);

CREATE OR REPLACE FUNCTION erp_financial_year(p_at timestamptz DEFAULT now()) RETURNS text
LANGUAGE sql STABLE AS $$
    SELECT CASE WHEN extract(month FROM d) >= 4
                THEN to_char(d, 'YY') || '-' || to_char(d + interval '1 year', 'YY')
                ELSE to_char(d - interval '1 year', 'YY') || '-' || to_char(d, 'YY') END
      FROM (SELECT (p_at AT TIME ZONE 'Asia/Kolkata')::date AS d) x
$$;

CREATE OR REPLACE FUNCTION erp_next_doc_number(p_code text) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE
    v_fy text := erp_financial_year();
    v_n  integer;
BEGIN
    INSERT INTO doc_sequences (code, fy, last_number) VALUES (p_code, v_fy, 1)
    ON CONFLICT (code, fy) DO UPDATE SET last_number = doc_sequences.last_number + 1
    RETURNING last_number INTO v_n;
    RETURN p_code || '/' || v_fy || '/' || lpad(v_n::text, 4, '0');
END;
$$;
