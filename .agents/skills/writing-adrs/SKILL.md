---
name: writing-adrs
description: Writes, edits, supersedes or deprecates Open-Locker architecture decision records in docs/adr/. Use when a change needs a Full ADR, when an existing ADR is outdated, or when an ADR's status must change.
---

# Writing ADRs

`AGENTS.md` decides *whether* a change needs an ADR. This skill covers *how*.

## New ADR

1. Check `docs/adr/` for an ADR that already covers the decision. If one does,
   continue with "Change an existing ADR" instead.
2. Name the file with the next free number and a kebab-case title:
   `docs/adr/NNNN-short-title.md`.
3. Use the sections of `docs/adr/0000-template.md`, in that order. Keep one
   decision per ADR.
4. List under Confirmation how the decision is checked. Each item names a test
   or a bench check.
5. Open the ADR as its own PR, before the implementation. Its status is
   `proposed` while the PR is open. When the PR is approved, set `accepted`
   and the Date to the acceptance date, then merge. Never merge an ADR as
   `proposed`.

Done when the ADR has every template section, a Confirmation list, and its
own PR.

## Change an existing ADR

The status decides what you may do:

| Status | Allowed change |
| --- | --- |
| `accepted` | Edit it until the decision is implemented or released. Add a dated line under Status for each change. |
| `implemented` | Only supersede or deprecate it. |
| `superseded` | Nothing. A newer ADR replaced it. |
| `deprecated` | Nothing. It no longer applies. |

- ADRs 0068 and lower, except 0053 and 0067, were accepted before these rules.
  Treat them as `implemented`, whatever their status says. Their status line
  may still be updated.
- Set `implemented` when the last PR of the decision merges.
- To **supersede**, write a new ADR and link old and new both ways.
- To **deprecate**, say in the status line why the decision no longer applies.

## Traceability

When code follows an ADR, name the ADR path in the commit message or the PR
description.
