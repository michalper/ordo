#!/usr/bin/env bash
# Succeeds when nothing but Markdown differs between <base> and <head>. Anything unclear (no base, a
# commit that can't be fetched) counts as "code changed", so a check is never skipped by accident.
# Used by .github/workflows/coverage.yml - docs/adr/0174.
#
# Usage: scripts/docs-only-since.sh <base-sha> [head]
set -euo pipefail

base="${1:-}"
head="${2:-HEAD}"

if [[ ! "$base" =~ ^[0-9a-f]{40}$ ]]; then
  echo "docs-only-since: no commit to compare with."
  exit 1
fi
if ! git cat-file -e "$base^{commit}" 2>/dev/null && ! git fetch --quiet --depth=1 origin "$base"; then
  echo "docs-only-since: can't fetch $base."
  exit 1
fi

# --no-renames: a code file renamed to .md has to show up as a deleted code file.
files="$(git diff --name-only --no-renames "$base" "$head")"
if other="$(grep -vE '\.md$' <<<"$files" | grep .)"; then
  echo "docs-only-since: not only Markdown changed since $base:"
  echo "$other"
  exit 1
fi
echo "docs-only-since: only Markdown changed since $base."
