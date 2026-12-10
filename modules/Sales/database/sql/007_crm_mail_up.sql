-- =====================================================================
-- CRM e-mail: mailboxes (one shared sales mailbox and / or a mailbox per salesperson),
-- e-mails sent from leads and read from the mailboxes (filed to a lead or waiting in "Unmatched").
-- =====================================================================

CREATE TABLE crm_mailboxes (
    id              bigserial PRIMARY KEY,
    uuid            uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    kind            text        NOT NULL CHECK (kind IN ('shared', 'personal')),
    user_id         bigint      UNIQUE REFERENCES users (id) ON DELETE CASCADE,   -- personal mailbox of this user
    email           text        NOT NULL CHECK (btrim(email) <> ''),
    display_name    text,
    username        text,
    password        text,                                   -- encrypted with APP_KEY (app-specific password)
    smtp_host       text,
    smtp_port       integer     NOT NULL DEFAULT 465,
    smtp_encryption text        NOT NULL DEFAULT 'ssl' CHECK (smtp_encryption IN ('ssl', 'tls', 'none')),
    imap_host       text,
    imap_port       integer     NOT NULL DEFAULT 993,
    imap_encryption text        NOT NULL DEFAULT 'ssl' CHECK (imap_encryption IN ('ssl', 'tls', 'none')),
    inbox_folder    text        NOT NULL DEFAULT 'INBOX',
    sent_folder     text        NOT NULL DEFAULT 'Sent',
    read_sent       boolean     NOT NULL DEFAULT true,      -- also read the Sent folder (e-mails written in Zoho)
    copy_to_sent    boolean     NOT NULL DEFAULT false,     -- put e-mails sent from the ERP into the Sent folder (IMAP APPEND)
    enabled         boolean     NOT NULL DEFAULT true,
    state           jsonb       NOT NULL DEFAULT '{}',      -- per folder: uidvalidity, last_uid
    checked_at      timestamptz,
    error           text,
    created_at      timestamptz NOT NULL DEFAULT now(),
    updated_at      timestamptz NOT NULL DEFAULT now(),
    version         integer     NOT NULL DEFAULT 1,
    CHECK ((kind = 'shared' AND user_id IS NULL) OR (kind = 'personal' AND user_id IS NOT NULL))
);
CREATE UNIQUE INDEX crm_mailboxes_shared_uq ON crm_mailboxes (kind) WHERE kind = 'shared';

CREATE TABLE crm_emails (
    id             bigserial PRIMARY KEY,
    uuid           uuid        NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    mailbox_id     bigint      REFERENCES crm_mailboxes (id) ON DELETE SET NULL,
    lead_id        bigint      REFERENCES crm_leads (id) ON DELETE SET NULL,
    activity_id    bigint      REFERENCES crm_activities (id) ON DELETE SET NULL,
    status         text        NOT NULL DEFAULT 'filed' CHECK (status IN ('filed', 'unmatched', 'ignored')),
    direction      text        NOT NULL CHECK (direction IN ('in', 'out')),
    message_id     text,
    in_reply_to    text,
    references_ids text,
    from_address   text,
    from_name      text,
    to_addresses   text,
    cc_addresses   text,
    subject        text,
    body_text      text,
    body_html      text,
    mail_at        timestamptz NOT NULL DEFAULT now(),
    imap_folder    text,
    imap_uid       bigint,
    sent_by        bigint      REFERENCES users (id) ON DELETE SET NULL,
    seen_at        timestamptz,
    seen_by        bigint      REFERENCES users (id) ON DELETE SET NULL,
    suggestions    jsonb       NOT NULL DEFAULT '[]',       -- leads it may belong to (unmatched)
    created_at     timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX crm_emails_message_uq ON crm_emails (message_id) WHERE message_id IS NOT NULL;
CREATE INDEX crm_emails_lead_idx   ON crm_emails (lead_id);
CREATE INDEX crm_emails_status_idx ON crm_emails (status);

CREATE TABLE crm_email_files (
    email_id bigint  NOT NULL REFERENCES crm_emails (id) ON DELETE CASCADE,
    file_id  bigint  NOT NULL REFERENCES files (id),
    sort     integer NOT NULL DEFAULT 0,
    PRIMARY KEY (email_id, file_id)
);

CREATE TRIGGER crm_mailboxes_version BEFORE UPDATE ON crm_mailboxes FOR EACH ROW EXECUTE FUNCTION erp_bump_version();
CREATE TRIGGER crm_mailboxes_audit AFTER INSERT OR UPDATE OR DELETE ON crm_mailboxes FOR EACH ROW EXECUTE FUNCTION erp_audit('password', 'state', 'checked_at', 'error');
