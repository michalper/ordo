# ADR 0099: Changelog fragments instead of a shared Unreleased section

## Status

Accepted.

## Context

Every PR added its entry to the one `## [Unreleased]` section of `docs/CHANGELOG.md`. With several
PRs open at once, each merge to `main` left the others conflicting on that section. Resolving the
conflicts by hand once produced two `### Changed` headings in the same section, which broke the
markdownlint check on `main` and on every open PR.

## Decision

- **One file per entry under `changelog.d/<section>/`** (`added`, `changed`, `deprecated`,
  `removed`, `fixed`, `security`). Two PRs never edit the same file, so they can't conflict.
- **`scripts/changelog-assemble.sh X.Y.Z` builds the dated section at release time** and deletes
  the fragments. The result has the same Keep a Changelog shape as before, so
  `scripts/changelog-section.sh`, `scripts/release.sh` and `.github/workflows/release.yml` are
  unchanged.
- **A unit test guards the format** (`Test/Unit/Changelog/ChangelogFragmentsTest.php`): an
  unknown folder, a non-bullet fragment, or an entry written straight under `## [Unreleased]`
  fails CI, so an entry can't be silently left out of a release.

Rejected alternatives:

- **`merge=union` in `.gitattributes`.** GitHub ignores merge drivers, so PRs would still show as
  conflicting. Locally, union merges are what produce duplicated headings.
- **Generating the changelog from commit messages.** Entries here are hand-written for readers,
  with context a commit subject doesn't carry.

## Consequences

- Between releases, pending changes are listed in `changelog.d/`, not in `docs/CHANGELOG.md`.
- The i18n CSVs have the same append-at-the-end conflict pattern. That is a separate problem and
  is not addressed here.
