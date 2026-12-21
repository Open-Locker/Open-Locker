---
name: reviewing-prs
description: Reviews Open-Locker pull requests and branches against REVIEW.md with severity-ranked findings, and guides a human reviewer through context, code and manual tests. Use for PR reviews, merge assessments, reviewer test preparation, or the self-review before a push.
metadata:
  version: "0.3.0"
---

# Reviewing PRs

Perform an evidence-based code review, show the findings before the walkthrough,
and help a human reviewer form and record their own assessment.

## Two modes

- **Self-review**: the author's own branch, before a push. The `pre-push`
  hook stops an agent push (Claude Code, Cursor) until this review
  is recorded. Follow "Self-review" below. Publish nothing.
- **Guided review**: someone else's PR, with a human reviewer. Run all steps.

## Self-review

The goal: find what a reader of the whole branch would find, but read only
what changed since the last review.

1. **Run it in a fresh subagent.** Never review in the context that wrote
   the code: the author's picture of the code hides the gaps. Give the
   subagent the diff range, the notes file (step 2), and the task. Do not
   give it your own view of the change, and do not tell it to skip the
   non-goals: it reports them as "known".
2. **Read the notes first.** The notes file of the pushed branch is
   `$(git rev-parse --git-path open-locker-review-notes)/<branch>.md`. It
   holds the earlier findings, what was checked, and the ADR decisions
   checked. The notes give context only. They never select the commits.
   Review the diff that the `pre-push` hook names for the pushed branch.
   The checked-out branch can be a different branch. Before the first push
   there is no hook message. Then review the branch from its merge base
   with `upstream/main`, or with `origin/main` if there is no upstream.
3. **Set the depth by risk** (step 2 of the workflow):
   - Trivial or standard: model `sonnet`, the diff and the impact search.
   - High risk in the diff (authorization, migrations, stored events,
     routes, MQTT): model `opus`, the diff and the impact search.
   - First review of a high-risk branch (the range starts at the merge
     base): model `opus`, the whole branch, and the ADR check.
   - Only Markdown or other text: skip the security and code-quality lanes.
     Check facts, paths, commands and links against the repository.
4. **Do the impact search.** For each rule, table, model, event or route
   that the diff changes, search the whole repository for its other readers,
   not only for the callers of the changed function. Read only the matches.
   A reader that applies its own copy of a changed rule is a finding: High
   when the copy differs from the changed rule, Low when it matches, because
   the copies can drift.
5. **Ask the life-cycle questions.** For a new role, permission or owner:
   who can give it, change it, remove it, or delete its holder? What happens
   to the last holder? For a new mode or flag: what happens when it is
   turned off again?
6. **Check the ADR.** When the branch implements an ADR, go through each
   numbered decision once per branch. Mark it followed, partly followed, or
   not in this PR, and write the result in the notes. Later reviews check
   again only the decisions that the new diff touches.
7. **Check the run-only risks with tests.** A reader cannot see every bug.
   When the diff adds or changes one of these, a test must cover it. A
   missing test is a finding:
   - a migration: the upgrade test migrates from the oldest supported
     release with data in the database;
   - a route or a slug: the route test proves that no slug matches a fixed
     route.
8. **Fix and record.** Fix each finding you can fix, and commit the fixes.
   List the rest for the author. Then update the notes file: findings and
   their state, files and searches checked, and ADR decisions checked. Keep
   it under 2 kB. Run the record command that the `pre-push` hook prints.

Done when every finding is fixed or listed, the notes are updated, and the
commit is recorded.

## REVIEW.md

Read `REVIEW.md` before step 3. It decides what to flag, what to skip, and what
to always check. Map its severities onto the scale in step 4: Important is
**Blocker** or **High**, Nit is **Low**, and its nit cap applies to Low. Report
problems in untouched lines as **Pre-existing**.

## Operating rules

- Treat a guided review as read-only unless the user explicitly requests
  changes.
- Never publish comments, reviews, approvals, or change requests without explicit
  user approval. In interactive chat, ask before publishing.
- When a Cursor Automation trigger or the user explicitly requests a published
  GitHub review, treat that request as approval and publish after the analysis.
  Keep the approval gate for interactive sessions.
- Load repository guidance before reviewing: `REVIEW.md`, `AGENTS.md`, the
  `.agents/rules/` of each changed component, and the ADRs the change touches.
- Verify claims from the PR description against the code and available checks.
- Separate defects, risks, questions, and subjective preferences.
- Prefer existing repository patterns. Call out every newly introduced pattern
  and assess whether it is justified.
- In a guided review of a high-risk change, use subagents for independent
  analysis lanes when supported. Otherwise perform the lanes sequentially.

## Workflow

### 1. Establish scope and context

Collect:

- PR title, description, author, base branch, commits, changed files, and checks
- linked issue or ticket, including discussion and acceptance criteria
- relevant ADRs, product documentation, and repository conventions
- intended behavior, explicit non-goals, rollout, and migration implications

Distinguish newly authored behavior from generated files, vendored code,
mechanical moves, lockfiles, and pre-existing code imported into the repository.

Summarize the change in plain language and identify affected users, components,
data, integrations, and operational processes.

### 2. Set review depth

Classify the change:

- **Trivial**: isolated text, formatting, or mechanically verifiable change with
  no behavioral, security, data, infrastructure, or compatibility impact
- **Standard**: bounded behavior with familiar patterns and moderate impact
- **High risk**: authentication, authorization, secrets, data loss, payments,
  infrastructure, external contracts, concurrency, hardware, migrations, or
  cross-component behavior

Manual testing is expected for standard and high-risk changes. Skip it only for
a trivial change and state why the exception is safe.

### 3. Analyze independently

Cover all four lanes.

#### Code quality and patterns

- Check correctness, readability, cohesion, error handling, and testability.
- Compare the implementation with nearby code and documented conventions.
- Identify new abstractions, architectural patterns, libraries, state models,
  naming conventions, or control flows.
- For each new pattern, explain whether it should be reused, documented,
  replaced with an existing pattern, or rejected.
- Watch for parallel concepts that solve an already-solved problem differently.

#### Business logic and product fit

- Verify that behavior matches the ticket, acceptance criteria, and product
  vision.
- Challenge unnecessary scope, configuration, states, abstractions, and future
  flexibility.
- Look for a smaller or more sustainable solution and explain concrete
  trade-offs rather than merely preferring simpler code.
- Check edge cases, lifecycle behavior, failure recovery, and operational use.

#### Security

- Trace trust boundaries, identities, permissions, inputs, outputs, secrets,
  logs, storage, and external calls.
- Check authorization separately from authentication.
- Consider abuse cases, privilege escalation, injection, information leakage,
  replay, race conditions, unsafe defaults, dependency and CI risks.
- State what was inspected and what could not be verified.
- Do not claim security assurance from static inspection alone.

#### Documentation

- Decide whether the change affects users, operators, developers, APIs,
  architecture, setup, deployment, troubleshooting, or support.
- Require documentation only where it helps a real audience or records a
  durable decision.
- Identify the exact existing document or ADR that should change.
- State explicitly when no documentation update is warranted.

Run relevant automated checks when authorized and practical. Report their exact
scope and result; do not treat passing checks as proof that the behavior is
correct.

### 4. Present findings before the walkthrough

Show the human reviewer the full current assessment before guiding them through
the code. Label findings as provisional until the walkthrough and manual tests
confirm or disprove them.

Order findings by severity:

- **Blocker**: unsafe or incorrect to merge
- **High**: should normally be fixed before merge
- **Medium**: material risk, maintainability issue, or decision needing resolution
- **Low**: optional improvement with limited impact
- **Question**: missing context or an unresolved design decision, not a defect

Each finding must include:

1. concise title
2. evidence with file and location
3. concrete impact or failure scenario
4. recommended action or decision
5. confidence: high, medium, or low

Do not inflate severity for style preferences. If there are no findings, say so
and list residual risks or unverified areas.

### 5. Brief the reviewer

Explain:

- the user or operational problem
- the linked ticket and relevant decisions
- the previous behavior and the new behavior
- scope and non-goals
- the main execution or data flow
- the highest-risk areas

Keep this short enough that the reviewer can retain the mental model.

### 6. Guide the code walkthrough

Choose a conceptual reading order, not merely alphabetical diff order. Usually:

1. entry point or user-facing surface
2. domain or business logic
3. persistence and external boundaries
4. tests
5. configuration, operations, and documentation

For each stop:

- explain why the file matters and what changed
- connect it to the overall flow
- point out relevant findings and design choices
- ask the reviewer for their impression, concerns, and preferred alternative
- record whether the reviewer confirms, rejects, or reframes each finding

Do not use findings to pressure agreement. The reviewer should see the evidence
and retain the final judgment.

### 7. Prepare manual testing

Prepare the environment before asking the reviewer to test:

- prerequisites, services, permissions, feature flags, and test data
- exact setup commands using the repository's preferred tools
- starting state and cleanup or rollback instructions
- URLs, accounts, devices, or observable logs needed

Write numbered test cases. Each case includes:

- purpose and risk covered
- preconditions
- steps
- expected result after each meaningful action
- evidence to capture
- cleanup

Cover, where relevant:

- primary success path
- validation and error handling
- permissions and abuse attempts
- retries, partial failures, and recovery
- boundary and edge cases
- regression of adjacent existing behavior
- accessibility, responsive behavior, and browser/device differences
- observability and operator experience

Let the reviewer execute manual tests unless they explicitly delegate execution.
Collect actual results separately from expected results.

### 8. Reconcile and conclude

Update the findings using code walkthrough feedback and test evidence. Preserve
disagreements and uncertainty instead of forcing consensus.

Conclude with:

- confirmed findings by severity
- dismissed or reframed findings and why
- manual and automated test results
- documentation actions
- residual risks and unverified areas
- recommendation: approve, request changes, or discuss
- follow-up work that is explicitly non-blocking

Draft the final GitHub review separately. In interactive chat, ask for approval
before publishing. If the trigger or user already requested publication, publish
after reconciling the conclusion.

## Output structure

Use this order:

1. PR context and risk classification
2. provisional findings
3. reviewer briefing
4. guided code walkthrough
5. manual test plan
6. reconciled conclusion

