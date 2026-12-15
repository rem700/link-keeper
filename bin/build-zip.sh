#!/bin/sh
# Builds the release zip from the committed tree. Files excluded from the
# release are marked export-ignore in .gitattributes (same list as .distignore).
set -e
cd "$(dirname "$0")/.."
version=$(sed -n 's/^Stable tag: *//p' readme.txt)
git archive --format=zip --prefix=link-keeper/ -o "link-keeper-${version}.zip" HEAD
echo "link-keeper-${version}.zip"
