-- Order of the part and its substitutes for one BOM line (1 = preferred). No rows = default order.
CREATE TABLE prd_bom_line_priorities (
    bom_line_id bigint  NOT NULL REFERENCES prd_bom_lines (id) ON DELETE CASCADE,
    item_id     bigint  NOT NULL REFERENCES inv_items (id) ON DELETE CASCADE,
    rank        integer NOT NULL,
    PRIMARY KEY (bom_line_id, item_id)
);
