# Changelog

## 0.2.0 (unreleased)

- Multi-currency: a billing currency per customer, a currency per product, a currency chosen per draft (the customer's by default, changeable while a draft) and catalog lines offered only in the draft's currency. Open balances are shown per currency; nothing is converted or added across currencies. The billing setting is now the default currency.
- Credit notes against issued invoices: a draft copies the invoice's lines, currency and frozen customer; issuing gives it a number in its own series (prefix `CN-`, set in Billing settings), freezes it and lowers the invoice's open balance. Payments and credit notes together never exceed the total, also under concurrent requests (the invoice row is locked by both). Credited invoices cannot be voided. Credit notes have PDFs, emails and customer links, and a Credit notes filter on Invoices. Invoices settled by credit show as Credited or Partly credited.
- Recurring invoices: schedules every 1 to 12 weeks, months or years with an optional last period or invoice count, making a draft or an issued (and optionally emailed) invoice per period, with the period printed on the invoice. Month-end dates never overflow. Pause, resume (skipping periods missed while paused), Repeat monthly from an invoice, and automatic pausing when the customer is archived. `invoicekit:recurring` runs hourly with cron; without cron, schedules catch up after a visit to Invoices or Recurring, or with Make due invoices now. One invoice per period, also when two runs start together.
- The draft editor's line rows are shared with the recurring form.
- Tests for the three features, including two-process races on MariaDB for a credit note against a payment and for two runs of one schedule; the browser pass covers the new screens and one more error form.
- Updated Laravel to 13.49.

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
