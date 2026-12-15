# Changelog fragments

Every PR that changes behavior adds **its own file** here instead of editing
`docs/CHANGELOG.md`. Separate files mean parallel PRs never conflict on the changelog.

## Format

- Put the file in the folder for its kind of change: `added/`, `changed/`, `deprecated/`,
  `removed/`, `fixed/` or `security/` (the Keep a Changelog sections).
- Name it after the change, e.g. `added/flow-condition-groups.md`. Within a section, entries are
  released in file-name order.
- The content is one or more ready-to-publish bullets, exactly as they should appear in
  `docs/CHANGELOG.md`: each starts with a dash and a space, continuation lines are indented two spaces. No
  headings.

```markdown
- `remove_tag` campaign action - removes the listed tags from the customer (e.g. drop a
  "cart abandoner" tag once they order).
```

`Test/Unit/Changelog/ChangelogFragmentsTest.php` fails on a fragment in an unknown folder or in
the wrong shape, and on anything written straight under `## [Unreleased]` in
`docs/CHANGELOG.md`.

## At release time

`scripts/changelog-assemble.sh X.Y.Z` builds the `## [X.Y.Z] - YYYY-MM-DD` section of
`docs/CHANGELOG.md` from these files and deletes them - see `CONTRIBUTING.md`'s "Cutting a
release".
