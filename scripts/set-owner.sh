#!/usr/bin/env bash
# Replaces the YOUR_GITHUB_USERNAME placeholder everywhere. Usage: scripts/set-owner.sh your-github-name
set -euo pipefail
[ $# -eq 1 ] || { echo "usage: $0 <github-username>"; exit 1; }
grep -rIl --exclude-dir=.git --exclude=set-owner.sh "YOUR_GITHUB_USERNAME" . | while read -r f; do perl -pi -e "s/YOUR_GITHUB_USERNAME/$1/g" "$f"; echo "updated $f"; done
