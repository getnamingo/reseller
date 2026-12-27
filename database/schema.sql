SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS schema_migrations (
    version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    applied_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS resellers (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    username VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    display_name VARCHAR(255) NOT NULL DEFAULT '',
    company VARCHAR(255) NOT NULL DEFAULT '',
    email VARCHAR(254) NOT NULL DEFAULT '',
    phone VARCHAR(32) NOT NULL DEFAULT '',
    address VARCHAR(2000) NOT NULL DEFAULT '',
    country_code CHAR(2) NOT NULL DEFAULT '',
    company_number VARCHAR(64) NOT NULL DEFAULT '',
    vat_number VARCHAR(32) NOT NULL DEFAULT '',
    billing_email VARCHAR(254) NOT NULL DEFAULT '',
    billing_city VARCHAR(128) NOT NULL DEFAULT '',
    billing_postcode VARCHAR(32) NOT NULL DEFAULT '',
    invoice_tax_mode VARCHAR(24) NOT NULL DEFAULT 'unconfigured',
    invoice_vat_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    invoice_tax_note VARCHAR(1000) NOT NULL DEFAULT '',
    password_hash VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    role TINYINT UNSIGNED NOT NULL DEFAULT 1,
    status ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    failed_logins SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT chk_reseller_role CHECK (role IN (0, 1)),
    CONSTRAINT chk_reseller_currency CHECK (currency REGEXP '^[A-Z]{3}$')
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS wallets (
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    available_balance DECIMAL(19,4) UNSIGNED NOT NULL DEFAULT 0.0000,
    held_balance DECIMAL(19,4) UNSIGNED NOT NULL DEFAULT 0.0000,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_wallet_reseller FOREIGN KEY (reseller_id) REFERENCES resellers(id),
    CONSTRAINT chk_wallet_currency CHECK (currency REGEXP '^[A-Z]{3}$')
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS auth_tokens (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    token_hash BINARY(32) NOT NULL UNIQUE,
    expires_at DATETIME(6) NOT NULL,
    last_used_at DATETIME(6) NULL,
    revoked_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    CONSTRAINT fk_token_reseller FOREIGN KEY (reseller_id) REFERENCES resellers(id),
    INDEX idx_token_expiry (expires_at),
    INDEX idx_token_reseller (reseller_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS registries (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    name VARCHAR(128) NOT NULL,
    profile VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    config_nonce BINARY(24) NOT NULL,
    config_cipher MEDIUMBLOB NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    INDEX idx_registry_enabled (enabled)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS reseller_registries (
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (reseller_id, registry_id),
    CONSTRAINT fk_rr_reseller FOREIGN KEY (reseller_id) REFERENCES resellers(id),
    CONSTRAINT fk_rr_registry FOREIGN KEY (registry_id) REFERENCES registries(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS registry_tlds (
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    tld VARCHAR(247) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (registry_id, tld),
    CONSTRAINT fk_tld_registry FOREIGN KEY (registry_id) REFERENCES registries(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS reseller_tlds (
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    tld VARCHAR(247) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (reseller_id, registry_id, tld),
    CONSTRAINT fk_rt_access FOREIGN KEY (reseller_id, registry_id) REFERENCES reseller_registries(reseller_id, registry_id),
    CONSTRAINT fk_rt_tld FOREIGN KEY (registry_id, tld) REFERENCES registry_tlds(registry_id, tld)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS auth_login_limits (
    ip_hash BINARY(32) PRIMARY KEY,
    window_started DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    attempts INT UNSIGNED NOT NULL DEFAULT 1,
    INDEX idx_login_window (window_started)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS registry_prices (
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '00000000-0000-0000-0000-000000000000',
    command VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    tld VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    period TINYINT UNSIGNED NOT NULL DEFAULT 0,
    amount DECIMAL(19,4) UNSIGNED NOT NULL,
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (registry_id, reseller_id, command, tld, period),
    CONSTRAINT fk_price_registry FOREIGN KEY (registry_id) REFERENCES registries(id),
    CONSTRAINT chk_price_currency CHECK (currency REGEXP '^[A-Z]{3}$')
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS object_ownership (
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    object_type ENUM('domain', 'contact', 'host') NOT NULL,
    object_name VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 0,
    domain_state ENUM('active', 'deleted') NOT NULL DEFAULT 'active',
    next_check_at DATETIME(6) NULL,
    check_until DATETIME(6) NULL,
    job_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    PRIMARY KEY (registry_id, object_type, object_name),
    INDEX idx_ownership_job (job_id),
    INDEX idx_ownership_check (domain_state, next_check_at, check_until),
    CONSTRAINT fk_ownership_registry FOREIGN KEY (registry_id) REFERENCES registries(id),
    CONSTRAINT fk_ownership_reseller FOREIGN KEY (reseller_id) REFERENCES resellers(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS epp_jobs (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    command VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    idempotency_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_hash BINARY(32) NOT NULL,
    request_nonce BINARY(24) NOT NULL,
    request_cipher MEDIUMBLOB NOT NULL,
    response_nonce BINARY(24) NULL,
    response_cipher MEDIUMBLOB NULL,
    status ENUM('queued', 'processing', 'succeeded', 'rejected', 'unknown', 'pending') NOT NULL DEFAULT 'queued',
    epp_code SMALLINT UNSIGNED NULL,
    parent_job_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    next_attempt_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    dispatch_until DATETIME(6) NULL,
    reconcile_at DATETIME(6) NULL,
    last_error VARCHAR(255) NULL,
    price DECIMAL(19,4) UNSIGNED NOT NULL DEFAULT 0.0000,
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    started_at DATETIME(6) NULL,
    finished_at DATETIME(6) NULL,
    UNIQUE KEY uq_job_idempotency (reseller_id, idempotency_key),
    INDEX idx_job_dispatch (status, next_attempt_at, dispatch_until),
    INDEX idx_job_reconcile (status, reconcile_at, dispatch_until),
    INDEX idx_job_parent (parent_job_id),
    INDEX idx_job_registry_status (registry_id, status),
    INDEX idx_job_reseller_created (reseller_id, created_at),
    CONSTRAINT fk_job_reseller FOREIGN KEY (reseller_id) REFERENCES resellers(id),
    CONSTRAINT fk_job_registry FOREIGN KEY (registry_id) REFERENCES registries(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS deposit_requests (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    client_reference VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    amount DECIMAL(19,4) UNSIGNED NOT NULL,
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    decided_at DATETIME(6) NULL,
    UNIQUE KEY uq_deposit_reference (reseller_id, client_reference),
    INDEX idx_deposit_status (status, created_at),
    CONSTRAINT fk_deposit_reseller FOREIGN KEY (reseller_id) REFERENCES resellers(id),
    CONSTRAINT chk_deposit_amount CHECK (amount > 0),
    CONSTRAINT chk_deposit_currency CHECK (currency REGEXP '^[A-Z]{3}$')
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ledger_entries (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    job_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    deposit_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    kind ENUM('deposit', 'hold', 'charge', 'release', 'adjustment') NOT NULL,
    available_delta DECIMAL(19,4) NOT NULL,
    held_delta DECIMAL(19,4) NOT NULL,
    available_after DECIMAL(19,4) UNSIGNED NOT NULL,
    held_after DECIMAL(19,4) UNSIGNED NOT NULL,
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    description VARCHAR(255) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_ledger_job_kind (job_id, kind),
    UNIQUE KEY uq_ledger_deposit_kind (deposit_id, kind),
    INDEX idx_ledger_reseller_created (reseller_id, created_at),
    CONSTRAINT fk_ledger_reseller FOREIGN KEY (reseller_id) REFERENCES resellers(id),
    CONSTRAINT fk_ledger_job FOREIGN KEY (job_id) REFERENCES epp_jobs(id),
    CONSTRAINT fk_ledger_deposit FOREIGN KEY (deposit_id) REFERENCES deposit_requests(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audit_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    action VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    target_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    target_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ip_hash BINARY(32) NULL,
    metadata_json JSON NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX idx_audit_reseller_created (reseller_id, created_at),
    INDEX idx_audit_action_created (action, created_at)
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('001_initial');

INSERT IGNORE INTO schema_migrations (version) VALUES ('002_ownership_pricing');

INSERT IGNORE INTO schema_migrations (version) VALUES ('003_foundry_panel');

INSERT IGNORE INTO schema_migrations (version) VALUES ('004_lifecycle_queue');
INSERT IGNORE INTO schema_migrations (version) VALUES ('005_account_details');

CREATE TABLE IF NOT EXISTS panel_contacts (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    data_nonce VARBINARY(24) NULL,
    data_cipher LONGBLOB NULL,
    registries JSON NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX idx_panel_contacts_owner (reseller_id, created_at),
    CONSTRAINT fk_panel_contact_owner FOREIGN KEY (reseller_id) REFERENCES resellers(id)
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('006_contacts');

CREATE TABLE IF NOT EXISTS panel_domain_operations (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    batch_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    domainname VARCHAR(253) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'prepared',
    data_nonce VARBINARY(24) NOT NULL,
    data_cipher LONGBLOB NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX idx_panel_domain_batch (reseller_id, batch_id),
    INDEX idx_panel_domain_object (reseller_id, registry_id, domainname, created_at),
    INDEX idx_panel_domain_progress (reseller_id, status),
    CONSTRAINT fk_panel_domain_owner FOREIGN KEY (reseller_id) REFERENCES resellers(id),
    CONSTRAINT fk_panel_domain_registry FOREIGN KEY (registry_id) REFERENCES registries(id)
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('007_panel_domains');

CREATE TABLE IF NOT EXISTS domain_transfers (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    domainname VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    direction ENUM('incoming', 'outgoing') NOT NULL,
    observation_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    request_job_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    latest_job_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    tr_status VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    requested_at VARCHAR(64) NOT NULL DEFAULT '',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    INDEX idx_transfers_owner (reseller_id, created_at, id),
    INDEX idx_transfers_domain (registry_id, reseller_id, domainname, status),
    INDEX idx_transfers_job (latest_job_id),
    INDEX idx_transfers_request (request_job_id),
    CONSTRAINT fk_transfer_registry FOREIGN KEY (registry_id) REFERENCES registries(id),
    CONSTRAINT fk_transfer_reseller FOREIGN KEY (reseller_id) REFERENCES resellers(id)
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('008_transfers');

CREATE TABLE IF NOT EXISTS invoice_sequences (
    series VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    next_number BIGINT UNSIGNED NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS invoices (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    invoice_number VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    issued_at DATETIME(6) NOT NULL,
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    total DECIMAL(19,4) UNSIGNED NOT NULL,
    snapshot_nonce BINARY(24) NOT NULL,
    snapshot_cipher MEDIUMBLOB NOT NULL,
    status ENUM('prepared','issued') NOT NULL DEFAULT 'prepared',
    pdf_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    email_status ENUM('pending','sending','sent','unknown') NOT NULL DEFAULT 'pending',
    email_attempts INT UNSIGNED NOT NULL DEFAULT 0,
    emailed_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_invoice_period (reseller_id, period_start),
    INDEX idx_invoice_period (period_start, reseller_id),
    CONSTRAINT fk_invoice_reseller FOREIGN KEY (reseller_id) REFERENCES resellers(id)
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('009_invoicing');

CREATE TABLE IF NOT EXISTS support_tickets (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    assignee_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    subject_nonce BINARY(24) NOT NULL,
    subject_cipher VARBINARY(616) NOT NULL,
    status ENUM('open', 'closed') NOT NULL DEFAULT 'open',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX idx_support_owner (reseller_id, updated_at, id),
    INDEX idx_support_updated (updated_at, id),
    CONSTRAINT fk_support_owner FOREIGN KEY (reseller_id) REFERENCES resellers(id),
    CONSTRAINT fk_support_assignee FOREIGN KEY (assignee_id) REFERENCES resellers(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS support_messages (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    ticket_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    author_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    is_staff TINYINT(1) NOT NULL DEFAULT 0,
    body_nonce BINARY(24) NOT NULL,
    body_cipher BLOB NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX idx_support_messages (ticket_id, created_at, id),
    CONSTRAINT fk_support_ticket FOREIGN KEY (ticket_id) REFERENCES support_tickets(id),
    CONSTRAINT fk_support_author FOREIGN KEY (author_id) REFERENCES resellers(id)
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('010_support_tickets');

-- Cardo DNS storage. client_id matches the reseller UUID rather than Cardo's default numeric user ID.
CREATE TABLE IF NOT EXISTS zones (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    client_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    domain_name VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    provider_id VARCHAR(11) NULL,
    zoneId VARCHAR(255) NULL,
    config TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_dns_domain (domain_name),
    INDEX idx_dns_owner (client_id, domain_name),
    CONSTRAINT fk_dns_owner FOREIGN KEY (client_id) REFERENCES resellers(id),
    CONSTRAINT fk_dns_registry FOREIGN KEY (registry_id) REFERENCES registries(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS records (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    domain_id BIGINT NOT NULL,
    recordId VARCHAR(255) NULL,
    type VARCHAR(10) NOT NULL,
    host VARCHAR(255) NOT NULL,
    value TEXT NOT NULL,
    ttl INT NULL,
    priority INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_dns_records (domain_id, host, type, id),
    CONSTRAINT fk_dns_record_zone FOREIGN KEY (domain_id) REFERENCES zones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO schema_migrations (version) VALUES ('011_dns_hosting');

ALTER TABLE registries ADD COLUMN IF NOT EXISTS signup_public TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE registry_tlds ADD COLUMN IF NOT EXISTS signup_public TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS panel_account_security (
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    recovery_email VARCHAR(254) NOT NULL,
    terms_sha256 BINARY(32) NULL,
    privacy_sha256 BINARY(32) NULL,
    accepted_at DATETIME(6) NULL,
    CONSTRAINT fk_panel_security_account FOREIGN KEY (reseller_id) REFERENCES resellers(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS panel_account_links (
    token_hash BINARY(32) PRIMARY KEY,
    purpose ENUM('verify-email', 'reset-password', 'confirm-recovery-email') NOT NULL,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    email VARCHAR(254) NOT NULL,
    account_guard BINARY(32) NULL,
    expires_at DATETIME(6) NOT NULL,
    INDEX idx_panel_link_expiry (expires_at),
    CONSTRAINT fk_panel_link_account FOREIGN KEY (reseller_id) REFERENCES resellers(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS panel_auth_limits (
    bucket_hash BINARY(32) PRIMARY KEY,
    window_started DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    attempts INT UNSIGNED NOT NULL DEFAULT 1,
    INDEX idx_panel_auth_window (window_started)
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('012_panel_accounts');

ALTER TABLE panel_domain_operations
    ADD COLUMN IF NOT EXISTS order_price DECIMAL(19,4) UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS order_currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NULL;

CREATE TABLE IF NOT EXISTS wallet_payments (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    order_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    gateway VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    amount DECIMAL(19,4) UNSIGNED NOT NULL,
    minor_units INT UNSIGNED NOT NULL,
    currency CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status ENUM('open', 'expired', 'paid', 'refund_pending', 'refunded', 'refund_failed') NOT NULL DEFAULT 'open',
    provider_session VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
    checkout_url VARCHAR(2048) CHARACTER SET ascii COLLATE ascii_bin NULL,
    provider_payment VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
    refund_requested_at DATETIME(6) NULL,
    provider_refund VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_payment_session (gateway, provider_session),
    UNIQUE KEY uq_payment_provider_payment (gateway, provider_payment),
    UNIQUE KEY uq_payment_provider_refund (gateway, provider_refund),
    INDEX idx_payment_account (reseller_id, created_at),
    INDEX idx_payment_order (order_id, created_at),
    CONSTRAINT fk_payment_account FOREIGN KEY (reseller_id) REFERENCES resellers(id),
    CONSTRAINT fk_payment_order FOREIGN KEY (order_id) REFERENCES panel_domain_operations(id)
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('013_wallet_payments');

ALTER TABLE resellers
    ADD COLUMN IF NOT EXISTS billing_type ENUM('company', 'individual') NOT NULL DEFAULT 'company';

ALTER TABLE epp_jobs
    ADD COLUMN IF NOT EXISTS billing_cycle ENUM('monthly', 'purchase') NOT NULL DEFAULT 'monthly',
    ADD COLUMN IF NOT EXISTS purchase_billing_nonce BINARY(24) NULL,
    ADD COLUMN IF NOT EXISTS purchase_billing_cipher MEDIUMBLOB NULL,
    ADD INDEX IF NOT EXISTS idx_job_purchase_billing (billing_cycle, status, id);

ALTER TABLE invoices
    ADD COLUMN IF NOT EXISTS purchase_job_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN IF NOT EXISTS document_type ENUM('invoice', 'receipt') NOT NULL DEFAULT 'invoice',
    ADD COLUMN IF NOT EXISTS monthly_period DATE NULL;

UPDATE invoices SET monthly_period = period_start WHERE purchase_job_id IS NULL AND monthly_period IS NULL;

ALTER TABLE invoices
    ADD UNIQUE INDEX IF NOT EXISTS uq_invoice_monthly (reseller_id, monthly_period),
    ADD UNIQUE INDEX IF NOT EXISTS uq_invoice_purchase (purchase_job_id),
    ADD CONSTRAINT fk_invoice_purchase FOREIGN KEY IF NOT EXISTS (purchase_job_id) REFERENCES epp_jobs(id),
    DROP INDEX IF EXISTS uq_invoice_period;

INSERT IGNORE INTO schema_migrations (version) VALUES ('014_purchase_invoices');


CREATE TABLE IF NOT EXISTS panel_totp (
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    secret_nonce BINARY(24) NOT NULL,
    secret_cipher VARBINARY(128) NOT NULL,
    last_step BIGINT UNSIGNED NOT NULL,
    CONSTRAINT fk_totp_account FOREIGN KEY (reseller_id) REFERENCES resellers(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS panel_passkeys (
    id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    credential_hash BINARY(32) NOT NULL UNIQUE,
    credential_id VARBINARY(1023) NOT NULL,
    public_key TEXT CHARACTER SET ascii NOT NULL,
    sign_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
    backup_eligible TINYINT(1) NOT NULL,
    label VARCHAR(80) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    last_used_at DATETIME(6) NULL,
    INDEX idx_panel_passkey_account (reseller_id),
    CONSTRAINT fk_passkey_account FOREIGN KEY (reseller_id) REFERENCES resellers(id)
) ENGINE=InnoDB;

ALTER TABLE auth_tokens
    ADD COLUMN IF NOT EXISTS api_label VARCHAR(80) NULL,
    ADD COLUMN IF NOT EXISTS api_scope ENUM('read', 'full') NULL;

INSERT IGNORE INTO schema_migrations (version) VALUES ('015_panel_mfa');


CREATE TABLE IF NOT EXISTS panel_totp_recovery_codes (
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    code_hash BINARY(32) NOT NULL,
    PRIMARY KEY (reseller_id, code_hash),
    CONSTRAINT fk_totp_recovery_factor FOREIGN KEY (reseller_id) REFERENCES panel_totp(reseller_id) ON DELETE CASCADE
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('016_totp_recovery_codes');

ALTER TABLE resellers
    ADD COLUMN IF NOT EXISTS auto_renew_domains TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS renewal_reminders TINYINT(1) NOT NULL DEFAULT 1;

ALTER TABLE object_ownership
    ADD COLUMN IF NOT EXISTS auto_renew_override TINYINT(1) NULL,
    ADD COLUMN IF NOT EXISTS domain_expires_on DATE NULL,
    ADD COLUMN IF NOT EXISTS expiry_checked_at DATETIME(6) NULL,
    ADD COLUMN IF NOT EXISTS expiry_refresh_at DATETIME(6) NULL,
    ADD INDEX IF NOT EXISTS idx_domain_expiry (object_type, active, domain_state, domain_expires_on),
    ADD INDEX IF NOT EXISTS idx_domain_expiry_refresh (object_type, active, domain_state, expiry_refresh_at);

CREATE TABLE IF NOT EXISTS domain_renewal_cycles (
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    domainname VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expires_on DATE NOT NULL,
    job_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    failure_code VARCHAR(64) NULL,
    retry_at DATETIME(6) NULL,
    month_notice_at DATETIME(6) NULL,
    week_notice_at DATETIME(6) NULL,
    expired_notice_at DATETIME(6) NULL,
    problem_notice_at DATETIME(6) NULL,
    notice_retry_at DATETIME(6) NULL,
    reported_status VARCHAR(16) NULL,
    PRIMARY KEY (reseller_id, registry_id, domainname, expires_on),
    INDEX idx_renewal_cycle_job (job_id),
    CONSTRAINT fk_renewal_cycle_account FOREIGN KEY (reseller_id) REFERENCES resellers(id),
    CONSTRAINT fk_renewal_cycle_registry FOREIGN KEY (registry_id) REFERENCES registries(id),
    CONSTRAINT fk_renewal_cycle_job FOREIGN KEY (job_id) REFERENCES epp_jobs(id)
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('017_domain_renewals');

CREATE TABLE IF NOT EXISTS public_domain_checks (
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    domainname VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    result ENUM('available', 'unavailable', 'unknown') NULL,
    expires_at DATETIME(6) NOT NULL,
    dispatch_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    dispatched_until DATETIME(6) NULL,
    PRIMARY KEY (registry_id, domainname),
    INDEX idx_public_check_expiry (expires_at),
    INDEX idx_public_check_dispatch (dispatch_id),
    CONSTRAINT fk_public_check_registry FOREIGN KEY (registry_id) REFERENCES registries(id) ON DELETE CASCADE
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('018_public_storefront');

ALTER TABLE registry_tlds
    ADD COLUMN IF NOT EXISTS escrow_required BOOLEAN NOT NULL DEFAULT FALSE;

ALTER TABLE resellers
    ADD COLUMN IF NOT EXISTS registrant_state VARCHAR(128) NOT NULL DEFAULT '';

CREATE TABLE IF NOT EXISTS one_registration_snapshots (
    automation_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    registry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    object_type ENUM('domain', 'contact', 'host') NOT NULL DEFAULT 'domain',
    domain_name VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reseller_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    registrar_expires_at DATETIME(6) NULL,
    creation_date DATETIME(6) NULL,
    contact_id VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NULL,
    registrant_name VARCHAR(255) NULL,
    registrant_organization VARCHAR(255) NULL,
    registrant_street VARCHAR(1000) NULL,
    registrant_city VARCHAR(128) NULL,
    registrant_state VARCHAR(128) NULL,
    registrant_postal_code VARCHAR(32) NULL,
    registrant_country CHAR(2) NULL,
    registrant_phone VARCHAR(32) NULL,
    registrant_email VARCHAR(254) NULL,
    public_rdds JSON NULL,
    next_sync_at DATETIME(6) NULL,
    UNIQUE KEY one_registration_owner (registry_id, domain_name),
    INDEX one_registration_contact (registry_id, reseller_id, contact_id),
    CONSTRAINT one_registration_domain_type CHECK (object_type = 'domain'),
    CONSTRAINT fk_one_registration_ownership FOREIGN KEY (registry_id, object_type, domain_name)
        REFERENCES object_ownership (registry_id, object_type, object_name) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS one_registrar_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    domain_id BIGINT UNSIGNED NULL,
    domain VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    type VARCHAR(40) NOT NULL,
    recipient VARCHAR(255) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    metadata JSON NOT NULL,
    sent_at DATETIME(6) NOT NULL,
    INDEX one_notice_domain (domain_id, type, sent_at),
    INDEX one_notice_type (type, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- NULL means an existing thin registration still needs a verified source.
ALTER TABLE one_registration_snapshots
    ADD COLUMN IF NOT EXISTS thin_registrant ENUM('account','contact') NULL;

CREATE OR REPLACE VIEW one_registration_feed AS
SELECT f.automation_id, f.registry_id, f.domain_name, f.reseller_id, f.registrar_expires_at,
       f.creation_date, f.public_rdds,
       CASE WHEN g.profile <> 'VRSN' OR (f.thin_registrant = 'contact' AND f.registrar_expires_at IS NOT NULL) THEN f.registrant_name ELSE COALESCE(NULLIF(TRIM(a.display_name), ''), TRIM(a.company)) END AS registrant_name,
       CASE WHEN g.profile <> 'VRSN' OR (f.thin_registrant = 'contact' AND f.registrar_expires_at IS NOT NULL) THEN f.registrant_organization ELSE a.company END AS registrant_organization,
       CASE WHEN g.profile <> 'VRSN' OR (f.thin_registrant = 'contact' AND f.registrar_expires_at IS NOT NULL) THEN f.registrant_street ELSE a.address END AS registrant_street,
       CASE WHEN g.profile <> 'VRSN' OR (f.thin_registrant = 'contact' AND f.registrar_expires_at IS NOT NULL) THEN f.registrant_city ELSE a.billing_city END AS registrant_city,
       CASE WHEN g.profile <> 'VRSN' OR (f.thin_registrant = 'contact' AND f.registrar_expires_at IS NOT NULL) THEN f.registrant_state ELSE a.registrant_state END AS registrant_state,
       CASE WHEN g.profile <> 'VRSN' OR (f.thin_registrant = 'contact' AND f.registrar_expires_at IS NOT NULL) THEN f.registrant_postal_code ELSE a.billing_postcode END AS registrant_postal_code,
       CASE WHEN g.profile <> 'VRSN' OR (f.thin_registrant = 'contact' AND f.registrar_expires_at IS NOT NULL) THEN f.registrant_country ELSE a.country_code END AS registrant_country,
       CASE WHEN g.profile <> 'VRSN' OR (f.thin_registrant = 'contact' AND f.registrar_expires_at IS NOT NULL) THEN f.registrant_phone ELSE a.phone END AS registrant_phone,
       CASE WHEN g.profile <> 'VRSN' OR (f.thin_registrant = 'contact' AND f.registrar_expires_at IS NOT NULL) THEN f.registrant_email ELSE a.email END AS registrant_email
FROM one_registration_snapshots f
JOIN registries g ON g.id = f.registry_id
LEFT JOIN resellers a ON a.id = f.reseller_id AND f.thin_registrant = 'account' AND f.registrar_expires_at IS NOT NULL;

CREATE VIEW IF NOT EXISTS one_escrow_domains AS
SELECT o.object_name AS domain_name, f.registrar_expires_at,
       f.registrant_name, f.registrant_organization, f.registrant_street,
       f.registrant_city, f.registrant_state, f.registrant_postal_code,
       f.registrant_country, f.registrant_phone, f.registrant_email
FROM object_ownership o
JOIN registry_tlds t ON t.registry_id = o.registry_id
    AND t.tld = SUBSTRING_INDEX(o.object_name, '.', -1) AND t.escrow_required = TRUE
LEFT JOIN one_registration_feed f ON f.registry_id = o.registry_id
    AND f.domain_name = o.object_name AND f.reseller_id = o.reseller_id
WHERE o.object_type = 'domain' AND o.active = 1;

CREATE VIEW IF NOT EXISTS one_rdds_domains AS
SELECT o.object_name AS domain_name, o.domain_expires_on, f.public_rdds
FROM object_ownership o
LEFT JOIN one_registration_feed f ON f.registry_id = o.registry_id
    AND f.domain_name = o.object_name AND f.reseller_id = o.reseller_id
WHERE o.object_type = 'domain' AND o.active = 1 AND o.domain_state = 'active';

INSERT IGNORE INTO schema_migrations (version) VALUES ('019_one_registration_feed');

CREATE TABLE IF NOT EXISTS domain_validation (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    backend VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    domain_id BIGINT UNSIGNED NOT NULL,
    domain_name VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    verification_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    contact_data_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    registrant_data_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    trigger_type VARCHAR(32) NOT NULL,
    triggered_at DATETIME(6) NOT NULL,
    deadline_at DATETIME(6) NOT NULL,
    status ENUM('pending', 'suspended', 'verified', 'inactive') NOT NULL DEFAULT 'pending',
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    token_issued_at DATETIME(6) NULL,
    email_sent_at DATETIME(6) NULL,
    reminder_sent_at DATETIME(6) NULL,
    verified_at DATETIME(6) NULL,
    verification_method VARCHAR(32) NULL,
    verification_note TEXT NULL,
    client_hold_added TINYINT(1) NOT NULL DEFAULT 0,
    client_transfer_prohibited_added TINYINT(1) NOT NULL DEFAULT 0,
    suspended_at DATETIME(6) NULL,
    restored_at DATETIME(6) NULL,
    last_error TEXT NULL,
    is_current TINYINT(1) NULL DEFAULT 1,
    ended_at DATETIME(6) NULL,
    UNIQUE KEY one_validation_current (backend, domain_id, is_current),
    INDEX one_validation_verified (verification_key, registrant_data_hash, verified_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE epp_jobs
    ADD COLUMN IF NOT EXISTS validation_write_intent TINYINT(1) NOT NULL DEFAULT 0;

INSERT IGNORE INTO schema_migrations (version) VALUES ('020_domain_validation');

-- Existing tickets remain general/normal and must not trigger a historical mail campaign.
ALTER TABLE support_tickets
    ADD COLUMN IF NOT EXISTS priority ENUM('normal', 'high', 'urgent') NOT NULL DEFAULT 'normal',
    ADD COLUMN IF NOT EXISTS category ENUM('general', 'domains', 'billing', 'technical', 'abuse', 'urs') NOT NULL DEFAULT 'general',
    ADD COLUMN IF NOT EXISTS notify_staff TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS notify_owner TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS notify_after DATETIME(6) NULL,
    ADD INDEX IF NOT EXISTS idx_support_notify (notify_after);

-- Enable notifications only for new inserts, including tickets opened by external automation.
ALTER TABLE support_tickets
    ALTER COLUMN notify_staff SET DEFAULT 1,
    ALTER COLUMN notify_owner SET DEFAULT 1,
    ALTER COLUMN notify_after SET DEFAULT CURRENT_TIMESTAMP(6);

INSERT IGNORE INTO schema_migrations (version) VALUES ('021_support_ticket_metadata');

-- An explicit ccTLD opt-in shares the private feed without extending escrow scope.
ALTER TABLE registry_tlds
    ADD COLUMN IF NOT EXISTS contact_verification_at DATETIME(6) NULL;

CREATE VIEW IF NOT EXISTS one_validation_scope AS
SELECT o.registry_id, o.object_name AS domain_name, o.reseller_id, o.job_id,
       o.active, o.domain_state, (g.registry_id IS NOT NULL) AS enforce_validation,
       c.contact_verification_at
FROM object_ownership o
LEFT JOIN registry_tlds g ON g.registry_id = o.registry_id
    AND g.tld = SUBSTRING_INDEX(o.object_name, '.', -1) AND g.escrow_required = TRUE
LEFT JOIN registry_tlds c ON c.registry_id = o.registry_id
    AND c.tld = SUBSTRING(o.object_name, LOCATE('.', o.object_name) + 1)
    AND c.enabled = 1 AND c.contact_verification_at IS NOT NULL
WHERE o.object_type = 'domain' AND (g.registry_id IS NOT NULL OR c.registry_id IS NOT NULL);

INSERT IGNORE INTO schema_migrations (version) VALUES ('022_registrant_verification');

ALTER TABLE registry_tlds ADD COLUMN IF NOT EXISTS use_tmch TINYINT(1) NOT NULL DEFAULT 0;

INSERT IGNORE INTO schema_migrations (version) VALUES ('023_tmch_claims');

CREATE TABLE IF NOT EXISTS mosapi_sessions (
    iana_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    config_hash BINARY(32) NOT NULL,
    cookie_nonce BINARY(24) NULL,
    cookie_cipher BLOB NULL,
    expires_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
    next_login_at BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('024_mosapi_sessions');

ALTER TABLE registry_tlds
    ADD COLUMN IF NOT EXISTS has_premiums TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS fee_version ENUM('1.0','0.9') NOT NULL DEFAULT '1.0',
    ADD COLUMN IF NOT EXISTS premium_markup DECIMAL(6,2) UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE public_domain_checks ADD COLUMN IF NOT EXISTS premium_json TEXT NULL;
ALTER TABLE object_ownership ADD COLUMN IF NOT EXISTS approved_renewal VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NULL;
ALTER TABLE domain_renewal_cycles ADD COLUMN IF NOT EXISTS renewal_attempt INT UNSIGNED NOT NULL DEFAULT 0;
INSERT IGNORE INTO schema_migrations (version) VALUES ('025_premium_domains');

INSERT IGNORE INTO schema_migrations (version) VALUES ('026_thin_registrant');
