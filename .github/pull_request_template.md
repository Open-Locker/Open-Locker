<!-- Title: type(scope): what changes, at most 64 characters, no issue number.
     The squash merge uses it as the commit subject and appends (#PR).
     Write for a reader who knows nothing about this work.
     Above the fold, only "How we know it works" is for a technical reader.
     Small change: one or two sentences for each section. -->

Closes #

## Problem

<!-- One concrete situation: who has the problem, and what goes wrong today. -->

## What changes

<!-- What people see after the merge, in normal text. Add screenshots for a screen, or a
     Mermaid diagram for a flow. Use a table only to compare three or more cases. -->

## How it works

<!-- The mechanism in three to six sentences, in time order. Say what starts it, what
     each part does, and what this PR changes there. Introduce each script, command or
     service by its job, with its name in brackets. Small change: delete this section
     when "What changes" already explains the mechanism. -->

## How we know it works

<!-- Technical proof: a failing then passing test, or short command output.
     Put long output and the other test runs under "Evidence" in the fold. -->

- **Before:**
- **After:**

**Not tested:** <!-- what nobody checked, or delete this line -->

## Risk

<!-- Easy or hard to undo, and why. Who notices a mistake, and how. -->

<!-- Add only the sections that this PR needs:
## Before you merge
## Before you deploy
## Decisions for you
## Still open
## Try it
## Words -->

<details>
<summary>Details for the code reviewer</summary>

**Decision record:** <!-- Full ADR (link its PR), Plan (the choice and the rejected
alternatives), or None (say why). See "When an ADR is needed" in AGENTS.md. -->

**Evidence:** <!-- long output, other test runs, linters; delete if all is shown above -->

**AI assistance:** <!-- which parts an AI tool wrote or drafted (see CONTRIBUTING.md) -->

</details>
