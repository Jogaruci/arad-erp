-- Picture an employee chooses to show to colleagues (the official photo stays for HR and the ID card),
-- and the designs of ID cards and business cards (backgrounds, address, element layout).
ALTER TABLE hr_employees ADD COLUMN avatar_file_id bigint REFERENCES files (id) ON DELETE SET NULL;

CREATE TABLE hr_card_designs (
    id               bigserial PRIMARY KEY,
    uuid             uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    kind             text          NOT NULL CHECK (kind IN ('id_card', 'business_card')),
    name             text          NOT NULL CHECK (btrim(name) <> ''),
    is_default       boolean       NOT NULL DEFAULT false,
    width_mm         numeric(6, 2) NOT NULL CHECK (width_mm BETWEEN 20 AND 300),
    height_mm        numeric(6, 2) NOT NULL CHECK (height_mm BETWEEN 20 AND 300),
    front_bg_file_id bigint        REFERENCES files (id) ON DELETE SET NULL,
    back_bg_file_id  bigint        REFERENCES files (id) ON DELETE SET NULL,
    settings         jsonb         NOT NULL DEFAULT '{}'::jsonb,
    created_by       bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at       timestamptz   NOT NULL DEFAULT now(),
    updated_at       timestamptz   NOT NULL DEFAULT now(),
    version          integer       NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX hr_card_designs_default_uq ON hr_card_designs (kind) WHERE is_default;
CREATE TRIGGER hr_card_designs_version BEFORE UPDATE ON hr_card_designs FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER hr_card_designs_audit   AFTER INSERT OR UPDATE OR DELETE ON hr_card_designs FOR EACH ROW EXECUTE FUNCTION erp_audit();
