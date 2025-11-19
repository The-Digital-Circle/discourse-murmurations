#!/usr/bin/env bash
set -euo pipefail

# Simple release packager for the Discourse Murmurations WordPress plugin.
# Creates a zip suitable for uploading to WordPress.org or distributing manually.
#
# Usage:
#   ./scripts/package-release.sh            # picks version from plugin header
#   ./scripts/package-release.sh 1.2.3      # override version
#   ./scripts/package-release.sh --out /tmp  # optional output directory (must be last)

REPO_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PLUGIN_MAIN="$REPO_ROOT/discourse-murmurations.php"

if ! command -v zip >/dev/null 2>&1; then
  echo "ERROR: 'zip' command not found. Install zip (e.g. apt install zip) and retry." >&2
  exit 1
fi

if [ ! -f "$PLUGIN_MAIN" ]; then
  echo "ERROR: plugin main file not found at $PLUGIN_MAIN" >&2
  exit 1
fi

OUT_DIR="$REPO_ROOT"
if [ "$#" -ge 1 ] && [ "$1" = "--out" ]; then
  shift
  OUT_DIR="$1"
  shift || true
fi

if [ "$#" -ge 1 ]; then
  VERSION="$1"
else
  # Extract the Version: header from the main plugin file
  VERSION_LINE=$(grep -m1 -E '^[[:space:]]*\*\s*Version:' "$PLUGIN_MAIN" || true)
  VERSION=${VERSION_LINE#*Version:}
  VERSION=${VERSION//[$'\r\n\t ']} # trim whitespace/newlines
fi

if [ -z "$VERSION" ]; then
  echo "ERROR: Could not determine plugin version. Pass it as the first argument." >&2
  exit 1
fi

ZIP_NAME="discourse-murmurations-${VERSION}.zip"
OUT_PATH="$OUT_DIR/$ZIP_NAME"

echo "Packaging Discourse Murmurations v$VERSION -> $OUT_PATH"

TMPDIR=$(mktemp -d)
trap 'rm -rf "$TMPDIR"' EXIT

# Copy repository to a staging dir, excluding dev files and previous zips
echo "Creating staging area..."
rsync -a --delete \
  --exclude='.git' \
  --exclude='tools' \
  --exclude='node_modules' \
  --exclude='.vscode' \
  --exclude='*.zip' \
  --exclude='tests' \
  --exclude='*.log' \
  "$REPO_ROOT/" "$TMPDIR/discourse-murmurations/"

echo "Creating zip archive..."
(cd "$TMPDIR" && zip -r "$OUT_PATH" "discourse-murmurations" >/dev/null)

echo "Done: $OUT_PATH"
echo "SHA256: $(sha256sum "$OUT_PATH" | awk '{print $1}')"

echo "Tip: mark the script executable if you want to run it directly: chmod +x scripts/package-release.sh"

exit 0
