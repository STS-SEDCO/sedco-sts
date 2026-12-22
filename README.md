# SEDCO Smart Training System

The repository contains two delivery modes:

- **GitHub Pages preview**: `.html` pages use browser storage so the UI can be previewed without PHP.
- **PHP/MySQL application**: `.php` pages use the database schema in `SQL.sql`.

## Shared front-end

- `sedco-shell.js` — one navbar/sidebar implementation for all application pages.
- `sedco-shell.css` — navbar/sidebar layout and responsive behaviour.
- `sedco-saas.css` — shared SaaS visual system and page component styles.
- `sedco-submission.js` — static GitHub Pages form preview only.
- `application-status.js` — Application Status rendering for both preview and PHP data.

## PHP back-end

- `includes/db.php` — single database connection.
- `includes/auth.php` — session/auth helpers.
- `submit_application.php` — saves BPL, PKK and TEA forms.
- `SQL.sql` — canonical MySQL schema; import it into the database selected in your hosting panel.

### Database environment variables

Set these on the PHP host for production:

- `DB_HOST`
- `DB_PORT`
- `DB_NAME`
- `DB_USER`
- `DB_PASS`

Local XAMPP defaults are used only when the variables are not set.

## Current approval workflow

BPL: Training initial review → HOD → GM → Pengerusi → Training Final Action → Completed.
HOD, GM and Pengerusi applicants skip their own approval level and the lower management levels.
Training applicants require another Training officer at both Training stages. No account can review its own BPL.
Finance remains available for its own historical actions and is no longer an active approval stage.

For an existing database, back up first and import `MIGRATE_P0_WORKFLOW_V2.sql` into the selected STS database before deploying the PHP update.
For a new, empty database, import `SQL.sql`. The migration does not delete users or review history.

## Access for each account

| Role | Application visibility | Actions and pages |
| --- | --- | --- |
| Staff / Applicant | Own submissions and full own workflow | BPL, own PKK, own drafts, calendar, search, profile and notifications |
| Training (both individual accounts) | All applications and full activity history | Training initial/final review, own BPL/PKK, operations overview and reports; cannot approve as another role or approve own BPL |
| HOD / Head of Division | Assigned department at the HOD stage, own historical decisions and own submissions | HOD review, own BPL/PKK and department TEA; full employee history is limited to own account |
| General Manager | GM stage, own historical decisions and own submissions | GM review and own BPL/PKK |
| Pengerusi | Pengerusi stage, own historical decisions and own submissions | Pengerusi review and own BPL/PKK |
| Finance (legacy) | Own records and applications previously reviewed by that account | Historical decisions; no active approval queue or new training forms |
| Admin | All applications and full history | User access, departments, settings, system health, reports and permitted review actions; cannot review own BPL or bypass independent Training review |

Menus use the same PHP policy as direct page requests. Detail, print, attachment, calendar and search access is checked on the server.
HODs cannot change their own access department through Profile. Inactive accounts lose access on their next request.
User Management shows the pages currently allowed for each account. System Health reports missing independent Training reviewers and invalid HOD department assignments.

## Run regression checks

`php tests/workflow-permissions.php` runs the shared policy checks without a database.

`python3 tests/http-access.py` starts a temporary PHP server and tests real logins, direct URLs, payload isolation, a full BPL correction/approval cycle and legacy migrations against MySQL/MariaDB.
Configure `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS` and optionally `STS_PHP` first.
The fixture resets only `sts_access_test` and `sts_migration_test`; use a test database server.
Set `STS_BROWSER_CHECKS=1` with Playwright installed to include menu, section-lock and quick-review browser checks.
GitHub Actions runs all checks on pull requests and `main`.

### Supabase staging

The PostgreSQL migrations under `supabase/migrations/` prepare a read-only API for the
planned shared service. Active reviewers can read `sts_review_queue` for actionable BPLs
and `sts_review_history` for permitted decisions. Applicants read their own full applications.
The two Training accounts and Admin can read all submitted applications.
The GitHub Pages preview continues to use browser storage. Hosted sign-in, form submission,
approvals and file storage still need integration before staff can use the shared service.

GitHub Actions tests the migrations with synthetic accounts in PostgreSQL 17. To run the
same checks locally, create an empty `sts_role_test` database in a disposable PostgreSQL
cluster, set the standard `PGHOST`, `PGPORT`, `PGUSER` and `PGPASSWORD` connection
variables as needed, and run `bash tests/postgres-access.sh`.

## Important

GitHub Pages cannot execute PHP. Use the `.html` pages only for preview. Deploy the PHP files to a PHP/MySQL host for the real application.


## Security notes

- PHP POST forms use session-based CSRF protection.
- Passwords are stored with PHP `password_hash()`.
- Public signup creates Staff accounts only; privileged roles should be assigned by an administrator.
- Database credentials are read from environment variables and are not committed to the repository.


## Password recovery and scheduled maintenance (PHP host only)

1. Back up the database, then apply `MIGRATE_PASSWORD_RECOVERY.sql` to an existing database before deploying these changes. Fresh installations already include the table in `SQL.sql`.
2. Set `STS_PUBLIC_BASE_URL` to the actual HTTPS application directory (not GitHub Pages). Set the verified sender address in Admin Settings and configure the host's PHP mail transport (SMTP/MTA). Password recovery uses the registered account email independently of the optional workflow email setting.
3. Configure a host cron job through the hosting panel to run every 15 minutes with the same DB environment as the PHP application. Example (replace paths):
   `*/15 * * * * /usr/bin/php /path/to/sts/jobs/run-maintenance.php`
   The command checks SLA and PKK/TEA reminders, retries queued/failed mail up to five total attempts and deletes expired reset tokens. Existing page-triggered reminders continue to work. Do not expose the job through HTTP.
4. Verify mail delivery with an authorized test inbox and monitor cron and queue failures in System Health. A successful PHP mail return means accepted by the local mail transport, not guaranteed inbox delivery. Retry after transport interruption can duplicate a message if the process stopped between sending and recording the result.
5. Password reset tokens are short-lived, hashed at rest, single-use and invalidated by password changes. Reset links must not be logged by the hosting access logs; configure query-string redaction or disable request URL logging for the reset endpoint. Existing sessions will need to sign in again when the session fingerprint check is first deployed.

GitHub Pages has no PHP, MySQL, mail transport or cron. Its Forgot password page explains this limitation and does not accept real passwords or send email.
