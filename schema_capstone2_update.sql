-- ============================================================
--  DisBasura — Full Database Schema (Capstone 2)
--  Run this ONE file in phpMyAdmin > Import. That's it.
--
--  This is the complete, final schema — every table, column and
--  relationship your Capstone 1 manuscript's ERD / Data Dictionary
--  (Chapter 3) documents, built directly rather than patched in
--  through migration steps.
-- ============================================================

CREATE DATABASE IF NOT EXISTS disbasura CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE disbasura;

-- ────────────────────────────────────────────────────────────
--  GEOGRAPHIC HIERARCHY  (Tables 6–9)
--  Cities → Barangays → Sitios → Sites
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS cities (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(100) NOT NULL UNIQUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS barangays (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    city_id    INT NOT NULL,
    name       VARCHAR(100) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_barangay (city_id, name),
    FOREIGN KEY (city_id) REFERENCES cities(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS sitios (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    name        VARCHAR(255) NOT NULL UNIQUE,
    barangay_id INT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (barangay_id) REFERENCES barangays(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS sites (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    sitio_id   INT NOT NULL,
    name       VARCHAR(100) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sitio_id) REFERENCES sitios(id) ON DELETE CASCADE
);

INSERT IGNORE INTO cities (id, name) VALUES (1, 'Cebu City');
INSERT IGNORE INTO barangays (id, city_id, name) VALUES (1, 1, 'Unassigned');

-- ────────────────────────────────────────────────────────────
--  ADMINISTRATOR  (Table 20)
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS administrators (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    full_name     VARCHAR(100) NOT NULL,
    username      VARCHAR(50)  NOT NULL UNIQUE,
    email         VARCHAR(100) UNIQUE,
    phone         VARCHAR(50),
    password      VARCHAR(255) NOT NULL,
    profile_photo VARCHAR(500) DEFAULT NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- ────────────────────────────────────────────────────────────
--  USERS  (Table 13 — residents & sitio leaders)
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS users (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    full_name   VARCHAR(255) NOT NULL,
    username    VARCHAR(100) NOT NULL UNIQUE,
    email       VARCHAR(255) NOT NULL UNIQUE,
    password    VARCHAR(255) NOT NULL,
    role        ENUM('resident','leader') NOT NULL DEFAULT 'resident',
    sitio       VARCHAR(255),
    sitio_id    INT NULL,
    phone       VARCHAR(50),
    sms_number  VARCHAR(20),
    profile_photo VARCHAR(500) DEFAULT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sitio_id) REFERENCES sitios(id) ON DELETE SET NULL
);

-- ────────────────────────────────────────────────────────────
--  COLLECTORS
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS collectors (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    full_name        VARCHAR(255) NOT NULL,
    sitio            VARCHAR(255) NOT NULL,
    sitio_id         INT NULL,
    email            VARCHAR(255) NULL,
    phone            VARCHAR(50),
    status           ENUM('available','sick','unavailable') NOT NULL DEFAULT 'available',
    username         VARCHAR(100) UNIQUE,
    password         VARCHAR(255),
    truck_lat        DECIMAL(10,7),
    truck_lng        DECIMAL(10,7),
    truck_updated_at DATETIME,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (sitio_id) REFERENCES sitios(id) ON DELETE SET NULL
);

-- ────────────────────────────────────────────────────────────
--  SCHEDULES  (Table 8 — actual collection instances)
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS schedules (
    id                    INT AUTO_INCREMENT PRIMARY KEY,
    sitio                 VARCHAR(255) NOT NULL,
    scheduled_at          DATETIME NOT NULL,
    waste_type            VARCHAR(100) NOT NULL,
    collector_id          INT,
    status                ENUM('scheduled','assigned','completed','cancelled','disputed','unverified') NOT NULL DEFAULT 'scheduled',
    proof_photo           VARCHAR(500),
    resident_proof_photo  VARCHAR(500),
    completed_at          DATETIME,
    created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (collector_id) REFERENCES collectors(id) ON DELETE SET NULL
);

-- ────────────────────────────────────────────────────────────
--  WEEKLY SCHEDULE  (recurring template)
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS weekly_schedule (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    day_name        VARCHAR(20) NOT NULL,
    sitio           VARCHAR(255) NOT NULL,
    status          ENUM('pending','received','missed','inactive') NOT NULL DEFAULT 'pending',
    collection_time TIME NOT NULL DEFAULT '07:00:00',
    waste_type      VARCHAR(100) NOT NULL DEFAULT 'Unsegregated',
    collector_id    INT,
    notes           TEXT,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_day_sitio (day_name, sitio),
    FOREIGN KEY (collector_id) REFERENCES collectors(id) ON DELETE SET NULL
);

-- ────────────────────────────────────────────────────────────
--  REQUESTS
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS requests (
    id                   INT AUTO_INCREMENT PRIMARY KEY,
    resident_id          INT NOT NULL,
    submitted_by         INT,
    sitio                VARCHAR(255) NOT NULL,
    sitio_id             INT NULL,
    location             VARCHAR(500),
    waste_type           VARCHAR(100) NOT NULL,
    preferred_date       DATETIME NOT NULL,
    note                 TEXT,
    status               ENUM('pending','leader_approved','approved','rejected','completed','assigned') NOT NULL DEFAULT 'pending',
    collector_id         INT,
    ai_suggested_id      INT NULL COMMENT 'Which collector the AI Smart Dispatch recommended',
    proof_photo          VARCHAR(500),
    resident_proof_photo VARCHAR(500),
    completed_at         DATETIME,
    created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (resident_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (collector_id) REFERENCES collectors(id) ON DELETE SET NULL,
    FOREIGN KEY (ai_suggested_id) REFERENCES collectors(id) ON DELETE SET NULL,
    FOREIGN KEY (sitio_id) REFERENCES sitios(id) ON DELETE SET NULL
);

-- Optional fees for resident special pickup requests. Disabled by default.
CREATE TABLE IF NOT EXISTS pickup_payment_settings (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    allow_qrph TINYINT(1) NOT NULL DEFAULT 1,
    allow_cash TINYINT(1) NOT NULL DEFAULT 1,
    merchant_name VARCHAR(160) NOT NULL DEFAULT '',
    instructions TEXT NULL,
    qr_image VARCHAR(500) NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);
INSERT IGNORE INTO pickup_payment_settings (id) VALUES (1);

CREATE TABLE IF NOT EXISTS pickup_payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    resident_id INT NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    method ENUM('qrph','cash') NOT NULL,
    reference_number VARCHAR(120) NULL,
    proof_photo VARCHAR(500) NULL,
    status ENUM('pending','paid','rejected') NOT NULL DEFAULT 'pending',
    admin_note VARCHAR(500) NULL,
    reviewed_by INT NULL,
    reviewed_by_role ENUM('admin','leader') NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_at DATETIME NULL,
    INDEX idx_pickup_payments_request (request_id, id),
    INDEX idx_pickup_payments_status (status, created_at),
    CONSTRAINT fk_pickup_payments_request FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_pickup_payments_resident FOREIGN KEY (resident_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ────────────────────────────────────────────────────────────
--  DISPUTES  (Table 19)
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS disputes (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    schedule_id  INT NOT NULL,
    user_id      INT NOT NULL,
    admin_id     INT NULL,
    proof_photo  VARCHAR(500),
    description  TEXT,
    status       ENUM('pending','resolved','rejected') NOT NULL DEFAULT 'pending',
    resolution   TEXT,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (admin_id) REFERENCES administrators(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS pickup_request_disputes (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    request_id   INT NOT NULL,
    resident_id  INT NOT NULL,
    collector_id INT NULL,
    admin_id     INT NULL,
    description  TEXT NOT NULL,
    proof_photo  VARCHAR(500) NULL,
    status       ENUM('pending','resolved') NOT NULL DEFAULT 'pending',
    resolution   ENUM('confirm','reopen') NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at  DATETIME NULL,
    UNIQUE KEY uq_pickup_request_dispute (request_id, resident_id),
    INDEX idx_pickup_request_disputes_status (status, created_at),
    FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE CASCADE,
    FOREIGN KEY (resident_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (collector_id) REFERENCES collectors(id) ON DELETE SET NULL,
    FOREIGN KEY (admin_id) REFERENCES administrators(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ────────────────────────────────────────────────────────────
--  NOTIFICATIONS  (Table 15)
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS notifications (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL,
    title      VARCHAR(100) NOT NULL DEFAULT 'Notification',
    message    TEXT NOT NULL,
    status     ENUM('sent','pending') NOT NULL DEFAULT 'sent',
    is_read    TINYINT NOT NULL DEFAULT 0 COMMENT 'Drives the unread-badge UI',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- ────────────────────────────────────────────────────────────
-- Collector accounts are separate from resident users, so collector alerts
-- have their own recipient table.
CREATE TABLE IF NOT EXISTS collector_notifications (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    collector_id INT NOT NULL,
    title       VARCHAR(100) NOT NULL DEFAULT 'Notification',
    message     TEXT NOT NULL,
    is_read     TINYINT NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_collector_notifications_unread (collector_id, is_read, created_at),
    FOREIGN KEY (collector_id) REFERENCES collectors(id) ON DELETE CASCADE
);

-- Admin accounts are stored separately from resident accounts, so they use a
-- dedicated notification table instead of notifications.user_id.
CREATE TABLE IF NOT EXISTS admin_notifications (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    admin_id   INT NOT NULL,
    title      VARCHAR(100) NOT NULL DEFAULT 'Admin Alert',
    message    TEXT NOT NULL,
    is_read    TINYINT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_admin_notifications_unread (admin_id, is_read, created_at),
    FOREIGN KEY (admin_id) REFERENCES administrators(id) ON DELETE CASCADE
);
--  PASSWORD RESET CODES
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS reset_codes (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    email      VARCHAR(255) NOT NULL,
    code       VARCHAR(10) NOT NULL,
    expires_at DATETIME NOT NULL,
    used       TINYINT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- ────────────────────────────────────────────────────────────
--  FEEDBACK  (Table 17)
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS feedback (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    schedule_id  INT NOT NULL,
    collector_id INT NULL,
    user_id      INT NOT NULL,
    rating       TINYINT NOT NULL DEFAULT 5 COMMENT '1-5 stars',
    comment      TEXT,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_feedback (schedule_id, user_id),
    FOREIGN KEY (schedule_id) REFERENCES schedules(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (collector_id) REFERENCES collectors(id) ON DELETE SET NULL
);

-- Resident ratings for completed special pickup requests.
CREATE TABLE IF NOT EXISTS pickup_request_feedback (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    request_id   INT NOT NULL,
    collector_id INT NULL,
    resident_id  INT NOT NULL,
    stars        TINYINT UNSIGNED NOT NULL,
    comment      TEXT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pickup_request_feedback (request_id, resident_id),
    INDEX idx_pickup_request_feedback_collector (collector_id),
    FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE CASCADE,
    FOREIGN KEY (collector_id) REFERENCES collectors(id) ON DELETE SET NULL,
    FOREIGN KEY (resident_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ────────────────────────────────────────────────────────────
--  ANNOUNCEMENTS
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS announcements (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    title      VARCHAR(255) NOT NULL,
    message    TEXT NOT NULL,
    sitio      VARCHAR(255) DEFAULT NULL COMMENT 'NULL = all sitios',
    created_by INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES administrators(id) ON DELETE CASCADE
);

-- ────────────────────────────────────────────────────────────
--  ACTIVITY LOG  (Table 21)
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS contact_messages (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    full_name  VARCHAR(120) NOT NULL,
    email      VARCHAR(190) NOT NULL,
    area       VARCHAR(160) NULL,
    message    TEXT NOT NULL,
    verification_code_hash VARCHAR(255) NULL,
    verification_token_hash CHAR(64) NULL,
    verification_expires_at DATETIME NULL,
    verification_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    email_verified TINYINT(1) NOT NULL DEFAULT 0,
    verified_at DATETIME NULL,
    admin_reply TEXT NULL,
    replied_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_contact_messages_created_at (created_at),
    INDEX idx_contact_messages_verified (email_verified, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS activity_log (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    actor_id            INT NOT NULL,
    actor_type          VARCHAR(20) NOT NULL DEFAULT 'admin' COMMENT 'admin | collector | resident | leader',
    action_type         VARCHAR(255) NOT NULL,
    affected_table      VARCHAR(100) NULL,
    affected_record_id  INT NULL,
    ip_address          VARCHAR(45) NULL,
    details             TEXT,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- ────────────────────────────────────────────────────────────
--  SMS LOG
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS sms_log (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    phone      VARCHAR(20) NOT NULL,
    message    TEXT NOT NULL,
    status     ENUM('sent','failed','pending') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- ────────────────────────────────────────────────────────────
--  USER PREFERENCES
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS user_preferences (
    user_id    INT PRIMARY KEY,
    dark_mode  TINYINT NOT NULL DEFAULT 0,
    language   VARCHAR(8) NOT NULL DEFAULT 'en',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- Resident participation points: 10 points per rating for a completed collection.
CREATE TABLE IF NOT EXISTS resident_reward_events (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    user_id       INT NOT NULL,
    activity_type ENUM('schedule_feedback','pickup_feedback') NOT NULL,
    activity_id   INT NOT NULL,
    points        SMALLINT UNSIGNED NOT NULL DEFAULT 10,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_resident_reward_activity (user_id, activity_type, activity_id),
    INDEX idx_resident_reward_user (user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ────────────────────────────────────────────────────────────
--  PROOF PHOTOS
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS proof_photos (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    request_id  INT NOT NULL,
    uploaded_by INT NOT NULL,
    photo_path  VARCHAR(500) NOT NULL,
    photo_type  ENUM('before','after') NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE CASCADE,
    FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE CASCADE
);

-- ────────────────────────────────────────────────────────────
--  TRACKING HISTORY  (Table 14)
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS tracking_history (
    tracking_id  INT AUTO_INCREMENT PRIMARY KEY,
    collector_id INT NOT NULL,
    latitude     DECIMAL(10,8) NOT NULL,
    longitude    DECIMAL(11,8) NOT NULL,
    accuracy     DECIMAL(7,2) NULL,
    client_point_id CHAR(36) NULL,
    `timestamp`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_tracking_history_point (collector_id, client_point_id),
    KEY idx_tracking_history_time (`timestamp`),
    FOREIGN KEY (collector_id) REFERENCES collectors(id) ON DELETE CASCADE
);

-- ────────────────────────────────────────────────────────────
--  RATINGS
-- ────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS ratings (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    rated_by   INT NOT NULL,
    stars      TINYINT NOT NULL,
    comment    VARCHAR(500),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE CASCADE,
    FOREIGN KEY (rated_by) REFERENCES users(id) ON DELETE CASCADE
);
