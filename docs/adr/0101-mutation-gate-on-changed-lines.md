# ADR 0101: Mutation testing gate on a PR's changed lines

## Status

Accepted.

## Context

`mutation-testing` gates the whole module at 69% MSI (`infection.json5`), a point under the
measured ~70% baseline. That number only stops the average from dropping. A PR adding a few
weakly tested lines barely moves a 15,000-mutant total, so it passes no matter how weak its own
tests are. `codecov/patch` requires 100% coverage of new lines, but coverage only proves a line
ran, not that any test would notice it breaking.

Measured on the 18 most recent merged PRs that touched PHP, with Infection limited to each PR's
own changed lines: median ~80%, the weakest at 50-68%. Three of the weak ones, checked by hand,
each had at least one real untested branch (e.g. a webhook's "no customer" path that no test reached, a `+=` that could
become `=` across several addresses without any test failing), next to a few mutants that can't
be killed at all.

## Decision

- **A second Infection run on pull requests, limited to the changed lines**
  (`--git-diff-lines` against the PR's base branch), **failing below 80% MSI** on those lines.
  It's a step in the existing `mutation-testing-run` job, so the required check stays
  `mutation-testing` and no branch protection changes.
- `--ignore-msi-with-no-mutations`: a PR that changes no mutable PHP (docs, tests, CI) passes.
- **Unkillable mutants are marked in the code with `// @infection-ignore-all`** above the
  statement, so the exception is visible in the PR diff and reviewed like any other line. The
  threshold isn't lowered to fit a PR.
- The whole-module gate stays as it is. It goes up separately as test work raises the measured
  number.

Rejected alternatives:

- **Raising the whole-module `minMsi` alone.** Old code's gaps would block unrelated PRs, and a
  new PR's weak tests would still hide in the average.
- **A higher threshold (85-90%).** Diffs are small, often 3-20 mutants, so one equivalent mutant
  costs 5-30 points. 80% already fails 6 of the 17 sampled PRs that produced any mutants.

## Consequences

- PRs that change PHP get one more Infection run, limited to their own mutants: about a minute
  more on CI.
- Some PRs that would have merged before now need an extra assertion, or an explicit
  `@infection-ignore-all` a reviewer can question.
- The full run's `infection-summary.log` is uploaded before the changed-lines run, which would
  otherwise overwrite it. The changed-lines log is a separate `infection-diff-report` artifact.
