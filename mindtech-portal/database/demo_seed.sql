-- =====================================================================
-- MindTech Student Portal: Demo Seed Data
-- 3 Microsoft Certification Courses & 30 Enrolled Students with Grades
-- =====================================================================
-- How to import:
-- 1. In phpMyAdmin, click your database (e.g. if0_43483331_portal).
-- 2. Click the "Import" tab at the top.
-- 3. Choose this file (demo_seed.sql) and click "Go".
-- =====================================================================

-- 1. Ensure the instructor account exists
INSERT IGNORE INTO users (role, first_name, last_name, username, password_hash, status)
VALUES ('instructor', 'Instructor', '', 'instructor', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active');

SET @instructor_id = (SELECT id FROM users WHERE username = 'instructor' LIMIT 1);

-- 2. Insert 30 Students (Password for all: Password123!)
INSERT IGNORE INTO users (role, first_name, last_name, username, password_hash, status) VALUES
  ('student', 'Aaron', 'Cruz', 'aaron.cruz', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Bea', 'Santos', 'bea.santos', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Carlos', 'Reyes', 'carlos.reyes', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Diana', 'Lim', 'diana.lim', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Ethan', 'Garcia', 'ethan.garcia', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Fiona', 'Mendoza', 'fiona.mendoza', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Gabriel', 'Ramos', 'gabriel.ramos', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Hannah', 'Torres', 'hannah.torres', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Ian', 'Bautista', 'ian.bautista', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Julia', 'Flores', 'julia.flores', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Kevin', 'Villanueva', 'kevin.villanueva', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Lara', 'Castillo', 'lara.castillo', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Miguel', 'Alvarez', 'miguel.alvarez', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Nicole', 'Aquino', 'nicole.aquino', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Oliver', 'De Leon', 'oliver.deleon', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Patricia', 'Morales', 'patricia.morales', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Quinn', 'Navarro', 'quinn.navarro', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Rafael', 'Soriano', 'rafael.soriano', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Samantha', 'Pascual', 'samantha.pascual', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Timothy', 'Mercado', 'timothy.mercado', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Ursula', 'Tan', 'ursula.tan', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Vincent', 'Dizon', 'vincent.dizon', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Wendy', 'Rivera', 'wendy.rivera', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Xavier', 'Cortez', 'xavier.cortez', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Ysabel', 'Dela Cruz', 'ysabel.delacruz', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Zachary', 'Valenzuela', 'zachary.valenzuela', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Andrei', 'Salazar', 'andrei.salazar', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Chloe', 'Domingo', 'chloe.domingo', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Daniel', 'Ocampo', 'daniel.ocampo', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active'),
  ('student', 'Ella', 'Pineda', 'ella.pineda', '$2y$10$2B4frYDOanWtioxdwWriEOKJ.0xoj.gcKe4WKV1ZZ3ivcTGTnprwC', 'active');

-- 3. Insert 3 Microsoft Courses for the instructor
INSERT INTO classes (instructor_id, name, description, class_code) VALUES
  (@instructor_id, 'AZ-900: Microsoft Azure Fundamentals', 'Core cloud concepts, Azure architecture, compute, storage, security, and governance.', 'AZ900MS1'),
  (@instructor_id, 'PL-300: Microsoft Power BI Data Analyst', 'Data preparation, DAX modeling, interactive report design, and Power BI workspace deployment.', 'PL300DA2'),
  (@instructor_id, 'SC-900: Microsoft Security & Compliance', 'Fundamentals of identity management, Microsoft Entra ID, security posture, and compliance solutions.', 'SC900SC3')
ON DUPLICATE KEY UPDATE description = VALUES(description);

-- 4. Enroll all 30 students into each of the 3 classes
INSERT IGNORE INTO enrollments (class_id, student_id)
SELECT c.id, u.id
FROM classes c
CROSS JOIN users u
WHERE c.class_code IN ('AZ900MS1', 'PL300DA2', 'SC900SC3')
  AND u.role = 'student'
  AND u.username NOT IN ('student');

-- 5. Standard Grading Weights (Activity 20%, Lab 25%, Quiz 25%, Exam 30%)
INSERT IGNORE INTO grading_weights (class_id, category, weight)
SELECT c.id, w.category, w.weight
FROM classes c
CROSS JOIN (
    SELECT 'activity' AS category, 20.00 AS weight UNION ALL
    SELECT 'laboratory', 25.00 UNION ALL
    SELECT 'quiz', 25.00 UNION ALL
    SELECT 'exam', 30.00
) w
WHERE c.class_code IN ('AZ900MS1', 'PL300DA2', 'SC900SC3');

-- 6. Assessments for Each Microsoft Course
-- Class 1: AZ-900
INSERT INTO assessments (class_id, category, title, max_score)
SELECT c.id, 'laboratory', 'Lab 1: Virtual Networks & Subnetting', 50.00 FROM classes c WHERE c.class_code = 'AZ900MS1'
UNION ALL
SELECT c.id, 'laboratory', 'Lab 2: Azure Virtual Machines & Storage', 50.00 FROM classes c WHERE c.class_code = 'AZ900MS1'
UNION ALL
SELECT c.id, 'quiz', 'Quiz 1: Cloud Concepts & SLAs', 30.00 FROM classes c WHERE c.class_code = 'AZ900MS1'
UNION ALL
SELECT c.id, 'activity', 'Hands-on: Cloud Architecture Diagram', 40.00 FROM classes c WHERE c.class_code = 'AZ900MS1'
UNION ALL
SELECT c.id, 'exam', 'Midterm Exam: Azure Fundamentals Certification Prep', 100.00 FROM classes c WHERE c.class_code = 'AZ900MS1'
ON DUPLICATE KEY UPDATE max_score = VALUES(max_score);

-- Class 2: PL-300
INSERT INTO assessments (class_id, category, title, max_score)
SELECT c.id, 'laboratory', 'Lab 1: Power Query ETL & Data Cleansing', 50.00 FROM classes c WHERE c.class_code = 'PL300DA2'
UNION ALL
SELECT c.id, 'laboratory', 'Lab 2: Star Schema Modeling & DAX Measures', 50.00 FROM classes c WHERE c.class_code = 'PL300DA2'
UNION ALL
SELECT c.id, 'quiz', 'Quiz 1: DAX Calculations & Time Intelligence', 30.00 FROM classes c WHERE c.class_code = 'PL300DA2'
UNION ALL
SELECT c.id, 'activity', 'Case Study: Executive Sales Dashboard', 40.00 FROM classes c WHERE c.class_code = 'PL300DA2'
UNION ALL
SELECT c.id, 'exam', 'Midterm Exam: Power BI Analyst Core Assessment', 100.00 FROM classes c WHERE c.class_code = 'PL300DA2'
ON DUPLICATE KEY UPDATE max_score = VALUES(max_score);

-- Class 3: SC-900
INSERT INTO assessments (class_id, category, title, max_score)
SELECT c.id, 'laboratory', 'Lab 1: Microsoft Entra ID Conditional Access', 50.00 FROM classes c WHERE c.class_code = 'SC900SC3'
UNION ALL
SELECT c.id, 'laboratory', 'Lab 2: Microsoft Defender for Cloud & XDR', 50.00 FROM classes c WHERE c.class_code = 'SC900SC3'
UNION ALL
SELECT c.id, 'quiz', 'Quiz 1: Zero Trust & Identity Protection', 30.00 FROM classes c WHERE c.class_code = 'SC900SC3'
UNION ALL
SELECT c.id, 'activity', 'Policy Audit: Compliance Manager Assessment', 40.00 FROM classes c WHERE c.class_code = 'SC900SC3'
UNION ALL
SELECT c.id, 'exam', 'Midterm Exam: Security & Compliance Fundamentals', 100.00 FROM classes c WHERE c.class_code = 'SC900SC3'
ON DUPLICATE KEY UPDATE max_score = VALUES(max_score);

-- 7. Populate Realistic Scores for All Students
INSERT IGNORE INTO scores (assessment_id, student_id, score)
SELECT 
    a.id, 
    u.id, 
    CASE 
        WHEN a.category = 'laboratory' THEN ROUND(a.max_score * (0.80 + ((u.id * 7 + a.id) % 19) / 100.0), 2)
        WHEN a.category = 'quiz'       THEN ROUND(a.max_score * (0.75 + ((u.id * 13 + a.id) % 24) / 100.0), 2)
        WHEN a.category = 'activity'   THEN ROUND(a.max_score * (0.85 + ((u.id * 5 + a.id) % 14) / 100.0), 2)
        WHEN a.category = 'exam'       THEN ROUND(a.max_score * (0.76 + ((u.id * 11 + a.id) % 22) / 100.0), 2)
        ELSE ROUND(a.max_score * 0.88, 2)
    END AS score
FROM assessments a
JOIN classes c ON a.class_id = c.id
JOIN enrollments e ON e.class_id = c.id
JOIN users u ON u.id = e.student_id
WHERE c.class_code IN ('AZ900MS1', 'PL300DA2', 'SC900SC3');

-- 8. Attendance Sessions (2 sessions per class: Recent & Today)
INSERT IGNORE INTO attendance_sessions (class_id, session_date, start_time, end_time, qr_token, wifi_ip)
SELECT c.id, CURDATE(), '08:00:00', '12:00:00', LOWER(MD5(CONCAT('session-today-', c.class_code))), '192.168.1.1'
FROM classes c WHERE c.class_code IN ('AZ900MS1', 'PL300DA2', 'SC900SC3')
UNION ALL
SELECT c.id, DATE_SUB(CURDATE(), INTERVAL 2 DAY), '08:00:00', '12:00:00', LOWER(MD5(CONCAT('session-prev-', c.class_code))), '192.168.1.1'
FROM classes c WHERE c.class_code IN ('AZ900MS1', 'PL300DA2', 'SC900SC3');

-- 9. Attendance Logs for Students
INSERT IGNORE INTO attendance (class_id, student_id, session_date, status, time_in)
SELECT 
    s.class_id, 
    e.student_id, 
    s.session_date,
    CASE ((e.student_id * 3 + s.id) % 10)
        WHEN 0 THEN 'late'
        WHEN 1 THEN 'absent'
        WHEN 2 THEN 'excused'
        ELSE 'present'
    END AS status,
    CASE ((e.student_id * 3 + s.id) % 10)
        WHEN 0 THEN '08:18:22'
        WHEN 1 THEN NULL
        WHEN 2 THEN NULL
        ELSE '08:03:15'
    END AS time_in
FROM attendance_sessions s
JOIN enrollments e ON e.class_id = s.class_id
WHERE s.session_date IN (CURDATE(), DATE_SUB(CURDATE(), INTERVAL 2 DAY));
