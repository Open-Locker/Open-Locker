# AGENTS.md

Guidance for coding agents (Claude Code, Cursor) in the Open-Locker monorepo.
`CLAUDE.md` imports this file, and Cursor reads it directly.

## Before you change code

- Read [`docs/Architecture.md`](docs/Architecture.md) for the components, the
  repository structure and the contracts between them. Read it again before a
  change that touches more than one component.
- The checks for each component are in the table in
  [`CONTRIBUTING.md`](CONTRIBUTING.md). Run the checks of each component you
  change; the `pre-push` hook runs them too. Run `just install-hooks` once per
  clone.
- Trust package manifests, routes and current source over older documentation
  when they disagree.

## Rules that always apply

- **Event sourcing.** Record the event and let projectors and reactors react.
  Write a read model directly only when no aggregate path exists.
- **MQTT.** Publish only through the typed publishers in
  `locker-backend/app/Mqtt/` (ADR-0008). Keep message IDs and transaction IDs
  separate (ADR-0002). Every topic or payload change updates
  `docs/asyncapi/mqtt.yaml` and its schemas and examples (ADR-0015).
- **Hardware.** Only `locker-client` and `locker-firmware` talk to the RS485
  lock boards. Never send an unlock again automatically when it may have
  reached the board, and let unlocks go ahead of polling.
- **Generated API client.** After an API change, run `pnpm generate:api` in
  `mobile-app/` with the backend running. Never edit
  `mobile-app/src/store/generatedApi.ts` by hand.

## Writing

Write text for people (PR and issue bodies, commit bodies, docs, code
comments, review comments) in ASD-STE100 Simplified Technical English: at
most 20 words per sentence, active voice, the imperative for instructions,
one term for one thing, and a pronoun only when its referent is obvious.
Code, commands, paths and quoted errors stay exact.

## When an ADR is needed

Ask: if this decision changed later, would other components, deployed devices
or stored data break? Choose the first tier that fits:

1. **Full ADR**: breaking API or schema changes, breaking MQTT topic or payload
   changes, RS485 hardware communication, stored event or other persisted
   formats, security boundaries (authentication, authorization, secrets, TLS),
   new infrastructure or runtime dependencies. Open the ADR as its own PR
   before the implementation, even when nobody asked for documentation.
2. **Plan under "Decision record" in the PR description**: a design trade-off that stays
   inside one component (internal structure, test tooling, CI, refactors).
   State the choice and the rejected alternatives.
3. **Nothing**: bug fixes, dependency bumps, small features that follow an
   existing pattern.

If unsure whether a change needs a Full ADR, write it. If unsure between a Plan
and nothing, pick nothing and say so in the PR. Check `docs/adr/` for
an ADR that already covers the decision. To write, edit or supersede an ADR,
use the `writing-adrs` skill.

## Working style

Adapted from [andrej-karpathy-skills](https://github.com/forrestchang/andrej-karpathy-skills)
(MIT license). Only the points that change what an agent does by default.

- **Think before coding.** If a request has more than one reading, list them
  and ask; do not pick one silently. If a simpler approach exists, say so
  before you build the asked one.
- **Simplicity first.** Write the minimum code that solves the request. If you
  wrote 200 lines and 50 would do, rewrite it.
- **Surgical changes.** Every changed line traces to the request. Mention
  unrelated dead code instead of deleting it; remove only what your own change
  made unused.
- **Goal-driven execution.** Turn the task into a check before you start: "fix
  the bug" becomes "write a test that reproduces it, then make it pass". Loop
  until the check passes.
- **A correction becomes a check.** When a person corrects an agent, first add
  a lint rule, a type or a test that catches the mistake. Give a lint rule a
  message that names the correct pattern. Add a line to `.agents/rules/` only
  when no check can catch the mistake.
- **No comments that defend a workaround.** Fix the root cause, or open an
  issue and link it. The `mobile-app` and `locker-client` linters reject the
  words "hack", "workaround" and "kludge" in comments. Comments that explain
  hardware or protocol facts stay.

## Where agent files live

Write rules, skills and hooks only in `.agents/`, this file and `REVIEW.md`.
Do not copy their text into the adapters in `.claude/`, `.cursor/` and the
component `CLAUDE.md` files. Change an adapter only to add, move or remove a
link, a symlink or an `@import`, or to set an env variable in
`.claude/settings.json`.

- Component rules: `<component>/.agents/rules/*.md`. Cursor reads them
  through `<component>/.cursor/rules/*.mdc` symlinks, Claude through the
  component `CLAUDE.md`. A new rule needs both: a symlink and an `@import`.
- Skills: `.agents/skills/<name>/SKILL.md`. Claude reads them through
  `.claude/skills/<name>` symlinks; add one for each new skill.
- Review gate: the git `pre-push` hook stops an agent push until the
  self-review of the `reviewing-prs` skill is recorded. It knows an agent
  by `OPEN_LOCKER_AGENT=1`, which `.claude/settings.json` sets, or by
  Cursor's `CURSOR_AGENT=1`.
- Review rules: `REVIEW.md`.
