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

The sports club admin sees all lockers of the club in the app and can open them.
The same person can also be a normal library member. In the library, they still
see only the lockers that someone granted to them. Nothing changes for normal
members.

## How it works

When the app opens, it asks the server for the list of lockers. Before, the server
looked only for grants: lockers that someone gave to this person or their groups.
Now it first checks which organizations the person is admin of. It adds all lockers
of these organizations to the list. The server already let the admin open these
lockers, so only the list changes.

## How we know it works

- **Before:** 2 of the 5 tests in `OrganizationAdminAppAccessTest` fail. The
  admin of the sports club gets an empty list.
- **After:** all 5 pass, and so does the full backend suite (1195 tests).

**Not tested:** the app on a phone. We only read its code, which needs no change.

## Risk

**Easy to undo.** No stored data changes. A mistake could show a person lockers
of another organization. Tests check this.

## Before you merge

Merge #511 first. It sends live updates to organization admins. Without it, the
admin sees a door change on these other lockers only after the app loads the list
again.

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

The trace of an open command now continues in the controller, so we can see where
the time goes. The firmware runs only on the newer ESP32-S3 chip, not on the
classic ESP32. A controller with defective extra memory now starts and opens
doors, but sends no traces. Before, it restarted without end.

## How it works

The server sends an open command with a trace number. The controller reads the
number, opens the lock, and notes how long each step took. A background task sends
these notes to the trace server, if the installer entered one. There they join the
notes of our server under the same number. Opening a door never waits for this.

The controller also remembers the last commands, so that it never opens a door
twice for one command. This list now has room for 512 commands instead of 288, so
an open does not wait while the controller cleans the list.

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

Title: `fix(mobile-app): accept openapi 3.1.2 in the client codegen`

````markdown
Refs #467

## Problem

A tool writes part of the mobile app code from the description of our API. A
dependency update (#467) writes that description in a newer format, and the tool
stops.

## What changes

The tool can read the new format. The app itself does not change.

## How we know it works

- **Before:** the check `Scramble OpenAPI vs generatedApi.ts` fails on #467 with
  `Unsupported OpenAPI version: 3.1.2`.
- **After:** the same check passes, and `generatedApi.ts` does not change.

## Risk

**Easy to undo.** It affects only the tool. The app does not ship it.

<details>
<summary>Details for the code reviewer</summary>

**Decision record:** None. A dependency fix in the existing override list: a pnpm
override selects `@apidevtools/swagger-parser` 13.1.0.

**Evidence:** typecheck, lint, format and `pnpm run test:ci` pass.

**AI assistance:** Claude Code wrote the change, the test and this description.

</details>
````
