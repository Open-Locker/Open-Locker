---
name: writing-commits
description: Writes Open-Locker commit messages and splits staged work into commits. Use whenever you commit, amend, squash or reword a commit, or name a PR title (the squash merge turns the PR title into the commit).
metadata:
  version: "0.1.0"
---

# Writing commits

Release notes come from commit subjects. git-cliff
(`.github/git-cliff/*.toml`) reads only Conventional Commits and silently drops
every other subject. The `commit-msg` hook rejects such subjects, and the
`pr-title` workflow rejects such PR titles.

## Subject line

```
type(scope): what changes, in the imperative (#issue)
```

- **type**, which also sets the release-notes group:

  | Type | Group | Use for |
  | --- | --- | --- |
  | `feat` | Features | new behavior for users or operators |
  | `fix` | Bug Fixes | wrong behavior made right |
  | `perf` | Performance | same behavior, faster |
  | `refactor` | Refactoring | same behavior, better structure |
  | `docs` | Documentation | docs, ADRs, agent instructions |
  | `test` | Tests | tests only |
  | `build`, `ci` | Build and CI | build, Docker, workflows |
  | `chore`, `style` | Maintenance | dependencies, formatting, housekeeping |

- **scope**: one or more from this list, comma-separated
  (`feat(firmware,backend): …`). Leave the scope out only for a change across
  the whole repository.

  | Scope | Area |
  | --- | --- |
  | `backend` | `locker-backend/` in general |
  | `admin` | the Filament admin panel |
  | `auth` | login, tokens, permissions |
  | `api` | REST endpoints and the OpenAPI document |
  | `mqtt` | MQTT contract, publishers, broker auth |
  | `realtime` | Reverb and live updates |
  | `mobile-app` | `mobile-app/` |
  | `locker-client` | `locker-client/` |
  | `simulator` | the locker simulator |
  | `firmware` | `locker-firmware/` |
  | `hardware` | `hardware/` KiCad designs |
  | `website` | `website/` |
  | `adr` | `docs/adr/` |
  | `agents` | `AGENTS.md`, `.agents/`, `REVIEW.md`, agent hooks |
  | `ci`, `deploy`, `release` | workflows, deployment, release tooling |
  | `deps` | dependency updates |

  Write `mobile-app`, not `mobile` or `app`, and `locker-client`, not `client`
  or `locker`.

- **text**: lower case, imperative, no full stop, at most 72 characters for the
  whole line. Say what changes for the user or operator, not which files moved.
- **(#issue)**: the issue number when there is one.
- **Breaking change**: add `!` after the scope (`feat(mqtt)!: …`) and explain
  the break in a `BREAKING CHANGE:` footer.

## Body

Leave a blank line after the subject. Explain why the change is needed and
what a reviewer cannot see in the diff. Wrap at 72 characters. Name the ADR
when the change follows one. Leave the body out when the subject says it all.

## One logical change per commit

Split staged work so each commit builds, passes its checks, and has one
subject. A refactor and the feature that needs it are two commits.

## Examples

```
fix(backend): default locker banks to rs485_lock_board (#398)
feat(firmware): report the unlock reply as opened or door_jammed (#395)
feat(realtime)!: connect to the Reverb server the backend advertises (#355)
perf(admin): eager-load the relations Filament tables resolve per row (#412)
```

Done when the subject passes `.githooks/commit-msg`, and the body explains
anything the diff does not.
