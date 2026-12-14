# AGENTS.md

Guidance for coding agents (Claude Code, Cursor) in the Open-Locker monorepo.
`CLAUDE.md` imports this file, so both tools read the same text.

## Components

- **`locker-backend/`**: Laravel 12 REST API and Filament admin panel. Source
  of truth for data, auth and the OpenAPI document. Uses **event sourcing**.
- **`mobile-app/`**: React Native (Expo, TypeScript) app. Uses an RTK Query
  client **generated** from the backend's OpenAPI document.
- **`locker-client/`**: TypeScript/Node service on a Raspberry Pi (Docker).
  Bridges MQTT to the **RS485** lock boards.
- **`locker-firmware/`**: ESP32 firmware that does the same job as
  `locker-client` on a microcontroller.
- **`website/`**: static Astro site and user documentation (open-locker.org).
- Supporting: `hardware/` (KiCad designs), `docs/` (architecture and ADRs).

Trust package manifests, routes and current source over older documentation
when they disagree.

## Architecture

`Mobile app → Laravel API → MQTT (Mosquitto) → locker-client or locker-firmware → RS485 → lockers`

- The admin panel (Filament) is the only server-rendered UI. Everything else is
  API-first.
- **Event sourcing.** Domain state changes go through
  `spatie/laravel-event-sourcing` in `locker-backend/app/`: `Aggregates/`
  record events, `StorableEvents/` are persisted, `Projectors/` build read
  models, `Reactors/` run side effects such as MQTT publishes. Record the event
  and let projectors and reactors react; write a read model directly only when
  no aggregate path exists.
- **MQTT contract.** The backend publishes through typed publishers in
  `locker-backend/app/Mqtt/` (ADR-0008). The contract is
  `docs/asyncapi/mqtt.yaml` with its schemas and examples (ADR-0015). Message id
  and transaction id are separate (ADR-0002). Mosquitto authenticates clients
  through the backend's `/api/mosq/*` endpoints.
- **Hardware stays in the clients.** The backend records an event, a reactor
  publishes MQTT, and `locker-client` or `locker-firmware` drives the RS485
  lock board behind `LockerBusPort` (ADR-0089). Serial operations run one at a
  time, unlocks go ahead of polling, and an unlock is never re-sent
  automatically. Modbus support was removed; `slaveId` and `modbus_connected`
  remain only as wire names in the MQTT contract.
- **Generated API client.** Scramble serves the OpenAPI document live at
  `/docs/api.json`. After an API change, run `pnpm generate:api` in
  `mobile-app/` with the backend running, then update the consumers.
  `mobile-app/src/store/generatedApi.ts` is generated output only.

## Commands

JS projects use `pnpm`. Run the checks of each component you change before you
push; the `pre-push` hook runs them too.

| Component | Checks | Single test |
| --- | --- | --- |
| `locker-backend/` | `composer quality` | `composer test:filter Name` |
| `mobile-app/` | `pnpm check && pnpm test:ci` | `pnpm test:ci path` |
| `locker-client/` | `pnpm check && pnpm test` | `pnpm test` |
| `locker-firmware/` | `python3 scripts/verify.py --skip-target` (without the ESP-IDF checks; the full run needs an ESP-IDF shell) | see `docs/testing.md` |

The backend runs on PostgreSQL in Docker (`php artisan migrate --seed`); its
tests use SQLite in memory. Run `just install-hooks` once per clone to enable
the git hooks in `.githooks/`.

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
