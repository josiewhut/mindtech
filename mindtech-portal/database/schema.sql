-- MindTech Student Portal: schema (MySQL / MariaDB)
-- Note for shared hosting (e.g. InfinityFree, cPanel):
-- Create your database in your hosting control panel first, select it in phpMyAdmin, then import this file.
-- (The statements below assume the target database is already selected).

-- CREATE DATABASE IF NOT EXISTS mindtech_portal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
-- USE mindtech_portal;

CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role          ENUM('admin','instructor','student') NOT NULL,
  first_name    VARCHAR(60)  NOT NULL,
  last_name     VARCHAR(60)  NOT NULL,
  username             VARCHAR(120) NOT NULL,
  password_hash        VARCHAR(255) NOT NULL,
  security_question    VARCHAR(160) NULL DEFAULT NULL,
  security_answer_hash VARCHAR(255) NULL DEFAULT NULL,
  status               ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_username (username)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS classes (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  instructor_id INT UNSIGNED NOT NULL,
  name          VARCHAR(120) NOT NULL,
  description   VARCHAR(255) NULL,
  class_code    CHAR(8) NOT NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_class_code (class_code),
  UNIQUE KEY uq_instructor_class_name (instructor_id, name),
  FOREIGN KEY (instructor_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS enrollments (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  class_id   INT UNSIGNED NOT NULL,
  student_id INT UNSIGNED NOT NULL,
  joined_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_enroll (class_id, student_id),
  FOREIGN KEY (class_id)   REFERENCES classes(id) ON DELETE CASCADE,
  FOREIGN KEY (student_id) REFERENCES users(id)   ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS assessments (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  class_id   INT UNSIGNED NOT NULL,
  category   ENUM('activity','laboratory','quiz','exam','other') NOT NULL,
  title      VARCHAR(120) NOT NULL,
  max_score  DECIMAL(6,2) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_class_assessment (class_id, category, title),
  FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Category weights per class (used by automatic grade computation)
CREATE TABLE IF NOT EXISTS grading_weights (
  id       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  class_id INT UNSIGNED NOT NULL,
  category ENUM('activity','laboratory','quiz','exam','other') NOT NULL,
  weight   DECIMAL(5,2) NOT NULL,           -- percent, e.g. 30.00
  UNIQUE KEY uq_weight (class_id, category),
  FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS scores (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  assessment_id INT UNSIGNED NOT NULL,
  student_id    INT UNSIGNED NOT NULL,
  score         DECIMAL(6,2) NOT NULL,
  updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_score (assessment_id, student_id),
  FOREIGN KEY (assessment_id) REFERENCES assessments(id) ON DELETE CASCADE,
  FOREIGN KEY (student_id)    REFERENCES users(id)       ON DELETE CASCADE
) ENGINE=InnoDB;

-- Attendance sessions uploaded by the instructor (date + start/end time window + unique QR token + classroom Wi-Fi IP)
CREATE TABLE IF NOT EXISTS attendance_sessions (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  class_id     INT UNSIGNED NOT NULL,
  session_date DATE NOT NULL,
  start_time   TIME NOT NULL,
  end_time     TIME NOT NULL,
  qr_token     CHAR(32) NOT NULL,
  wifi_ip      VARCHAR(45) DEFAULT NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_class_session (class_id, session_date),
  UNIQUE KEY uq_session_qr (qr_token),
  FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS attendance (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  class_id     INT UNSIGNED NOT NULL,
  student_id   INT UNSIGNED NOT NULL,
  session_date DATE NOT NULL,
  status       ENUM('present','late','absent','excused') NOT NULL,
  time_in      TIME NULL DEFAULT NULL,
  UNIQUE KEY uq_att (class_id, student_id, session_date),
  FOREIGN KEY (class_id)   REFERENCES classes(id) ON DELETE CASCADE,
  FOREIGN KEY (student_id) REFERENCES users(id)   ON DELETE CASCADE
) ENGINE=InnoDB;

-- Audit trail of security-relevant and data-changing actions (no foreign keys, so entries survive account deletion)
CREATE TABLE IF NOT EXISTS audit_logs (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  actor_id       INT UNSIGNED NULL,
  actor_username VARCHAR(120) NULL,
  actor_role     VARCHAR(20) NULL,
  action         VARCHAR(50) NOT NULL,
  entity_type    VARCHAR(40) NULL,
  entity_id      INT UNSIGNED NULL,
  details        VARCHAR(500) NOT NULL DEFAULT '',
  ip_address     VARCHAR(45) NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_audit_created (created_at),
  KEY idx_audit_actor (actor_id),
  KEY idx_audit_action (action)
) ENGINE=InnoDB;

-- In-portal user notifications
CREATE TABLE IF NOT EXISTS notifications (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id    INT UNSIGNED NOT NULL,
  type       VARCHAR(50) NOT NULL DEFAULT 'system',
  title      VARCHAR(150) NOT NULL,
  message    VARCHAR(500) NOT NULL,
  link       VARCHAR(255) NULL DEFAULT NULL,
  is_read    TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_user_read (user_id, is_read),
  KEY idx_user_created (user_id, created_at),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Shared class learning materials uploaded by instructors for student view/download
CREATE TABLE IF NOT EXISTS class_materials (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  class_id      INT UNSIGNED NOT NULL,
  instructor_id INT UNSIGNED NOT NULL,
  title         VARCHAR(150) NOT NULL,
  description   VARCHAR(500) NULL DEFAULT NULL,
  original_name VARCHAR(255) NOT NULL,
  stored_name   VARCHAR(100) NOT NULL,
  mime_type     VARCHAR(120) NOT NULL,
  file_size     INT UNSIGNED NOT NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_mat_class (class_id, created_at),
  FOREIGN KEY (class_id)      REFERENCES classes(id) ON DELETE CASCADE,
  FOREIGN KEY (instructor_id) REFERENCES users(id)   ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Sample accounts for testing. Password for all three: Password123!
-- Remove these rows before real use; admins will create accounts from admin/users.php later.
INSERT IGNORE INTO users (role, first_name, last_name, username, password_hash) VALUES
  ('admin',      'Admin',      '', 'admin',      '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC'),
  ('instructor', 'Instructor', '', 'instructor', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC'),
  ('student',    'Student',    '', 'student',    '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC');
