-- Migration 003: administrators, dynamic roles with granular permissions, login protection,
-- audit trail, and API clients (optional keys with their own rate limits; the public API
-- works without a key).

CREATE TABLE admin_users (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name                VARCHAR(120) NOT NULL,
    email               VARCHAR(190) NOT NULL UNIQUE,
    password_hash       VARCHAR(255) NOT NULL,
    is_active           TINYINT(1) NOT NULL DEFAULT 1,
    failed_login_count  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until        TIMESTAMP NULL DEFAULT NULL,
    last_login_at       TIMESTAMP NULL DEFAULT NULL,
    last_login_ip       VARCHAR(45) NULL,
    password_changed_at TIMESTAMP NULL DEFAULT NULL,
    created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE roles (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(80) NOT NULL,
    slug        VARCHAR(80) NOT NULL UNIQUE,
    description VARCHAR(255) NULL,
    is_system   TINYINT(1) NOT NULL DEFAULT 0,   -- system roles cannot be deleted
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE permissions (
    id          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    code        VARCHAR(80) NOT NULL UNIQUE,
    name        VARCHAR(120) NOT NULL,
    group_name  VARCHAR(60) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE role_permissions (
    role_id       INT UNSIGNED NOT NULL,
    permission_id SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (role_id, permission_id),
    CONSTRAINT fk_rp_role FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE,
    CONSTRAINT fk_rp_perm FOREIGN KEY (permission_id) REFERENCES permissions (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE admin_user_roles (
    admin_user_id INT UNSIGNED NOT NULL,
    role_id       INT UNSIGNED NOT NULL,
    PRIMARY KEY (admin_user_id, role_id),
    CONSTRAINT fk_aur_user FOREIGN KEY (admin_user_id) REFERENCES admin_users (id) ON DELETE CASCADE,
    CONSTRAINT fk_aur_role FOREIGN KEY (role_id) REFERENCES roles (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE login_attempts (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email       VARCHAR(190) NOT NULL,
    ip_address  VARCHAR(45) NOT NULL,
    succeeded   TINYINT(1) NOT NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_la_email (email, created_at),
    KEY ix_la_ip (ip_address, created_at)
) ENGINE=InnoDB;

CREATE TABLE audit_logs (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    admin_user_id INT UNSIGNED NULL,
    action        VARCHAR(80) NOT NULL,
    entity_type   VARCHAR(60) NULL,
    entity_id     VARCHAR(60) NULL,
    details       JSON NULL,
    ip_address    VARCHAR(45) NULL,
    user_agent    VARCHAR(255) NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_audit_created (created_at),
    KEY ix_audit_user (admin_user_id, created_at),
    KEY ix_audit_action (action, created_at),
    CONSTRAINT fk_audit_user FOREIGN KEY (admin_user_id) REFERENCES admin_users (id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE api_clients (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name                VARCHAR(120) NOT NULL,
    key_prefix          CHAR(8) NOT NULL,
    key_hash            CHAR(64) NOT NULL UNIQUE,     -- sha256 of the full key; the key itself is never stored
    requests_per_minute SMALLINT UNSIGNED NOT NULL DEFAULT 300,
    is_active           TINYINT(1) NOT NULL DEFAULT 1,
    created_by          INT UNSIGNED NULL,
    last_used_at        TIMESTAMP NULL DEFAULT NULL,
    created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_api_creator FOREIGN KEY (created_by) REFERENCES admin_users (id) ON DELETE SET NULL
) ENGINE=InnoDB;

ALTER TABLE registration_snapshots
    ADD CONSTRAINT fk_rs_published_by FOREIGN KEY (published_by) REFERENCES admin_users (id) ON DELETE SET NULL,
    ADD CONSTRAINT fk_rs_resolved_by FOREIGN KEY (exceptions_resolved_by) REFERENCES admin_users (id) ON DELETE SET NULL;
ALTER TABLE import_batches
    ADD CONSTRAINT fk_ib_admin FOREIGN KEY (admin_user_id) REFERENCES admin_users (id) ON DELETE SET NULL;

INSERT INTO permissions (code, name, group_name) VALUES
    ('dashboard.view', 'View the admin dashboard', 'General'),
    ('imports.view', 'View import batches and reports', 'Imports'),
    ('imports.upload', 'Upload and check source files', 'Imports'),
    ('imports.confirm', 'Confirm an import into the database', 'Imports'),
    ('imports.replace', 'Replace a file already loaded for a date', 'Imports'),
    ('imports.accept_differences', 'Import a file that disagrees with another file of the same date', 'Imports'),
    ('snapshots.view', 'View registration snapshots, drafts included', 'Snapshots'),
    ('snapshots.rebuild', 'Rebuild calculated statistics for a snapshot', 'Snapshots'),
    ('snapshots.publish', 'Publish a snapshot that passed validation', 'Snapshots'),
    ('snapshots.resolve_exceptions', 'Accept documented exceptions so a snapshot can be published', 'Snapshots'),
    ('snapshots.withdraw', 'Withdraw a published snapshot', 'Snapshots'),
    ('areas.edit', 'Edit display names and URL slugs of areas', 'Areas'),
    ('users.view', 'View administrators', 'Administrators'),
    ('users.manage', 'Create, edit and deactivate administrators', 'Administrators'),
    ('roles.manage', 'Create and edit roles and their permissions', 'Administrators'),
    ('audit.view', 'View the audit log', 'Administrators'),
    ('api_clients.manage', 'Issue and revoke API keys', 'API'),
    ('cache.clear', 'Clear the public statistics cache', 'System');

INSERT INTO roles (name, slug, description, is_system) VALUES
    ('Super Administrator', 'super-admin', 'Every permission, including roles and administrators.', 1),
    ('Data Manager', 'data-manager', 'Uploads, checks and imports IEBC files; prepares snapshots.', 0),
    ('Publisher', 'publisher', 'Reviews and publishes snapshots.', 0),
    ('Viewer', 'viewer', 'Read-only access to the admin area.', 0);

INSERT INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id FROM roles r CROSS JOIN permissions p WHERE r.slug = 'super-admin';
INSERT INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN
        ('dashboard.view', 'imports.view', 'imports.upload', 'imports.confirm', 'snapshots.view', 'snapshots.rebuild', 'areas.edit')
    WHERE r.slug = 'data-manager';
INSERT INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN
        ('dashboard.view', 'imports.view', 'snapshots.view', 'snapshots.publish', 'snapshots.resolve_exceptions', 'snapshots.withdraw', 'cache.clear')
    WHERE r.slug = 'publisher';
INSERT INTO role_permissions (role_id, permission_id)
    SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN
        ('dashboard.view', 'imports.view', 'snapshots.view', 'audit.view')
    WHERE r.slug = 'viewer';
