DELETE FROM prd_wo_events WHERE event IN ('rnd_requested', 'rnd_approved', 'rnd_returned');
ALTER TABLE prd_wo_events DROP CONSTRAINT prd_wo_events_event_check;
ALTER TABLE prd_wo_events ADD CONSTRAINT prd_wo_events_event_check CHECK (event IN ('created', 'edited', 'parts_ordered', 'started', 'stage',
    'completed_partial', 'completed', 'cancelled', 'reopened'));
ALTER TABLE prd_work_orders DROP COLUMN rnd_status, DROP COLUMN rnd_requested_at, DROP COLUMN rnd_requested_by,
    DROP COLUMN rnd_approved_at, DROP COLUMN rnd_approved_by, DROP COLUMN rnd_note;
ALTER TABLE prd_boms DROP COLUMN requires_rnd_approval;
