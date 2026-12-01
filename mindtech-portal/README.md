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

The portal is designed for high-security, turnkey production deployment across Apache (shared cPanel/VPS, InfinityFree), Nginx + PHP-FPM, or cloud containers (Docker, Render, Railway, AWS, DigitalOcean) while remaining zero-configuration for local XAMPP development.

### Quick Guide: Deploying to InfinityFree (Free Hosting)

1. **Create an Account & Free Domain**:
   - In InfinityFree, create a new hosting account (e.g. `yourname.infinityfreeapp.com`).
2. **Create the Database in vPanel**:
   - Go to the **Control Panel (vPanel)** > **MySQL Databases**.
   - Create a new database (e.g., `portal`). InfinityFree will prefix it, giving you something like `epiz_12345678_portal`.
   - Take note of your **MySQL Details** from the sidebar or MySQL Databases page:
     - **MySQL Hostname**: e.g., `sql123.epizy.com` (*never* `localhost` on InfinityFree)
     - **Database Name**: e.g., `epiz_12345678_portal`
     - **MySQL Username**: e.g., `epiz_12345678`
     - **MySQL Password**: your vPanel account password
3. **Upload Files**:
   - Use the web File Manager (Monsta FTP) or FileZilla to upload all files and folders into your domain's `/htdocs/` directory.
   - *Tip*: Upload all files directly inside `htdocs/` so the portal opens at `https://yourname.infinityfreeapp.com/`. The portal auto-detects `APP_BASE_URL=""` automatically.
4. **Configure Database Credentials (`.env`)**:
   - Inside `/htdocs/`, create a `.env` file (or rename [.env.example](file:///c:/xampp/htdocs/mindtech-portal/.env.example) to `.env`):
     ```env
     APP_ENV=production
     APP_DEBUG=false
     APP_AUTO_INSTALL=true
     DB_HOST=sql123.epizy.com
     DB_PORT=3306
     DB_NAME=epiz_12345678_portal
     DB_USER=epiz_12345678
     DB_PASS=your_vpanel_password
     ```
   - *Note*: If `.env` is hidden by your FTP client or file manager, you can also set these directly in [config/database.php](file:///c:/xampp/htdocs/mindtech-portal/config/database.php).
5. **Initialize Database**:
   - Because `APP_AUTO_INSTALL=true` is set, simply opening your website in a browser will automatically create all tables and sample accounts!
   - Alternatively, open **phpMyAdmin** from vPanel, select `epiz_12345678_portal`, and import [database/schema.sql](file:///c:/xampp/htdocs/mindtech-portal/database/schema.sql).
   - Once initialized, set `APP_AUTO_INSTALL=false` in `.env`.
6. **Enable Free SSL (Mandatory for QR Camera Time-in)**:
   - Modern mobile browsers require **HTTPS** for camera access (`HTML5_QRCODE_JS`).
   - In your InfinityFree Client Area, click **Free SSL Certificates**, choose your domain, select **ZeroSSL** or **Let's Encrypt**, add the automatic CNAME record, and click **Install SSL Certificate**.
   - Always access your portal over `https://`.
7. **Purge Test Accounts**:
   - In phpMyAdmin, run:
     ```sql
     DELETE FROM users WHERE username IN ('admin', 'instructor', 'student');
     ```
   - Register your real admin or student accounts.

---

### 1. Environment Configuration (`.env` or Server Environment Variables)
Copy [.env.example](file:///c:/xampp/htdocs/mindtech-portal/.env.example) to `.env` in the project root (or set corresponding environment variables in your server/hosting panel):
```bash
cp .env.example .env
```
Key configuration parameters:
- `APP_ENV`: Set to `production` (disables raw error display, enables hardened error logging). Set to `development` locally.
- `APP_DEBUG`: Set to `false` in production. When `true`, database error traces are shown for troubleshooting.
- `APP_BASE_URL`: Set to `""` (empty) when the portal is hosted at a domain root (e.g. `https://portal.school.edu`), or `"/subpath"` if hosted in a subfolder (e.g. `https://example.com/portal`). Defaults to `"/mindtech-portal"` locally.
- `APP_TIMEZONE`: Timezone for attendance, scores, and timestamps (defaults to `Asia/Manila`).
- `APP_AUTO_INSTALL`: Set to `true` on the very first run to automatically build the database schema and sample accounts. Once created, set to `false` for optimal production response times (bypassing repetitive table checks).
- `APP_TRUST_PROXY`: Set to `true` when deployed behind a reverse proxy, load balancer, or CDN (Cloudflare, AWS ALB, Nginx reverse proxy). Enables trusted header parsing for client IPs (`CF-Connecting-IP`, `X-Forwarded-For`) so audit logs and brute-force throttling accurately identify remote clients instead of the proxy IP.
- `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`: Production MySQL/MariaDB credentials.

### 2. Database Initialization & Sample Account Cleanup
1. On managed MySQL hosts (e.g., cPanel or cloud DBs) where your database user lacks `CREATE DATABASE` privileges, create the database in your control panel and provide the credentials in `.env`.
2. Either run the site once with `APP_AUTO_INSTALL=true` or import [database/schema.sql](file:///c:/xampp/htdocs/mindtech-portal/database/schema.sql) directly via phpMyAdmin or the MySQL CLI:
   ```bash
   mysql -u db_user -p mindtech_portal < database/schema.sql
   ```
3. **CRITICAL**: Before opening the portal to faculty and students, delete the default testing accounts:
   ```sql
   DELETE FROM users WHERE username IN ('admin', 'instructor', 'student');
   ```
   Create your initial production Administrator account either through `admin/users.php` or by inserting an admin record with a custom bcrypt password hash.

### 3. Web Server Hardening

#### Apache / cPanel
The root [.htaccess](file:///c:/xampp/htdocs/mindtech-portal/.htaccess) and internal directory [.htaccess](file:///c:/xampp/htdocs/mindtech-portal/config/.htaccess) files are configured with:
- `Options -Indexes -MultiViews`: Disables directory browsing and file negotiation.
- Dual Apache 2.2 and Apache 2.4 access controls (`Require all denied` / `Deny from all`).
- Defense-in-depth rewrites blocking direct HTTP access to `config/`, `database/`, and `includes/`.
- Protection against direct access to `.env`, `.git`, `.sql`, `.log`, `.md`, and `.bak` files.
- Automated Gzip compression (`mod_deflate`) and 30-day browser caching headers (`mod_expires`).

#### Nginx + PHP-FPM
A production-ready server block is provided in [nginx.conf.example](file:///c:/xampp/htdocs/mindtech-portal/nginx.conf.example). It enforces:
- HTTP to HTTPS redirection.
- FastCGI execution for `.php` files passing `APP_ENV`, `APP_BASE_URL`, and `APP_TRUST_PROXY`.
- Strict blocking (`404 Not Found`) of internal folders (`config`, `database`, `includes`), dotfiles, and sensitive extensions (`.sql`, `.env`, `.md`, `.log`).
- High-performance static asset caching for CSS, JS, fonts, and images.

### 4. SSL / HTTPS & Security Headers
All portal pages automatically emit comprehensive security headers via [includes/auth.php](file:///c:/xampp/htdocs/mindtech-portal/includes/auth.php):
- `X-Frame-Options: SAMEORIGIN` (Clickjacking defense)
- `X-Content-Type-Options: nosniff` (MIME sniffing prevention)
- `Referrer-Policy: strict-origin-when-cross-origin`
- `Permissions-Policy: camera=(self), microphone=(), geolocation=()` (Restricts hardware access to camera for QR code attendance scanning)
- `Content-Security-Policy`: Pinned to self, Google Fonts, and jsDelivr CDN assets
- `Strict-Transport-Security`: HSTS header (`max-age=31536000; includeSubDomains`) automatically sent over HTTPS connections
- Cookie Hardening: `HttpOnly`, `SameSite=Lax`, and `Secure` flags automatically applied to session cookies.

### 5. Academic Data Backups & Maintenance
- Administrators can generate instant single-file SQL dumps via **Admin > Backup** (`admin/backup.php`) or restore records with automatic foreign key dependency ordering and table allowlisting.
- All administrative and security actions are continuously logged to the `audit_logs` table.

## Changelog

Newest first. Updated with every change.

### 2026-11-30
- **Instructor & Admin Dashboard Analytics and Graphs** ([instructor/dashboard.php](file:///c:/xampp/htdocs/mindtech-portal/instructor/dashboard.php), [admin/dashboard.php](file:///c:/xampp/htdocs/mindtech-portal/admin/dashboard.php), [config/config.php](file:///c:/xampp/htdocs/mindtech-portal/config/config.php), [assets/css/style.css](file:///c:/xampp/htdocs/mindtech-portal/assets/css/style.css)):
  - Added `CHART_JS` (Chart.js 4.4.7 via jsDelivr CDN) to [config/config.php](file:///c:/xampp/htdocs/mindtech-portal/config/config.php).
  - **Instructor Dashboard**: Added a 2-column chart row (**Class standing vs. attendance %** grouped bar chart and **Student standing distribution** doughnut chart), plus new **Attendance trend** (stacked session chart) and **Attention needed** (priority-sorted at-risk students `< 75%` + complete pending assessment grading queue, each with **Show all / Show less** toggles) tabs.
  - **Admin Dashboard**: Added a 2-column chart row (**7-day sign-ins vs. security alerts** trend line chart and **Portal attendance health** doughnut chart), plus **Class performance** (comparison bar chart + metrics table) and **System & storage checks** (uploaded file storage, password recovery readiness, and incomplete class setup indicators) tabs.
- **Class Materials Upload, In-Browser Viewing & Download** ([instructor/materials.php](file:///c:/xampp/htdocs/mindtech-portal/instructor/materials.php), [student/materials.php](file:///c:/xampp/htdocs/mindtech-portal/student/materials.php), [file.php](file:///c:/xampp/htdocs/mindtech-portal/file.php), [includes/materials.php](file:///c:/xampp/htdocs/mindtech-portal/includes/materials.php), [config/database.php](file:///c:/xampp/htdocs/mindtech-portal/config/database.php), [database/schema.sql](file:///c:/xampp/htdocs/mindtech-portal/database/schema.sql), [admin/backup.php](file:///c:/xampp/htdocs/mindtech-portal/admin/backup.php)):
  - Added the `class_materials` table (auto-migrated via `schema_v11_synced`) and included it in `admin/backup.php`.
  - Instructors can upload files up to 8 MB (compatible with InfinityFree's 10 MB cap) per class, automatically notifying enrolled students and logging uploads/deletes in `audit_logs`.
  - Validates extensions and actual file MIME bytes via `fileinfo` (allowing PDF, Word, PowerPoint, Excel, TXT, CSV, JPG, PNG, GIF, WEBP, ZIP) and stores files with randomized names inside `uploads/materials/` blocked from direct HTTP execution via [.htaccess](file:///c:/xampp/htdocs/mindtech-portal/.htaccess) and [uploads/.htaccess](file:///c:/xampp/htdocs/mindtech-portal/uploads/.htaccess).
  - Students and instructors can search/sort files, download any uploaded file, and preview PDFs, images, and TXT/CSV files directly inline inside a modal or new tab via [file.php](file:///c:/xampp/htdocs/mindtech-portal/file.php) (native browser streaming, 100% compatible with InfinityFree).
- **Self-Service "Forgot Password?" for All Roles** ([login.php](file:///c:/xampp/htdocs/mindtech-portal/login.php), [profile.php](file:///c:/xampp/htdocs/mindtech-portal/profile.php), [includes/auth.php](file:///c:/xampp/htdocs/mindtech-portal/includes/auth.php), [config/database.php](file:///c:/xampp/htdocs/mindtech-portal/config/database.php), [database/schema.sql](file:///c:/xampp/htdocs/mindtech-portal/database/schema.sql)):
  - Added `security_question` and hashed `security_answer_hash` columns to `users` (auto-migrated via `schema_v10_synced` in `config/database.php`).
  - Every role (**Admin**, **Instructor**, and **Student**) can configure or update their password recovery question under **Profile > Security & password** (`profile.php?tab=security`), and new students set one during registration (`login.php?mode=register`).
  - On `login.php?mode=forgot`, any account can reset its own password in two steps: enter username → answer the security question and set a new password (protected by CSRF, bcrypt-hashed answers, 10-minute session expiry, and IP brute-force throttling).
  - Resets are logged to `audit_logs` (`auth.password_reset` / `auth.reset_failed`) and trigger an in-portal security notification for the account owner.
- **Public Landing Page** ([index.php](file:///c:/xampp/htdocs/mindtech-portal/index.php), [login.php](file:///c:/xampp/htdocs/mindtech-portal/login.php)):
  - Replaced the bare guest redirect in [index.php](file:///c:/xampp/htdocs/mindtech-portal/index.php) with a responsive public landing page styled to match the MindTech Synergy Navy & Gold theme (`Playfair Display` + `Nunito`).
  - Added sticky navigation, hero section with a live **Academic Overview** card pulling real aggregate counts, computed class standings, attendance rates, and today's session schedule directly from the database (without exposing individual student PII), plus a 4-card core features grid, role-based workspace overview (`Students`, `Instructors`, `Administrators`), 3-step onboarding strip, CTA banner, and footer.
  - Logged-in users visiting `/` continue to be redirected automatically to their role dashboard.
  - Linked the brand header on [login.php](file:///c:/xampp/htdocs/mindtech-portal/login.php) back to the landing page.

### 2026-11-23
- **Instant Student Search & Multi-Column Sorting Toolbar Across Academic Modules** ([instructor/scores.php](file:///c:/xampp/htdocs/mindtech-portal/instructor/scores.php), [instructor/attendance.php](file:///c:/xampp/htdocs/mindtech-portal/instructor/attendance.php), [instructor/standing.php](file:///c:/xampp/htdocs/mindtech-portal/instructor/standing.php), [instructor/classes.php](file:///c:/xampp/htdocs/mindtech-portal/instructor/classes.php), [admin/users.php](file:///c:/xampp/htdocs/mindtech-portal/admin/users.php), [admin/classes.php](file:///c:/xampp/htdocs/mindtech-portal/admin/classes.php), [admin/records.php](file:///c:/xampp/htdocs/mindtech-portal/admin/records.php), [includes/footer.php](file:///c:/xampp/htdocs/mindtech-portal/includes/footer.php), [assets/css/style.css](file:///c:/xampp/htdocs/mindtech-portal/assets/css/style.css)):
  - Added live, instant search inputs above all student and account tables allowing instructors and administrators to search students by first name, last name, or username with zero latency or page reloads.
  - Implemented dynamic inline **"Sort by"** controls enabling instant sorting across multiple criteria: Name (A–Z / Z–A), Scores (High to Low / Low to High), Computed Grades, Attendance Rates, Attendance Status (Present/Absent first), Time-in (Latest/Earliest), and Joined Dates.
  - Synchronized live user inputs with sorting: re-ordering rows in score encoding and attendance sheets dynamically syncs current unsubmitted input values without reloading or losing state.
  - Implemented dynamic result counters (`Showing X of Y students` / `No matching students`) and empty-state messaging when no records match a query.
  - Hardened form submissions in score encoding and attendance recording so hidden rows retain their input state and submit cleanly without data loss.
  - Updated "Mark all Present" in [instructor/attendance.php](file:///c:/xampp/htdocs/mindtech-portal/instructor/attendance.php) to selectively target visible filtered rows when an active search query is applied.

### 2026-11-21
- **Production Deployment Readiness & Web Server Hardening** ([config/config.php](file:///c:/xampp/htdocs/mindtech-portal/config/config.php), [config/database.php](file:///c:/xampp/htdocs/mindtech-portal/config/database.php), [includes/auth.php](file:///c:/xampp/htdocs/mindtech-portal/includes/auth.php), [.htaccess](file:///c:/xampp/htdocs/mindtech-portal/.htaccess), [.env.example](file:///c:/xampp/htdocs/mindtech-portal/.env.example), [nginx.conf.example](file:///c:/xampp/htdocs/mindtech-portal/nginx.conf.example)):
  - Added lightweight native `.env` file loader in [config/config.php](file:///c:/xampp/htdocs/mindtech-portal/config/config.php) so administrators can configure environments without modifying codebase files.
  - Implemented environment-aware error handling (`APP_ENV=production` vs `development`, `APP_DEBUG=false`): suppresses on-screen stack traces and SQL details in production while recording full context to PHP error logs.
  - Hardened session security defaults (`session.use_strict_mode=1`, `session.use_only_cookies=1`, `session.cookie_httponly=1`, `session.gc_maxlifetime=1800`).
  - Added modern HTTP security headers: `Content-Security-Policy` (scoped to self, Google Fonts, and jsDelivr CDN), `Permissions-Policy` (allowing camera on self for QR attendance; disallowing microphone and geolocation), and conditional HSTS (`Strict-Transport-Security`) over HTTPS.
  - Updated client IP resolution across audit logging and brute-force throttling (`client_network_ip()`) to support reverse proxies (`APP_TRUST_PROXY=true`) without exposing the portal to IP spoofing.
  - Hardened root and directory [.htaccess](file:///c:/xampp/htdocs/mindtech-portal/.htaccess) rules with dual Apache 2.2/2.4 syntax, defense-in-depth routing blocks for internal directories (`config/`, `database/`, `includes/`), hidden dotfile blocking, sensitive extension blocks (`.sql`, `.log`, `.env`, `.md`), `mod_deflate` Gzip compression, and browser asset caching.
  - Provided production template artifacts [.env.example](file:///c:/xampp/htdocs/mindtech-portal/.env.example) and [nginx.conf.example](file:///c:/xampp/htdocs/mindtech-portal/nginx.conf.example).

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
