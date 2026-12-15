-- Legacy-mode idempotency keys for stock mutations (receive, dispatch, barcode scan).
-- One row per tenant and key: PENDING while the first attempt runs, COMPLETED with the
-- response a retry replays. Canonical mode uses inventory.stock_movements instead.
CREATE TABLE IF NOT EXISTS stock_mutation_keys (
    tenant_id VARCHAR(100) NOT NULL,
    mutation_id VARCHAR(100) NOT NULL,
    fingerprint CHAR(64) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'PENDING' CHECK (status IN ('PENDING', 'COMPLETED')),
    response_status INT,
    response_body TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at TIMESTAMPTZ,
    PRIMARY KEY (tenant_id, mutation_id)
);
