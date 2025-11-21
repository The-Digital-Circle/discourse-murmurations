#!/usr/bin/env bash
set -euo pipefail

# Vendor Leaflet into the plugin's assets/vendor/leaflet directory.
# Usage: ./scripts/vendor-leaflet.sh [version]
# Example: ./scripts/vendor-leaflet.sh 1.9.4

# If caller passes 'latest' or omits the version, fetch the latest published
# release from unpkg by using the package path without a version suffix.
RAW_VERSION_INPUT="${1:-latest}"
if [ "$RAW_VERSION_INPUT" = "latest" ] || [ -z "$RAW_VERSION_INPUT" ]; then
  VERSION=""
  BASE_URL="https://unpkg.com/leaflet/dist"
else
  VERSION="$RAW_VERSION_INPUT"
  BASE_URL="https://unpkg.com/leaflet@${VERSION}/dist"
fi
DEST_DIR="$(cd "$(dirname "$0")/.." && pwd)/assets/vendor/leaflet"

echo "Vendoring Leaflet v${VERSION} into: ${DEST_DIR}"

mkdir -p "${DEST_DIR}/images"

download() {
  local url="$1"
  local out="$2"
  echo "  -> Downloading ${url}"
  curl -fL --retry 3 --retry-delay 2 "${url}" -o "${out}.tmp"
  mv "${out}.tmp" "${out}"
}

# Files to fetch
download "${BASE_URL}/leaflet.js" "${DEST_DIR}/leaflet.js"
download "${BASE_URL}/leaflet.css" "${DEST_DIR}/leaflet.css"

# Images referenced by the leaflet CSS
IMAGES=("images/marker-icon.png" "images/marker-icon-2x.png" "images/marker-shadow.png")
for img in "${IMAGES[@]}"; do
  fname="$(basename "$img")"
  download "${BASE_URL}/${img}" "${DEST_DIR}/images/${fname}"
done

chmod 644 "${DEST_DIR}/leaflet.js" "${DEST_DIR}/leaflet.css" || true
chmod 644 "${DEST_DIR}/images/"* || true

echo "Leaflet v${VERSION} vendored into ${DEST_DIR}"
