# Contributing

## Workflow

Every change of its own (a feature, a fix, a documentation update) goes through a pull request:

1. Branch off an up-to-date `main`, one branch per change, named after it: `feature/…`, `fix/…`, `docs/…`,
   `ci/…`.
2. Open a pull request into `main` that says what changes and why, and how it was tested.
3. Squash-merge when the CI checks pass (lint, unit tests, coverage, the Joomla 5.4 and 6.2 integration tests).

Releases are tagged on `main` (`vX.Y.Z`); the tag must match the version in `src/qrzlitenginxpurge.xml`. See
*Releases* in the [README](README.md).

## Before opening the pull request

```sh
composer lint        # PHP syntax, code style, static analysis
composer test        # unit tests
```

A change of behaviour comes with tests and a line in `CHANGELOG.md`. A change to what the plugin deletes comes with
tests of what it must not delete.
