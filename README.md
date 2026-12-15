# PHARVIO — Pharmacy Management & POS System

PHARVIO is a complete, secure, modular Pharmacy Management & Point-of-Sale system built with
**native PHP 8.2+, MySQL 8+, Bootstrap 5 and vanilla JavaScript**. It runs on a standard
XAMPP (Apache + MySQL) installation — **no Composer, no npm, no Node.js, no PHP framework**.

## Features

- Role-based access control with exactly three roles: **Super Administrator**, **Pharmacy Manager**, **Pharmacist**
- Secure authentication (password hashing, sessions, CSRF, failed-login protection, session timeouts)
- Medicine catalogue with categories, units, barcode/SKU, prescription flag and reorder levels
- Multi-batch inventory with **FEFO (First Expiry, First Out)** sales and expiry monitoring
- Stock movements, adjustments, low-stock and near-expiry / expired alerts
- Point of Sale (POS) with cart, discounts, payment methods (Cash, Mobile Money, Card, Bank Transfer, Credit) and printable receipts
- Sales, returns & refunds, customers (with balances and credit limits), suppliers, purchases (with batch receiving)
- Accounting (income, expenses, accounts, profit/loss), employees, attendance and payroll
- Database-driven reports with date filters, charts (Chart.js), print layouts and CSV export
- Notifications (low stock, expiry, system alerts) and an optional **server-side AI assistant** (OpenAI)
- Comprehensive audit logging and server-side validation everywhere
- Health check endpoint (`/health`) and clean 404 / 403 / 500 pages

## Requirements

| Component | Version |
|-----------|---------|
| PHP | 8.2 or newer |
| MySQL | 8.0 or newer (MariaDB 10.6+ also works) |
| Apache | 2.4 (with `mod_rewrite`) |
| cURL PHP extension | Required for the AI assistant |

[XAMPP](https://www.apachefriends.org/) provides all of the above in one installer.

## Quick start (XAMPP)

1. Install XAMPP and start **Apache** and **MySQL**.
2. Copy the `pharvio` folder into `C:\xampp\htdocs\pharvio`.
3. Open phpMyAdmin, create a database named **`pharvio`** and import `database/schema.sql`.
4. Copy `.env.example` to `.env` and adjust values if needed (defaults work for a standard XAMPP install).
5. Open **http://localhost/pharvio/** — you should see the login page.

Development accounts (seeded by `schema.sql`):

| Role | Username | Password |
|------|----------|----------|
| Super Administrator | `admin` | `password` (forces a password change on first login) |
| Pharmacy Manager | `manager` | `manager` |
| Pharmacist | `pharmacist` | `pharmacist` |

> **Change these passwords immediately after the first login** — they are for development only.

## Creating users

Administrators create additional logins under **Settings → Users** (URL `http://localhost/pharvio/settings/users`):

1. Log in with an account that has the `create-user` permission (the `admin` account has it).
2. Fill in the **name**, **username**, **email**, **role** (Super Administrator / Pharmacy Manager / Pharmacist), a **temporary password** and the account **status**.
3. Save. The new user is forced to change their password on first login.
4. Use **Edit**, **Change password** and **Delete** in the same page to manage existing accounts.

All sensitive actions are permission-gated, CSRF-protected and written to the audit log.

## Folder structure

```
pharvio/
├── app/
│   ├── Controllers/      # HTTP request handlers
│   ├── Core/             # Router, Database (PDO), Auth, Config, Env, ErrorHandler, Response
│   ├── Helpers/          # base_url(), asset_url(), view(), e(), money(), requirePermission() ...
│   ├── Middleware/       # Auth / Role / Permission middleware
│   ├── Services/         # Business logic (FEFO, sales, returns, reports, payroll, AI ...)
├── api/                  # Reserved for JSON API helpers
├── config/               # autoload.php, bootstrap.php
├── database/             # schema.sql (+ migrations/, seeds/)
├── docs/                 # PHARVIO_SPECIFICATION.md, INSTALLATION.md, DEVELOPMENT.md
├── public/               # Front controller (index.php), .htaccess, css/, js/, images/, uploads/, vendor/
├── resources/views/      # layouts/, auth/, dashboard/, medicines/, pos/, sales/ ... per module
├── routes/               # web.php, api.php
├── storage/              # logs/, uploads/, exports/
├── .env / .env.example   # environment configuration
```

## Documentation

- `docs/INSTALLATION.md` — step-by-step installation & configuration guide
- `docs/DEVELOPMENT.md` — architecture, development phases, testing and contribution notes

## AI Assistant (optional)

The assistant calls the OpenAI API **from PHP only**. To enable it, set the following in the
server-side `.env` file (never in JavaScript or templates):

```
AI_ENABLED=true
OPENAI_API_KEY=sk-your-key-here
OPENAI_MODEL=gpt-4o-mini
```

When no key is configured the assistant degrades gracefully and no network request is made.

## Security notes

- All passwords use `password_hash()` / `password_verify()` — never stored in plain text.
- Every SQL statement is a prepared PDO statement — no string-concatenated queries.
- ALL user input is validated and escaped on the server; all forms and POST APIs require CSRF tokens.
- RBAC is enforced server-side (`requireAuth` / `requireRole` / `requirePermission`) — hiding buttons is never enough.
- FEFO sales run inside database transactions with row locking; expired batches can never be sold and stock can never go negative.
- Sensitive files (`.env`, source `.php` outside `public/`) are blocked by `.htaccess`; the API key never leaves the server.
- Financial values use `DECIMAL(12,2)` — never `FLOAT`, never floating-point arithmetic for money.

## Troubleshooting

- **404 on `http://localhost/pharvio/`** — make sure Apache has `mod_rewrite` enabled and `.htaccess` overrides are allowed (`AllowOverride All` in `httpd.conf`).
- **Database connection error** — confirm MySQL is running, the `pharvio` database exists and `.env` credentials match your MySQL.
- **Blank page / 500** — check `storage/logs/` for details and make sure `APP_DEBUG=true` while developing.
- **Permissions** — the `storage/logs`, `storage/uploads` and `storage/exports` folders must be writable by Apache.

See `docs/INSTALLATION.md` for the full guide.