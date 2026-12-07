-- R & D approval: a product whose BOM is marked "requires R & D approval" cannot have its parts
-- ordered until R & D approves the work order for production. For linked WOs (product + sub-assemblies)
-- one approval for the whole set, kept on the top WO.
ALTER TABLE prd_boms ADD COLUMN requires_rnd_approval boolean NOT NULL DEFAULT false;

ALTER TABLE prd_work_orders
    ADD COLUMN rnd_status       text CHECK (rnd_status IN ('pending', 'approved', 'returned')),
    ADD COLUMN rnd_requested_at timestamptz,
    ADD COLUMN rnd_requested_by bigint REFERENCES users (id) ON DELETE SET NULL,
    ADD COLUMN rnd_approved_at  timestamptz,
    ADD COLUMN rnd_approved_by  bigint REFERENCES users (id) ON DELETE SET NULL,
    ADD COLUMN rnd_note         text;
CREATE INDEX prd_work_orders_rnd_idx ON prd_work_orders (rnd_status) WHERE rnd_status IS NOT NULL;

ALTER TABLE prd_wo_events DROP CONSTRAINT prd_wo_events_event_check;
ALTER TABLE prd_wo_events ADD CONSTRAINT prd_wo_events_event_check CHECK (event IN ('created', 'edited', 'parts_ordered', 'started', 'stage',
    'completed_partial', 'completed', 'cancelled', 'reopened', 'rnd_requested', 'rnd_approved', 'rnd_returned'));
