---
name: writing-prs
description: Writes Open-Locker pull request titles and descriptions and opens or updates the PR. Use when you open a PR, write or rewrite a PR body, or prepare a branch for review.
metadata:
  version: "0.1.0"
---

# Writing PRs

A PR has two readers: the reviewer now, and the release notes later. The
squash merge turns the title into the commit subject on `main`, and git-cliff
builds the release notes from it.

## Steps

1. **Read the context.** Read the linked issue and its discussion, the
   commits (`git log origin/main..HEAD`) and the diff
   (`git diff origin/main...HEAD`). Done when you can say in one sentence what
   changes for a user or operator.
2. **Write the title** with the `writing-commits` skill: the type and scope
   of the main change, at most 64 characters, no issue number. The squash
   merge appends ` (#PR)`. The `pr-title` workflow rejects any other shape.
3. **Write the body** in a draft file outside the repository, for example
   `/tmp/pr-<branch>.md`, so it cannot be committed by accident. Use the
   sections of `.github/pull_request_template.md`, in that order:
   - **Closes #n** on the first line, or `Refs #n` when the PR does not
     finish the issue.
   - **Summary**: what changes and why, in a few sentences. Add a diagram
     only when it shows what the diff cannot: a Mermaid flow across
     components, or a state chart for a behavior change. Do not restate the
     diff in a `diff` block, a file tree or a call tree.
   - **Evidence**: before and after. Prefer a test that fails before and
     passes after, then command output, then screenshots for UI changes.
   - **Decision record**: tick one box. Link the Full ADR PR, or write the
     Plan (the choice and the rejected alternatives), or say why none is
     needed. "When an ADR is needed" in `AGENTS.md` decides.
   - **Merge danger**: the door (two-way when a revert undoes it; one-way for
     migrations, stored data, MQTT contracts and deployed devices) and the
     blast radius.
   - **AI assistance**: which parts an AI tool wrote, as `CONTRIBUTING.md`
     asks.
   See `references/examples.md` for two finished bodies.
4. **Show the draft to the user** with the title. Change it until they
   approve. Push and open the PR only after that approval.
5. **Open the PR** as a draft unless the user asks for review:
   `gh pr create --draft --title "<title>" --body-file <file>`. The labeler
   workflow adds the component labels and assigns the author.

Done when the PR exists, its title passes the `pr-title` check, and every
template section is filled or removed on purpose.

## Writing style

- Plain language and short sentences. Name things the way users and the code
  name them.
- Explain what the diff cannot show: why, what was rejected, what is risky.
- Leave out what the diff already shows, such as file lists.
- Keep the description current: when the branch changes, update the body.
