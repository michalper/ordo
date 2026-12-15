#!/usr/bin/env bash
# Builds a release's dated section in docs/CHANGELOG.md out of the changelog.d/ fragments, then
# deletes the fragments it used. Every PR adds its own fragment file instead of editing the shared
# "## [Unreleased]" section, so parallel PRs never conflict on the changelog (see
# changelog.d/README.md and docs/adr/0099-changelog-fragments.md).
#
# Usage: scripts/changelog-assemble.sh <version> [date] [changelog-path] [fragments-dir]
#   date defaults to today (YYYY-MM-DD); paths default to docs/CHANGELOG.md and changelog.d.
# The output keeps the existing Keep-a-Changelog shape, so scripts/changelog-section.sh,
# scripts/release.sh and .github/workflows/release.yml read it unchanged.
set -euo pipefail
shopt -s nullglob

version="${1:?Usage: scripts/changelog-assemble.sh <version> [date] [changelog-path] [fragments-dir]}"
date="${2:-$(date +%F)}"
changelog="${3:-docs/CHANGELOG.md}"
dir="${4:-changelog.d}"

if [[ ! "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
  echo "changelog-assemble: '$version' isn't a plain X.Y.Z version - refusing." >&2
  exit 1
fi
if [[ ! "$date" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then
  echo "changelog-assemble: '$date' isn't a YYYY-MM-DD date - refusing." >&2
  exit 1
fi
if grep -qE "^## \[${version//./\\.}\]" "$changelog"; then
  echo "changelog-assemble: $changelog already has a [$version] section - refusing." >&2
  exit 1
fi
# Anything still written straight under "## [Unreleased]" would be silently left out of the
# release - make it a fragment first.
if awk '/^## \[Unreleased\]/ { f=1; next } f && /^## \[/ { exit } f && NF { found=1 } END { exit !found }' "$changelog"; then
  echo "changelog-assemble: '## [Unreleased]' in $changelog isn't empty - move those entries into $dir/ first." >&2
  exit 1
fi

# Keep a Changelog's own section order.
sections=("added:Added" "changed:Changed" "deprecated:Deprecated" "removed:Removed" "fixed:Fixed" "security:Security")
body=""
used=()
for section in "${sections[@]}"; do
  key="${section%%:*}"
  title="${section#*:}"
  files=("$dir/$key"/*.md)
  ((${#files[@]})) || continue
  body+="### $title"$'\n\n'
  for file in "${files[@]}"; do
    # $(...) strips the fragment's own trailing newlines, so spacing stays uniform.
    body+="$(cat "$file")"$'\n'
    used+=("$file")
  done
  body+=$'\n'
done

if [[ -z "$body" ]]; then
  echo "changelog-assemble: no fragments in $dir/ - nothing to release." >&2
  exit 1
fi

section_file="$(mktemp)"
trap 'rm -f "$section_file" "$section_file.out"' EXIT
printf '## [%s] - %s\n\n%s' "$version" "$date" "$body" > "$section_file"

# Prints "## [Unreleased]", one blank line, the new section (which ends in its own blank line),
# then the rest of the file with the blank lines that followed "## [Unreleased]" dropped.
awk -v section_file="$section_file" '
  inserted && skipping && $0 == "" { next }
  { skipping = 0; print }
  /^## \[Unreleased\]/ && !inserted {
    print ""
    while ((getline line < section_file) > 0) { print line }
    inserted = 1
    skipping = 1
  }
' "$changelog" > "$section_file.out"
mv "$section_file.out" "$changelog"

rm -f "${used[@]}"
echo "Added [$version] - $date to $changelog from ${#used[@]} fragment(s)."
