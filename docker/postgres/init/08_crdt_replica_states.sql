-- Multi-Region CRDT Replication States Table (Roadmap 6.5)
CREATE TABLE IF NOT EXISTS crdt_replica_states (
    id VARCHAR(255) PRIMARY KEY,
    tenant_id VARCHAR(128) NOT NULL,
    sku VARCHAR(128) NOT NULL,
    location_id VARCHAR(128) NOT NULL,
    increments JSONB NOT NULL DEFAULT '{}'::jsonb,
    decrements JSONB NOT NULL DEFAULT '{}'::jsonb,
    version INTEGER NOT NULL DEFAULT 1,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (tenant_id, sku, location_id)
);
CREATE INDEX IF NOT EXISTS idx_crdt_replica_states_tenant ON crdt_replica_states(tenant_id);
