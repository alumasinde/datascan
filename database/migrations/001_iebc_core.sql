-- Migration 001: IEBC register core (areas by IEBC code, source tables, base voter counts).
-- Written and tested with the importer in src/Import. Do not edit; add a new migration instead.
-- IEBC voter registration data: normalised MySQL 8 / MariaDB 10.6+ schema.
-- No ENUMs: every fixed list is a lookup table. Electoral areas are keyed by IEBC codes.
-- Counts are stored as base cells only (age band x sex). Sub-totals and totals printed in the
-- PDFs are checked on import and then derived by SUM, so they can never disagree.

SET NAMES utf8mb4;

-- ---------------------------------------------------------------- lookups

CREATE TABLE area_levels (
    id      TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    code    VARCHAR(20)  NOT NULL UNIQUE,      -- county, constituency, ward, centre, station
    name    VARCHAR(50)  NOT NULL,
    depth   TINYINT UNSIGNED NOT NULL           -- 1 county ... 5 polling station
) ENGINE=InnoDB;

CREATE TABLE area_kinds (
    id      TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    code    VARCHAR(20)  NOT NULL UNIQUE,      -- county, diaspora, prisons
    name    VARCHAR(50)  NOT NULL
) ENGINE=InnoDB;

CREATE TABLE age_bands (
    id      TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    code    VARCHAR(20)  NOT NULL UNIQUE,      -- 18_35, 36_plus, all
    name    VARCHAR(50)  NOT NULL,
    min_age TINYINT UNSIGNED NULL,
    max_age TINYINT UNSIGNED NULL
) ENGINE=InnoDB;

CREATE TABLE sexes (
    id      TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    code    VARCHAR(20)  NOT NULL UNIQUE,      -- male, female, others, all
    name    VARCHAR(50)  NOT NULL
) ENGINE=InnoDB;

CREATE TABLE report_types (
    id      TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    code    VARCHAR(40)  NOT NULL UNIQUE,      -- registration_disaggregated, registration_total
    name    VARCHAR(100) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE import_outcomes (
    id      TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    code    VARCHAR(30)  NOT NULL UNIQUE,      -- imported, unchanged, replaced, conflict, rejected, imported_with_differences
    name    VARCHAR(100) NOT NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- electoral areas (IEBC codes)

CREATE TABLE counties (
    id           SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    iebc_code    CHAR(3)      NOT NULL UNIQUE,  -- 001..047, 048 Diaspora, 049 Prisons
    name         VARCHAR(100) NOT NULL,
    area_kind_id TINYINT UNSIGNED NOT NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_counties_kind FOREIGN KEY (area_kind_id) REFERENCES area_kinds (id)
) ENGINE=InnoDB;

CREATE TABLE constituencies (
    id         SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    iebc_code  CHAR(3)      NOT NULL UNIQUE,    -- 001..290
    county_id  SMALLINT UNSIGNED NOT NULL,
    name       VARCHAR(100) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_const_county FOREIGN KEY (county_id) REFERENCES counties (id)
) ENGINE=InnoDB;

-- Wards also hold IEBC's "registration areas" outside the 1450 wards: 1451 PRISONS (under
-- constituency 292 PRISONS) and 5000+ one per country (under constituency 291 DIASPORA).
CREATE TABLE wards (
    id              SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    iebc_code       CHAR(4)      NOT NULL UNIQUE,   -- 0001..1450 wards, 1451 prisons, 5000+ diaspora
    constituency_id SMALLINT UNSIGNED NOT NULL,
    name            VARCHAR(100) NOT NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ward_const FOREIGN KEY (constituency_id) REFERENCES constituencies (id)
) ENGINE=InnoDB;

-- Registration centres (schools, halls, prisons, embassies). IEBC's 13-digit code is
-- county(3) + constituency(3) + ward(4) + centre number(3), e.g. 0010010001001.
CREATE TABLE registration_centres (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    iebc_code  CHAR(13)     NOT NULL UNIQUE,
    centre_no  CHAR(3)      NOT NULL,
    ward_id    SMALLINT UNSIGNED NOT NULL,
    name       VARCHAR(150) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_centre_ward FOREIGN KEY (ward_id) REFERENCES wards (id)
) ENGINE=InnoDB;

-- Polling stations (streams) inside a centre. 15-digit code = centre code + stream(2).
CREATE TABLE polling_stations (
    id                     INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    iebc_code              CHAR(15)     NOT NULL UNIQUE,
    station_no             CHAR(2)      NOT NULL,
    registration_centre_id INT UNSIGNED NOT NULL,
    name                   VARCHAR(150) NOT NULL,
    created_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_station_centre FOREIGN KEY (registration_centre_id) REFERENCES registration_centres (id)
) ENGINE=InnoDB;

-- Names printed differently in a later PDF ("PortReitz", "Port Reitz") are kept here, the
-- stored name is never overwritten by an import.
CREATE TABLE area_name_variants (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    area_level_id TINYINT UNSIGNED NOT NULL,
    iebc_code    VARCHAR(15)  NOT NULL,
    name         VARCHAR(150) NOT NULL,
    first_seen_source_document_id INT UNSIGNED NULL,
    UNIQUE KEY uq_variant (area_level_id, iebc_code, name),
    CONSTRAINT fk_variant_level FOREIGN KEY (area_level_id) REFERENCES area_levels (id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- uploads and snapshots

CREATE TABLE source_documents (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    sha256            CHAR(64)     NOT NULL UNIQUE,   -- same file uploaded twice = same row
    original_filename VARCHAR(255) NOT NULL,
    storage_path      VARCHAR(255) NULL,
    title             VARCHAR(255) NULL,
    page_count        SMALLINT UNSIGNED NULL,
    uploaded_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- One snapshot = the register at one date, at one level, for one scope. A ward-level PDF and
-- the county annex of the same date are two snapshots; the importer checks that they agree.
-- scope_key is 'ALL' for a national file, or 'K049' / 'K048' for a file that lists one county
-- only (the 2022 prisons and diaspora polling-station lists), so both can sit at station level.
CREATE TABLE snapshots (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    as_at_date         DATE NOT NULL,
    area_level_id      TINYINT UNSIGNED NOT NULL,
    scope_key          VARCHAR(4) NOT NULL DEFAULT 'ALL',
    report_type_id     TINYINT UNSIGNED NOT NULL,
    source_document_id INT UNSIGNED NOT NULL,
    grand_total        INT UNSIGNED NOT NULL,          -- as printed and verified
    area_count         INT UNSIGNED NOT NULL,
    created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_snapshot (as_at_date, area_level_id, scope_key),
    CONSTRAINT fk_snap_level  FOREIGN KEY (area_level_id)      REFERENCES area_levels (id),
    CONSTRAINT fk_snap_type   FOREIGN KEY (report_type_id)     REFERENCES report_types (id),
    CONSTRAINT fk_snap_source FOREIGN KEY (source_document_id) REFERENCES source_documents (id)
) ENGINE=InnoDB;

-- Base cells. area_key makes the unique key work although the finer ids can be NULL
-- (county-level rows, Diaspora, Prisons): 'K047', 'C290', 'W1450', 'R0010010001001',
-- 'S049292145100101'.
CREATE TABLE voter_counts (
    id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    snapshot_id            INT UNSIGNED NOT NULL,
    county_id              SMALLINT UNSIGNED NOT NULL,
    constituency_id        SMALLINT UNSIGNED NULL,
    ward_id                SMALLINT UNSIGNED NULL,
    registration_centre_id INT UNSIGNED NULL,
    polling_station_id     INT UNSIGNED NULL,
    area_key               VARCHAR(16) NOT NULL,
    age_band_id     TINYINT UNSIGNED NOT NULL,
    sex_id          TINYINT UNSIGNED NOT NULL,
    voters          INT UNSIGNED NOT NULL,
    UNIQUE KEY uq_cell (snapshot_id, area_key, age_band_id, sex_id),
    KEY ix_county (county_id, snapshot_id),
    KEY ix_const  (constituency_id, snapshot_id),
    KEY ix_ward   (ward_id, snapshot_id),
    KEY ix_centre (registration_centre_id, snapshot_id),
    KEY ix_station (polling_station_id, snapshot_id),
    CONSTRAINT fk_vc_snapshot FOREIGN KEY (snapshot_id)     REFERENCES snapshots (id) ON DELETE CASCADE,
    CONSTRAINT fk_vc_county   FOREIGN KEY (county_id)       REFERENCES counties (id),
    CONSTRAINT fk_vc_const    FOREIGN KEY (constituency_id) REFERENCES constituencies (id),
    CONSTRAINT fk_vc_ward     FOREIGN KEY (ward_id)         REFERENCES wards (id),
    CONSTRAINT fk_vc_centre   FOREIGN KEY (registration_centre_id) REFERENCES registration_centres (id),
    CONSTRAINT fk_vc_station  FOREIGN KEY (polling_station_id)     REFERENCES polling_stations (id),
    CONSTRAINT fk_vc_age      FOREIGN KEY (age_band_id)     REFERENCES age_bands (id),
    CONSTRAINT fk_vc_sex      FOREIGN KEY (sex_id)          REFERENCES sexes (id)
) ENGINE=InnoDB;

-- Polling stations per registration centre, as printed in the registration centre file.
CREATE TABLE centre_station_counts (
    snapshot_id            INT UNSIGNED NOT NULL,
    registration_centre_id INT UNSIGNED NOT NULL,
    polling_stations       SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (snapshot_id, registration_centre_id),
    CONSTRAINT fk_csc_snapshot FOREIGN KEY (snapshot_id)            REFERENCES snapshots (id) ON DELETE CASCADE,
    CONSTRAINT fk_csc_centre   FOREIGN KEY (registration_centre_id) REFERENCES registration_centres (id)
) ENGINE=InnoDB;

-- Where two IEBC files of the same date disagree and the file was imported anyway (import with
-- --accept-differences), each difference is kept here so the site can show it next to the area.
CREATE TABLE snapshot_discrepancies (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    snapshot_id       INT UNSIGNED NOT NULL,
    other_snapshot_id INT UNSIGNED NOT NULL,
    area_key          VARCHAR(16) NOT NULL,
    detail            VARCHAR(255) NOT NULL,
    created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_disc_snapshot FOREIGN KEY (snapshot_id)       REFERENCES snapshots (id) ON DELETE CASCADE,
    CONSTRAINT fk_disc_other    FOREIGN KEY (other_snapshot_id) REFERENCES snapshots (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Every upload attempt, including rejected ones, with the reason.
CREATE TABLE import_runs (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    source_document_id INT UNSIGNED NULL,
    snapshot_id        INT UNSIGNED NULL,
    import_outcome_id  TINYINT UNSIGNED NOT NULL,
    message            TEXT NULL,
    created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_run_source  FOREIGN KEY (source_document_id) REFERENCES source_documents (id),
    CONSTRAINT fk_run_snap    FOREIGN KEY (snapshot_id)        REFERENCES snapshots (id) ON DELETE SET NULL,
    CONSTRAINT fk_run_outcome FOREIGN KEY (import_outcome_id)  REFERENCES import_outcomes (id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------- seed lookups

INSERT INTO area_levels (id, code, name, depth) VALUES
    (1, 'county', 'County', 1), (2, 'constituency', 'Constituency', 2), (3, 'ward', 'County Assembly Ward', 3),
    (4, 'centre', 'Registration Centre', 4), (5, 'station', 'Polling Station', 5);
INSERT INTO area_kinds (id, code, name) VALUES
    (1, 'county', 'County'), (2, 'diaspora', 'Diaspora'), (3, 'prisons', 'Prisons');
INSERT INTO age_bands (id, code, name, min_age, max_age) VALUES
    (1, '18_35', '18 to 35 years', 18, 35), (2, '36_plus', '36 years and above', 36, NULL), (3, 'all', 'All ages', 18, NULL);
INSERT INTO sexes (id, code, name) VALUES
    (1, 'male', 'Male'), (2, 'female', 'Female'), (3, 'others', 'Others'), (4, 'all', 'All');
INSERT INTO report_types (id, code, name) VALUES
    (1, 'registration_disaggregated', 'Registered voters by age band and sex'),
    (2, 'registration_total', 'Registered voters, total only');
INSERT INTO import_outcomes (id, code, name) VALUES
    (1, 'imported', 'Imported'), (2, 'unchanged', 'Same file already imported'),
    (3, 'replaced', 'Replaced an earlier file for the same date'),
    (4, 'conflict', 'Different file for a date already imported'), (5, 'rejected', 'Failed validation'),
    (6, 'imported_with_differences', 'Imported, but disagrees with another file of the same date');

-- ---------------------------------------------------------------- views for the API

-- Total per area per snapshot, any level. Charts and /api/v1 read from here.
CREATE VIEW v_area_totals AS
SELECT s.as_at_date, l.code AS level, s.scope_key, vc.area_key,
       co.iebc_code AS county_code, co.name AS county_name,
       cn.iebc_code AS const_code, cn.name AS const_name,
       w.iebc_code  AS ward_code,  w.name  AS ward_name,
       rc.iebc_code AS centre_code, rc.name AS centre_name,
       ps.iebc_code AS station_code, ps.name AS station_name,
       SUM(vc.voters) AS voters,
       SUM(CASE WHEN ab.code = '18_35' THEN vc.voters ELSE 0 END) AS voters_18_35,
       SUM(CASE WHEN sx.code = 'female' THEN vc.voters ELSE 0 END) AS female,
       SUM(CASE WHEN sx.code = 'male' THEN vc.voters ELSE 0 END) AS male
FROM voter_counts vc
JOIN snapshots s    ON s.id = vc.snapshot_id
JOIN area_levels l  ON l.id = s.area_level_id
JOIN counties co    ON co.id = vc.county_id
LEFT JOIN constituencies cn ON cn.id = vc.constituency_id
LEFT JOIN wards w   ON w.id = vc.ward_id
LEFT JOIN registration_centres rc ON rc.id = vc.registration_centre_id
LEFT JOIN polling_stations ps     ON ps.id = vc.polling_station_id
JOIN age_bands ab   ON ab.id = vc.age_band_id
JOIN sexes sx       ON sx.id = vc.sex_id
GROUP BY s.as_at_date, l.code, s.scope_key, vc.area_key, co.iebc_code, co.name, cn.iebc_code, cn.name,
         w.iebc_code, w.name, rc.iebc_code, rc.name, ps.iebc_code, ps.name;
