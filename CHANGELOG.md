# Changelog

## 0.1.0 (2026-12-22)

First release of InvoiceKit.

### Added

- Generated from the shared starter 0.1.0 (Laravel 13.48).
- Billing settings: business identity, logo (PNG or JPEG, stored by content hash), one two-decimal currency, number prefixes, payment and estimate days, default terms.
- Customers and products, archived instead of deleted; drafts copy their details and prices.
- Estimates: draft, sent (numbered and frozen), accepted or declined by hand with date and note, expired when the date has passed.
- Conversion of an accepted estimate into one invoice draft, safe against retries and parallel requests.
- Invoice editor with integer quantities, unit prices, one discount and one tax rate per line; totals calculated on the server with half-up rounding to the cent.
- Issue with a locked, gap-free number sequence and frozen parties, lines and totals; void for unpaid invoices with a reason.
- PDFs rendered with Dompdf from frozen details only, with remote fetching, PHP and JavaScript disabled; email with the PDF attached through the outbox; resend without a new number.
- Payments with a one-time request key, overpayment refused under concurrency; unpaid, partly paid, paid and overdue filters.
- Expiring, revocable read-only customer links storing only a token hash.
- `invoicekit:demo` command with the handbook's designer example.
- Release package workflow: publishing a release builds the install ZIP and its SHA-256 file from the tag and attaches both.
- Browser pass for check S-T08 in GitHub Actions: headless Chrome at 360 px with long names, keyboard only, plus screenshots at 360 px and 1280 px.
