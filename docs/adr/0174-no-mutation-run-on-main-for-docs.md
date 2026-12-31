# ADR 0174: No whole-module mutation run on main when only Markdown changed

## Status

Accepted. Narrows ADR 0127, whose whole-module run on main stays for everything else.

## Context

A release is cut by merging a PR that only assembles the changelog. The release then waited for the
whole-module mutation run (24-35 minutes), although the same code had just passed it: cutting 1.27.1
on 2026-12-31 meant running it twice in a row for nothing. On pull requests such a change already
skips it; on main every push counted as a code change.

## Decision

- On a push to main, `coverage.yml` skips `mutation-testing-run` when only `*.md` files differ from the
  last commit on which this workflow passed on main.
- That commit is asked for from the GitHub API. If there is none, or it can't be fetched, the run
  happens as before.
- Only the mutation run is skipped. The coverage, Sonar, unit, API and integration checks still run on
  every push, and the release still waits for them.

## Alternatives considered

- **Comparing with the previous commit.** Merging cancels the run that is still going for the commit
  before. A code change followed by a changelog PR would then be released without ever passing the
  mutation run.
- **Skipping by commit message or branch name** ("assemble X.Y.Z"). Says nothing about what changed.

## Consequences

- A release is out a few minutes after its changelog PR is merged, if main was green before.
- If the last code change on main was never checked to the end, the changelog commit runs the full
  mutation run, as before.
