# Checks

Results of the InvoiceKit product cases (A08-T01 to A08-T06) and the shared release cases (S-T01 to S-T10) for InvoiceKit 0.1.0, and the checks for the 0.2.0 recurring invoices, credit notes and multi-currency. The starter's own run is recorded in its repository.

## Run of 24 December 2026, InvoiceKit 0.2.0 (recurring invoices, credit notes, multi-currency)

Environment: Laravel 13.49.0, PHP 8.3.6, MariaDB 10.11.14 and SQLite. The automated suite (189 tests) passed on MariaDB 10.11, including the seven two-process race tests; on SQLite 180 pass and 9 are skipped by design (the race tests and two installer tests need MySQL or MariaDB). A 0.1.0 MariaDB database with the demo data, its billing currency switched to EUR, was migrated to 0.2.0 (products took EUR, balances unchanged), rolled back and migrated again; the same round trip ran on SQLite.

| Check | Result | Evidence |
| --- | --- | --- |
| Drafts start in the customer's currency, or the one chosen | Pass | `MultiCurrencyTest::test_new_drafts_use_the_customers_currency_unless_another_is_chosen`: a default customer gets USD, a EUR customer EUR, an explicit GBP wins; an unknown code is refused. |
| Prices never cross currencies | Pass | `test_products_are_priced_in_one_currency_and_never_cross_currencies`: a USD product cannot start or join a EUR draft (form and action both refuse), the draft lists only EUR products. |
| A draft's currency can change; issued documents keep theirs | Pass | `test_changing_a_drafts_currency_keeps_the_line_prices_and_issued_documents_keep_theirs`: line prices are kept as typed (₹243.00); an issued invoice refuses the change and its PDF shows INR. |
| Open balances per currency, never added | Pass | `test_open_balances_are_shown_per_currency_and_never_added_together`: EUR 486.00 and USD 143.00 are listed apart; no combined figure appears. |
| Credit note draft copies the invoice | Pass | `CreditNoteTest::test_a_draft_copies_the_invoice_lines_currency_and_frozen_customer`: lines, currency and the customer as frozen on the invoice; a draft changes no balance. |
| Own number series, balance lowered, idempotent issue | Pass | `test_issuing_lowers_the_open_balance_and_uses_its_own_series`: CN-0001 then CN-0002, invoice numbers untouched, $43.00 credit leaves $200.00 open ("Partly credited"), issuing again uses no new number. |
| A credit cannot exceed what is open | Pass | `test_a_credit_cannot_exceed_what_is_still_open` and `test_a_payment_after_a_credit_cannot_overpay`: after a $100 payment only $143.00 can be credited; after a credit a payment is capped at the rest. A full credit shows as Credited and under the Paid filter (`test_a_full_credit_settles_the_invoice`). |
| Credit and payment at the same moment | Pass | `ConcurrencyTest::test_a_credit_note_and_a_payment_at_once_cannot_overpay` (MariaDB, two processes): $200 credit and $200 payment against $243, exactly one commits. This test found a real race in the first version (the invoice was read before it was locked, so the balance came from a stale snapshot); fixed by making the lock the transaction's first read. |
| Only issued invoices; credited invoices stay | Pass | `test_only_issued_invoices_take_credit_notes_and_credited_invoices_cannot_be_voided`: drafts and void invoices refuse credit notes, a credited invoice cannot be voided, a draft credit note for an invoice voided since cannot be issued. |
| Roles and isolation | Pass | `test_members_prepare_credit_notes_and_managers_issue_them` (members 403 on issue; credit note and invoice routes refuse each other's documents), `test_another_workspace_cannot_reach_credit_notes`, `RecurringInvoiceTest::test_another_workspace_cannot_reach_schedules` and `test_managers_create_and_change_schedules_over_http` (members 403 on create, pause, resume and run). |
| Credit note PDF and customer link | Pass | `test_the_pdf_and_customer_link_show_the_credit`: "Credit note", "Credits invoice INV-0001", "Total credit (USD)"; the link page shows no amount due. |
| Month-end and leap-day dates | Pass | `RecurringInvoiceTest::test_months_never_overflow_and_keep_the_anchor_day`: Jan 31 → Feb 28 → Mar 31 → Apr 30; Feb 29 yearly → Feb 28; every 2 weeks; quarterly. |
| One invoice per period, frozen lines, current customer | Pass | `test_a_due_period_makes_one_draft_with_frozen_lines_and_current_customer_details`: a repriced product does not change the schedule's invoice, a changed address does reach it, the period is Jan 31 to Feb 27, a second run the same day makes nothing. |
| Catch-up in order, bounded | Pass | `test_nothing_is_made_before_the_date_and_missed_periods_are_caught_up_in_order`: nothing early; four missed months in order; 12 per run, the next run continues. |
| Issue and email at once | Pass | `test_issue_mode_numbers_and_emails_each_invoice`: INV-0001 issued on the period date, due 14 days later, emailed through the outbox; the PDF prints the period. |
| End date, count, pause, archived customer | Pass | `test_an_end_date_or_count_ends_the_schedule`, `test_pausing_stops_it_and_resuming_skips_the_missed_periods`, `test_an_archived_customer_pauses_the_schedule`. |
| Each workspace by its own date | Pass | `test_the_command_runs_every_workspace_by_its_own_date`: `invoicekit:recurring` bills a UTC+14 workspace and not yet a UTC-11 one at the same instant. |
| Without cron | Pass | `test_without_cron_a_visit_to_the_invoices_page_catches_up`: with no scheduler heartbeat, opening Invoices makes the due invoice after the response; with a heartbeat it leaves the work to cron. `test_make_due_invoices_now_and_repeat_an_invoice` covers the button and Repeat monthly (a paused schedule that makes nothing). |
| Two runs of one schedule at once | Pass | `ConcurrencyTest::test_two_runs_of_one_schedule_at_once_make_one_invoice` (MariaDB, two processes): one makes INV-0001, the other makes nothing. |
| S-T04 with the new fields | Pass | `BillingIsolationTest::test_extra_fields_are_ignored` still passes; `currency` was removed from its list of ignored fields because a draft's currency is now editable on purpose. |
| S-T08 browser pass | Pass | Run here in headless Chromium 158 at 360 px with the long names: 4 guest pages, 29 signed-in pages (including credit note 4, a EUR draft, an invoice made by a schedule, Recurring and two schedules) and 10 error forms (one new: a schedule limited to zero invoices). 43 checks, 0 problems. Screenshots refreshed in [docs/screenshots](screenshots/README.md). |
| S-T09 backup and restore | Pass | `BillingReleaseChecksTest::test_billing_data_survives_backup_and_restore` and the starter's `BackupRestoreTest` pass with the new table and columns. |
| S-T10 upgrade from 0.1.0 | Pass | Migrated on MariaDB as described above, then rolled back and re-applied. |

Not tried for real: a real cron on a shared host running `invoicekit:recurring` over days, recurring emails reaching a real inbox, a real phone or a screen reader. There are no exchange rates to try: amounts are never converted.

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
