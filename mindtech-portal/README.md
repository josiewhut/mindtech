# MindTech Student Portal and Academic Records System

Web-based portal where instructors create classes and record scores and attendance, and students join with a class code and view their own records. Built with PHP, MySQL, and Bootstrap 5 (loaded with Bootstrap Icons and the Source Serif 4 font via CDN).

## Current status

| Step | Feature | Status |
|------|---------|--------|
| 1 | Project setup | Done |
| 2 | Database schema and sample accounts | Done |
| 3 | Login, sessions, role-based redirect | Done |
| 4 | Dashboard shells (admin, instructor, student) | Done |
| 5 | Class creation and joining with a class code | Done |
| 6 | Assessments and score encoding | Done |
| 7 | Attendance recording | Done |
| 8 | Automatic grade computation | Done |
| 9 | Student view of scores and attendance | Done |
| 10 | Admin account management and backup | Done |

## Setup (XAMPP)

1. Copy this folder into `xampp/htdocs/` and start Apache and MySQL.
2. Open `http://localhost/mindtech-portal/`. On first run the app creates the `mindtech_portal` database, the tables, and the sample accounts automatically from `database/schema.sql`. No phpMyAdmin import is needed.
3. If the folder name or location differs, change `BASE_URL` in `config/config.php`. If MySQL has a root password, change it in `config/database.php`.
4. After setup, set `AUTO_INSTALL` to `false` in `config/config.php` (recommended for real deployments).

To reset everything, drop the `mindtech_portal` database in phpMyAdmin and reload the site; it will be rebuilt. Importing `schema.sql` manually still works too.

Troubleshooting: "Database error" means MySQL is not running or the credentials in `config/database.php` are wrong (check the PHP error log).

Bootstrap 5.3.3 and Bootstrap Icons 1.11.3 load from the jsDelivr CDN, and the heading font (Source Serif 4) loads from Google Fonts, so the browser needs an internet connection to show the styled pages. The URLs and integrity hashes are in `config/config.php`. Without internet the pages still work but appear unstyled.

## Sample accounts (testing only)

Password for all: `Password123!`

| Role | Username |
|------|----------|
| Admin | admin |
| Instructor | instructor |
| Student | student |

Delete these rows from the `users` table before any real use.

Already created the database with the old `email` column? `config/database.php` automatically renames `users.email` to `users.username` and updates the sample usernames on the next page load when `AUTO_INSTALL` is `true` (or you can drop `mindtech_portal` in phpMyAdmin and reload the site).

## File structure

```
mindtech-portal/
├── README.md
├── index.php                 entry point: redirects to login or the user's dashboard
├── login.php                 login form and student-only account creation
├── logout.php                destroys the session
├── profile.php               edit account details (name, username) and change password for all roles
├── config/
│   ├── config.php            BASE_URL, app name, session timeout, AUTO_INSTALL
│   └── database.php          PDO connection; auto-creates database and tables on first run
├── includes/
│   ├── auth.php              sessions, require_role(), CSRF helpers, e()
│   ├── grades.php            shared automatic grade computation (weights & class standing)
│   ├── header.php            shared top bar for logged-in pages
│   ├── ui.php                render_dashboard() section list shared by all dashboards
│   └── footer.php
├── database/
│   └── schema.sql            tables and sample accounts (read by auto-install)
├── assets/
│   └── css/style.css         custom styles on top of Bootstrap (school records look)
├── admin/
│   ├── dashboard.php
│   ├── users.php             create accounts, reset passwords, activate/deactivate users
│   ├── classes.php           view all classes, instructors, and enrolled students
│   ├── records.php           monitor scores, attendance, and class standing across classes
│   └── backup.php            download SQL backups and restore academic records
├── instructor/
│   ├── dashboard.php
│   ├── classes.php           create classes, copy class codes, view enrolled students
│   ├── scores.php            create assessments and encode student scores
│   ├── attendance.php        upload attendance sessions, generate QR codes, and record attendance
│   └── standing.php          configure category weights and view computed grades
└── student/
    ├── dashboard.php
    ├── classes.php           join a class with an 8-character code, view enrolled classes
    ├── scores.php            view personal assessment scores per class
    ├── attendance.php        scan session QR code to time in and view personal attendance
    └── standing.php          view personal computed grade and category breakdown
```

## Database tables

`users`, `classes`, `enrollments`, `assessments`, `grading_weights`, `scores`, `attendance_sessions`, `attendance`. See `database/schema.sql`.

## Security & efficiency notes

- Passwords hashed with `password_hash()` (bcrypt) and checked with `password_verify()`.
- Session ID regenerated on login; cookies are HttpOnly, SameSite=Lax, and automatically marked `Secure` under HTTPS or behind an HTTPS reverse proxy (`X-Forwarded-Proto`); 30-minute idle timeout.
- HTTP security headers (`X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`) sent on all responses.
- `.htaccess` rules disable directory listing (`Options -Indexes`) and block direct HTTP access to `config/`, `database/`, and `includes/`.
- CSRF tokens verified on all state-changing forms (`login.php`, `instructor/classes.php`, `student/classes.php`); lockout for one minute after 5 failed login attempts.
- Every protected page starts with `require_role(...)`; users who open another role's page are sent back to their own dashboard. Active account status and role are verified against `users` on every database-connected request (`config/database.php`) so deactivated accounts are logged out immediately.
- Database-level uniqueness and referential integrity across all 8 tables (`uq_username`, `uq_class_code`, `uq_instructor_class_name`, `uq_enroll`, `uq_class_assessment`, `uq_weight`, `uq_score`, `uq_class_session`, `uq_session_qr`, `uq_att`, and `FOREIGN KEY` constraints).
- Shared input normalization and validation helpers (`clean_text()`, `valid_person_name()`, `valid_username()`, `valid_decimal_input()`, `valid_iso_date()` in `includes/auth.php`) enforce consistent formatting, prevent future-dated attendance or non-standard numeric inputs, and block SQL restores that target tables outside the portal.
- All database queries use PDO prepared statements (`ATTR_EMULATE_PREPARES => false`), atomic single-query inserts (`INSERT` with duplicate-key retry for class codes; `INSERT IGNORE` on `uq_enroll` for student enrollments), and strict `ONLY_FULL_GROUP_BY`-compatible SQL; all output goes through `e()`.

## Online deployment (production checklist)

The app is ready for online hosting (shared cPanel/Apache hosts, VPS, or cloud platforms like Render/Railway) while keeping XAMPP defaults for local development:

1. **Environment variables (or `config/` settings)**:
   - `APP_BASE_URL`: set to `""` (empty) when deployed at the root of a domain (e.g. `https://portal.example.com`), or `"/subpath"` if hosted in a subfolder. Defaults to `"/mindtech-portal"` locally.
   - `APP_AUTO_INSTALL`: set to `"false"` (or `false` in `config/config.php`) after the database tables are created so production requests skip the table-existence check.
   - `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`: set your production MySQL/MariaDB credentials via environment variables or directly in `config/database.php`.
2. **Database initialization**:
   - On managed MySQL hosts where the database user cannot run `CREATE DATABASE`, pre-create the database in your hosting panel, set `DB_NAME` to match, and either import `database/schema.sql` once or let the first page load with `APP_AUTO_INSTALL=true` create the tables automatically.
3. **Remove sample accounts**:
   - Before going live, delete the three sample rows from the `users` table:
     ```sql
     DELETE FROM users WHERE username IN ('admin', 'instructor', 'student');
     ```
4. **HTTPS & web server protection**:
   - Serve the site over HTTPS; `includes/auth.php` automatically sets the `Secure` cookie flag on direct HTTPS and behind reverse proxies/CDNs (`HTTP_X_FORWARDED_PROTO = https`).
   - On Apache, the included `.htaccess` files block direct web access to `config/`, `database/`, and `includes/`. On Nginx, add `location ~ ^/(config|database|includes)/ { deny all; }`.

## Changelog

Newest first. Updated with every change.

### 2026-11-17
- Progressive-disclosure tabbed & modal UI (`instructor/attendance.php`, `instructor/scores.php`, `instructor/standing.php`, `profile.php`, `admin/audit.php`, `student/dashboard.php`, `instructor/dashboard.php`): refactored multi-section pages so only one primary workspace is visible on load. Moved creation/configuration forms into header-triggered modals (`#uploadSessionModal`, `#qrModal`, `#newAssessmentModal`, `#weightsModal`, `#createUserModal`), replaced stacked panels with Bootstrap tabs (`Attendance sheet` / `Sessions history`, `Account details` / `Security & password`, and dashboard activity tabs), and tucked secondary audit filters inside a collapsible `#auditFiltersCollapse` drawer.
- Cleaner portal layout (`assets/css/style.css`, `student/dashboard.php`, `instructor/dashboard.php`, `admin/dashboard.php`, `student/attendance.php`, `notifications.php`, `admin/audit.php`, `admin/users.php`): widened `.app-content` to `1240px`, softened `.records` card borders/shadows, replaced rows of 3–4 separate stat cards with a single unified `.stat-strip`, integrated the `admin/audit.php` filter controls into a `.panel-toolbar` inside the log table card, and moved the `Create account` form in `admin/users.php` into a modal (`#createUserModal`) so the accounts table spans full width.
- Role-specific live dashboards (`student/dashboard.php`, `instructor/dashboard.php`, `admin/dashboard.php`): replaced the redundant navigation "Sections" list (now handled by the sidebar) with live KPI cards and actionable panels per role:
  - **Student**: enrolled classes, average standing, attendance rate, unread notifications, today's active/upcoming attendance sessions (with classroom Wi-Fi indicator and direct **Scan QR** button), and the 5 most recent assessment scores.
  - **Instructor**: class/enrollment/assessment/today's-session counts, today's attendance sessions with live `Present / Late / Absent / Excused` counts, and a classes snapshot table with quick links to Scores, Attendance, and Standing.
  - **Admin**: account totals by role/status, class & enrollment totals, today's uploaded sessions, 24-hour security alerts, and the latest 8 `audit_logs` entries.
- Unified sidebar layout for all roles (`includes/header.php`, `includes/footer.php`): enabled the `.app-shell` / `.app-side` sidebar and `.app-top` bar for **Admin** (`Accounts`, `All classes`, `Records`, `Backup`, `Audit logs`, `Notifications`, `Profile`) and **Instructor** (`My classes`, `Scores`, `Attendance`, `Class standing`, `Notifications`, `Profile`) accounts, matching the Student layout.
- Notification logic & CSS fixes (`includes/header.php`, `includes/ui.php`, `notifications.php`, `assets/css/style.css`, `student/classes.php`): ensured `config/database.php` loads in `includes/header.php` so dashboards display notifications, fixed first-visit unread badge count ordering, hardened redirect validation in `notifications.php`, preserved unread filter state across actions, and added `line-clamp: 2` + mobile dropdown positioning in `assets/css/style.css`.

### 2026-11-16
- In-portal notifications system (`notifications` table, `notifications.php`, `includes/header.php`, `includes/ui.php`, `includes/auth.php`): added a top-right notification bell icon with an unread badge on both the student and admin/instructor headers. The dropdown reveals recent notifications with category icons, relative timestamps (`time_ago()`), and a 1-click "Mark all read" button. Clicking a notification automatically marks it as read and navigates to the relevant detail. A dedicated `notifications.php` activity center allows users to review all or unread notifications, toggle individual read statuses, clear read notifications, and jump directly to relevant records. Real-time notifications are automatically triggered when: students join classes (notifying instructors), instructors post new assessments or encode scores (notifying enrolled students), attendance sessions are uploaded or recorded, students complete a QR time-in, and account security details or passwords are changed. Auto-migrated via `schema_v9_synced` in `config/database.php`.

### 2026-11-15
- Log out confirmation (`includes/header.php`, `includes/footer.php`, `logout.php`): added a Bootstrap 5 modal confirmation dialog (`#logoutModal`) when clicking "Log out" from any role's interface (student sidebar, admin/instructor navbar). The modal prevents accidental session terminations by asking the user to confirm logout, offering a "Cancel" button to stay on the current page and a "Log out" button with CSRF protection. If `logout.php` is accessed directly via GET, it presents a standalone confirmation card rather than abruptly ending the session.

### 2026-11-10
- Admin audit logs (`admin/audit.php`, `audit_logs` table, `audit_log()` in `includes/auth.php`): added a read-only audit trail for the admin role, linked from `admin/dashboard.php`. Records who did what, when, and from which IP for: sign-ins, failed sign-ins, lockouts, logouts, student registration (`login.php`, `logout.php`), profile and password changes (`profile.php`), admin account creation / activation / password resets (`admin/users.php`), backup downloads and restores (`admin/backup.php`), class creation and joining, assessment creation / deletion, score saving, grading weight changes, attendance session upload / QR regeneration / Wi-Fi sync / deletion / recording, and QR time-ins plus scans rejected for being off the classroom Wi-Fi. The viewer supports search, activity / role / date filters, pagination, and CSV export (the export is itself logged). Passwords, hashes, and QR tokens are never written to the log. `audit_logs` has no foreign keys so entries survive account deletion, and it is intentionally excluded from backup/restore so a restore cannot rewind the audit trail. Auto-migrated via `schema_v8_synced` in `config/database.php`.

### 2026-11-09
- Classroom Wi-Fi-restricted QR code session time-in (`attendance_sessions.qr_token`, `attendance_sessions.wifi_ip`, `instructor/attendance.php`, `student/attendance.php`): replaced the plain Time-in button with per-session QR codes displayed on both `instructor/attendance.php` and `student/attendance.php` and locked to the classroom Wi-Fi network (`client_network_ip()` and `same_wifi_network()` in `includes/auth.php`). Uploading an attendance session, regenerating its QR code, or clicking **Sync Wi-Fi** on `instructor/attendance.php` records the instructor's classroom Wi-Fi IP (`wifi_ip`). When a student scans the QR code (via **Scan with camera** using `HTML5_QRCODE_JS` or a phone camera), the server verifies whether they are connected to the classroom Wi-Fi and rejects scans made from home or another network.
- Profile section for all roles (`profile.php`): added a **Profile** page accessible from `admin/dashboard.php`, `instructor/dashboard.php`, `student/dashboard.php`, and the top navigation bar (`includes/header.php`) where any logged-in user can update their name, username (with duplicate checking), and password (verifying current password).
- Instructor-uploaded attendance sessions (`attendance_sessions`): moved attendance scheduling from a fixed class time to per-session date and time uploads in `instructor/attendance.php` (`session_date`, `start_time`, `end_time`, stored in `attendance_sessions` with `uq_class_session`). Students can **Time in** on `student/attendance.php` during the instructor's uploaded session window (marked **Present** if `< 10` mins after `start_time`, or **Late** if `>= 10` mins after `start_time`), instructors can record/override attendance with automatic timestamps, and `sync_expired_attendance()` automatically marks unmarked enrolled students **Absent** once an uploaded session's `end_time` passes.
- Data consistency, duplicate prevention, and validation hardening: added `uq_instructor_class_name (instructor_id, name)` on `classes` and `uq_class_assessment (class_id, category, title)` on `assessments` in `database/schema.sql` (with auto-migration in `config/database.php`), live active-account verification in `config/database.php`, shared validation/normalization helpers (`clean_text()`, `valid_person_name()`, `valid_username()`, `valid_decimal_input()`, `valid_iso_date()`) in `includes/auth.php`, future-date prevention in `instructor/attendance.php`, and statement allowlisting in `admin/backup.php`.
- Changed `email` to `username` across the entire portal: renamed `users.email` to `users.username` in `database/schema.sql` (with automatic column migration and sample account username update to `admin`, `instructor`, `student` in `config/database.php`), and updated all login, student registration, admin account management, class roster, score, attendance, and class standing views.
- Student self-registration on `login.php`: added a **Create student account** tab (`?mode=register`) on `login.php` that allows users to register an account strictly under the `student` role (hardcoded server-side; instructor and admin accounts remain restricted to administrator creation in `admin/users.php`).
- Step 10 — Admin account management and backup: added `admin/users.php` for creating admin/instructor/student accounts, resetting passwords, and activating/deactivating users, plus `admin/backup.php` for pure-PHP PDO SQL backup downloads and restores (works on online hosts without requiring `mysqldump`). Linked both on `admin/dashboard.php`.
- Step 8 — Automatic grade computation: added `includes/grades.php` for shared weighted grade and attendance rate calculation, `instructor/standing.php` for instructors to configure per-class category weights (`grading_weights` totaling 100%) and view computed student grades, `student/standing.php` for students to inspect their overall grade and category breakdown, and a Class standing tab on `admin/records.php`. Linked across `instructor/dashboard.php`, `instructor/classes.php`, `student/dashboard.php`, and `student/classes.php`.
- Schedule-aware attendance & student "Time in": added `start_time` and `end_time` to `classes` and `time_in` to `attendance` in `database/schema.sql` (with auto-migration in `config/database.php`). When an instructor records attendance (`present`, `late`, `absent`, `excused`) on `instructor/attendance.php`, a timestamp is saved automatically and the student no longer needs to time in. When a student clicks **Time in now** on `student/attendance.php`, their attendance is marked **Present** or **Late** (if 10+ minutes past `start_time`). Once `end_time` passes, any enrolled student still without a record for that session is automatically marked **Absent** (`sync_expired_attendance()` in `includes/auth.php`).
- Step 7 & Step 9 — Attendance recording and student/admin views: added `instructor/attendance.php` for recording and updating student attendance (`present`, `late`, `absent`, `excused`) per class and session date in a single transaction, `student/attendance.php` for students to view their session attendance and summary counts per class, and an Attendance view on `admin/records.php`. Linked across `instructor/dashboard.php`, `instructor/classes.php`, `student/dashboard.php`, and `student/classes.php`.
- Updated Student and Admin views for classes and scores: added `student/scores.php` (students view their own assessment scores and percentages per enrolled class, linked from `student/dashboard.php` and `student/classes.php`), `admin/classes.php` (admins view all classes, instructors, and enrolled rosters), and `admin/records.php` (admins monitor assessments and scores across classes, linked from `admin/dashboard.php`).
- Step 6 — Assessments and score encoding: added `instructor/scores.php` for creating assessments (`activity`, `laboratory`, `quiz`, `exam`, `other`) and batch-encoding enrolled students' scores in a transaction; linked from `instructor/dashboard.php` and `instructor/classes.php`.
- Removed unused local `assets/vendor/` files so all Bootstrap 5, Bootstrap Icons, and font assets load exclusively from CDNs; fixed dashboard row links in `includes/ui.php` and added stylesheet cache-busting in `includes/header.php`.
- Production & online deployment readiness: added environment variable support (`APP_BASE_URL`, `APP_AUTO_INSTALL`, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`) with XAMPP fallbacks in `config/config.php` and `config/database.php`; added reverse-proxy HTTPS cookie detection, HTTP security headers, and a portable `str_len()` helper (works even without `ext-mbstring`) in `includes/auth.php`; optimized class creation and enrollment to atomic single-round-trip queries with `ONLY_FULL_GROUP_BY` compatibility; added `.htaccess` files to protect `config/`, `database/`, and `includes/`; documented online deployment in `README.md`.
- Step 5 — Class creation and joining with a class code: added `instructor/classes.php` (instructors create classes with an auto-generated unique 8-character code, copy codes, and view enrolled students) and `student/classes.php` (students join a class by entering its 8-character code and see their enrolled classes). Linked both from `instructor/dashboard.php` and `student/dashboard.php` via `includes/ui.php`.

### 2026-10-31
- Sample accounts now have only a role name (Admin, Instructor, Student) with no first or last name. `login.php` trims the display name so empty last names leave no extra space. If you already created the database, run the UPDATE statement from the README note or drop the `mindtech_portal` database and reload.
- Everything now loads from CDNs: the heading font (Source Serif 4) comes from Google Fonts (`FONTS_CSS` in `config/config.php`). Removed `assets/vendor/` and the local `@font-face` rule in `style.css`; the project has no bundled third-party files.
- Bootstrap and Bootstrap Icons now load from the jsDelivr CDN (pinned versions with integrity hashes, defined once in `config/config.php`). Removed the local copies in `assets/vendor/bootstrap/` and `assets/vendor/bootstrap-icons/`. Pages need an internet connection to load styles. Only the heading font is still bundled locally.
- New look (school records office): deep green and slate with a brass-ringed seal on the letterhead, Source Serif 4 headings (bundled locally, replaces Bricolage Grotesque), and a plain white login panel with a show/hide password button. Dashboards now list their sections as rows marked Not yet available instead of feature cards. Changed `style.css`, `login.php`, `includes/header.php`, `includes/ui.php`.
- Visual redesign: navy, blue, and gold palette (gold nods to medals and certification); Bricolage Grotesque headings; Bootstrap Icons. Login page now shows a sample student score card. Dashboards use a welcome banner and role-specific feature cards marked "Coming soon" until built. Added `includes/ui.php` and bundled the icon and font files in `assets/vendor/`.
- Switched the UI to Bootstrap 5.3.3, bundled locally in `assets/vendor/bootstrap/` (no internet needed). Rebuilt the login page, top navbar, and dashboard shells with Bootstrap components; `style.css` reduced to a few custom rules. `includes/footer.php` now loads Bootstrap's JS.
- Added automatic database setup: `config/database.php` creates the database and runs `schema.sql` on first run when `AUTO_INSTALL` is true (new setting in `config/config.php`). Manual phpMyAdmin import is no longer required.
- Added this README.
- Moved sample accounts into `database/schema.sql` (one import sets up everything); removed `database/seed.php`.
- Initial build: database schema, login page, sessions, role-based redirect, dashboard shells, stylesheet.
