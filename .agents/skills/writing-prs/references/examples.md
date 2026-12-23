# PR examples

Three finished bodies, shortened. Match their plain words and their density.

## Behavior change: who sees what

Title: `feat(api): show organization admins all their compartments`

````markdown
Closes #494

## Problem

Two organizations can share one Open-Locker installation, for example a library
and a sports club. The sports club admin opens the app and sees only the lockers
that someone granted to them. The other lockers of their own club are missing.

## What changes

| Person | Before | After |
|---|---|---|
| Sports club admin, club lockers | Granted lockers | **All lockers** |
| Same person, as a library member | Granted lockers | Granted lockers |
| Normal member | Granted lockers | Granted lockers |

The admin can also open these lockers from the app.

## How we know it works

- **Before:** 2 of the 5 tests in `OrganizationAdminAppAccessTest` fail. The
  admin of the sports club gets an empty list.
- **After:** all 5 pass, and so does the full backend suite (1195 tests).

## Risk

**Easy to undo.** No stored data changes. A mistake could show a person lockers
of another organization. Tests check this.

## Still open

For lockers without a grant, the app shows a door change only after it loads the
list again. #493 fixes this.

<details>
<summary>Details for the code reviewer</summary>

**Decision record:** None. This change implements ADR-0067 decision 14.

**Evidence:** Pint and PHPStan pass.
`.github/scripts/check-openapi-mobile-drift.sh` reports that the generated client
is in sync. One test proves that more banks and compartments cause no more queries.

**AI assistance:** Claude Code wrote the code, the tests and this description.

</details>
````

## Hard to undo, with many changes

Title: `feat(firmware)!: run only on the ESP32-S3, with tracing`

````markdown
Refs #455

## Problem

The firmware is the program on the small controller that opens the locks. When a
door opens slowly or fails, we can follow the command only as far as the message
server. The trace does not show what the controller did.

## What changes

| Topic | Before | After |
|---|---|---|
| Controller chip | Classic ESP32 | **Only ESP32-S3** |
| Trace of an open command | Ends at the message server | Continues in the controller |
| Defective extra memory | Restarts without end | Starts and opens doors |
| Remembered commands | 288 | 512 |

## How we know it works

- **Before:** with a forced PSRAM failure, the board restarts 23 times in 12 s.
- **After:** with the same failure, the board starts once and runs. On an
  ESP32-S3 board with a simulated lock panel, 11 of 11 checks pass.

**Not tested:** a real lock panel, and Wi-Fi, MQTT and TLS on the ESP32-S3.

## Risk

**Hard to undo** after a controller has this firmware: older firmware cannot read
the larger list of commands. No controller is deployed today.

## Before you merge

Merge #507 first. It holds the decisions for this change.

<details>
<summary>Details for the code reviewer</summary>

**Decision record:** Full ADR: #507 (ADR-0091 to ADR-0094).

**Evidence:**

- `verify.py --skip-target`: 30 of 30 host suites and 83 tool tests pass.
- ESP-IDF host tests: 29 of 29 pass.
- Journal index: with 288 commands, one claim took 1.08 s instead of 1 ms. In a
  simulation of 5000 commands, no claim waits for a compaction now.

**AI assistance:** Claude Code wrote the code, the tests and the docs, with
decisions from the author.

</details>
````

## Small change

Title: `docs(agents): add REVIEW.md for pull request reviews`

````markdown
Refs #89

## Problem

AI reviewers do not know what matters most in Open-Locker, so they rank serious
and trivial findings by their own defaults.

## What changes

A new file, `REVIEW.md`, tells reviewers what is important and limits small
remarks to five.

## How we know it works

Each rule was checked against the CI workflows and the ADRs it names.

## Risk

**Easy to undo.** It affects only review comments.

<details>
<summary>Details for the code reviewer</summary>

**Decision record:** None. Review guidance only, no architecture change.

**AI assistance:** <the tool and the parts it wrote, or none>

</details>
````
