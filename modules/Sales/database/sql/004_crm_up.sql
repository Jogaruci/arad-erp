-- =====================================================================
-- CRM: leads (enquiries), configurable stages / sources / lost reasons,
-- activities (timeline), link to sales orders, catalogue of documents
-- (datasheets) shared with customers by link.
-- =====================================================================

CREATE TABLE crm_stages (
    id          bigserial PRIMARY KEY,
    name        text        NOT NULL CHECK (btrim(name) <> ''),
    kind        text        NOT NULL DEFAULT 'open' CHECK (kind IN ('open', 'won', 'lost')),
    probability smallint    NOT NULL DEFAULT 0 CHECK (probability BETWEEN 0 AND 100),
    color       text        NOT NULL DEFAULT 'slate',
    sort        integer     NOT NULL DEFAULT 0,
    is_active   boolean     NOT NULL DEFAULT true,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    version     integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX crm_stages_name_uq ON crm_stages (lower(name));

CREATE TABLE crm_sources (
    id          bigserial PRIMARY KEY,
    name        text         NOT NULL CHECK (btrim(name) <> ''),
    sla_hours   numeric(6,1) CHECK (sla_hours > 0),          -- first response (working hours); NULL = CRM default
    sort        integer      NOT NULL DEFAULT 0,
    is_active   boolean      NOT NULL DEFAULT true,
    created_at  timestamptz  NOT NULL DEFAULT now(),
    updated_at  timestamptz  NOT NULL DEFAULT now(),
    version     integer      NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX crm_sources_name_uq ON crm_sources (lower(name));

CREATE TABLE crm_lost_reasons (
    id          bigserial PRIMARY KEY,
    name        text        NOT NULL CHECK (btrim(name) <> ''),
    sort        integer     NOT NULL DEFAULT 0,
    is_active   boolean     NOT NULL DEFAULT true,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    version     integer     NOT NULL DEFAULT 1
);
CREATE UNIQUE INDEX crm_lost_reasons_name_uq ON crm_lost_reasons (lower(name));

CREATE TABLE crm_leads (
    id                 bigserial PRIMARY KEY,
    uuid               uuid          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    number             text          NOT NULL UNIQUE,
    title              text          NOT NULL CHECK (btrim(title) <> ''),
    -- pending = added by a salesperson, waiting for the sales manager; rejected = not accepted
    status             text          NOT NULL DEFAULT 'open' CHECK (status IN ('pending', 'open', 'won', 'lost', 'rejected')),
    stage_id           bigint        NOT NULL REFERENCES crm_stages (id),
    source_id          bigint        REFERENCES crm_sources (id) ON DELETE SET NULL,
    campaign           text,                                   -- e.g. "Electronica India 2027", "Website: contact form"
    customer_id        bigint        REFERENCES sal_customers (id) ON DELETE SET NULL,
    company_name       text,
    contact_name       text,
    contact_role       text,
    email              text,
    phone              text,
    whatsapp           text,
    website            text,
    industry           text,
    country            char(2)       CHECK (country ~ '^[A-Z]{2}$'),
    state              text,
    city               text,
    description        text,
    estimated_value    numeric(18,2) CHECK (estimated_value >= 0),
    currency_code      char(3)       NOT NULL DEFAULT 'INR' REFERENCES currencies (code),
    probability        smallint      CHECK (probability BETWEEN 0 AND 100),
    expected_close     date,
    priority           text          NOT NULL DEFAULT 'warm' CHECK (priority IN ('hot', 'warm', 'cold')),
    owner_id           bigint        REFERENCES users (id) ON DELETE SET NULL,
    -- timer: the next step (required for open leads) and the first response
    next_action_type   text          CHECK (next_action_type IN ('call', 'email', 'meeting', 'demo', 'quote', 'follow_up', 'other')),
    next_action_at     timestamptz,
    next_action_note   text,
    first_response_due timestamptz,
    first_response_at  timestamptz,
    reminded_at        timestamptz,                            -- owner told that the timer ran out
    escalated_at       timestamptz,                            -- sales manager told
    customer_po        text,                                   -- customer's PO number (won)
    lost_reason_id     bigint        REFERENCES crm_lost_reasons (id) ON DELETE SET NULL,
    lost_note          text,
    closed_at          timestamptz,
    approved_by        bigint        REFERENCES users (id) ON DELETE SET NULL,
    approved_at        timestamptz,
    rejected_note      text,
    external_ref       text UNIQUE,                            -- website form submission (no double leads)
    created_by         bigint        REFERENCES users (id) ON DELETE SET NULL,
    created_at         timestamptz   NOT NULL DEFAULT now(),
    updated_at         timestamptz   NOT NULL DEFAULT now(),
    version            integer       NOT NULL DEFAULT 1
);
CREATE INDEX crm_leads_status_idx   ON crm_leads (status);
CREATE INDEX crm_leads_owner_idx    ON crm_leads (owner_id);
CREATE INDEX crm_leads_stage_idx    ON crm_leads (stage_id);
CREATE INDEX crm_leads_customer_idx ON crm_leads (customer_id);
CREATE INDEX crm_leads_email_idx    ON crm_leads (lower(email));
CREATE TRIGGER crm_leads_number BEFORE INSERT ON crm_leads FOR EACH ROW EXECUTE FUNCTION pur_assign_number('LD');

-- products the customer asks about
CREATE TABLE crm_lead_items (
    id          bigserial PRIMARY KEY,
    lead_id     bigint        NOT NULL REFERENCES crm_leads (id) ON DELETE CASCADE,
    item_id     bigint        REFERENCES inv_items (id) ON DELETE SET NULL,
    description text,
    quantity    numeric(18,4) CHECK (quantity > 0),
    sort        integer       NOT NULL DEFAULT 0
);
CREATE INDEX crm_lead_items_lead_idx ON crm_lead_items (lead_id);

-- colleagues who follow a lead (they see it)
CREATE TABLE crm_lead_watchers (
    lead_id bigint NOT NULL REFERENCES crm_leads (id) ON DELETE CASCADE,
    user_id bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    PRIMARY KEY (lead_id, user_id)
);

-- timeline: notes, calls, meetings, e-mails (pasted), WhatsApp chats, documents sent, stage changes ...
CREATE TABLE crm_activities (
    id          bigserial PRIMARY KEY,
    uuid        uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    lead_id     bigint      NOT NULL REFERENCES crm_leads (id) ON DELETE CASCADE,
    kind        text        NOT NULL CHECK (kind IN ('note', 'call', 'meeting', 'demo', 'email', 'whatsapp', 'documents', 'stage', 'assign', 'system')),
    direction   text        CHECK (direction IN ('in', 'out')),
    subject     text,
    body        text,
    meta        jsonb       NOT NULL DEFAULT '{}',
    occurred_at timestamptz NOT NULL DEFAULT now(),
    created_by  bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX crm_activities_lead_idx ON crm_activities (lead_id, occurred_at DESC);

CREATE TABLE crm_activity_files (
    activity_id bigint  NOT NULL REFERENCES crm_activities (id) ON DELETE CASCADE,
    file_id     bigint  NOT NULL REFERENCES files (id),
    sort        integer NOT NULL DEFAULT 0,
    PRIMARY KEY (activity_id, file_id)
);

-- won: the sales orders made from the customer's PO (one product per SO, so possibly several)
CREATE TABLE crm_lead_orders (
    lead_id    bigint      NOT NULL REFERENCES crm_leads (id) ON DELETE CASCADE,
    order_id   bigint      NOT NULL REFERENCES sal_orders (id) ON DELETE CASCADE,
    created_by bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lead_id, order_id)
);
CREATE INDEX crm_lead_orders_order_idx ON crm_lead_orders (order_id);

-- ---------------------------------------------------------------------
-- Catalogue of documents (datasheets, brochures, manuals, certificates)
-- ---------------------------------------------------------------------
CREATE TABLE crm_documents (
    id            bigserial PRIMARY KEY,
    uuid          uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    title         text        NOT NULL CHECK (btrim(title) <> ''),
    category      text,
    language      text        NOT NULL DEFAULT 'EN',
    version_label text,
    tags          text,
    description   text,
    file_id       bigint      NOT NULL REFERENCES files (id),
    is_active     boolean     NOT NULL DEFAULT true,
    created_by    bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_at    timestamptz NOT NULL DEFAULT now(),
    version       integer     NOT NULL DEFAULT 1
);

CREATE TABLE crm_document_items (
    document_id bigint NOT NULL REFERENCES crm_documents (id) ON DELETE CASCADE,
    item_id     bigint NOT NULL REFERENCES inv_items (id) ON DELETE CASCADE,
    PRIMARY KEY (document_id, item_id)
);

-- a link for the customer with chosen documents (no login, expires)
CREATE TABLE crm_shares (
    id         bigserial PRIMARY KEY,
    token      text        NOT NULL UNIQUE,
    lead_id    bigint      REFERENCES crm_leads (id) ON DELETE CASCADE,
    note       text,
    expires_at timestamptz NOT NULL,
    created_by bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX crm_shares_lead_idx ON crm_shares (lead_id);

CREATE TABLE crm_share_documents (
    share_id    bigint  NOT NULL REFERENCES crm_shares (id) ON DELETE CASCADE,
    document_id bigint  NOT NULL REFERENCES crm_documents (id) ON DELETE CASCADE,
    sort        integer NOT NULL DEFAULT 0,
    PRIMARY KEY (share_id, document_id)
);

-- when the customer opened the link / downloaded a file
CREATE TABLE crm_share_hits (
    id          bigserial PRIMARY KEY,
    share_id    bigint      NOT NULL REFERENCES crm_shares (id) ON DELETE CASCADE,
    document_id bigint      REFERENCES crm_documents (id) ON DELETE SET NULL,
    ip          text,
    at          timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX crm_share_hits_share_idx ON crm_share_hits (share_id);

CREATE TRIGGER crm_stages_version       BEFORE UPDATE ON crm_stages       FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER crm_sources_version      BEFORE UPDATE ON crm_sources      FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER crm_lost_reasons_version BEFORE UPDATE ON crm_lost_reasons FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER crm_leads_version        BEFORE UPDATE ON crm_leads        FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER crm_documents_version    BEFORE UPDATE ON crm_documents    FOR EACH ROW EXECUTE FUNCTION erp_bump_version();

CREATE TRIGGER crm_stages_audit       AFTER INSERT OR UPDATE OR DELETE ON crm_stages       FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER crm_sources_audit      AFTER INSERT OR UPDATE OR DELETE ON crm_sources      FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER crm_lost_reasons_audit AFTER INSERT OR UPDATE OR DELETE ON crm_lost_reasons FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER crm_leads_audit        AFTER INSERT OR UPDATE OR DELETE ON crm_leads        FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER crm_lead_items_audit   AFTER INSERT OR UPDATE OR DELETE ON crm_lead_items   FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER crm_lead_orders_audit  AFTER INSERT OR UPDATE OR DELETE ON crm_lead_orders  FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER crm_documents_audit    AFTER INSERT OR UPDATE OR DELETE ON crm_documents    FOR EACH ROW EXECUTE FUNCTION erp_audit();
CREATE TRIGGER crm_shares_audit       AFTER INSERT OR UPDATE OR DELETE ON crm_shares       FOR EACH ROW EXECUTE FUNCTION erp_audit('token');

INSERT INTO crm_stages (name, kind, probability, color, sort) VALUES
    ('New', 'open', 10, 'slate', 10),
    ('Contacted', 'open', 20, 'blue', 20),
    ('Qualified', 'open', 40, 'cyan', 30),
    ('Demo', 'open', 50, 'violet', 40),
    ('Quotation sent', 'open', 60, 'amber', 50),
    ('Negotiation', 'open', 80, 'orange', 60),
    ('On hold', 'open', 10, 'gray', 70),
    ('Won', 'won', 100, 'green', 80),
    ('Lost', 'lost', 0, 'red', 90);

INSERT INTO crm_sources (name, sla_hours, sort) VALUES
    ('Website', 4, 10), ('Expo / trade fair', 16, 20), ('LinkedIn', 8, 30), ('Referral (friends, partners)', 8, 40),
    ('Existing customer', 4, 50), ('Distributor', 8, 60), ('Phone call', 4, 70), ('E-mail', 4, 80), ('Other', NULL, 90);

INSERT INTO crm_lost_reasons (name, sort) VALUES
    ('Price too high', 10), ('Chose a competitor', 20), ('No budget', 30), ('No response from the customer', 40),
    ('Project cancelled', 50), ('Requirements not met', 60), ('Duplicate', 70), ('Other', 80);
