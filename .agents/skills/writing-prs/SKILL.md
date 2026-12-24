---
name: writing-prs
description: Writes Open-Locker pull request titles and descriptions and opens or updates the PR. Use when you open a PR, write or rewrite a PR body, or prepare a branch for review.
metadata:
  version: "0.3.0"
---

# Writing PRs

A PR has two readers: a person with no context now, and the release notes
later. The squash merge turns the title into the commit subject on `main`, and
git-cliff builds the release notes from it.

## Steps

1. **Read the context.** Read the linked issue and its discussion, the
   commits (`git log origin/main..HEAD`) and the diff
   (`git diff origin/main...HEAD`). Done when you can say in one sentence what
   changes for a user or operator.
2. **Write the title** with the `writing-commits` skill: the type and scope
   of the main change, at most 64 characters, no issue number. The squash
   merge appends ` (#PR)`. The `pr-title` workflow rejects any other shape.
3. **Write the body** in a draft file outside the repository, for example
   `/tmp/pr-<branch>.md`, so it cannot be committed by accident. Start with
   `Closes #n`, or `Refs #n` when the PR does not finish the issue. Then use
   the sections of `.github/pull_request_template.md`, as "Body" below
   describes. Read `references/examples.md` for finished bodies. Done when the
   text above the fold passes the cold read: a person who sees only that text
   can say what was wrong, what changes, how it works, and what can break.
4. **Show the draft to the user** with the title. Change it until they
   approve. Push and open the PR only after that approval.
5. **Open the PR** as a draft unless the user asks for review:
   `gh pr create --draft --title "<title>" --body-file <file>`. The labeler
   workflow adds the component labels and assigns the author.

Done when the PR exists, its title passes the `pr-title` check, and every
template section is filled or removed on purpose.

## Body

Write for a **cold reader**: a person who knows Open-Locker lets people open
lockers, but does not know the code, the issue, the ADRs or earlier PRs.

### Always

- **Problem**: one concrete situation. Name who has the problem and what goes
  wrong today. State the background it needs, such as "two organizations can
  share one installation".
- **What changes**: what people see after the merge, in normal text. "Picture"
  below says when a picture helps.
- **How it works**: the mechanism in three to six sentences. Tell it as a story
  in time order: what starts it, which parts act, and what each part does. Then
  say what this PR changes in that story. Introduce each script, command or
  service by its job, with its name in brackets: "a script creates the first
  administrator (`55-first-admin.sh`)".
- **How we know it works**: the technical proof, before and after. Prefer a test
  that fails before and passes after, then command output. Show the result that
  proves the change here, and put the full proof in the fold. Put each
  important thing that nobody checked after **Not tested:**.
- **Risk**: "Easy to undo" when a revert undoes it. "Hard to undo" for
  migrations, stored data, MQTT contracts and deployed devices. Then say who
  notices a mistake, and how.

### Only when the PR needs it

- **Before you merge** or **Before you deploy**: an order of PRs, a setting to
  change, or a stop that happens on purpose.
- **Decisions for you**: a table of each choice the reader must approve and
  its consequence. An ADR PR always has it.
- **Still open**: a known gap, or a part of the issue that this PR does not do.
- **Try it**: steps a person can do without special hardware. Use it for
  screen changes.
- **Words**: at most five terms. First try to explain the term in the sentence
  that uses it.

### Folded

Put these in the `<details>` block, for the code reviewer:

- **Decision record**: link the Full ADR PR, or write the Plan (the choice and
  the rejected alternatives), or say why none is needed. "When an ADR is
  needed" in `AGENTS.md` decides.
- **Evidence**: the full proof: long CLI output, the other test runs, linters
  and the steps to repeat a check. Leave it out when "How we know it works"
  already shows everything.
- **AI assistance**: which parts an AI tool wrote, as `CONTRIBUTING.md` asks.
- Class names, ADR decision numbers and limits that only a code reviewer needs.

### Picture

Normal text is the default. Add a picture only when it shows something faster
than two or three sentences can. Choose the first row that fits.

| Change | Picture |
|---|---|
| A screen | Screenshots before and after |
| A flow or messages between components | Mermaid diagram |
| A status or lifecycle | Mermaid state diagram |
| Three or more people, roles or settings, each with a different result | Table with one row for each |
| Everything else | None |

If you cannot make or upload a screenshot, say so in the PR and ask the author
to add it.

### Special cases

- **Small change** (cleanup, dependency update, small fix): one or two
  sentences or one short output for each section. Leave out "How it works" when
  "What changes" already explains the mechanism.
- **Work not started**: write only **Goal**, **Next steps** and **Open
  questions**, without the other sections and the fold. Write the full body
  before you ask for review.

## Writing style

- Use everyday words above the fold: "the sports club admin", "the server
  stops". Use a code name only when the reader must type it or see it. Two
  sections differ: "How it works" gives the name of each part after its job, and
  "How we know it works" is for a technical reader.
- In multi-organization PRs, use the same two organizations each time: a
  library and a sports club.
- Say what an issue or ADR decided, then link it. The number alone tells a
  cold reader nothing.
- Leave out what the diff already shows, such as file lists.
- Keep the description current: when the branch changes, update the body.
