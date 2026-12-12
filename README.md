# YMDEP — Youth Minds & Digital Empowerment Program

A modern, database-driven youth empowerment platform for Rwanda, built with **PHP 8.3+**, **MySQL 8+**, **Bootstrap 5**, **jQuery**, **Chart.js** and **PHPMailer**.

## Features

- **Public website** — Home, About, Programs (four pillars), Opportunities, Impact, Get Involved, Resources, Blog, Contact, Privacy, Terms
- **Four pillars** — Digital Literacy, Mental Health Literacy, Financial Literacy, Youth in Action (with pillar-specific theming for the three department-led pillars)
- **Opportunities platform** — Published scholarships, fellowships, grants, internships, competitions, jobs, training and more, with full admin CRUD, categories, deadlines, featured/published toggles and application guidance
- **Authentication** — Registration with email verification, strong-password generator, login with "Remember Me", forgot/reset password, rate limiting
- **Roles** — Super Admin, Director, Department Manager, Facilitator, Participant, Volunteer, Partner (unique dashboards)
- **Sessions & attendance** — Session codes (e.g. `DL-2026-AB123`), Jitsi live links, automatic attendance open/close via cron
- **Resources** — Filterable/downloadable resources with bookmarks
- **AI assistant** — Floating chat widget answering from site content + live DB stats
- **WhatsApp** — Floating contact button
- **Impact analytics** — Live, database-driven statistics with animated counters

## Requirements

- PHP 8.3+ (extensions: `pdo_mysql`, `mbstring`)
- MySQL 8+
- Composer (to install PHPMailer)
- Apache (with `mod_rewrite` for `.htaccess`)

## Installation

1. Import the database schema:
   ```sql
   mysql -u root -p < database/ymdep.sql
   ```

2. Install PHPMailer via Composer:
   ```bash
   composer require phpmailer/phpmailer
   ```

3. Configure `config/config.php`:
   - Set `APP_URL` to your base URL
   - Set `APP_ENV` to `'production'` when live
   - Add your SMTP credentials (`MAIL_USERNAME`, `MAIL_PASSWORD`)
   - Set your `WHATSAPP_NUMBER`

4. Configure the database in `config/database.php` (DB name, user, password).

5. Create the super admin and seed default groups:
   ```bash
   php database/setup.php
   ```
   Default admin: `admin@ymdep.rw` / `Admin@2026#YMDEP` — **change this immediately.**

6. Run the registration-flow migration if you already have an older `users` table
   (fresh installs using `database/ymdep.sql` already include the columns):
   ```bash
   mysql -u root -p ymdep_db < database/registration-flow-migration.sql
   ```
   This adds the OTP and Terms/Media-consent columns used by the new
   register → confirm email → OTP → consent → login flow.

7. Import the opportunities table (or it is already included in `database/ymdep.sql`):
   ```bash
   mysql -u root -p ymdep_db < database/opportunities.sql
   ```
   Admins manage opportunities from **Dashboard → Opportunities**.

8. **PHPMailer** — the mailer (`includes/mailer.php`) automatically uses PHPMailer when found at
   `vendor/phpmailer/phpmailer/src`, `PHPMailer-master/src` or `PHPMailer/src`.
   If you downloaded a `PHPMailer-master` folder, place it in the project root —
   no extra configuration is needed.

9. Set up the cron job to run every minute (automatic session lifecycle):
   ```
   * * * * * php /path/to/cron/process-sessions.php >> /path/to/cron/sessions.log 2>&1
   ```

10. Make sure the `uploads/` directory is writable.

## Timezone

All session logic runs on **Africa/Kigali** (set centrally in `config/config.php`).

## Images

Placeholder SVG images are provided under `assets/images/`. Replace them with **real WebP photos** of Rwandan/East-African youth in educational environments before launch:
- `logo.webp`, `favicon.webp`, `og-image.webp`
- `hero-youth.webp`, `partner-placeholder.webp` (used for partners)

## New features: attendance, protection & publication

### Automatic attendance
Enrolling in a course and joining an online session now create attendance
automatically, in **Africa/Kigali**, in the **existing `attendance` table**
(no second attendance system):

| Trigger | Source recorded | Dedupe key |
|---|---|---|
| Course enrollment (`modules/courses/enroll.php`) | `COURSE_ENROLLMENT` | `COURSE_ENROLLMENT:<course>:<user>` |
| Online session join (`modules/sessions/join.php`) | `SESSION_JOIN` | `SESSION_JOIN:<session>:<user>` |
| Facilitator marking (`modules/sessions/attendance.php`) | `SESSION_MANUAL` | — |
| Cron session close (`cron/process-sessions.php`) | `SESSION_CRON` | — |

Dedupe is enforced by a **UNIQUE index** on `attendance.event_key`, so a double
click, a retried POST or a page refresh can never create a second row.

### Attendance reports
* **Admin / director / dept manager** — full report, search, filters, details,
  CSV and Excel export.
* **Facilitator** — own department's courses + own sessions, CSV/Excel export.
* **Mentor** — view only for their department; **no export** (enforced in
  `modules/attendance/export.php`, not just hidden).
* **Participant / volunteer** — `dashboard/attendance.php`, own data only.

Report columns: Rank, Full Name, Telephone, Email, Academic Year, Level,
Total Attendance and Courses/Sessions Attended (comma-separated in **one** cell).
Sorted highest → lowest, alphabetical tie-break. Filtering, counting, grouping
and sorting all run in MySQL; the browser only receives the current page.

Add the columns by importing the migration (it is also applied automatically on
demand, so this step is optional):
```bash
mysql -u <user> -p <database> < database/attendance_results_migration.sql
```

### Course content protection
`modules/courses/learn.php` and `modules/courses/take_test.php` load
`assets/js/course-protect.js` + `assets/css/ymdep-protect.css`, which discourage
right-click, copy/cut/drag, Ctrl+C/S/P/U, F12, Shift+I/J/C and printing.

**This is a deterrent, not a guarantee.** No web page can prevent an
operating-system screenshot, a camera, developer tools or a modified client.
The authoritative control is server-side: `api/resource.php` serves a
course-attached resource flagged `resources.is_protected = 1` **only** to an
enrolled participant or the authorised facilitator/mentor/admin.
`is_protected` defaults to `0`, so every resource that is public today keeps
downloading exactly as before.

Typing, scrolling, video playback, form answers, screen readers and normal
navigation are deliberately left working.

### Result publication
`tests.publish_mode` is `auto` (default — marks visible immediately, unchanged)
or `manual` (hidden until published). Facilitators/admins switch the mode and
press **Publish / Unpublish** in *Course → Tests*. Unpublished marks are never
rendered to a participant (`modules/courses/results.php`), and automatic vs
manual grading behaviour is untouched.

### Course thumbnails
`uploadFile()` stores a path relative to `/uploads` (`courses/x.jpg`), while the
templates prefixed `/uploads/courses/` again — producing a 404. All card and
detail views now use `courseThumbnailUrl()`, which resolves absolute URLs,
relative paths, bare filenames and case differences, verifies the file exists and
falls back to the existing placeholder icon. No uploaded image is moved or lost.

## Security

Password hashing (bcrypt), CSRF tokens, prepared statements (SQL injection protection), output escaping (XSS), rate limiting, session hardening, email verification, secure password reset, RBAC, and activity logs are implemented throughout.

## Deployment

Developed for **InfinityFree** initially (set `APP_URL` and upload files to `htdocs/`). Easy to migrate to Hostinger/VPS later by changing only the config values and rebuilding for your Apache/VPS setup.

## Project Structure

```
config/       → app config, DB connection
includes/     → header/footer, helpers, mailer, dashboard layout
assets/       → CSS/JS/fonts/images
pages/        → public site pages
auth/         → login, register, verify, password reset
dashboard/    → role-based dashboards, profile, analytics
modules/      → sessions, notifications, (attendance/reports/community/email/ai/resources)
api/          → AJAX endpoints (AI assistant, resource actions)
cron/         → automatic session lifecycle processor
database/     → schema + setup script
uploads/      → avatars, resources, community files
```