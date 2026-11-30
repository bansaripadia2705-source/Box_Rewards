# Box Rewards

Box Rewards is a customer loyalty web application for businesses that sell
products in boxes. Customers earn points by entering a unique code found inside
a purchased box, then exchange their points for rewards. Business staff use the
admin area to manage products, codes, rewards, and customer claims.

## Purpose

The project provides a simple way to connect physical product purchases with an
online rewards program:

1. A customer creates an account and buys a participating product.
2. They enter the one-time code printed inside the product box.
3. The application validates the code and adds the product's points to their
   account.
4. The customer uses their points to request an available reward.
5. An administrator reviews and fulfils or rejects the request.

## Main features

### Customer experience

- Account registration and login.
- Redeem box codes and view a points balance and transaction history.
- Browse available rewards and submit reward claims.
- Track the status of reward claims.

### Administration

- Dashboard with redemption, customer, points, and pending-claim statistics.
- Create code batches for products, download generated codes as CSV, and void
  batches when needed.
- Manage products and the rewards catalogue.
- Review customer accounts, activity, and points ledger; make points
  adjustments or block accounts.
- Fulfil or reject reward claims and record delivery notes.
- Review failed attempts and suspicious activity.

### Abuse prevention and data integrity

- Box codes are single-use and redeemed atomically.
- The database stores keyed HMAC hashes of codes, not the plain codes.
- Configurable failed-attempt lockouts and daily redemption limits.
- Points are recorded in a transaction ledger.

## Technology

- **PHP 8.1+**, using built-in PHP features and no application framework.
- **PDO** for database access, with support for **MySQL/MariaDB** and **SQLite**.
- **HTML and CSS** for the server-rendered interface.
- **Vanilla JavaScript** for progressive UI enhancements.
- No Composer or frontend package installation is required.

## Run locally with XAMPP

These steps assume the project is in `C:\XAMPP\htdocs\loyalty8`.

1. Start **Apache** and **MySQL** from the XAMPP Control Panel.
2. Open phpMyAdmin at <http://localhost/phpmyadmin>.
3. Select **Import**, choose `database/database.sql`, and import it. The script
   creates the `loyalty` database and demo records.
4. Copy `.env.example` to `.env`. Update `CODE_PEPPER` to a long random secret
   and set the database values to match your local MySQL setup. Keep `.env`
   private; it is intentionally excluded from Git.
5. Open <http://localhost/loyalty8/public/> in your browser.
6. To change the demo administrator credentials, run this from the project
   directory:

   ```powershell
   php bin/set_admin.php admin@example.com YourNewPassword123
   ```

   The password must be at least 10 characters. You can also use a different
   administrator email.

The starter database includes demo accounts with publicly known passwords.
Use these only for local testing, and change the administrator password before
using the application with real data.

## Database options

- **MySQL/MariaDB:** Import `database/database.sql`, then configure `DB_DRIVER`,
  `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASS` in `.env`.
- **SQLite:** Set `DB_DRIVER=sqlite` in `.env`. The application uses
  `DB_PATH` (default: `storage/loyalty.sqlite`); the schema is initialized by
  the application.

## Setup check and tests

Open <http://localhost/loyalty8/public/check.php> from the local machine to
check the PHP version, environment configuration, database connection, and
required tables.

Run the automated tests from the project directory:

```powershell
php tests/run.php
```

By default, the test runner uses a temporary SQLite database. If you configure
`DB_DRIVER=mysql`, it requires a dedicated database whose name ends in `_test`
unless `ALLOW_DESTRUCTIVE_TESTS=1` is explicitly set. See [TESTS.md](TESTS.md)
for coverage and the latest recorded result.

## Important for deployment

This repository is configured as a local/demo application. Before using it in
production, configure strong private secrets and database credentials, replace
the demo accounts and data, serve it over HTTPS, and configure the web server
so private files (including `.env`) cannot be accessed over HTTP.

See [ARCHITECTURE.md](ARCHITECTURE.md) for additional design details.
See [ASSUMPTIONS.md](ASSUMPTIONS.md) for implementation assumptions and
[AI_LOG.md](AI_LOG.md) for the AI-assisted work log.
