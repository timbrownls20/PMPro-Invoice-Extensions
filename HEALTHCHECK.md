# Healthcheck note — keep qhta-pmpro-invoice-extensions's canaries current

**Standing rule.** When this plugin is created or changed in a way that adds or alters an external
dependency (a PMPro class or hook, a `pmpropdf_*` function, a template path, or the invoice output directory), update its **qhta-healthcheck** canaries in the *same* change.

The canaries live **in this repository**, in `qhta-pmpro-invoice-extensions.php` (inline — the plugin is one file), registered on qhta-healthcheck's
`qhta_healthcheck_checks` filter. That is the whole point: changing the dependency and changing the
canary for it are the same diff, in the same review, deployed together. There is no central copy to
keep in step — `qhta-healthcheck/includes/checks.php` deliberately holds none.

A new dependency with no canary is the silent-failure risk qhta-healthcheck exists to catch.

## How it behaves

- Nothing runs unless **qhta-healthcheck** is installed. `add_filter()` on a hook nobody applies
  costs nothing, so this file is inert without it.
- The assertion helpers (`qhta_healthcheck_assert_*`) belong to qhta-healthcheck and are only ever
  called from inside its runner, which wraps every check in a try/catch. An older qhta-healthcheck
  missing one shows up as a failed check, never a fatal.
- Until this plugin is deployed at **1.2.2** or later, qhta-healthcheck reports it amber —
  *"no canaries defined"*. That is expected during the rollout, not a bug: each plugin joins on its
  own next deploy, no coordinated release needed.

## This plugin's canaries (6)

| Canary | Sev | Watches |
|---|---|---|
| PMPro `MemberOrder` | critical | PMPro present |
| `pmpro_orders_user_row_actions` | critical | the Regenerate Invoice link's hook |
| **PMPro PDF Invoices internals** | critical | `pmpropdf_generate_pdf`, `pmpropdf_get_invoice_directory_or_url`, `pmpropdf_generate_invoice_name` |
| Regenerate handler registered | critical | `admin_post_qhta_regenerate_invoice` |
| PMPro invoice template override | warning | any `.html` override under `uploads/` — actual: `pmpro-invoice-templates/order.html` |
| PMPro invoice output directory | warning | the real directory, or the guessed fallback |

**This is the most exposed of the eight plugins**, and this repo's README already says so: it calls
undocumented `pmpropdf_*` functions belonging to a third-party plugin, and its `function_exists()`
guards turn an upstream rename into an admin notice nobody sees until they actually try to reissue an
invoice. These canaries move that discovery forward.

**Packaging note.** Until 1.2.0 this was a bare `regenerate_invoice.php` at the plugins root — the
only QHTA plugin that could not be updated by uploading a zip, because WordPress identifies a plugin
by its path. 1.2.0 moves it to `qhta-pmpro-invoice-extensions/`, matching the rest.

The canaries register under the canonical `qhta-pmpro-invoice-extensions` rather than a folder name,
so they attach whichever layout is installed. qhta-healthcheck also matches on plugin name (both
"QHTA PMPro Invoice Extensions" and the old "QHTA Regenerate Invoice") and keeps `regenerate_invoice`
in its alias map — during the migration it labels the old copy a leftover to delete rather than
reporting it as an uncovered plugin.

## More
- Full rule, rationale and the per-plugin canary list: `qhta-healthcheck/qhta-healthcheck-handover.md`.
- qhta-healthcheck covers internal correctness only; site-up liveness is the external "QHTA site guardian" HTTP task. Keep both.
