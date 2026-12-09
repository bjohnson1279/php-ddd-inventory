-- Autonomous Inventory Execution Logs Table (Roadmap 6.6)
CREATE TABLE IF NOT EXISTS autonomous_execution_logs (
    id VARCHAR(64) PRIMARY KEY,
    tenant_id VARCHAR(128) NOT NULL,
    sku VARCHAR(128) NOT NULL,
    action VARCHAR(64) NOT NULL,
    quantity INTEGER NOT NULL,
    mode VARCHAR(32) NOT NULL DEFAULT 'HUMAN_IN_THE_LOOP',
    status VARCHAR(32) NOT NULL DEFAULT 'PENDING_APPROVAL',
    trigger_source VARCHAR(32) NOT NULL DEFAULT 'MANUAL',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    decided_at TIMESTAMP NULL
);
CREATE INDEX IF NOT EXISTS idx_autonomous_execution_logs_tenant ON autonomous_execution_logs(tenant_id);
