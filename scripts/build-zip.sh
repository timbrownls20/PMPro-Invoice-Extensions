#!/usr/bin/env bash
#
# Produce the deploy zip for wp-admin -> Plugins -> Add New -> Upload Plugin.
#
# This is a single-FILE plugin living in a repo whose folder name has a space in
# it, so — unlike every other QHTA plugin — the archive cannot simply be the repo
# directory. The script stages the shipped files into a correctly named folder
# and zips that.
#
# The folder it builds is `qhta-pmpro-invoice-extensions`, the canonical slug.
#
#   !! DEPLOYMENT WARNING !!
#   If this plugin is currently installed on the site under a DIFFERENT folder
#   (or as a bare regenerate_invoice.php in wp-content/plugins/), uploading this
#   zip installs a SECOND copy rather than replacing the first — and both will
#   try to register the same admin-post handler and row action.
#
#   Check wp-admin -> Plugins for an existing "QHTA Regenerate Invoice" first.
#   If its folder differs: install this one, activate it, then deactivate and
#   delete the old copy. qhta-healthcheck's alias map covers either location, so
#   monitoring is not what forces the move — a clean canonical slug is.
#
# Usage: ./scripts/build-zip.sh

set -euo pipefail

PLUGIN_SLUG="qhta-pmpro-invoice-extensions"
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BOOTSTRAP="$REPO_DIR/regenerate_invoice.php"

VERSION="$(sed -n "s/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*\([0-9][^[:space:]]*\).*/\1/p" "$BOOTSTRAP")"

if [[ -z "$VERSION" ]]; then
	echo "error: could not read the version from $BOOTSTRAP" >&2
	exit 1
fi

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
zip -rq "$staging_dir/build.zip" "$PLUGIN_SLUG"
mv "$staging_dir/build.zip" "$ZIP_PATH"

echo "built $ZIP_PATH ($VERSION)"
unzip -l "$ZIP_PATH"

cat <<MSG

Next:
  0. READ THE DEPLOYMENT WARNING at the top of this script first — check
     wp-admin -> Plugins for an existing "QHTA Regenerate Invoice" and note the
     folder it is installed in.
  1. wp-admin -> Plugins -> Add New -> Upload Plugin -> activate
  2. If the old copy was in a different folder: deactivate and delete it now.
  3. Smoke test:
     a. Memberships -> Orders -> hover a row -> "Regenerate Invoice" is present
     b. Tools -> QHTA Health -> this plugin shows 6 canaries and appears ONCE
     c. the "PMPro PDF Invoices internals" canary is green — if it is red, the
        upstream pmpropdf_* functions have been renamed and regeneration is
        broken, which is exactly what it is there to tell you
MSG
