-- E-mails of RFQs and POs: sent from the ERP (out) and vendor replies found in the purchase mailbox (in).
CREATE TABLE pur_doc_mails (
    id           bigserial PRIMARY KEY,
    doc_type     text        NOT NULL CHECK (doc_type IN ('rfq', 'po')),
    doc_id       bigint      NOT NULL,
    direction    text        NOT NULL CHECK (direction IN ('out', 'in')),
    message_id   text,
    from_address text,
    from_name    text,
    to_addresses text,
    cc_addresses text,
    subject      text,
    attachments  text,
    body         text,
    imap_uid     bigint,
    sent_by      bigint      REFERENCES users (id) ON DELETE SET NULL,
    seen_at      timestamptz,
    seen_by      bigint      REFERENCES users (id) ON DELETE SET NULL,
    mail_at      timestamptz NOT NULL DEFAULT now(),
    created_at   timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX pur_doc_mails_doc_idx ON pur_doc_mails (doc_type, doc_id, mail_at);
CREATE UNIQUE INDEX pur_doc_mails_msgid_uq ON pur_doc_mails (direction, message_id) WHERE message_id IS NOT NULL;
CREATE INDEX pur_doc_mails_unseen_idx ON pur_doc_mails (doc_type, doc_id) WHERE direction = 'in' AND seen_at IS NULL;
