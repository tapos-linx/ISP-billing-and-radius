-- =============================================================================
-- Citus 12.1 + PostgreSQL 16: Subscribers Table with 128-Shard Distribution
-- Matches Laravel Model: Subscriber.php
-- =============================================================================

CREATE EXTENSION IF NOT EXISTS citus;
CREATE EXTENSION IF NOT EXISTS pgcrypto;

-- -----------------------------------------------------------------------------
-- 1. Reference Tables (Replicated to All Citus Worker Nodes for Fast Joins)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS tariffs (
    tariff_id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL,
    name VARCHAR(64) NOT NULL,
    rate_limit VARCHAR(64) NOT NULL, -- e.g. '20M/20M'
    price_bdt NUMERIC(10, 2) NOT NULL,
    validity_days INT NOT NULL DEFAULT 30,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);
SELECT create_reference_table('tariffs');

CREATE TABLE IF NOT EXISTS nas (
    id SERIAL PRIMARY KEY,
    nasname VARCHAR(128) NOT NULL UNIQUE,
    shortname VARCHAR(32),
    type VARCHAR(30) NOT NULL DEFAULT 'mikrotik',
    ports INT DEFAULT 1812,
    secret VARCHAR(128) NOT NULL,
    server VARCHAR(64),
    coa_port INT NOT NULL DEFAULT 3799,
    description VARCHAR(200),
    tenant_id INT NOT NULL DEFAULT 1,
    api_host VARCHAR(128),
    api_port INT DEFAULT 8728,
    api_username VARCHAR(64),
    api_password_encrypted TEXT,
    api_use_tls BOOLEAN DEFAULT TRUE,
    last_synced_at TIMESTAMPTZ,
    sync_status VARCHAR(32) DEFAULT 'pending'
);
SELECT create_reference_table('nas');

CREATE TABLE IF NOT EXISTS radgroupreply (
    id BIGSERIAL PRIMARY KEY,
    groupname VARCHAR(64) NOT NULL,
    attribute VARCHAR(64) NOT NULL,
    op CHAR(2) NOT NULL DEFAULT ':=',
    value VARCHAR(253) NOT NULL
);
SELECT create_reference_table('radgroupreply');

CREATE TABLE IF NOT EXISTS radgroupcheck (
    id SERIAL PRIMARY KEY,
    groupname VARCHAR(64) NOT NULL DEFAULT '',
    attribute VARCHAR(64) NOT NULL DEFAULT '',
    op CHAR(2) NOT NULL DEFAULT '==',
    value VARCHAR(253) NOT NULL DEFAULT ''
);
SELECT create_reference_table('radgroupcheck');

CREATE TABLE IF NOT EXISTS radusergroup (
    id SERIAL PRIMARY KEY,
    username VARCHAR(64) NOT NULL DEFAULT '',
    groupname VARCHAR(64) NOT NULL DEFAULT '',
    priority INT NOT NULL DEFAULT 1
);
SELECT create_reference_table('radusergroup');

CREATE TABLE IF NOT EXISTS radpostauth (
    id BIGSERIAL PRIMARY KEY,
    username VARCHAR(64) NOT NULL,
    pass VARCHAR(64) NOT NULL,
    reply VARCHAR(32) NOT NULL,
    authdate TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);
SELECT create_reference_table('radpostauth');

-- -----------------------------------------------------------------------------
-- 2. Distributed Core Tables (128 Shards Co-located on subscriber_id)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS subscribers (
    subscriber_id UUID NOT NULL DEFAULT gen_random_uuid(),
    tenant_id INT NOT NULL,
    tariff_id INT REFERENCES tariffs(tariff_id),
    username VARCHAR(64) NOT NULL,
    mac_address VARCHAR(17),
    vlan_id INT,
    bandwidth_profile VARCHAR(64),
    status VARCHAR(32) NOT NULL DEFAULT 'active', -- active | expired | suspended | vacation
    expires_at TIMESTAMPTZ NOT NULL DEFAULT (CURRENT_TIMESTAMP + INTERVAL '30 days'),
    grace_until TIMESTAMPTZ,
    vacation_until TIMESTAMPTZ,
    auto_pay_enabled BOOLEAN DEFAULT FALSE,
    pro_rata_balance NUMERIC(10, 2) DEFAULT 0.00,
    phone_verified_at TIMESTAMPTZ,
    portal_otp_hash VARCHAR(255),
    portal_otp_expires_at TIMESTAMPTZ,
    last_portal_login_at TIMESTAMPTZ,
    suspended_at TIMESTAMPTZ,
    dunning_state VARCHAR(32) DEFAULT 'active',
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (subscriber_id, tenant_id)
);
-- Distribute on subscriber_id with 128 shards, co-located with radcheck/radreply
SELECT create_distributed_table('subscribers', 'subscriber_id', shard_count := 128);
CREATE INDEX IF NOT EXISTS idx_subscribers_username ON subscribers (username);
CREATE INDEX IF NOT EXISTS idx_subscribers_status_exp ON subscribers (status, expires_at);
CREATE INDEX IF NOT EXISTS idx_subscribers_tenant_status ON subscribers (tenant_id, status);
CREATE INDEX IF NOT EXISTS idx_subscribers_tenant_expires ON subscribers (tenant_id, expires_at);
CREATE INDEX IF NOT EXISTS idx_subscribers_tenant_grace ON subscribers (tenant_id, grace_until);

CREATE TABLE IF NOT EXISTS radcheck (
    id BIGSERIAL,
    subscriber_id UUID NOT NULL,
    tenant_id INT NOT NULL DEFAULT 1,
    username VARCHAR(64) NOT NULL,
    attribute VARCHAR(64) NOT NULL DEFAULT 'SSHA-Password',
    op CHAR(2) NOT NULL DEFAULT ':=',
    value VARCHAR(253) NOT NULL,
    PRIMARY KEY (id, subscriber_id)
);
SELECT create_distributed_table('radcheck', 'subscriber_id', colocate_with := 'subscribers');
CREATE INDEX IF NOT EXISTS idx_radcheck_username ON radcheck (username);

CREATE TABLE IF NOT EXISTS radreply (
    id BIGSERIAL,
    subscriber_id UUID NOT NULL,
    tenant_id INT NOT NULL DEFAULT 1,
    username VARCHAR(64) NOT NULL,
    attribute VARCHAR(64) NOT NULL,
    op CHAR(2) NOT NULL DEFAULT ':=',
    value VARCHAR(253) NOT NULL,
    PRIMARY KEY (id, subscriber_id)
);
SELECT create_distributed_table('radreply', 'subscriber_id', colocate_with := 'subscribers');
CREATE INDEX IF NOT EXISTS idx_radreply_username ON radreply (username);

CREATE TABLE IF NOT EXISTS invoices (
    invoice_id UUID NOT NULL DEFAULT gen_random_uuid(),
    subscriber_id UUID NOT NULL,
    tenant_id INT NOT NULL,
    subtotal_bdt NUMERIC(12, 2) NOT NULL DEFAULT 0.00,
    vat_rate_percent NUMERIC(5, 2) NOT NULL DEFAULT 5.00,
    vat_amount_bdt NUMERIC(12, 2) NOT NULL DEFAULT 0.00,
    total_bdt NUMERIC(12, 2) NOT NULL DEFAULT 0.00,
    amount_bdt NUMERIC(10, 2) NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'unpaid', -- unpaid | paid | overdue
    isp_bin_number VARCHAR(32),
    mushak_6_3_number VARCHAR(64),
    customer_bin_nid VARCHAR(32),
    due_date TIMESTAMPTZ NOT NULL,
    paid_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, invoice_id)
);
SELECT create_distributed_table('invoices', 'tenant_id', shard_count := 128);
CREATE INDEX IF NOT EXISTS idx_invoices_mushak ON invoices (mushak_6_3_number);
CREATE INDEX IF NOT EXISTS idx_invoices_status_due ON invoices (status, due_date);

CREATE TABLE IF NOT EXISTS btrc_audit_logs (
    id BIGSERIAL,
    subscriber_id UUID NOT NULL,
    actor_type VARCHAR(32) NOT NULL,
    action VARCHAR(64) NOT NULL,
    framed_ip INET,
    metadata JSONB,
    retained_until TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id, subscriber_id)
);
SELECT create_distributed_table('btrc_audit_logs', 'subscriber_id', colocate_with := 'subscribers');
CREATE INDEX IF NOT EXISTS idx_btrc_retention ON btrc_audit_logs (retained_until);

CREATE TABLE IF NOT EXISTS payment_webhooks (
    webhook_id UUID NOT NULL DEFAULT gen_random_uuid(),
    subscriber_id UUID NOT NULL,
    invoice_id UUID NOT NULL,
    tenant_id INT NOT NULL,
    gateway VARCHAR(32) NOT NULL, -- bkash | nagad | sslcommerz
    trx_id VARCHAR(128) NOT NULL,
    amount_bdt NUMERIC(10, 2) NOT NULL,
    hmac_verified BOOLEAN NOT NULL DEFAULT FALSE,
    processed_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, webhook_id)
);
SELECT create_distributed_table('payment_webhooks', 'tenant_id', shard_count := 128);
CREATE INDEX IF NOT EXISTS idx_payment_webhooks_trx ON payment_webhooks (tenant_id, gateway, trx_id);

CREATE TABLE IF NOT EXISTS failed_coa_jobs (
    id BIGSERIAL PRIMARY KEY,
    subscriber_id UUID NOT NULL,
    username VARCHAR(128) NOT NULL,
    nas_ip VARCHAR(64) NOT NULL,
    action VARCHAR(32) NOT NULL,
    error_reason TEXT,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS ont_devices (
    ont_id UUID NOT NULL DEFAULT gen_random_uuid(),
    subscriber_id UUID NOT NULL,
    serial_number VARCHAR(64) NOT NULL,
    olt_pon_port VARCHAR(64),
    rx_power_dbm NUMERIC(5, 2),
    tx_power_dbm NUMERIC(5, 2),
    tr069_device_id VARCHAR(128),
    last_seen_at TIMESTAMPTZ,
    PRIMARY KEY (ont_id, subscriber_id)
);
SELECT create_distributed_table('ont_devices', 'subscriber_id', colocate_with := 'subscribers');

-- -----------------------------------------------------------------------------
-- 3. Distributed RADIUS Accounting Table (128 Shards, Co-located with subscribers)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS radacct (
    radacctid BIGSERIAL,
    subscriber_id UUID NOT NULL,
    acctsessionid VARCHAR(64) NOT NULL,
    acctuniqueid VARCHAR(32) NOT NULL,
    username VARCHAR(64) NOT NULL,
    realm VARCHAR(64),
    nasipaddress INET NOT NULL,
    nasportid VARCHAR(32),
    nasporttype VARCHAR(32),
    acctstarttime TIMESTAMPTZ,
    acctupdatetime TIMESTAMPTZ,
    acctstoptime TIMESTAMPTZ,
    acctinterval INT,
    acctsessiontime BIGINT,
    acctauthentic VARCHAR(32),
    connectinfo_start VARCHAR(128),
    connectinfo_stop VARCHAR(128),
    acctinputoctets BIGINT DEFAULT 0,
    acctoutputoctets BIGINT DEFAULT 0,
    calledstationid VARCHAR(50),
    callingstationid VARCHAR(50),
    terminatecause VARCHAR(32),
    servicetype VARCHAR(32),
    framedprotocol VARCHAR(32),
    framedipaddress INET,
    framedipv6prefix INET,
    tenant_id INT NOT NULL,
    PRIMARY KEY (radacctid, subscriber_id)
);
SELECT create_distributed_table('radacct', 'subscriber_id', colocate_with := 'subscribers');
CREATE INDEX IF NOT EXISTS idx_radacct_user_start ON radacct (username, acctstarttime DESC);
CREATE INDEX IF NOT EXISTS idx_radacct_active_ip ON radacct (framedipaddress) WHERE acctstoptime IS NULL;

-- -----------------------------------------------------------------------------
-- 4. WireGuard Peers for Hardened FreeRADIUS
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS wireguard_peers (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    shortname VARCHAR(32) NOT NULL,
    wireguard_ip INET NOT NULL,
    public_key VARCHAR(128) NOT NULL,
    radius_secret_encrypted TEXT NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'active',
    last_handshake_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (tenant_id, wireguard_ip)
);
SELECT create_reference_table('wireguard_peers');

-- -----------------------------------------------------------------------------
-- 5. IP Allocations (for IPAM)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS ip_pools (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    name VARCHAR(64) NOT NULL,
    subnet INET NOT NULL,
    gateway INET,
    vlan_id INT,
    description TEXT,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);
SELECT create_reference_table('ip_pools');

CREATE TABLE IF NOT EXISTS ip_allocations (
    id BIGSERIAL,
    tenant_id INT NOT NULL DEFAULT 1,
    ip_pool_id INT REFERENCES ip_pools(id),
    subscriber_id UUID,
    ip_address INET NOT NULL,
    mac_address VARCHAR(17),
    status VARCHAR(32) NOT NULL DEFAULT 'allocated', -- allocated | released | reserved
    allocated_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    released_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id, tenant_id)
);
SELECT create_distributed_table('ip_allocations', 'tenant_id', shard_count := 128);
CREATE INDEX IF NOT EXISTS idx_ip_allocations_pool_ip ON ip_allocations (ip_pool_id, ip_address);
CREATE INDEX IF NOT EXISTS idx_ip_allocations_subscriber ON ip_allocations (subscriber_id);

-- -----------------------------------------------------------------------------
-- 6. Notification Tables
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS notification_templates (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    channel VARCHAR(32) NOT NULL, -- email, sms, whatsapp
    code VARCHAR(64) NOT NULL,
    subject VARCHAR(255),
    body TEXT NOT NULL,
    variables JSONB,
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (tenant_id, channel, code)
);
SELECT create_reference_table('notification_templates');

CREATE TABLE IF NOT EXISTS notification_logs (
    id BIGSERIAL,
    tenant_id INT NOT NULL DEFAULT 1,
    subscriber_id UUID,
    channel VARCHAR(32) NOT NULL,
    recipient VARCHAR(255) NOT NULL,
    template_code VARCHAR(64),
    content TEXT NOT NULL,
    status VARCHAR(32) DEFAULT 'queued', -- queued, sent, failed
    external_id VARCHAR(255),
    error_message TEXT,
    sent_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id, tenant_id)
);
SELECT create_distributed_table('notification_logs', 'tenant_id', shard_count := 128);
CREATE INDEX IF NOT EXISTS idx_notification_logs_subscriber ON notification_logs (subscriber_id);
CREATE INDEX IF NOT EXISTS idx_notification_logs_status ON notification_logs (tenant_id, channel, status);

-- -----------------------------------------------------------------------------
-- 7. Credit Notes
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS credit_notes (
    id SERIAL PRIMARY KEY,
    credit_note_number VARCHAR(64) UNIQUE NOT NULL,
    tenant_id INT NOT NULL DEFAULT 1,
    invoice_id UUID,
    subscriber_id UUID,
    subtotal_bdt NUMERIC(10, 2) NOT NULL,
    vat_bdt NUMERIC(10, 2) DEFAULT 0.00,
    total_bdt NUMERIC(10, 2) NOT NULL,
    reason TEXT NOT NULL,
    status VARCHAR(32) DEFAULT 'issued',
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);

-- -----------------------------------------------------------------------------
-- 8. Device Health Metrics (SNMP / ICMP Polling)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS device_health_metrics (
    id BIGSERIAL,
    tenant_id INT NOT NULL DEFAULT 1,
    device_type VARCHAR(32) NOT NULL, -- nas, olt, switch
    device_id VARCHAR(64) NOT NULL,
    cpu_usage_percent NUMERIC(5, 2),
    memory_usage_percent NUMERIC(5, 2),
    temperature_celsius NUMERIC(5, 2),
    ping_rtt_ms NUMERIC(8, 2),
    packet_loss_percent NUMERIC(5, 2),
    status VARCHAR(32) DEFAULT 'healthy',
    polled_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id, tenant_id)
);
SELECT create_distributed_table('device_health_metrics', 'tenant_id', shard_count := 128);
CREATE INDEX IF NOT EXISTS idx_device_health_polled ON device_health_metrics (polled_at DESC);
CREATE INDEX IF NOT EXISTS idx_device_health_device ON device_health_metrics (tenant_id, device_type, device_id);

-- -----------------------------------------------------------------------------
-- 9. Hotspot / Voucher Tables
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS hotspot_profiles (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    name VARCHAR(64) NOT NULL,
    duration_minutes INT NOT NULL,
    data_limit_mb INT,
    bandwidth_limit VARCHAR(32),
    price_bdt NUMERIC(10, 2) DEFAULT 0.00,
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);
SELECT create_reference_table('hotspot_profiles');

CREATE TABLE IF NOT EXISTS hotspot_vouchers (
    id BIGSERIAL,
    tenant_id INT NOT NULL DEFAULT 1,
    profile_id INT REFERENCES hotspot_profiles(id),
    code VARCHAR(32) NOT NULL,
    password VARCHAR(32) NOT NULL,
    status VARCHAR(32) DEFAULT 'unused', -- unused, active, consumed, expired
    subscriber_id UUID,
    activated_at TIMESTAMPTZ,
    expires_at TIMESTAMPTZ,
    consumed_data_mb BIGINT DEFAULT 0,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id, tenant_id),
    UNIQUE (tenant_id, code)
);
SELECT create_distributed_table('hotspot_vouchers', 'tenant_id', shard_count := 128);
CREATE INDEX IF NOT EXISTS idx_hotspot_vouchers_status ON hotspot_vouchers (status, expires_at);

-- -----------------------------------------------------------------------------
-- 10. CGNAT PBA Logs (RFC 6888 / BTRC Compliance)
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS cgnat_pba_logs (
    id BIGSERIAL,
    tenant_id INT NOT NULL DEFAULT 1,
    subscriber_id UUID,
    private_ip INET,
    public_ip INET,
    port_start INT NOT NULL,
    port_end INT NOT NULL,
    protocol VARCHAR(8) DEFAULT 'ALL',
    allocated_at TIMESTAMPTZ NOT NULL,
    deallocated_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id, tenant_id)
);
SELECT create_distributed_table('cgnat_pba_logs', 'tenant_id', shard_count := 256);
-- Composite index required by BTRC Lawful Intercept & RFC 6888 queries:
CREATE INDEX IF NOT EXISTS idx_cgnat_pba_lookup ON cgnat_pba_logs (public_ip, port_start, port_end, allocated_at);

-- -----------------------------------------------------------------------------
-- 11. Automated Encrypted Backup Runs
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS backup_runs (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    run_uuid UUID UNIQUE NOT NULL DEFAULT gen_random_uuid(),
    status VARCHAR(32) DEFAULT 'pending', -- pending, running, completed, failed
    file_path VARCHAR(255),
    checksum_sha256 VARCHAR(64),
    bytes_size BIGINT DEFAULT 0,
    started_at TIMESTAMPTZ,
    completed_at TIMESTAMPTZ,
    error_message TEXT,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_backup_runs_status ON backup_runs (tenant_id, status, created_at);

-- -----------------------------------------------------------------------------
-- 12. NOC Action Audits
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS noc_action_audits (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    user_id BIGINT,
    action VARCHAR(64) NOT NULL,
    target_type VARCHAR(64) NOT NULL,
    target_id VARCHAR(64) NOT NULL,
    reason TEXT,
    metadata JSONB,
    ip_address INET,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_noc_action_audits_action ON noc_action_audits (tenant_id, action);

-- -----------------------------------------------------------------------------
-- 13. AI Copilot Diagnostic Logs
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS copilot_diagnostic_logs (
    id BIGSERIAL,
    tenant_id INT NOT NULL DEFAULT 1,
    subscriber_id UUID,
    tool_name VARCHAR(64) NOT NULL,
    parameters JSONB,
    result JSONB,
    status VARCHAR(32) DEFAULT 'success',
    latency_ms INT DEFAULT 0,
    error_message TEXT,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id, tenant_id)
);
SELECT create_distributed_table('copilot_diagnostic_logs', 'tenant_id', shard_count := 128);
CREATE INDEX IF NOT EXISTS idx_copilot_logs_subscriber ON copilot_diagnostic_logs (tenant_id, subscriber_id);

-- -----------------------------------------------------------------------------
-- 14. Payment Webhook Idempotency Logs
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS payment_webhook_logs (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    subscriber_id UUID,
    gateway VARCHAR(32) NOT NULL,
    idempotency_key VARCHAR(128) NOT NULL,
    payload_hash VARCHAR(64) NOT NULL,
    payload JSONB NOT NULL,
    status VARCHAR(32) DEFAULT 'processed',
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (tenant_id, gateway, idempotency_key)
);

-- -----------------------------------------------------------------------------
-- 15. Dunning Events
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS dunning_events (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    subscriber_id UUID NOT NULL,
    invoice_id UUID NOT NULL,
    stage VARCHAR(32) NOT NULL, -- grace_active, late_fee_applied, suspended
    fee_assessed_bdt NUMERIC(10, 2) DEFAULT 0.00,
    notes TEXT,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_dunning_subscriber ON dunning_events (subscriber_id);
CREATE INDEX IF NOT EXISTS idx_dunning_invoice ON dunning_events (invoice_id);

-- -----------------------------------------------------------------------------
-- 16. FUP Quota / Data Topups
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS fup_quotas (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    subscriber_id UUID NOT NULL,
    cycle_start DATE NOT NULL,
    cycle_end DATE NOT NULL,
    quota_bytes BIGINT NOT NULL,
    used_bytes BIGINT DEFAULT 0,
    status VARCHAR(32) DEFAULT 'active',
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (subscriber_id, cycle_start)
);

CREATE TABLE IF NOT EXISTS data_topups (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    subscriber_id UUID NOT NULL,
    amount_mb INT NOT NULL,
    price_bdt NUMERIC(10, 2) NOT NULL,
    status VARCHAR(32) DEFAULT 'active',
    expires_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);

-- -----------------------------------------------------------------------------
-- 17. Time of Day Profiles
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS time_of_day_profiles (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    name VARCHAR(64) NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    bandwidth_boost VARCHAR(32), -- e.g. '50M/50M'
    days_of_week VARCHAR(14) DEFAULT '1,2,3,4,5,6,7',
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);

-- -----------------------------------------------------------------------------
-- 18. NetFlow Records
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS netflow_records (
    id BIGSERIAL,
    tenant_id INT NOT NULL DEFAULT 1,
    src_ip INET,
    dst_ip INET,
    src_port INT,
    dst_port INT,
    protocol INT,
    bytes BIGINT,
    packets INT,
    start_time TIMESTAMPTZ,
    end_time TIMESTAMPTZ,
    PRIMARY KEY (id, tenant_id)
);
SELECT create_distributed_table('netflow_records', 'tenant_id', shard_count := 256);

-- -----------------------------------------------------------------------------
-- 19. Helpdesk / Ticketing
-- -----------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS tickets (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    subscriber_id UUID,
    subject VARCHAR(255) NOT NULL,
    description TEXT NOT NULL,
    status VARCHAR(32) DEFAULT 'open', -- open, in_progress, resolved, closed
    priority VARCHAR(16) DEFAULT 'normal', -- low, normal, high, critical
    assigned_to BIGINT,
    sla_id BIGINT,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS ticket_comments (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    ticket_id BIGINT NOT NULL,
    user_id BIGINT,
    comment TEXT NOT NULL,
    is_internal BOOLEAN DEFAULT FALSE,
    created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS ticket_slas (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    name VARCHAR(64) NOT NULL,
    response_time_minutes INT,
    resolution_time_minutes INT,
    is_active BOOLEAN DEFAULT TRUE
);

CREATE TABLE IF NOT EXISTS ticket_canned_replies (
    id SERIAL PRIMARY KEY,
    tenant_id INT NOT NULL DEFAULT 1,
    title VARCHAR(128) NOT NULL,
    content TEXT NOT NULL,
    is_active BOOLEAN DEFAULT TRUE
);

-- -----------------------------------------------------------------------------
-- 20. Dunning Event Migration (add columns to subscribers table)
-- -----------------------------------------------------------------------------

-- The dunning_state, suspended_at, grace_until columns are already included in the subscribers table above.
-- This section is a reminder that these columns must exist for the DunningPipelineService to function.

-- -----------------------------------------------------------------------------
-- 21. Wave 1B Pre-Auth / Webhook / M2M Tenant Resolver Functions (SECURITY DEFINER)
-- -----------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION public.resolve_invoice_tenant_id(p_invoice_id uuid)
RETURNS integer
LANGUAGE plpgsql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
DECLARE
    v_tenant_id integer;
BEGIN
    SELECT i.tenant_id
      INTO v_tenant_id
      FROM public.invoices AS i
     WHERE i.invoice_id = p_invoice_id
     LIMIT 1;

    RETURN v_tenant_id;
END;
$$;

CREATE OR REPLACE FUNCTION public.resolve_subscriber_tenant_id(p_subscriber_id uuid)
RETURNS integer
LANGUAGE plpgsql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
DECLARE
    v_tenant_id integer;
BEGIN
    SELECT s.tenant_id
      INTO v_tenant_id
      FROM public.subscribers AS s
     WHERE s.subscriber_id = p_subscriber_id
     LIMIT 1;

    RETURN v_tenant_id;
END;
$$;

CREATE OR REPLACE FUNCTION public.verify_invoice_subscriber_binding(p_invoice_id uuid, p_subscriber_id uuid)
RETURNS integer
LANGUAGE plpgsql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
DECLARE
    v_tenant_id integer;
BEGIN
    SELECT i.tenant_id
      INTO v_tenant_id
      FROM public.invoices AS i
     WHERE i.invoice_id = p_invoice_id
       AND i.subscriber_id = p_subscriber_id
     LIMIT 1;

    RETURN v_tenant_id;
END;
$$;

CREATE OR REPLACE FUNCTION public.resolve_voucher_tenant_id(p_code text)
RETURNS integer
LANGUAGE plpgsql
STABLE
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
DECLARE
    v_tenant_id integer;
BEGIN
    SELECT v.tenant_id
      INTO v_tenant_id
      FROM public.hotspot_vouchers AS v
     WHERE v.code = p_code
     LIMIT 1;

    RETURN v_tenant_id;
END;
$$;

REVOKE ALL ON FUNCTION public.resolve_invoice_tenant_id(uuid) FROM PUBLIC;
REVOKE ALL ON FUNCTION public.resolve_subscriber_tenant_id(uuid) FROM PUBLIC;
REVOKE ALL ON FUNCTION public.verify_invoice_subscriber_binding(uuid, uuid) FROM PUBLIC;
REVOKE ALL ON FUNCTION public.resolve_voucher_tenant_id(text) FROM PUBLIC;

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'isp_app') THEN
        GRANT EXECUTE ON FUNCTION public.resolve_invoice_tenant_id(uuid) TO isp_app;
        GRANT EXECUTE ON FUNCTION public.resolve_subscriber_tenant_id(uuid) TO isp_app;
        GRANT EXECUTE ON FUNCTION public.verify_invoice_subscriber_binding(uuid, uuid) TO isp_app;
        GRANT EXECUTE ON FUNCTION public.resolve_voucher_tenant_id(text) TO isp_app;
    END IF;
END $$;

-- -----------------------------------------------------------------------------
-- End of init-citus-subscribers.sql
-- Apply with: psql -h citus_master -U isp_admin -d isp_bss_oss -f init-citus-subscribers.sql
-- =============================================================================