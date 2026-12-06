-- =====================================================================
-- Purchase orders (7b): approval workflow, history, RFQ link per line.
-- draft -> (pending_approval) -> approved -> sent -> partial / received (receipt notes, 7c)
-- =====================================================================
ALTER TABLE pur_pos
    ADD COLUMN submitted_by  bigint REFERENCES users (id) ON DELETE SET NULL,
    ADD COLUMN submitted_at  timestamptz,
    ADD COLUMN sent_at       timestamptz,
    ADD COLUMN cancel_reason text;

CREATE TABLE pur_po_events (
    id         bigserial PRIMARY KEY,
    po_id      bigint      NOT NULL REFERENCES pur_pos (id) ON DELETE CASCADE,
    event      text        NOT NULL,   -- created, edited, submitted, approved, approval_reset, sent, cancelled, ...
    note       text,
    user_id    bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX pur_po_events_po_idx ON pur_po_events (po_id, id);

CREATE INDEX pur_po_lines_po_idx ON pur_po_lines (po_id, sort);
