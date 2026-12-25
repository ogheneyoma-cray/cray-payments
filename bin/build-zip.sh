#!/usr/bin/env bash
# Builds dist/cray-payments.zip: the plugin as WordPress installs it (top folder cray-payments/),
# without repository-only files. Attach it to a GitHub release so sites can update.
set -euo pipefail
root="$(cd "$(dirname "$0")/.." && pwd)"
version="$(sed -n 's/^ \* Version: *//p' "$root/cray-payments.php" | tr -d '[:space:]')"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/cray-payments" "$root/dist"
rsync -a \
	--exclude '.git' --exclude '.github' --exclude '.gitignore' --exclude '.DS_Store' \
	--exclude '.impeccable' --exclude 'README.md' --exclude 'bin' --exclude 'dist' --exclude 'node_modules' --exclude 'tests' \
	"$root/" "$work/cray-payments/"
rm -f "$root/dist/cray-payments.zip"
(cd "$work" && zip -qr "$root/dist/cray-payments.zip" cray-payments)
echo "Built dist/cray-payments.zip (version $version)"
