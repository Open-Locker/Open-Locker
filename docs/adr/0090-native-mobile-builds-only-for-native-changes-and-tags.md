# ADR-0090: Native mobile builds only for native changes and release tags

## Status

Accepted

## Date

2026-12-21

## Context

`mobile-app-build.yml` compiles the Android app and the iOS Simulator app with
`eas build --local`. It ran on every pull request that touched `mobile-app/`,
on every push to `main`, on `mobile-v*` tags and on manual runs. In run
`50857185900`, the native build took 937 s on Android and 1,810 s on iOS. All
other steps took less than one minute.

ADR-0032 made `main` builds installable test builds for testers. ADR-0055 moved
signed store builds to `mobile-v*` tags. It kept the `main` builds, because
skipping them "removes native iOS compilation coverage from integration
branches". At that time, a `dev` branch collected the work. A `dev` to `main`
pull request synchronized it.

The `dev` branch is gone. Pull requests merge straight into `main`. Nobody
installs the preview APK or the Simulator archive. Most pull requests change
only JavaScript, tests or Maestro flows. Such a change keeps the native app of
`main`, so the native build only repeats a known result.

## Decision

1. A pull request builds the native apps only in two cases:
   - Its Expo native fingerprint differs from its base. The job uses
     `@expo/fingerprint` with the `preview` app variant.
   - It changes `mobile-app/eas.json` or `mobile-app-build.yml`.

   If the fingerprint job fails, the builds run.

2. A push to `main` does not build the native apps.
3. `mobile-v*` tags and manual runs (`workflow_dispatch`) build as before.
4. Maestro flows and `*.test.ts(x)` files do not trigger the workflow.
5. A new push to a pull request cancels the older preview run. Tag runs never
   cancel.

## Rationale

The pull request is now the only check before a change reaches `main`. The
fingerprint builds every pull request that can change the native app. The
squash merge puts the same tree on `main`, so a second build on `main` proves
nothing new. The tag build checks the native app again before any store
submission.

## Alternatives Considered

### Alternative A: Keep the `main` builds

- Pros: catches two native pull requests that build alone but break together.
- Cons: about 46 runner minutes for each mobile merge, for a rare case.
- Why not chosen: the next `mobile-v*` tag build catches that case before a
  release. A manual run can check `main` at any time.

### Alternative B: Use the fingerprint on `main` too

- Pros: fewer `main` builds, and native merges still build on `main`.
- Cons: the pull request already built the same native change.
- Why not chosen: it repeats the pull request build.

### Alternative C: A fixed list of native file paths instead of the fingerprint

- Pros: no extra job.
- Cons: the list goes out of date when Expo plugins or autolinking change.
- Why not chosen: the fingerprint follows Expo's own view of the native app.

## Consequences

### Positive

- A pull request that changes only JavaScript waits about one minute, not
  about 30 minutes, for the native check.
- Merges to `main` use no macOS runner time.

### Negative

- `main` has no preview APK or Simulator archive. Use a manual run when one is
  needed.
- Two native pull requests can build alone but break together. The next tag
  build or manual run finds this, not the merge.
- No run on `main` writes the Gradle cache any more. A pull request can restore
  only the caches of its own ref and of `main`. When the `main` cache expires,
  the first native pull request builds cold. ADR-0047 measured 14m23s cold and
  10m25s warm.

### Risks

- A native change that the fingerprint does not see skips the pull request
  build. The fallback in decision 1 covers a failed job, not a wrong hash. The
  tag build is the last check before a release.

## Rollout / Migration

PR #502 changes `mobile-app-build.yml`, `eas.json` and
`.github/scripts/validate_release_workflows.rb` in one step.

To undo this decision, revert the squash commit of PR #502 as a whole. A partial revert
breaks the workflow or the validator:

- The `android` and `ios` jobs need the `native-changes` job and read its
  output. Remove both from their `needs` and `if` when you remove the job.
- The validator allows only release tags in the push trigger. Restore its
  branch-push policy when you restore the `main` trigger.

## Confirmation

- `.github/scripts/validate_release_workflows.rb` runs in the job `validate` of
  `release-workflow-ci.yml`. It fails in three cases:
  - the push trigger has more than the release tags;
  - store runs can cancel;
  - the event matrix changes.
- The job `Detect native changes` writes a notice with the reason when it
  starts or skips the native builds.

## Supersedes / Superseded By

- Supersedes: the `main` part of ADR-0055 decision 1 (`main` runs build the
  preview and Simulator apps). ADR-0055 had already superseded ADR-0032
  decision 1.
- Superseded by: none

## References

- Related PRs: #502, #501, #452
- Related issues: none
- Related docs: `mobile-app/docs/internal-builds.md`,
  ADR-0047 (`docs/adr/0047-android-internal-build-abi-and-cache-strategy.md`)
