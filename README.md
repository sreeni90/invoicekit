# InvoiceKit

Self-hosted estimates and invoices for freelancers and small studios: send an estimate, record the client's answer, convert it once into a numbered invoice, email a PDF that never changes after issue, and reconcile the payments you receive by bank transfer or cheque. Since 0.2.0 it also bills retainers on a schedule, writes credit notes and invoices each customer in their own currency.

Status: **0.2.0, ready to tag**. Built on the shared [Laravel SaaS Starter](https://github.com/sreeni90/laravel-saas-starter) 0.1.0 (see `STARTER_VERSION` and `.starter-origin`). Names and the support matrix are provisional until the release checks pass on real hosts.

## The workflow

1. **Settings and catalog.** Managers set the business identity (name, address, email, tax number, logo), a default currency, number prefixes, payment days and default terms. Members keep customers (each with an optional billing currency) and products (each priced in one currency, with a tax rate). Customers and products are archived, never deleted, once documents use them.
2. **Estimate.** Choose a customer, an expiration date and lines. The draft copies the customer's details and the product's current price. A manager marks it sent (it gets a number, for example EST-0001, and is frozen), then records the client's acceptance or decline by hand with a date and a note. A sent estimate whose date has passed shows as expired.
3. **Convert.** An accepted estimate converts into an invoice draft at most once. Converting again, or from a second tab, opens the same draft.
4. **Invoice editor.** Whole-number quantities, non-negative unit prices and one discount and one tax rate per line. Subtotal, discount, tax and total are calculated on the server; totals sent by the browser are ignored.
5. **Issue.** A manager issues the draft. The draft and the number sequence are locked together, so the same draft issued twice uses one permanent number (INV-0001). Business and customer details, lines and totals are frozen; the due date is the issue date plus the payment days.
6. **PDF and sending.** PDFs are rendered from the frozen details only, with remote resource fetching, PHP and JavaScript off; the logo is embedded from a content-addressed private file. Changing the customer, catalog or business later never changes an issued PDF. Email it as often as you like: resending never issues another number, and a double click sends one email. With SMTP down, the email waits visibly in the outbox and can be retried.
7. **Payments.** Managers record amount, date and reference. The open balance is the total minus posted payments. Each form carries a one-time request key, so a retried submission posts once, and the invoice row is locked while the balance is checked, so two payments can never together overpay. Filters: unpaid, partly paid, paid and overdue (an open balance after the due date, worked out on every request, no cron needed).
8. **Customer links.** A read-only page and PDF for one frozen document, valid for 1 to 90 days, revocable, never showing internal notes or payment references. Only a hash of the token is stored.
9. **Void.** An issued invoice with no payments or credit notes can be voided with a reason. Its number stays used.

### Added in 0.2.0

- **Multi-currency.** Each document has one currency, chosen when the draft is made: the customer's billing currency unless you pick another, and changeable while it is a draft. Products are priced in one currency, and a draft only offers products in its own currency. Amounts are never converted and never added across currencies: the Invoices page shows one open balance per currency. Eighteen two-decimal currencies are available (USD, EUR, GBP, INR, AUD, CAD and others); zero- and three-decimal currencies such as JPY are not.
- **Credit notes.** From an issued invoice, write a credit note: the draft copies the invoice's lines, currency and frozen customer, and you edit it down to what is being credited (a returned item, a price agreed after issue). A manager issues it with its own number series (CN-0001, prefix in Billing settings). It lowers the invoice's open balance and is frozen, with its own PDF, email and customer link. Payments and issued credit notes together can never exceed the invoice total, also when both arrive at the same moment. A credited invoice cannot be voided. Nothing is refunded: money already paid stays paid.
- **Recurring invoices.** A manager sets up a schedule: a customer, a currency, lines, every 1 to 12 weeks, months or years, a first date, and optionally a last period or a number of invoices. Each period makes one invoice, either a draft for a manager to issue or issued at once (and optionally emailed to the customer's billing email). Months never overflow: a schedule that starts on the 31st bills on the last day of shorter months. Each invoice records the period it covers, which is printed on the PDF. The lines are frozen in the schedule, so catalog price changes do not reach it; the customer's details are copied as they are on the day. Pause and resume (periods that fell while paused are skipped), or start a paused monthly schedule from any invoice with **Repeat monthly**. An archived customer pauses its schedules. Schedules run hourly with cron (`invoicekit:recurring`); without cron they run after the page is sent when someone opens Invoices or Recurring (at most every ten minutes per workspace), or when a manager presses **Make due invoices now**. Missed periods are caught up in order, up to 12 per run. One invoice per period is guaranteed even when two runs start together.

**Money math.** Amounts are integer minor units (cents), rates are basis points (10000 = 100%). For each line: base = quantity × unit; discount = base × rate rounded half up to the cent; tax on the discounted amount, rounded the same way; the document adds the rounded lines. Inputs are parsed as text, never as floats, and every value is bounds-checked.

### Demo

```bash
php artisan invoicekit:demo <workspace-slug>
```

A designer (Lumen Design Studio) estimates two logo concepts at $125.00 each with 10% off and 8% tax: discount $25.00, tax $18.00, total **$243.00**. The client accepts, the estimate becomes INV-0001 and a $100.00 payment leaves **$143.00** open. Post the remaining $143.00 from the invoice page to see it under Paid, then change the product price or the customer name and open the PDF again: it still shows the issued details. All demo data is synthetic. Use `--unpaid` to stop before the payment.

### Limits in 0.2.0

- No online payments and no refunds. A credit note can cover at most what is still open on its invoice.
- No exchange rates: amounts in different currencies are never converted or added together. Two-decimal currencies only. One discount and one tax rate per line.
- Recurring invoices bill fixed lines; there is no usage-based billing, proration or automatic card charging.
- Tax rules, invoice numbering, archiving and electronic invoicing requirements differ by country. Check yours before using InvoiceKit for real invoices.

## What comes from the starter

Accounts with email verification, workspaces with member, manager and owner roles, invitations, private files, an email outbox, a browser installer gated by a one-time secret, and portable `starter:backup` / `starter:restore` ZIPs. All of it runs on ordinary shared hosting.

## Screenshots

At 360 px, from the keyboard-only browser pass (more, and 1280 px versions, in [docs/screenshots](docs/screenshots/README.md)):

<p>
<img src="docs/screenshots/invoice-360.png" alt="An issued invoice with its payment log at 360 px" width="200">
<img src="docs/screenshots/invoice-editor-360.png" alt="The invoice editor at 360 px" width="200">
<img src="docs/screenshots/invoices-360.png" alt="The invoice list with filters at 360 px" width="200">
<img src="docs/screenshots/recurring-edit-360.png" alt="A recurring invoice schedule at 360 px" width="200">
<img src="docs/screenshots/credit-note-360.png" alt="An issued credit note at 360 px" width="200">
</p>

## Requirements

| Component | Supported targets |
| --- | --- |
| PHP | 8.3 and 8.4 (web and CLI) |
| Laravel | 13.49 (security fixes until March 17, 2028) |
| Database | MySQL 8.4 or MariaDB 10.11, InnoDB, utf8mb4 |
| Services | SMTP recommended, cron optional. No Redis, queue worker, daemon or Docker. |

Tested in development on PHP 8.3 with MariaDB 10.11 and SQLite. MySQL 8.4 and PHP 8.4 run in CI. PDFs use [Dompdf](https://github.com/dompdf/dompdf) (pure PHP, no system binary). See [docs/CHECKS.md](docs/CHECKS.md).

## Download and install

Each [release](https://github.com/sreeni90/invoicekit/releases) has an install ZIP, `invoicekit-<version>-install.zip`, and its `.sha256` file. The `Release package` workflow builds both from the release's tag and attaches them when the release is published. The ZIP holds production dependencies and compiled assets, so the host needs neither Composer nor npm. Follow [docs/INSTALL.md](docs/INSTALL.md) to upload it and run the browser installer.

To install from source instead, run `composer install --no-dev --optimize-autoloader`, then `npm ci && npm run build`, then the steps under "Source checkout" in [docs/INSTALL.md](docs/INSTALL.md). You can also build the ZIP yourself from a tag with `scripts/build-release.sh <version>`.

## Quick start for developers

```bash
composer install && npm ci && npm run build
cp .env.example .env && php artisan key:generate
# set DB_* in .env
php artisan migrate
php artisan starter:install
php artisan invoicekit:demo <workspace-slug>   # optional synthetic demo data
php artisan serve
php artisan test
```

## Documentation

- [Install](docs/INSTALL.md): release ZIP with the browser installer, or a source checkout
- [Hosting](docs/HOSTING.md): host checklist, cron, troubleshooting
- [Upgrade](docs/UPGRADE.md) and [Backup and recovery](docs/RECOVERY.md)
- [Architecture](docs/ARCHITECTURE.md) and [Generating an application](docs/GENERATING-AN-APP.md)
- [InvoiceKit and shared checks](docs/CHECKS.md) and the [release checklist](docs/release-checklist.md)
- [Contributing](CONTRIBUTING.md), [Security policy](SECURITY.md), [Changelog](CHANGELOG.md)

## License

MIT. See [LICENSE](LICENSE) and [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md).
