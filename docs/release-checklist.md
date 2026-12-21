# Beta Release Checklist

Open Locker has **no production deployment yet**. This beta is a controlled
pre-production pilot with named testers and selected Raspberry Pis. It is not
approval for an unrestricted production rollout.

The Beta scope review in
[issue #209](https://github.com/Open-Locker/Open-Locker/issues/209) is closed;
component tags follow [ADR-0043](adr/0043-monorepo-release-strategy.md).
The first source tags exist, but unchecked artifact, deployment, and field
acceptance items below remain open.

## Release record

- [ ] Release owner:
- [ ] Backend operator:
- [ ] Pi/client operator:
- [ ] Mobile operator:
- [ ] Pilot site and tester group:
- [ ] Planned start, decision time, and monitoring window:
- [x] First candidate tags: `backend-v1.0.0-beta.1`,
      `client-v1.0.0-beta.1`, `mobile-v1.0.0-beta.1`
- [x] Candidate commit:
      `0365b8a5ff17e4e68f54293a4b939ba80e5843a4`
- [ ] Immutable image digests:
- [ ] Database backup identifier and timestamp:

## 1. Hard gates

Do not create a component's release tag until its applicable hard gates are
closed and verified.

- [x] #50 — per-component release workflows and notes are operational with
      `backend-v*`, `client-v*`, and `mobile-v*`.
- [x] #209 — the beta scope and release-readiness issue is closed or has explicit
      release-owner acceptance with no unresolved blocker.
- [x] #67 — complete the Beta task and record its outcome. It is required Beta
      work even though it is tracked separately from the hard-gate list above.
- [ ] #242 — before any `mobile-v*` tag, provision iOS signing and validate the
      signed Beta 2 build on a physical device. This does not block backend or
      locker-client tags. A mobile source tag already exists, but physical-device
      and Android distribution acceptance are still incomplete.

The real deployment checks require the versioned images produced by this
release. External MQTTS acceptance (#233) and the Raspberry Pi/Modbus soak
(#169), together with the stale-command policy (#134), are therefore Beta 2
work and do not block the first Beta artifacts.

## 2. Candidate preparation

- [ ] Confirm all intended changes are merged to `main` and have passed their
      pull request checks. `main` is the only long-lived branch; there is no
      integration branch to promote from.
- [ ] Confirm no open Beta change is represented as shipped merely because it
      exists in a pull request.
- [ ] Run the complete component checks on the exact candidate commit:
  - [ ] Backend: `cd locker-backend && composer quality`
  - [ ] Locker client: `cd locker-client && pnpm check && pnpm test`
  - [ ] Mobile: `cd mobile-app && pnpm check && pnpm test:ci`
  - [ ] MQTT contract CI and any cross-component integration checks pass.
- [ ] Regenerate and verify the mobile API client from the live candidate
      backend when the OpenAPI contract changed.
- [ ] Review API, MQTT, schema, and migration compatibility in the release
      notes, including minimum supported component versions.
- [ ] Verify `main` contains the exact candidate commit and that its required
      checks passed. Merging to `main` is not itself a release.

## 3. Version and artifact preparation

- [x] Choose independent SemVer prerelease tags only for changed components, for
      example `backend-v1.0.0-beta.1`, `client-v1.0.0-beta.1`, and
      `mobile-v1.0.0-beta.1`.
- [x] Confirm each tag points to the intended commit on `main`.
- [x] Confirm the candidate commit is also the current `main` tip; every
      component release workflow rejects tags on older `main` commits.
- [x] Confirm non-`main` and manual workflow runs cannot overwrite `latest` or
      mint a SemVer release.
- [ ] Before a `mobile-v*` tag, confirm the repository `EXPO_TOKEN` secret is
      available and EAS holds valid Android, iOS, and App Store Connect
      credentials. Pull request and manual CI use Android preview and unsigned
      iOS Simulator builds.
- [ ] Confirm Actions can write GHCR packages and GitHub Releases through the
      workflow-scoped `GITHUB_TOKEN` permissions.
- [x] Create each required component tag using the approved release process.
- [ ] Before you create the tag, add it to [`CHANGELOG.md`](../CHANGELOG.md)
      and merge that change to `main`. The release gates accept only a tag on
      the current `main` tip, so a later changelog commit makes them fail.
- [ ] Create every new release tag on the current `main` tip as a signed tag:
      `git tag -s <tag> -m <tag>`,
      or set `git config --global tag.gpgSign true` before you create it. You
      cannot sign a tag that already exists. Use a GPG or SSH signing key that
      is registered on your GitHub account, so the tag shows as "Verified". The
      openCode security badge requires at least 80 % signed tags.
- [ ] Confirm each published image has a build provenance attestation
      (`gh attestation verify oci://ghcr.io/open-locker/<image>:<tag> --owner Open-Locker`)
      and an SBOM attestation (add
      `--predicate-type https://spdx.dev/Document/v2.3` to the same command).
      Without the flag, the command checks only build provenance.
- [ ] Verify each generated release contains component-scoped notes, contract
      changes, migration instructions, and known risks.
- [ ] Backend image exists under the immutable version tag and reports that
      version from `GET /api/identify`.
- [ ] Client multi-architecture image exists under the immutable version tag,
      has the expected digest, and is pullable on the target Pi architecture.
- [ ] Mobile artifacts identify the intended version/build and originated from
      the validated `mobile-v*` release path.
- [ ] Record immutable tags and image digests. Do not deploy `latest` to the beta
      pilot.

## 4. Abort and recovery

There is no previous official version to restore for this first beta pilot.

- [ ] Document the immutable candidate and baseline before rollout.
- [ ] Take and verify a database backup immediately before migrations.
- [ ] If the pilot must stop, pause store distribution and further deployments.
- [ ] Preserve each Pi's `config/` and `/data`, including identity, credentials,
      runtime overlay, and deduplication state.
- [ ] Prefer a forward fix from the documented candidate.
- [ ] Restore the pre-migration database backup only when necessary and only
      after the release owner accepts and records the resulting data-loss
      window.

## 5. MQTT credential rollout (PR #227)

The order is mandatory. Existing legacy credentials continue to work until a
bank is deliberately re-provisioned.

- [ ] Deploy the compatible `client-v*` image to every pilot Pi first and verify
      it persists `lockerUuid` separately from the opaque MQTT username.
- [ ] Do **not** reset or re-provision any locker bank before the compatible
      client is confirmed.
- [ ] Deploy the backend image and database migration that add identity mapping,
      revocation metadata, and the updated provisioning reply.
- [ ] Restart all queue workers after the backend deployment; queued reactors
      must not continue running old credential-issuance code.
- [ ] Verify legacy credentials still authenticate and remain scoped to their
      own locker topics.
- [ ] Re-provision only the designated pilot bank, then verify one enabled
      identity, a new opaque username, correct locker UUID topics, and denial of
      the revoked identity.
- [ ] Do not delete or reuse revoked identity rows.

## 6. Beta 2 field acceptance

Run this section after the versioned Beta images exist. It validates the release
in a controlled deployment and does not block creating those artifacts.

### MQTTS acceptance (#233)

- [ ] Coolify only: proxy publishes `8883` and `--entrypoints.mqtts.address=:8883`,
      then the Coolify proxy was restarted.
- [ ] Deploy the versioned backend and client images with the accepted TLS
      configuration.
- [ ] Verify trusted DNS/SNI and certificate handling on port 8883.
- [ ] Confirm plaintext MQTT is not externally reachable.
- [ ] Verify authentication, ACL denial, and the complete locker flow through
      the deployed endpoint.

### Raspberry Pi and Modbus acceptance (#169, PR #228)

- [ ] Record the exact Pi, USB/serial adapter, Waveshare board, port, and client
      tag used for acceptance.
- [ ] Confirm startup completes safely when the bus is temporarily unavailable
      and does not energize a relay.
- [ ] Unplug the adapter long enough to exhaust a reconnect cycle; verify the bus
      becomes unreachable without a process restart loop.
- [ ] Reconnect the adapter; verify polling initiates a later reconnect cycle and
      returns to connected without operator restart.
- [ ] Confirm observed serial error codes match the reconnectable classification
      assumed by PR #228 and
      [ADR-0051](adr/0051-modbus-reconnect-declares-an-unreachable-bus.md). Any
      unclassified real-device error blocks acceptance.
- [ ] Verify heartbeat/admin hardware status, serialized Modbus operations,
      Waveshare hardware-flash pulse limits, and one supervised open cycle.
- [ ] Attach this evidence to the #169 Pi soak result.

## 7. Beta 2 deployment smoke tests

- [ ] Deploy the pinned backend tag, run migrations, and restart long-running
      services and queue workers.
- [ ] Verify backend health, database, Redis, scheduler, queue/event workers,
      Reverb, MQTT listener, and admin sign-in.
- [ ] Perform an external MQTTS smoke test using the deployed certificate trust
      path: connect, authenticate, publish/subscribe only to authorized topics,
      and verify a deliberately unauthorized topic is denied.
- [ ] Confirm plaintext MQTT is not accidentally exposed where #163's accepted
      beta design forbids it.
- [ ] Deploy the pinned client tag to the selected Pi and verify image digest,
      online heartbeat, Modbus reachability, retained compartment snapshot, and
      stable reconnect behavior.
- [ ] Complete the core flow with a supervised locker: sign in, list accessible
      compartments, request open, observe one hardware pulse, and receive the
      live door-state update.
- [ ] Verify command deduplication by the approved non-actuating test method; do
      not intentionally cause a second physical pulse.
- [ ] Verify content notes, audit/event history, and admin operational views.

## 8. Mobile beta distribution

- [ ] Complete #242 in Beta 2 before creating a `mobile-v*` tag; record signing,
      provisioning, and physical-device evidence.
- [ ] Verify the candidate against the beta backend on physical iOS and Android
      devices before submission.
- [ ] Push the approved `mobile-v*` tag to invoke the only workflow path allowed
      to submit to TestFlight and the configured Android Beta/internal track.
- [ ] Confirm the Android artifact and track are appropriate for the named pilot;
      an internal APK is not automatically an external beta programme.
- [ ] Restrict access to the named pilot tester group.
- [ ] On both platforms verify sign-in, terms, compartment list, open request,
      live door state, content notes, session expiry, and displayed backend
      identity/version.
- [ ] Record store processing status and the known-good build that testers can
      use if distribution is paused.

## 9. Go/no-go and release notes

- [ ] Release notes state that this is a controlled pre-production beta and that
      no production deployment currently exists.
- [ ] Notes list all component tags/digests, schema and contract changes,
      PR #227 credential ordering, known issues, upgrade steps, and the immutable
      candidate/baseline. Add PR #228 field evidence after Beta 2 validation.
- [ ] The release owner reviews hard gates, backups, artifact evidence, and
      release-workflow results.
- [ ] Record one decision: **continue**, **pause**, or **abort**, with owner,
      time, rationale, and affected versions.

## 10. Pilot observation

- [ ] Observe the core open/status flow, Pi and MQTT connectivity, hardware
      anomalies, mobile failures, and named-tester feedback during the agreed
      pilot window.
- [ ] Stop expansion immediately for a security boundary failure, data
      corruption, unexpected door actuation, repeated stuck relay, credential
      cross-access, or loss of the core open/status flow.
- [ ] Record the pilot outcome and any required forward fix.
