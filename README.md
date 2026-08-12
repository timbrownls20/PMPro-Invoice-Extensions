# QHTA PMPro Invoice Extensions

Small WordPress plugin for qhta.com.au that fills gaps in **Paid Memberships
Pro** invoicing. Currently one job: a **Regenerate Invoice** action on the PMPro
Orders screen, for when an order's PDF is missing, stale, or was generated
before the invoice template / billing details were fixed.

Out of the box there is no way to re-issue a PDF for an existing order — the
PDF is produced once, when the order is created. This adds that button.

## Requirements

- WordPress with **Paid Memberships Pro** active (supplies `MemberOrder` and
  the Orders admin screen).
- **PMPro PDF Invoices** (Yoohoo Plugins) active — it does the actual PDF
  rendering. Without it the action reports an error rather than doing anything.
- Admin only: every entry point is gated on `manage_options`.

## Install

Build the zip and upload it — the same as every other QHTA plugin:

```bash
./scripts/build-zip.sh
```

Then wp-admin → Plugins → Add New → Upload Plugin → activate
**QHTA PMPro Invoice Extensions**.

### Migrating from the old bare-file install (one time, before 1.2.0)

Until 1.2.0 this shipped as a loose `regenerate_invoice.php` dropped straight
into `wp-content/plugins/`. WordPress identifies a plugin by its path, so the
foldered zip does not update that file — it installs alongside it. Order matters:

1. Deactivate **QHTA Regenerate Invoice** (the bare one)
2. Upload the zip and activate **QHTA PMPro Invoice Extensions**
3. Delete `wp-content/plugins/regenerate_invoice.php`
4. Tools → QHTA Health → the plugin appears once, with 6 canaries

Getting 1 and 2 the wrong way round is untidy, not fatal: the file bails if a
copy is already loaded, and both function declarations are wrapped in
`function_exists()`, so a second copy declares nothing and hooks nothing. Until
step 3 the health board names the old one as a leftover to delete.

## Using it

**Memberships → Orders** → hover an order row → **Regenerate Invoice**.

There is no confirmation step: the link deletes the existing PDF and rebuilds it
immediately, then returns you to the Orders list with a success or failure
notice naming the order code.

## How it works

1. `pmpro_orders_user_row_actions` adds the row action, with a per-order nonce.
2. The link hits `admin-post.php`, where the handler re-checks capability and
   nonce, then loads the order as a `MemberOrder`.
3. `qhta_delete_invoice_pdf()` removes the existing file. It asks the PDF
   Invoices plugin where the file lives
   (`pmpropdf_get_invoice_directory_or_url()` +
   `pmpropdf_generate_invoice_name()`) and only falls back to guessing
   `uploads/pmpro-invoices/<order code>.pdf` if those helpers are absent.
4. Regeneration calls `pmpropdf_generate_pdf( $order )`.
5. Redirect back to the Orders list; `admin_notices` renders the outcome from
   the `regenerate` query arg.

The delete-then-generate order is deliberate: the plugin assumes PDF Invoices
skips an invoice that is already on disk, so calling generate on its own would
be a no-op. (Assumption inherited from the code, not re-verified against the
upstream plugin.)

## Known rough edges

These are worth knowing before relying on it:

- **It leans on another plugin's internals.** `pmpropdf_*` are not a documented
  API. A rename upstream breaks regeneration; the `function_exists()` guards
  turn that into a visible error notice rather than a fatal, which is the most
  they can do.
- ~~**The fallback path is a guess.**~~ **Confirmed and fixed in 1.2.1.** The
  helper returns a *URL* on this site, not a path, so the old file was never
  deleted and regeneration was a silent no-op. The directory is now resolved by
  `qhta_pmpro_invoice_dir()`, which validates the helper's answer and falls back
  to `uploads/pmpro-invoices/` — the directory the URL itself names.
- **The secondary fallback has side effects.** If only
  `pmpropdf_attach_pdf_email()` exists, the handler fires the
  `pmpro_added_order` action — which other plugins may treat as a genuinely new
  order (customer emails, integrations). Prefer fixing the primary path over
  relying on this branch.
- **Success is partly verified (1.2.1).** The notice now distinguishes "the old
  PDF was deleted and regeneration ran" from "no previous PDF was found", which
  is the case that means regeneration did nothing. It still does not confirm a
  new file landed on disk.

## Scope

Named plural because it is meant to collect PMPro *invoice* fixes for
qhta.com.au — anything about how invoices are produced, re-issued or delivered
belongs here. WooCommerce behaviour goes to `qhta-commerce`; presentation goes
to `qhta-theme-extras`.
