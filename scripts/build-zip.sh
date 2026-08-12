#!/usr/bin/env bash
#
# Produce the deploy zip for wp-admin -> Plugins -> Add New -> Upload Plugin.
#
# Standard QHTA build script. Reads the version out of the plugin header and
# refuses to build unless the header and QHTA_PMPRO_INVOICE_EXT_VERSION agree —
# a mismatch means the two sources of truth for "what version is live" have
# drifted.
#
# The repo directory has a space in its name and does not match the plugin slug,
# so unlike the sibling plugins this cannot zip its own directory. It stages the
# shipped files into a correctly named folder and zips that instead.
#
# Usage: ./scripts/build-zip.sh

set -euo pipefail

PLUGIN_SLUG="qhta-pmpro-invoice-extensions"
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BOOTSTRAP="$REPO_DIR/$PLUGIN_SLUG.php"

if [[ ! -f "$BOOTSTRAP" ]]; then
	echo "error: no plugin bootstrap at $BOOTSTRAP" >&2
	exit 1
fi

header_version="$(sed -n "s/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*\([0-9][^[:space:]]*\).*/\1/p" "$BOOTSTRAP")"
const_version="$(sed -n "s/^define([[:space:]]*'QHTA_PMPRO_INVOICE_EXT_VERSION',[[:space:]]*'\([^']*\)'.*/\1/p" "$BOOTSTRAP")"

if [[ -z "$header_version" || -z "$const_version" ]]; then
	echo "error: could not read the version from $BOOTSTRAP" >&2
	echo "       header='$header_version' constant='$const_version'" >&2
	exit 1
fi

if [[ "$header_version" != "$const_version" ]]; then
	echo "error: version mismatch — bump both before deploying." >&2
	echo "       plugin header:                   $header_version" >&2
	echo "       QHTA_PMPRO_INVOICE_EXT_VERSION:  $const_version" >&2
	exit 1
fi

VERSION="$header_version"
ZIP_PATH="$REPO_DIR/$PLUGIN_SLUG-$VERSION.zip"

if command -v php >/dev/null 2>&1; then
	php -l "$BOOTSTRAP" >/dev/null
else
	echo "note: php not on PATH, skipping syntax check" >&2
fi

rm -f "$ZIP_PATH"

staging_dir="$(mktemp -d)"
trap 'rm -rf "$staging_dir"' EXIT
mkdir -p "$staging_dir/$PLUGIN_SLUG"

cp "$BOOTSTRAP" "$staging_dir/$PLUGIN_SLUG/"
cp "$REPO_DIR/README.md" "$staging_dir/$PLUGIN_SLUG/" 2>/dev/null || true

cd "$staging_dir"
zip -rq "$staging_dir/build.zip" "$PLUGIN_SLUG" -x "*.DS_Store"
mv "$staging_dir/build.zip" "$ZIP_PATH"

echo "built $ZIP_PATH ($VERSION)"
unzip -l "$ZIP_PATH"

cat <<MSG

  FIRST INSTALL OF THE FOLDERED VERSION — one-time migration
  Until 1.2.0 this plugin was a bare file: wp-content/plugins/regenerate_invoice.php.
  WordPress identifies a plugin by its path, so this zip does NOT update that file
  — it installs alongside it. The old one has to go, and the order matters:

    1. Plugins -> deactivate "QHTA Regenerate Invoice" (the bare one)
    2. Plugins -> Add New -> Upload Plugin -> this zip -> Activate
       (it now appears as "QHTA PMPro Invoice Extensions")
    3. Delete wp-content/plugins/regenerate_invoice.php
    4. Tools -> QHTA Health -> the plugin appears ONCE, with 6 canaries

  Getting steps 1 and 2 the wrong way round is untidy, not fatal: the file bails
  out if a copy is already loaded, and both function declarations are wrapped in
  function_exists(), so a second copy declares nothing and hooks nothing. You
  would just see two rows on the Plugins screen until step 3.

  AFTER THE MIGRATION this updates like every other QHTA plugin: run this script,
  upload the zip, replace. No more bare-file copying.

  Smoke test:
    a. Memberships -> Orders -> hover a row -> "Regenerate Invoice" is present
    b. Tools -> QHTA Health -> 6 canaries, plugin listed once
    c. the "PMPro PDF Invoices internals" canary is green — if it is red, the
       upstream pmpropdf_* functions have been renamed and regeneration is
       broken, which is exactly what it is there to tell you
MSG
