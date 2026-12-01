# Spec — automatic releases

## Goal

Every change merged into `main` that the changelog marks as notable is released by GitHub Actions: version number, changelog section, tag and GitHub release, with no step by the user.

## Why not a tag-triggered workflow

A workflow triggered by a new tag still needs someone to choose the version and push the tag: the work the user wants to drop. Tools based on commit messages (release-please, semantic-release) need Conventional Commits and write their own changelog, which conflicts with the Keep a Changelog file canovaccio workflows maintain; release-please also waits for the user to merge a release pull request.

## Requirements

### R1 Version from the changelog (must)

The next version comes from the latest released version in `CHANGELOG.md` and the sections under `## [Unreleased]`:

| Unreleased contains | Bump from 1.0.0 on | Bump before 1.0.0 |
|---|---|---|
| `### Removed`, or an entry starting with `**BREAKING**` | major | minor |
| `### Added`, `### Changed` or `### Deprecated` | minor | minor |
| only `### Fixed` and/or `### Security` | patch | patch |
| nothing | no release | no release |

- AC1.1 Each row of the table gives the stated version (unit tests).
- AC1.2 An empty Unreleased section, or one with headings and no entries, gives no release.

### R2 Release on main after CI (must)

When the `ci` workflow succeeds on a push to `main`, a `release` workflow:

1. stops if `main` has moved past the commit CI checked (the run for the newer commit releases instead);
2. moves the Unreleased entries into `## [X.Y.Z] - YYYY-MM-DD` (UTC date), leaves an empty `## [Unreleased]`, commits `Release X.Y.Z` as `github-actions[bot]` and pushes it to `main`;
3. tags that commit `vX.Y.Z` and creates the GitHub release `vX.Y.Z`, not a pre-release, with the section's entries as notes.

Releases never run in parallel and are never cancelled half way.

- AC2.1 After a push that adds an Unreleased entry, `main` has the release commit, the tag and the release.
- AC2.2 The release commit does not start CI or another release.

### R3 Publishing a written but unpublished version (must)

When the newest version section in the changelog has no tag (today `0.1.0`), it is released as it is, on the current commit, without a changelog commit. Unreleased entries, if any, are released in the next run.

- AC3.1 The first run after this feature is merged publishes `v0.1.0` from the existing `## [0.1.0] - 2026-12-01` section.

### R4 Manual override (should)

The `release` workflow can be started by hand with a `bump` input (`major`, `minor`, `patch`) that replaces the computed bump, for example to publish 1.0.0.

### R5 Safety (must)

- Nothing is released if CI failed.
- An existing tag is never moved or recreated: if `vX.Y.Z` exists, the run stops with an error.
- The changelog script is covered by unit tests run in CI.

## Out of scope

- The `vitodeploy-plugin` topic (the user adds it after the real-account test).
- Pre-releases, release branches, release assets beyond GitHub's source archives.
- Changing how canovaccio workflows write the changelog.

## Technical choices

- `scripts/release.py` (Python 3 standard library, present on GitHub runners) parses and rewrites `CHANGELOG.md`; commands `plan` (prints version, bump reason and notes as JSON) and `apply` (rewrites the file). Rationale: it is tooling, not plugin code, and needs no Vito checkout; tests use `unittest`.
- `.github/workflows/release.yml`: `workflow_run` on `ci` (branch `main`, conclusion success) and `workflow_dispatch`; `permissions: contents: write`; `concurrency: release` without cancellation; tag and release through `gh`, with the workflow's `GITHUB_TOKEN`. Commits pushed with that token do not trigger other workflows, which satisfies AC2.2.
- Developer tooling gets no changelog entry (see `project-changelog`), so merging this feature releases only 0.1.0.
