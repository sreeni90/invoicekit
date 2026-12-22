# Checks

Results of the InvoiceKit product cases (A08-T01 to A08-T06) and the shared release cases (S-T01 to S-T10) for InvoiceKit 0.1.0. The starter's own run is recorded in its repository.

## Run of 22 December 2026, InvoiceKit 0.1.0 (pre-release)

Environment: Laravel 13.48.0, Livewire 4.4.13, Dompdf 3.1.6, PHP 8.3.6 (CLI and the PHP built-in web server), Composer 2.8.12, Node 22.24. Databases: MariaDB 10.11.14 and SQLite. The automated suite (161 tests) passed on MariaDB; on SQLite 154 pass and 7 are skipped by design (the full browser install and the six two-process race tests need MySQL or MariaDB). CI repeats the suite on PHP 8.3 with MySQL 8.4 and PHP 8.4 with MariaDB 10.11, then installs from the command line and checks the demo figures.

Not run in this environment: MySQL 8.4 and PHP 8.4 (CI jobs), a real shared-hosting account and a real SMTP server.

## Reconciliation fixture

The handbook example, computed by hand and by `LineCalculator`:

| Step | Amount |
| --- | --- |
| 2 × $125.00 | $250.00 |
| 10% discount, rounded half up | −$25.00 |
| 8% tax on $225.00, rounded half up | $18.00 |
| Total | **$243.00** |
| Payment | −$100.00 |
| Open balance | **$143.00** |

## InvoiceKit cases

| Case | Result | Evidence |
| --- | --- | --- |
| A08-T01 Calculate 2 × $125, 10% off and 8% tax | Pass | `LineCalculatorTest::test_the_handbook_example_gives_discount_25_tax_18_and_total_243`: base 25000, discount 2500, tax 1800, total 24300 minor units. The same figures come out of the editor (`CatalogAndDraftTest`), the demo command and the CI install step. |
| A08-T02 Apply 10% tax to a five-cent line | Pass | `LineCalculatorTest::test_ten_percent_tax_on_five_cents_rounds_half_up_to_one_cent`: half a cent rounds up to one. Eight more rounding cases (below half, exactly half, discount rounded first, tax on the rounded net, 100% rates, zero price, fractional rates) and the bounds are covered by `test_line_rounding` and `test_bounds_are_checked`. Text is parsed to integers without floats (`test_money_is_parsed_and_printed_without_floats`). |
| A08-T03 Issue the same draft from two tabs | Pass | `EstimateAndIssueTest::test_issuing_the_same_draft_from_two_tabs_uses_one_number`: the second request answers "already issued as INV-0001" and the sequence moves once. `ConcurrencyTest::test_two_simultaneous_issues_of_one_draft_use_one_number` (MariaDB, two processes released together): one issues, the other finds INV-0001, and the next number is INV-0002. Two different drafts issued at once get INV-0001 and INV-0002, also for the very first numbers of a series. |
| A08-T04 Change a customer name after issue | Pass | `PdfTest::test_changing_the_customer_catalog_and_business_after_issue_leaves_the_pdf_unchanged`: after renaming the customer, repricing the product and changing the business name and currency, the HTML the PDF is drawn from is byte-for-byte the same and shows the frozen name. A replaced logo leaves the issued PDF's logo unchanged (`test_the_logo_is_frozen_with_the_document_and_inlined`). |
| A08-T05 Retry a $100 payment with one request key | Pass | `PaymentTest::test_retrying_a_payment_with_the_same_key_posts_it_once`: three submissions, one payment, $143.00 open. `ConcurrencyTest::test_a_payment_retried_concurrently_with_one_key_posts_once` does the same with two processes. |
| A08-T06 Submit two $100 payments against $143 left | Pass | `ConcurrencyTest::test_two_simultaneous_payments_cannot_overpay` (MariaDB, two processes): one commits, the other is refused with "The open balance is $43.00". `PaymentTest::test_a_payment_that_would_overpay_is_refused` covers the sequential case. |

Ticket completion conditions: A08-01 a draft copies products and customer details (`CatalogAndDraftTest::test_members_build_the_catalog_and_a_draft_copies_product_and_customer`); A08-02 known rounding examples pass at line level (`LineCalculatorTest`); A08-03 a retry never allocates a second invoice number (above, plus one conversion per estimate: `ConcurrencyTest::test_two_simultaneous_conversions_create_one_invoice`); A08-04 catalog changes do not change an issued PDF (A08-T04); A08-05 payment and overdue totals reconcile under retries (`PaymentTest::test_open_balance_reconciles_under_retries` and `test_overdue_is_derived_from_the_due_date_and_the_open_balance`).

## Shared cases

| Case | Result | Evidence |
| --- | --- | --- |
| S-T01 Installer without a secret, then after setup | Pass | Starter `InstallerTest`, unchanged in this app, passes. |
| S-T02 Cross-workspace replay | Pass | `BillingIsolationTest::test_replayed_requests_against_another_workspace_return_404_and_change_nothing`: every InvoiceKit route replayed with another workspace's ids, through either workspace's slug, returns 404; no document, line, payment, link, customer, product, sequence, email or activity entry changes. A draft cannot be created for another workspace's customer or product, and another workspace's product id inside a line is not linked. Starter `WorkspaceIsolationTest` passes. |
| S-T03 Member removed with an open screen | Pass | `BillingIsolationTest::test_a_removed_member_loses_access_on_the_next_request`: the open editor's next save, the PDF and the lists return 404. InvoiceKit has no queued exports. Starter `MembershipTest` passes. |
| S-T04 Hidden fields to raise privileges | Pass | `BillingIsolationTest::test_extra_fields_are_ignored`: `state`, `number`, totals, `workspace_id`, `kind`, snapshots, `currency`, `source_estimate_id`, `issued_by`, `role`, `archived_at`, `voided_at` and `due_on` sent with forms are ignored; totals are recalculated from the lines. Members get 403 for sending, issuing, converting, voiding, payments, emails and links (`EstimateAndIssueTest`). Starter `PrivilegeEscalationTest` passes. |
| S-T05 Repeat a successful public request | Pass | Payments carry a one-time request key (A08-T05); the email form carries one too, so a double click queues one email (`BillingReleaseChecksTest::test_documents_survive_a_mail_outage_and_resending_keeps_the_number`); issuing and conversion are idempotent (A08-T03). Customer links are read-only and rate-limited to 30 a minute per address (`PublicLinkTest`). |
| S-T06 SMTP and cron disabled | Pass | `BillingReleaseChecksTest::test_documents_survive_a_mail_outage_and_resending_keeps_the_number`: with SMTP unreachable, issuing and payments work, the email is kept as pending and shown on the invoice with Retry now; the retry sends it, and a deliberate resend uses the same number. Overdue is worked out on each request, so no cron is needed. A queued email for an invoice voided meanwhile is cancelled. Starter `MailAndCronOutageTest` passes. |
| S-T07 Disallowed upload and private path | Pass | The only new upload is the logo: PHP and SVG content named `.png` is refused; PNG and JPEG are stored outside the web root under their content hash and served only to members (`CatalogAndDraftTest::test_logo_upload_accepts_images_only_and_is_private`). PDFs are drawn with remote fetching, PHP and JavaScript off, only `data:` resources allowed and a chroot to an empty folder; markup in names is escaped (`PdfTest::test_the_pdf_fetches_nothing_external_and_escapes_text`). Starter `PrivateFilesTest` passes. |
| S-T08 Long labels, keyboard and 360 px | Pass | `BillingReleaseChecksTest::test_billing_pages_are_labelled_with_long_names`: 13 billing pages, for an owner and for a member, plus the customer link page, have a skip link, a main landmark, one h1, unique ids, a label for every control, visible button text and `aria-describedby` targets that exist; a payment error is tied to its own field only. Browser pass (`tests/Browser/run.mjs`, workflow `Browser pass`), run here in headless Chromium 158 against `php artisan serve`: at 360 x 800 with an 82-character workspace name, a 66-character owner name, an 80-character customer name and long line descriptions, it signs in by keyboard, walks 4 guest pages (including a customer link) and 21 signed-in pages with Tab only (opening the mobile menu with Enter), and sends 9 forms with bad input (an empty customer name, a price with three decimals, a fractional quantity, an overpaying payment and the starter's five). 34 checks, 0 problems: every control was reached, every focused control showed a visible change and stayed inside the view, every error was visible and tied to its field, and no page scrolled sideways. Fixed on the way: the invoice editor scrolled sideways at 360 px because of a long customer email. Screenshots at 360 px and 1280 px: [docs/screenshots](screenshots/README.md). Not covered: a screen reader and a real phone. |
| S-T09 Restore a snapshot to a separate account | Pass | `BillingReleaseChecksTest::test_billing_data_survives_backup_and_restore` (SQLite and MariaDB): every InvoiceKit table and the logo file are in the backup, counts match after restore, the restored invoice has the same total, open balance and PDF source, the customer link still opens it, and the next number continues at INV-0002. Starter `BackupRestoreTest` passes. |
| S-T10 Upgrade the previous release | Not applicable | 0.1.0 is the first InvoiceKit release. The InvoiceKit migration rolls back and re-applies cleanly on MariaDB. |

## Problems found and fixed during these checks

- Two first-ever invoice numbers taken at the same moment deadlocked on MariaDB: `INSERT IGNORE` on the sequence row took a shared lock before both requests asked for the row lock. The allocator now locks an existing row first and inserts only for a series' first number, and the issuing transaction is retried on a deadlock. Covered by `ConcurrencyTest::test_the_first_two_numbers_of_a_series_taken_at_once_are_distinct`.
- Error messages from the actions (an overpayment, voiding a paid invoice, sharing a draft) landed in the default error bag, so they were not shown beside their form's field. Each form now gets its own bag.
- The invoice editor scrolled sideways at 360 px with a long customer email (S-T08 browser pass).
