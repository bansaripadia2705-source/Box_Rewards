# ARCHITECTURE.md

## Stack and design
- **PHP 8.1+ without external frameworks**: Pure, auditable code with explicit PDO transactions and CSRF handling.
- **Dual database support**: SQLite (`storage/loyalty.sqlite`) and MySQL/MariaDB via `.env` (`DB_DRIVER=mysql` or `DB_DRIVER=sqlite`).
- **Atomic single-use codes**: Guaranteed via guarded `UPDATE ... WHERE status='active'` and transaction write-locks.
- **Keyed HMAC-SHA256**: Codes stored exclusively as keyed hashes with a server pepper (`CODE_PEPPER`); plain codes are never stored in the database.
- **Points Ledger**: Append-only transaction ledger (`ledger` table) where customer balance equals `SUM(delta)`.
- **Progressive UI**: Server-rendered HTML with modern CSS, dark/light theme toggle, custom modal confirmations, and JS input auto-formatting.
