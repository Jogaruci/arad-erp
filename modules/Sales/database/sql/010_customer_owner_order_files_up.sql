-- Salesperson who handles a customer (account owner): offered first when a new lead of this company is assigned.
ALTER TABLE sal_customers ADD COLUMN owner_id bigint REFERENCES users (id) ON DELETE SET NULL;
CREATE INDEX sal_customers_owner_idx ON sal_customers (owner_id);

-- Files of a sales order for production (instructions, drawings, special documents); shown in the work order.
-- late = added after the order went to production.
CREATE TABLE sal_order_files (
    order_id   bigint      NOT NULL REFERENCES sal_orders (id) ON DELETE CASCADE,
    file_id    bigint      NOT NULL REFERENCES files (id) ON DELETE CASCADE,
    sort       integer     NOT NULL DEFAULT 0,
    late       boolean     NOT NULL DEFAULT false,
    created_by bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (order_id, file_id)
);
