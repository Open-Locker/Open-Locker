# Review instructions

These rules apply to pull request reviews only. Project rules live in
`CLAUDE.md`, `AGENTS.md` and the files they import. Treat a violation of those
rules as a finding, but do not repeat them here.

## What Important means here

Reserve Important for findings that break behavior, lose data, weaken security,
or break a deployed locker or client:

- `locker-client/` sends an unlock again when the first request may have
  reached the lock board, or lets polling run ahead of a queued unlock.
- Backend code talks to hardware directly, or publishes MQTT outside the typed
  publishers in `locker-backend/app/Mqtt/` (ADR-0008).
- Code writes a read model directly where an aggregate and event path exists,
  or changes the shape of a stored event without a path for old events.
- An MQTT topic or payload change that a deployed `locker-client` cannot read,
  or code that mixes up message id and transaction id (ADR-0002).
- An API response shape changes and the PR does not regenerate the mobile
  client, or someone edits `mobile-app/src/store/generatedApi.ts` by hand.
- An endpoint or Filament action has no authorization check, or a user can act
  on another user's compartment.
- Secrets, provisioning tokens, MQTT credentials or personal data appear in
  logs, error messages, MQTT payloads or committed fixtures.
- A migration that is not backward compatible on PostgreSQL.
- A change that needs a Full ADR under `adr-decision-required.mdc` and has none.

Style, naming, refactoring and wording suggestions are Nit at most.

## Cap the nits

Report at most five Nits per review. Keep the five that help the most.

## Do not report

- Anything CI already enforces: Pint, PHPStan, ESLint, Prettier, `tsc`,
  `expo-doctor` and `expo install --check`.
- Generated or vendored files: the content of `generatedApi.ts`, `*.lock`,
  `pnpm-lock.yaml`, `locker-backend/public/build/` and KiCad files under
  `hardware/`.
- Notes under `docs/research/`.
- Missing new documentation in a code PR. New docs go in a separate docs PR.
- Problems in lines the PR does not touch, unless the PR makes them worse.
  Report those as Pre-existing.

## Always check

- A bug fix has a regression test that fails without the fix.
- Backend tests mock the MQTT boundary. No test needs a running
  `locker-client` or lock board.
- A new or changed endpoint uses a Form Request, a JSON Resource and a Policy,
  and Scramble can infer its types.
- New PHP files start with `declare(strict_types=1);`.
- New user-facing mobile text uses `t(...)` keys, with both `en` and `de`
  entries in `src/i18n/resources.ts`.
- When the change makes a website page or an ADR wrong, the PR fixes that text.
- A design trade-off inside one component has a Plan section in the PR
  description.

## Evidence

- A claim about behavior needs a `file:line` citation in the source, not an
  inference from names.
- For MQTT or hardware findings, name the topic or handler and the path the
  message takes.
