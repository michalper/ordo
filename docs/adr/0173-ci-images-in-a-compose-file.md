# ADR 0173: The images our test workflows start are listed in a compose file

## Status

Accepted.

## Context

Four workflows start MySQL, OpenSearch, a browser and a mail catcher as service containers. Their
versions were written in each workflow, up to four times. Dependabot doesn't look for images inside
workflow files (dependabot-core issues 5541 and 5819, open since 2022), so nobody was told about new
ones: OpenSearch was five patch releases behind and the browser six releases.

## Decision

- The versions are in `.github/ci-images/docker-compose.yml`, which nobody starts. Dependabot reads
  compose files and opens its update PRs against it.
- `.github/workflows/ci-images.yml` reads that file and passes the versions to the four workflows. It
  fails when an image is missing, because GitHub silently skips a service whose image is empty.
- `api-tests` and `integration-tests` also fail when reading the versions failed. Otherwise the tests
  would be skipped, and a skipped test counts as passed there.
- MySQL stays on 8.0 and OpenSearch on 2.x: the Magento versions we test on decide that.
- Updates of the browser and the mail catcher don't merge by themselves. Only MFTF uses them, and it
  doesn't run on pull requests.

## Alternatives considered

- **Renovate** reads images in workflows directly, but it is a second bot with access to the repository,
  next to a Dependabot that already covers everything else.
- **A compose file plus a test that compares it with the workflows**: no extra job, but every update would
  still need the same change by hand in up to four files.
- **Starting the containers with `docker compose up` in a step**: replaces the health checks and port
  handling of service containers in four working workflows.

## Consequences

- One more short job runs before the tests in each of the four workflows.
- An image used by a new workflow has to be added to the compose file and to `ci-images.yml`.
