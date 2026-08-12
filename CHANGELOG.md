# Changelog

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
