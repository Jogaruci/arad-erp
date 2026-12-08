-- "Aster Data send enable" on the BOM: work orders of this product are given to Aster Data
-- (GET /api/v1/work-orders/active) while they are in production.
ALTER TABLE prd_boms ADD COLUMN aster_send boolean NOT NULL DEFAULT false;
