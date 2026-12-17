#!/usr/bin/env bash
# Copy the CiviCRM extension into bundled/ so a release zip carries it. Built by cyan (A-110).
# Run from anywhere inside this repository. bundled/ is git-ignored (a copy, not a fork).
set -euo pipefail
here="$(cd "$(dirname "$0")/.." && pwd)"
src="$here/../../extension/org.amalfination.webhook"
[ -d "$src" ] || { echo "extension not found at $src" >&2; exit 1; }
rm -rf "$here/bundled"
mkdir -p "$here/bundled"
rsync -a --exclude tests --exclude phpunit.xml.dist "$src" "$here/bundled/"
echo "bundled $(du -sk "$here/bundled" | cut -f1) KB"
