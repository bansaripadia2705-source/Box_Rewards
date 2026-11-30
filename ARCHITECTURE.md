# Architecture

## Stack choices

| Choice | Reason |
|---|---|
| PHP 8.1+ without a framework | Keeps the application compatible with a standard XAMPP/PHP setup and avoids a Composer dependency for this small server-rendered app. |
| PDO with SQLite and MySQL/MariaDB support | Uses one database abstraction for local file-based development or a typical XAMPP/MySQL installation. Prepared statements are used for database input. |
| Server-rendered HTML and CSS | Keeps page rendering and form handling on the PHP server without requiring a separate frontend build. |
| Vanilla JavaScript enhancements | Provides small interactive improvements while the main customer and admin flows remain ordinary HTTP forms. |
| Relational schema and explicit transactions | Enforces relationships and supports atomic code redemption, points changes, and reward claims. |

## Application structure

- `public/index.php` is the HTTP entry point and router; it renders customer
  pages and dispatches admin pages.
- `public/lib.php` contains shared request, session, rendering, and access
  control helpers.
- `public/admin.php` implements administrator routes and screens.
- `src/Env.php` loads configuration from process environment variables and the
  local `.env` file.
- `src/Db.php` creates PDO connections and initializes/upgrades the selected
  database schema.
- `src/Loyalty.php` contains business rules for code generation and redemption,
  points, rewards, claims, and admin actions.
- `src/schema.sql` is the SQLite schema; `database/database.sql` creates the
  MySQL/MariaDB schema and optional demo data.

## Data model

```mermaid
erDiagram
    USERS ||--o{ CODES : redeems
    USERS ||--o{ LEDGER : owns
    USERS ||--o{ REWARD_CLAIMS : submits
    USERS o|--o{ ATTEMPTS : may_have
    PRODUCTS ||--o{ BATCHES : has
    BATCHES ||--o{ CODES : issues
    REWARDS ||--o{ REWARD_CLAIMS : requested_as

    USERS {
        int id PK
        string email UK
        string role
        string status
    }
    PRODUCTS {
        int id PK
        string name
        int points
        bool active
    }
    BATCHES {
        int id PK
        int product_id FK
        int quantity
        string status
    }
    CODES {
        int id PK
        int batch_id FK
        string code_hash UK
        string status
        int redeemed_by FK
    }
    LEDGER {
        int id PK
        int user_id FK
        int delta
        string reason
        string ref
    }
    REWARDS {
        int id PK
        string name
        int cost
        int stock
    }
    REWARD_CLAIMS {
        int id PK
        int user_id FK
        int reward_id FK
        int cost
        string status
    }
    ATTEMPTS {
        int id PK
        int user_id FK
        string ip
        string outcome
    }
```

`ATTEMPTS.user_id` may be empty for unauthenticated attempts. A product's
points value is captured when a code is redeemed in the ledger entry; a claim
also stores its cost so later catalogue edits do not change that transaction's
history.

## Important flows and integrity rules

1. An administrator creates a code batch for an active product. The application
   generates random 12-character codes and returns the formatted plaintext
   codes once for printing/export.
2. The database stores a keyed HMAC-SHA256 of each code, not its plaintext.
   Redemption normalizes the submitted code, calculates its HMAC, and updates
   the code's state inside a transaction. SQLite takes an immediate write lock;
   MySQL/MariaDB uses InnoDB transactions and guarded updates.
3. Points are recorded as ledger deltas. The balance is derived from the sum of
   a customer's ledger entries rather than maintained as a separate balance
   field.
4. A reward claim checks the current points and stock, reserves one unit, and
   writes a debit and claim record transactionally. Rejecting a pending claim
   marks it rejected, restores stock, and records a refund. Fulfilment is
   recorded by an administrator with an optional note.
5. Failed attempts are recorded with an IP address and optional user ID so
   lockout and monitoring rules can be applied.

## Configuration and trust boundaries

`.env` is local configuration and must not be committed. `CODE_PEPPER` is
required to hash product codes and must be a long, private random value.
Administrators are trusted to generate codes and fulfil claims; physical
printing, shipping, email delivery, and payment processing are outside the
application.
