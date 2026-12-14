# AGENTS.md

Guidance for coding agents (Claude Code, Cursor) in the Open-Locker monorepo.
`CLAUDE.md` imports this file, so both tools read the same text.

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
2. **Plan section in the PR description**: a design trade-off that stays
   inside one component (internal structure, test tooling, CI, refactors).
   State the choice and the rejected alternatives.
3. **Nothing**: bug fixes, dependency bumps, small features that follow an
   existing pattern.

If unsure whether a change needs a Full ADR, write it. If unsure between a Plan
section and nothing, pick nothing and say so in the PR. Check `docs/adr/` for
an ADR that already covers the decision. To write, edit or supersede an ADR,
use the `writing-adrs` skill.

## Working style

From [andrej-karpathy-skills](https://github.com/forrestchang/andrej-karpathy-skills)
(MIT license), based on Andrej Karpathy's observations on LLM coding mistakes.
Project rules above take precedence.

Behavioral guidelines to reduce common LLM coding mistakes. Merge with project-specific instructions as needed.

**Tradeoff:** These guidelines bias toward caution over speed. For trivial tasks, use judgment.

### 1. Think Before Coding

**Don't assume. Don't hide confusion. Surface tradeoffs.**

Before implementing:
- State your assumptions explicitly. If uncertain, ask.
- If multiple interpretations exist, present them - don't pick silently.
- If a simpler approach exists, say so. Push back when warranted.
- If something is unclear, stop. Name what's confusing. Ask.

### 2. Simplicity First

**Minimum code that solves the problem. Nothing speculative.**

- No features beyond what was asked.
- No abstractions for single-use code.
- No "flexibility" or "configurability" that wasn't requested.
- No error handling for impossible scenarios.
- If you write 200 lines and it could be 50, rewrite it.

Ask yourself: "Would a senior engineer say this is overcomplicated?" If yes, simplify.

### 3. Surgical Changes

**Touch only what you must. Clean up only your own mess.**

When editing existing code:
- Don't "improve" adjacent code, comments, or formatting.
- Don't refactor things that aren't broken.
- Match existing style, even if you'd do it differently.
- If you notice unrelated dead code, mention it - don't delete it.

When your changes create orphans:
- Remove imports/variables/functions that YOUR changes made unused.
- Don't remove pre-existing dead code unless asked.

The test: Every changed line should trace directly to the user's request.

### 4. Goal-Driven Execution

**Define success criteria. Loop until verified.**

Transform tasks into verifiable goals:
- "Add validation" → "Write tests for invalid inputs, then make them pass"
- "Fix the bug" → "Write a test that reproduces it, then make it pass"
- "Refactor X" → "Ensure tests pass before and after"

For multi-step tasks, state a brief plan:
```
1. [Step] → verify: [check]
2. [Step] → verify: [check]
3. [Step] → verify: [check]
```

Strong success criteria let you loop independently. Weak criteria ("make it work") require constant clarification.

---

**These guidelines are working if:** fewer unnecessary changes in diffs, fewer rewrites due to overcomplication, and clarifying questions come before implementation rather than after mistakes.

## Where agent files live

Edit only the files in `.agents/` and this file. The other locations are
adapters that point here.

- Component rules: `<component>/.agents/rules/*.md`. Cursor reads them
  through `<component>/.cursor/rules/*.mdc` symlinks, Claude through the
  component `CLAUDE.md`. A new rule needs both: a symlink and an `@import`.
- Skills: `.agents/skills/<name>/SKILL.md`. Claude reads them through
  `.claude/skills/<name>` symlinks; add one for each new skill.
- Agent hooks: `.agents/hooks/`, wired up in `.claude/settings.json` and
  `.cursor/hooks.json`.
- Review rules: `REVIEW.md`.
