-- Migration 002: public platform layer.
-- A "registration snapshot" is everything IEBC published for one date (one or more source files
-- at different levels, kept in the `snapshots` table from migration 001). It is what the public
-- site and /api/v1 call a snapshot. It is created as a draft by an import, checked, and only
-- shown to the public once an administrator publishes it.
-- area_statistics holds per-area figures computed from voter_counts when a snapshot is built,
-- so public reads never aggregate millions of rows. It is rebuilt, never edited by hand.

-- ---------------------------------------------------------------- display names and URLs

ALTER TABLE counties
    ADD COLUMN display_name VARCHAR(100) NULL AFTER name,
    ADD COLUMN slug VARCHAR(120) NULL AFTER display_name,
    ADD UNIQUE KEY uq_county_slug (slug);

ALTER TABLE constituencies
    ADD COLUMN display_name VARCHAR(100) NULL AFTER name,
    ADD COLUMN slug VARCHAR(120) NULL AFTER display_name,
    ADD UNIQUE KEY uq_const_slug (county_id, slug);

ALTER TABLE wards
    ADD COLUMN display_name VARCHAR(100) NULL AFTER name,
    ADD COLUMN slug VARCHAR(120) NULL AFTER display_name,
    ADD KEY ix_ward_slug (slug);

CREATE INDEX ix_counties_name ON counties (name);
CREATE INDEX ix_const_name ON constituencies (name);
CREATE INDEX ix_wards_name ON wards (name);

-- ---------------------------------------------------------------- lookups

CREATE TABLE snapshot_statuses (
    id   TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,   -- draft, published, withdrawn
    name VARCHAR(50) NOT NULL,
    is_public TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE validation_statuses (
    id   TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    code VARCHAR(30) NOT NULL UNIQUE,   -- pending, passed, exceptions, failed
    name VARCHAR(80) NOT NULL,
    can_publish TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE file_formats (
    id   TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    code VARCHAR(10) NOT NULL UNIQUE,   -- pdf, txt, csv, xlsx
    name VARCHAR(50) NOT NULL,
    mime_types VARCHAR(255) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE import_batch_statuses (
    id   TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    code VARCHAR(30) NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL
) ENGINE=InnoDB;

INSERT INTO snapshot_statuses (id, code, name, is_public) VALUES
    (1, 'draft', 'Draft (not public)', 0), (2, 'published', 'Published', 1), (3, 'withdrawn', 'Withdrawn', 0);
INSERT INTO validation_statuses (id, code, name, can_publish) VALUES
    (1, 'pending', 'Not yet validated', 0), (2, 'passed', 'All checks passed', 1),
    (3, 'exceptions', 'Passed with documented exceptions that need an administrator''s decision', 0),
    (4, 'failed', 'Failed validation', 0);
INSERT INTO file_formats (id, code, name, mime_types) VALUES
    (1, 'pdf', 'PDF', 'application/pdf'), (2, 'txt', 'Text export', 'text/plain'),
    (3, 'csv', 'CSV', 'text/csv,text/plain,application/csv,application/vnd.ms-excel'),
    (4, 'xlsx', 'Excel workbook', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/zip,application/octet-stream');
INSERT INTO import_batch_statuses (id, code, name) VALUES
    (1, 'previewed', 'Checked, waiting for confirmation'), (2, 'imported', 'Imported'),
    (3, 'imported_with_differences', 'Imported with recorded differences'), (4, 'unchanged', 'Same file already imported'),
    (5, 'conflict', 'Different file already loaded for this date'), (6, 'rejected', 'Failed validation'),
    (7, 'failed', 'Error while importing'), (8, 'discarded', 'Discarded by an administrator');

-- ---------------------------------------------------------------- registration snapshots

CREATE TABLE registration_snapshots (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    as_at_date            DATE NOT NULL UNIQUE,
    title                 VARCHAR(255) NULL,
    snapshot_status_id    TINYINT UNSIGNED NOT NULL DEFAULT 1,
    validation_status_id  TINYINT UNSIGNED NOT NULL DEFAULT 1,
    -- Reconciliation value: the grand total printed in the most complete national source file.
    -- It belongs to this snapshot only and is never used as a constant anywhere else.
    expected_total        INT UNSIGNED NULL,
    total_registered      INT UNSIGNED NULL,
    male_voters           INT UNSIGNED NULL,
    female_voters         INT UNSIGNED NULL,
    others_voters         INT UNSIGNED NULL,
    youth_voters          INT UNSIGNED NULL,      -- 18 to 35, only where the source has age bands
    has_sex_breakdown     TINYINT(1) NOT NULL DEFAULT 0,
    has_age_breakdown     TINYINT(1) NOT NULL DEFAULT 0,
    deepest_area_level_id TINYINT UNSIGNED NULL,
    validation_report     JSON NULL,
    exception_note        TEXT NULL,
    exceptions_resolved_by INT UNSIGNED NULL,
    exceptions_resolved_at TIMESTAMP NULL DEFAULT NULL,
    published_at          TIMESTAMP NULL DEFAULT NULL,
    published_by          INT UNSIGNED NULL,
    stats_built_at        TIMESTAMP NULL DEFAULT NULL,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    KEY ix_rs_status (snapshot_status_id, as_at_date),
    CONSTRAINT fk_rs_status FOREIGN KEY (snapshot_status_id) REFERENCES snapshot_statuses (id),
    CONSTRAINT fk_rs_validation FOREIGN KEY (validation_status_id) REFERENCES validation_statuses (id),
    CONSTRAINT fk_rs_level FOREIGN KEY (deepest_area_level_id) REFERENCES area_levels (id)
) ENGINE=InnoDB;

-- Per-area figures for one registration snapshot, at county (1), constituency (2) and ward (3)
-- level. Official counts are copied from voter_counts; shares are calculated and marked as such
-- by the API. NULL means the source does not publish that figure: it is never filled in.
CREATE TABLE area_statistics (
    registration_snapshot_id INT UNSIGNED NOT NULL,
    area_level_id    TINYINT UNSIGNED NOT NULL,
    area_id          INT UNSIGNED NOT NULL,
    county_id        SMALLINT UNSIGNED NOT NULL,
    constituency_id  SMALLINT UNSIGNED NULL,
    source_snapshot_id INT UNSIGNED NOT NULL,
    total_voters     INT UNSIGNED NOT NULL,
    male_voters      INT UNSIGNED NULL,
    female_voters    INT UNSIGNED NULL,
    others_voters    INT UNSIGNED NULL,
    age_18_35        INT UNSIGNED NULL,
    age_36_plus      INT UNSIGNED NULL,
    male_18_35       INT UNSIGNED NULL,
    female_18_35     INT UNSIGNED NULL,
    others_18_35     INT UNSIGNED NULL,
    male_36_plus     INT UNSIGNED NULL,
    female_36_plus   INT UNSIGNED NULL,
    others_36_plus   INT UNSIGNED NULL,
    youth_share      DECIMAL(8,5) NULL,
    female_share     DECIMAL(8,5) NULL,
    PRIMARY KEY (registration_snapshot_id, area_level_id, area_id),
    KEY ix_as_total  (registration_snapshot_id, area_level_id, total_voters),
    KEY ix_as_youth  (registration_snapshot_id, area_level_id, youth_share),
    KEY ix_as_female (registration_snapshot_id, area_level_id, female_share),
    KEY ix_as_county (registration_snapshot_id, area_level_id, county_id),
    KEY ix_as_const  (registration_snapshot_id, area_level_id, constituency_id),
    KEY ix_as_area   (area_level_id, area_id),
    CONSTRAINT fk_as_snapshot FOREIGN KEY (registration_snapshot_id) REFERENCES registration_snapshots (id) ON DELETE CASCADE,
    CONSTRAINT fk_as_level FOREIGN KEY (area_level_id) REFERENCES area_levels (id),
    CONSTRAINT fk_as_source FOREIGN KEY (source_snapshot_id) REFERENCES snapshots (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- import batches

-- One uploaded file: parsed and checked first (previewed), then imported on confirmation.
CREATE TABLE import_batches (
    id                       INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    admin_user_id            INT UNSIGNED NULL,
    original_filename        VARCHAR(255) NOT NULL,
    stored_path              VARCHAR(255) NOT NULL,
    sha256                   CHAR(64) NOT NULL,
    file_size                INT UNSIGNED NOT NULL,
    file_format_id           TINYINT UNSIGNED NOT NULL,
    as_at_override           DATE NULL,
    expected_total           INT UNSIGNED NULL,
    import_batch_status_id   TINYINT UNSIGNED NOT NULL,
    detected_type            VARCHAR(40) NULL,
    detected_as_at           DATE NULL,
    error_count              SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    warning_count            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    validation_report        JSON NULL,
    result                   JSON NULL,
    registration_snapshot_id INT UNSIGNED NULL,
    created_at               TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at             TIMESTAMP NULL DEFAULT NULL,
    KEY ix_ib_created (created_at),
    KEY ix_ib_sha (sha256),
    CONSTRAINT fk_ib_format FOREIGN KEY (file_format_id) REFERENCES file_formats (id),
    CONSTRAINT fk_ib_status FOREIGN KEY (import_batch_status_id) REFERENCES import_batch_statuses (id),
    CONSTRAINT fk_ib_rs FOREIGN KEY (registration_snapshot_id) REFERENCES registration_snapshots (id) ON DELETE SET NULL
) ENGINE=InnoDB;

ALTER TABLE import_runs ADD COLUMN import_batch_id INT UNSIGNED NULL AFTER id,
    ADD CONSTRAINT fk_run_batch FOREIGN KEY (import_batch_id) REFERENCES import_batches (id) ON DELETE SET NULL;
