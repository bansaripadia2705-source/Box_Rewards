# Assumptions and scope decisions

This project is a demonstration of a box-code loyalty workflow, not a complete
commerce or shipping platform. The following choices fill gaps that would
otherwise require product-owner decisions.

| Gap or ambiguity | Assumption used | Why |
|---|---|---|
| What event earns points? | Possession of an unused, valid code inside a participating product box is accepted as evidence of an eligible purchase. | The project has no payment processor or order integration; a single-use printed code is the smallest workable proof for the requested flow. |
| How are codes issued? | An administrator selects a product and quantity; generated codes are exported for the business to print and place in packaging. | The application can generate and track codes, but cannot control a factory's printing or packaging process. |
| How much is a code worth? | Each code inherits the fixed points value of the product attached to its batch. | This keeps earning rules easy to explain and lets administrators configure products without a separate promotion engine. |
| Can codes be reused or guessed? | Codes are 12 characters from a restricted uppercase alphabet, are single-use, and only keyed HMAC hashes are stored. Attempts are rate-limited/locked according to configuration. | This is an application-level control for a printed-code MVP; it is not a substitute for secure packaging or operational monitoring. |
| Can points become negative or expire? | Reward spending requires enough points; points do not expire in the current customer-facing rules. Admin adjustments and reversals are represented in the ledger. | This provides a consistent, auditable balance without an expiry scheduler or separate stored balance. |
| How are rewards delivered? | Customers submit a claim; an administrator fulfils it and may record a note, or rejects it and the application refunds points and restores stock. | No address collection, email provider, courier integration, or digital voucher system is configured. Manual fulfilment avoids assuming a third-party service. |
| What do VIP tiers do? | The application calculates and displays tier information from lifetime earned points. External benefits such as priority shipping or multipliers are not integrated. | The codebase has tier calculations, but operational fulfilment and discount systems are out of scope. |
| Which database is expected? | SQLite is the simple local default; MySQL/MariaDB is supported for a common XAMPP setup. | This supports quick local setup while allowing a conventional database server. |
| Who manages fraud and disputes? | Administrators review logged attempts and customer activity and can block accounts, void batches, or reverse redemptions. | These actions are provided in the admin workflow; automatic fraud adjudication is not assumed. |
| Is this production-ready? | No. Demo records and credentials are for local testing only; deployment owners must configure secrets, HTTPS, and web-server access controls. | The repository includes starter data and local-development defaults, not a managed production deployment. |

## Out of scope

- Payment verification, order management, and automatic code printing.
- Email verification, password reset delivery, and outbound notifications.
- Customer address capture, shipping labels, carrier tracking, and fulfilment
  integrations.
- External voucher issuance, automatic discounts, or VIP benefit enforcement.
- Multi-company tenancy, localization, and a deployment-specific operations
  runbook.
