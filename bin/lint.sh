#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
status=0

while IFS= read -r -d '' file; do
	if ! out="$(php -l "$file" 2>&1)"; then
		printf '%s\n' "$out"
		status=1
	fi
done < <(find "$root/wp-content" "$root/docker" "$root/tests" -name '*.php' -print0)

exit "$status"
