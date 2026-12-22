# Architecture

## Layout

```text
app/Actions/         One class per state-changing use case (workspaces, files, accounts)
app/Http/Requests/   Input validation and normalization
app/Http/Middleware/ Workspace resolution, installer gate, security headers
app/Livewire/        Interactive workspace screens (members, settings)
app/Policies/        Workspace and file permissions
app/Support/         Outbox, installer, backups, settings, CSV, activity log
database/migrations/ Ordered, forward-compatible schema changes
resources/views/     Blade pages and components
tests/Feature/       Policy, workflow, isolation and shared check tests
docs/                Install, hosting, upgrade, recovery and checks
```

## From request to commit

1. `ResolveWorkspace` loads `/w/{ws}` through the signed-in user's active membership. Anything else is a 404. Child records are loaded through the workspace (`$workspace->attachments()->whereKey(...)`), never by id alone.
2. A Form Request or Livewire `validate()` checks input. A policy is checked on every mutation. Only validated values reach the action.
3. The action writes related rows in one transaction and records activity. Email is recorded in the outbox in the same transaction and attempted after commit.
4. HTML writes answer with 303 and a status message. Disallowed actions are 403, inaccessible records 404.

Livewire components use the `BelongsToWorkspace` trait: the workspace id is `#[Locked]`, and the membership is re-resolved on every request, so removing a member takes effect on their next click.

## Identity and roles

| Role | Stored as | Can |
| --- | --- | --- |
| Member | `memberships.role = member` | Daily work, files. |
| Manager | `memberships.role = manager` | Workspace settings, activity log, exports. |
| Owner | `workspaces.owner_user_id` | Invitations, roles, removal, transfer, deletion. |
| Operator | `users.is_operator` | Installation settings only. No implicit workspace access. |

Registration never grants a membership. Invitations are accepted once, by POST, with the matching verified address.

## Tables

`users`, `workspaces`, `memberships`, `invitations`, `activity_logs`, `deliveries`, `attachments` and `settings`. Invitation tokens are stored as a SHA-256 digest for lookup and encrypted with the `APP_KEY` so the email can be rebuilt on retry. Deliveries store the recipient, kind and subject, never the message body.

## Email outbox

`Outbox::record()` writes a delivery with a unique `event_key`. `Outbox::attempt()` claims it with a lease, rebuilds the message from current state (a revoked invitation is cancelled, not sent), and records success or a short error code. Failures back off exponentially and stop after five tries. SMTP can accept a message just before a process dies, so the outbox can send twice in rare cases; each attempt carries a stable Message-ID.

## Installer

`Installation::state()` is `installed` when the flag file exists or the database holds an `installed_at` setting, so a lost flag file never reopens setup. The installer refuses to run without a 32+ byte secret in a private file, compares it in constant time, rate-limits attempts, runs read-only checks, refuses non-empty databases, writes `.env` atomically, journals each step for safe resumption and deletes the secret when done.

## Adding a product feature

1. Add a migration with `workspace_id` and indexes for common filters.
2. Add a model, an action per use case and a policy method on `WorkspacePolicy` or a new policy.
3. Put routes inside the `w/{ws}` group and load records through the workspace.
4. Add feature tests for the happy path, a role that is refused (403) and a cross-workspace replay (404).
5. Add new tables to the isolation test and check that `starter:backup` picks them up (it backs up every table that is not a framework table).

## InvoiceKit

| Piece | Where |
| --- | --- |
| Tables | `billing_profiles`, `customers`, `products`, `documents` (estimates and invoices), `document_lines`, `number_sequences`, `payments`, `document_links` |
| Abilities | `billing.prepare` (member) and `billing.manage` (manager) in `InvoiceKitServiceProvider` |
| Use cases | `app/Actions/Billing`: `CreateDraft`, `SaveDraft`, `AddCatalogLine`, `RefreshCustomerDetails`, `SendEstimate`, `RecordEstimateResponse`, `ConvertEstimate`, `IssueInvoice`, `VoidInvoice`, `RecordPayment`, `SendDocument`, `ManageDocumentLinks`, `SaveBillingProfile`, `SaveCatalogEntry` |
| Money | `App\Support\Billing\LineCalculator` (the only place amounts are calculated), `Money` and `Percent` (text to integers without floats) |
| Numbers | `App\Support\Billing\DocumentNumbers`, called inside the issuing transaction |
| PDF | `App\Support\Billing\DocumentPdf` (Dompdf) and `resources/views/billing/pdf.blade.php` |

**Integers only.** Amounts are `unsigned bigint` minor units and rates are basis points. A line stores its quantity, unit price, rates and the four calculated amounts; a document stores the sums of its rounded lines. Quantities, prices and totals have upper bounds so that `amount × 10000` stays far below `PHP_INT_MAX`.

**Freezing.** A draft holds a copy of the customer's details (`customer_snapshot`). Sending an estimate or issuing an invoice writes `party_snapshot` (business and customer, including the logo's content-addressed path) and from then on every write action refuses the document. The PDF, the email and the customer page read only the snapshot and the document's own lines.

**Numbering.** `number_sequences` has one row per workspace and series. Issuing locks the draft row, then the sequence row, takes `next_value`, increments it and writes the number in the same transaction. A retry finds the draft already issued and returns it. A failed issue rolls back and gives its value back; a committed number is never reused, including after void. The transaction is retried on a deadlock, which two first-ever numbers can cause. Tested with two processes on MariaDB.

**Payments.** `RecordPayment` locks the invoice row, returns the existing payment for a repeated `(document_id, request_key)`, and refuses an amount above `total − sum(payments)`. Payment status and overdue are derived in queries (`Document::scopePaymentStatus`), never stored.

**Conversion.** `documents.source_estimate_id` is unique, so an estimate has at most one invoice even if two requests race past the application check.

**Customer links.** `document_links` stores a SHA-256 of a 48-character random token, an expiry and a revocation time. `/d/{token}` is rate-limited, sends `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex` and `Cache-Control: no-store`, and shows only frozen fields.
