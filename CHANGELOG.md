# Changelog

## 1.2.2 — 12 August 2026

### Fixed
- **The template canary was looking in the wrong directory.** It searched
  `uploads/pmpro-pdf-invoices/` — the path recorded in the June handover notes —
  but the override on this site is at
  **`uploads/pmpro-invoice-templates/order.html`**. Combined with 1.2.1's
  filename fix, this canary had now been wrong twice about the same file while
  the file sat plainly on disk.

  It no longer assumes. It searches `pmpro-invoice-templates`,
  `pmpro-pdf-invoices` and `pmpro-invoices` for any `.html` template and reports
  which directory the answer came from, so the result is checkable rather than
  asserted. Extendable via `qhta_pmpro_invoice_template_dirs`.

  Worth stating plainly: a canary that reports a missing file which is in fact
  present is worse than no canary. It sends somebody hunting for a problem they
  do not have, and it teaches them to distrust the board — which is the one thing
  the board cannot survive.

## 1.2.1 — 12 August 2026

### Fixed
- **"Regenerate Invoice" was silently doing nothing.** Found by the healthcheck
  canary on its first run against production.

  `pmpropdf_get_invoice_directory_or_url( 'path' )` does not return a path on
  this site. It returns a **URL** —
  `https://qhta.com.au/?pmpro_restricted_file_dir=pmpro-invoices&pmpro_restricted_file`
  — because PMPro serves these files through its restricted-file handler rather
  than exposing the directory. The old code pasted that straight into a filepath,
  so `file_exists()` was always false and the previous PDF was never deleted. PDF
  Invoices skips an invoice that is already on disk, so the regenerate that
  followed was a no-op — and the admin notice said "regenerated successfully"
  regardless.

  Every part of that failure was predicted in this plugin's own README under
  "Known rough edges": leaning on undocumented internals, a fallback path that is
  a guess, and success that is not verified. All three landed at once.

  The helper's answer is now validated rather than trusted — a value containing
  `://` is not a filesystem path — and falls back to `uploads/pmpro-invoices/`,
  which the URL itself names via `pmpro_restricted_file_dir`. The guess was right
  all along; the helper was the problem.

- **The notice now says what actually happened.** When no previous PDF was found
  to delete, it reports that rather than claiming success, and points at the
  canary. Silent success was what let this hide.

### Changed
- `qhta_pmpro_invoice_dir()` is a single resolver used by both the delete path
  and the healthcheck canary, so the check and the code it checks cannot
  disagree about where invoices live.
- **The template canary no longer insists on a filename.** It looked for
  `invoice.html`; the override deployed on this site is `order.html`, so it
  reported a missing template that was sitting right there. It now reports
  whatever `.html` templates are in `uploads/pmpro-pdf-invoices/`. A canary that
  sends you hunting for a problem you do not have is worse than no canary.
- The directory canary reports the URL trap even when green, so the next person
  to write code against that helper does not walk into the same hole.

## 1.2.0 — 12 August 2026

### Changed
- **Repackaged as a normal foldered plugin**, matching the other seven:
  `qhta-pmpro-invoice-extensions/qhta-pmpro-invoice-extensions.php`, with a
  `scripts/build-zip.sh` that cross-checks the plugin header against
  `QHTA_PMPRO_INVOICE_EXT_VERSION` and refuses to build on a mismatch.

  This was the only QHTA plugin that could not be updated by uploading a zip. It
  shipped as a bare `regenerate_invoice.php` at the plugins root, and WordPress
  identifies a plugin by its path — so a foldered archive installed as a *second*
  plugin rather than updating the first. Moving to a folder is a one-time
  migration; see the README.

- **Renamed to "QHTA PMPro Invoice Extensions"** from "QHTA Regenerate Invoice".
  The repo has always been named plural, because it is meant to collect PMPro
  invoice fixes and regeneration is only the first; the plugin header now says
  the same thing, and it lines up with the rest of the fleet. Renaming the header
  name is safe — WordPress keys on file path, not display name — and
  qhta-healthcheck knows both names.

## 1.1.1 — 12 August 2026

### Fixed
- **Two copies installed at once no longer fatal.** With the plugin present at
  two paths — which is exactly what installing the foldered zip alongside the old
  bare file produces — both files loaded and PHP hit
  `Cannot redeclare qhta_delete_invoice_pdf()`.

  Both function declarations are now wrapped in `function_exists()`, and the file
  bails early if a copy is already loaded. The wrapper is the part that matters:
  PHP binds unconditional top-level function declarations at *compile* time, so
  an early return alone would have fatalled before running.

  A duplicate copy is now inert — it declares nothing, hooks nothing, and the
  Orders row action and admin-post handler are registered exactly once.

## 1.1.0 — 12 August 2026

### Added
- **Healthcheck canaries** — six checks registered on `qhta-healthcheck`'s
  `qhta_healthcheck_checks` filter, covering PMPro's `MemberOrder`, the Orders
  row-action hook, the three undocumented `pmpropdf_*` functions this plugin
  leans on, the admin-post handler, the invoice template override and the PDF
  output directory.

  The `pmpropdf_*` canary is the point of the exercise. Those are another
  plugin's internals, not an API, and the `function_exists()` guards here turn an
  upstream rename into an admin notice nobody sees until they actually try to
  reissue an invoice. This finds it first.
