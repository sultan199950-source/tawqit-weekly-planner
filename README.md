# Tawqit / توقيت — Weekly Planner

A bilingual (Arabic/English) weekly schedule planner by **Sultan Al-Hajri**, built as a single-file PHP/MySQL application (~7,900 lines).

## Features
- Weekly timetable grid with per-day times, categories and colours
- Accounts (register/login, bcrypt password hashing), per-user tasks and settings
- Arabic RTL / English LTR, dark mode, themes/customizer, onboarding, timeline view
- Optional Google Calendar sync via OAuth (per-user tokens)
- Schedule export/share views

## Tech
PHP 8+ (PDO MySQL), vanilla JavaScript, MySQL/MariaDB. No build step.

## Setup
1. Create a MySQL database and import `schema.sql` (tables: `users`, `tasks`, `google_oauth`; no seed/user data).
2. Set environment variables (see `.env.example`): `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`.
3. Serve `index.php` over HTTPS and register an account from the UI.
4. Optional Google Calendar: create a Web OAuth client in Google Cloud Console, set `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET`, and add redirect URI `https://your-domain/index.php?action=google_callback`.

## Security notes
Credentials come only from environment variables — never commit real values. Sessions use HttpOnly/SameSite cookies, POST API calls require a CSRF token, and passwords are stored with `password_hash`.
