#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
version=$(sed -n 's/.*<version>\([^<]*\)<\/version>.*/\1/p' install.xml)
test -n "$version"
mkdir -p dist
archive="dist/probg-stock-status-filter-v${version}.ocmod.zip"
rm -f "$archive"
zip -q "$archive" install.xml README.md
unzip -t "$archive"
