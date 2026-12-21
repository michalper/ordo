# ADR 0127: Whole-module mutation run on main only, not on pull requests

## Status

Accepted.

## Context

`mutation-testing-run` ran Infection twice on every pull request: once over the whole module
(about 14,000 mutants, the 69% average in `infection.json5`) and once over the PR's changed lines
alone (80%, ADR 0101). The whole-module run took 20-28 minutes and was the last required check
every PR waited for; on 2026-12-20/21 it was the only thing still running on each PR of a
five-PR batch, long after everything else was green.

The two runs guard different things:

- The changed-lines run checks the new code itself, at a stricter 80%.
- The whole-module run only checks that the average did not drop. New code that passes 80% on
  its own lines cannot pull a 69% average down. What can lower it is a change to existing tests
  (a deleted or weakened assertion), which only shows up when the whole module is mutated.

## Decision

- **On pull requests, only the changed-lines run.** The whole-module step is skipped there.
- **On push to main, the whole-module run as before.** It runs after every merge, and
  `trigger-release` already waits for `mutation-testing`, so no release is cut with the average
  below 69%.
- The required check stays `mutation-testing`; branch protection does not change.

Rejected alternatives:

- **Keep both runs on every PR.** Safest, but costs 20+ minutes on every PR for a check that new
  code alone cannot fail.
- **Run the whole-module job on a nightly schedule instead of on main.** It would no longer gate
  the release, and a drop would surface up to a day later instead of right after the merge.
- **Faster coverage driver (pcov instead of xdebug).** May still be worth doing, but it shortens
  both runs without removing the redundant one, and its gain is not measured yet.

## Consequences

- A PR that only weakens existing tests now passes its own checks; the drop shows up on main
  right after the merge, as a red `mutation-testing` on that commit and no release from it. The
  fix is a follow-up PR restoring the tests.
- A PR that changes no mutable PHP passes the mutation check in about a minute
  (`--ignore-msi-with-no-mutations`).
- The full `infection-report` artifact now exists only for runs on main.
