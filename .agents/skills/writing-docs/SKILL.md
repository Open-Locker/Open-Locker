---
name: writing-docs
description: Writes and reviews Open-Locker's human-facing documentation so readers finish their task quickly. Use whenever creating, editing, restructuring or reviewing website docs, READMEs, install or operations guides, tutorials, how-tos, reference or concept pages, or when a change alters behaviour that docs describe. For ADRs, use writing-adrs instead.
metadata:
  version: "0.1.0"
---

# Writing Docs

People open documentation to finish a task. Three things decide whether a page
works, in this order: it is **correct**, the reader **lands on their task fast**,
and it is **easy to act on**. Work through the steps in order, because polish on
a wrong page has no value.

The reasons and their sources are in
[references/evidence.md](references/evidence.md). Read it when a rule is
challenged or does not seem to fit.

## 1. Name the reader and the task

Pick one reader and write down the one task or question the page serves.

| Reader | Typical tasks |
| --- | --- |
| Evaluator | Is it mature? What does it take to run? |
| End user | Sign in, open a compartment, door did not open, ask for help |
| Locker manager | Add a bank, map compartments, give access, react to an offline bank |
| Self-hoster | Deploy, create the first admin, connect a controller, update, back up, troubleshoot |
| Builder | Parts, wiring, assembly |
| Contributor | See the system work, set up one component, change a contract |

Done when you can say "a [reader] reads this to [task]" in one sentence. If it
takes two readers or two tasks, plan two pages and link them. A task and its undo,
such as granting and revoking, can share a page.

## 2. Pick one page type

| The reader wants to | Type | Shape |
| --- | --- | --- |
| Learn by doing | Tutorial | One guided path to a first success, nothing optional |
| Reach a goal | How-to | Steps, a check, failures by symptom |
| Look something up | Reference | Tables, complete and neutral, same order as the thing described |
| Understand why or how | Explanation | One real scenario, states, trade-offs, limits |

Use these types to shape each page. Organize navigation by reader and task, so a
self-hoster finds "Update the client" under self-hosting and never has to decide
what kind of document it is.

Copy the matching template from
[references/page-templates.md](references/page-templates.md).

## 3. Verify every fact against its source

Existing docs in this repo have drifted from the code, so treat them as leads.
Read the source that owns each fact you state:

| Fact | Source that owns it |
| --- | --- |
| HTTP API | `locker-backend/routes/`, controllers, the live spec at `/docs/api.json` |
| Admin panel labels and flows | `locker-backend/app/Filament/`, `locker-backend/lang/de.json`, Filament's own `lang` files for default buttons |
| Permissions and business rules | `locker-backend/app/Enums/`, `locker-backend/app/Services/`, feature tests |
| MQTT topics and payloads | `docs/asyncapi/` |
| Decisions and their reasons | `docs/adr/` (check the status and any supersession) |
| Configuration | `.env.example` files, `locker-client/locker-config.yml.example`, Compose files |
| Versions | `composer.json`, `package.json`, Dockerfiles, CI workflows |
| App behaviour | `mobile-app/src/` |

Run every command and procedure you can. For admin panel flows, click through a
local panel with seeded test users if one is running. Otherwise exercise the flow
through feature tests, and report it as tested, not clicked.

Done when each claim on the page traces to a source you read or a command you ran,
and you have a list of whatever you could not run. Report that list to the user,
along with any conflicting statements or bugs you find along the way. Fix a wrong
statement if it is in scope, and otherwise flag it.

## 4. Put it in the right place

- **Reader docs** go on the website as a page pair with the same filename:
  English in `website/src/content/docs/dokumentation/`, German in
  `website/src/content/docs/de/dokumentation/`. Use a lowercase kebab-case
  filename. Each page needs `title` and `description` frontmatter, plus
  `sidebar.order` to place it among its neighbours, and a link from `index.md`
  in the same language. Write both languages, or tell the user which one is
  missing.
- **German pages** link to `/de/dokumentation/...`, because `/dokumentation/...`
  is the English page. Use the labels the panel shows from `lang/de.json`, and
  match the form of address and gender style of the neighbouring pages.
- **Contracts, ADRs and engineering notes** go in `docs/`.
- **Component READMEs** orient a reader and link onward.
- **Canonical sources** stay canonical: link to OpenAPI, AsyncAPI and ADRs.

Before adding a page, search for an existing one that covers the fact and extend
or link it, because every copy is a future contradiction. The docs restructure is
tracked in issue #180 and PR #329. Before moving pages, check their state, and
follow the new layout if it has landed.

## 5. Write for a reader who skims

- **Answer first.** Open with the result or answer in one to three sentences.
- **Name the subject in every heading**, with the informative word first:
  "Connect a Raspberry Pi", not "Overview" or "Details".
- **Give one action per numbered step** in the imperative. State a condition
  before its instruction: "If the bank shows offline, restart the client."
- **Make examples complete.** Readers copy them, so they must run as written.
  Prefer real, safe values and explain each value the reader must change.
- **Show success.** Follow a step with what the reader should see, and end a
  how-to with one observable check.
- **List failures by exact symptom**: the error text or what the reader sees, then
  the cause, then the fix. Cover the failures this reader is likely to hit, and
  keep the page short enough to skim.
- **Keep warnings and critical concepts beside the step they affect**, since many
  readers jump straight to the step. Repeating a key warning is fine.
- **Use plain words and keep field terms.** Address the reader as "you" and use
  active voice. Define a technical term once and link to the definition; MQTT and
  Modbus are correct terms for self-hosters and contributors. Many readers are not
  native English speakers.
- **Use one term per concept.** Write Open-Locker, locker bank and compartment.
- **State limits and maturity plainly**: beta status, untested hardware, what the
  feature does not do today.
- **Write what is true now.** Plans, PR numbers and dated status belong in issues
  and release notes, so reader pages stay correct over time.
- **Publish only sections with content.** Add a section when you can fill it.

### Explaining the architecture

Start from the question most readers bring: what happens when a compartment
opens? Show one numbered path through the system (app, API, MQTT, locker-client
or locker-firmware, RS485 lock board, door), then the states and what each means. Use a context or container diagram
only where it adds something, and link ADRs for the reasoning instead of restating
them.

## 6. Check the page before finishing

Done when each line holds:

- [ ] The first lines give the answer or result for the named reader.
- [ ] Each command was run, or is on the list you report as not run.
- [ ] Each fact traces to its source, with nothing copied from another doc unchecked.
- [ ] Each relative link and anchor points at something that exists.
- [ ] Each paired language page exists, or the gap is reported.
- [ ] `pnpm build` passes in `website/` if you changed site pages, or you report
      that it could not run.
- [ ] A change touching an ADR trigger has its ADR.

When a code change alters behaviour, update the docs that describe it in the same
change: search the docs for the affected names, commands and settings.
