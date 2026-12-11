-- Custom orders: goods or services described in text (not Inventory items).
--   Custom request (Requests) -> custom RFQ at once (vendor may be chosen later) -> custom PO.
--   Or a custom RFQ / custom PO directly. Never in the Production Deficit, never in stock.
ALTER TABLE pur_requests
    ALTER COLUMN item_id DROP NOT NULL,
    ADD COLUMN custom_kind text CHECK (custom_kind IN ('goods', 'service')),
    ADD COLUMN rfq_id bigint REFERENCES pur_rfqs (id) ON DELETE SET NULL,
    ADD CONSTRAINT pur_requests_custom_check CHECK ((custom_kind IS NULL) = (item_id IS NOT NULL));

ALTER TABLE pur_rfqs
    ALTER COLUMN supplier_id DROP NOT NULL,
    ADD COLUMN custom_kind text CHECK (custom_kind IN ('goods', 'service')),
    ADD CONSTRAINT pur_rfqs_vendor_check CHECK (supplier_id IS NOT NULL OR custom_kind IS NOT NULL);

ALTER TABLE pur_pos
    ADD COLUMN custom_kind text CHECK (custom_kind IN ('goods', 'service'));

-- lines: an item or a description (with its own unit)
ALTER TABLE pur_rfq_lines
    ALTER COLUMN item_id DROP NOT NULL,
    ADD COLUMN description text,
    ADD COLUMN unit text,
    ADD CONSTRAINT pur_rfq_lines_what_check CHECK (item_id IS NOT NULL OR description IS NOT NULL);
ALTER TABLE pur_po_lines
    ALTER COLUMN item_id DROP NOT NULL,
    ADD COLUMN description text,
    ADD COLUMN unit text,
    ADD CONSTRAINT pur_po_lines_what_check CHECK (item_id IS NOT NULL OR description IS NOT NULL);
ALTER TABLE pur_receipt_lines
    ALTER COLUMN item_id DROP NOT NULL,
    ADD COLUMN description text,
    ADD COLUMN unit text,
    ADD CONSTRAINT pur_receipt_lines_what_check CHECK (item_id IS NOT NULL OR description IS NOT NULL);
ALTER TABLE pur_return_lines
    ALTER COLUMN item_id DROP NOT NULL,
    ADD COLUMN description text,
    ADD COLUMN unit text,
    ADD CONSTRAINT pur_return_lines_what_check CHECK (item_id IS NOT NULL OR description IS NOT NULL);
