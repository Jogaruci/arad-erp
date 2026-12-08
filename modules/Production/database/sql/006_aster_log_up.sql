-- Log of the Aster Data API calls (Production → Aster Data log): what Aster Data asked for and what the ERP answered.
-- Kept 60 days (older rows are deleted automatically by the ERP).
CREATE TABLE prd_aster_log (
    id          bigserial PRIMARY KEY,
    created_at  timestamptz NOT NULL DEFAULT now(),
    method      text        NOT NULL,
    path        text        NOT NULL,
    query       text,
    status      smallint    NOT NULL,
    duration_ms integer,
    ip          text,
    token_id    bigint,
    token_name  text,
    summary     text,                       -- e.g. "3 WO: WO/26-27/0012, …" or "added 2, updated 0, errors 0"
    work_orders text[],                     -- WO numbers given to / sent by Aster Data
    error       text
);
CREATE INDEX prd_aster_log_created_idx ON prd_aster_log (created_at DESC);
