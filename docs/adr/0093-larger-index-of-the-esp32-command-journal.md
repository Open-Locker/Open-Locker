# ADR-0093: Larger index of the ESP32 command journal

## Status

Proposed

## Date

2026-12-22

## Context

The command journal keeps an index in RAM
([ADR-0081](0081-esp32-command-journal-retention.md)). The index holds 288
transactions: 32 open ones and the newest 256 delivered ones.

- A compaction keeps 256, so the index is full again after 32 commands. The
  flash region is then only about half full.
- A full index forces the compaction into the next claim. The unlock behind the
  claim waits for it. On an ESP32-S3 one such claim took 1.08 s instead of 1 ms.
- The spare region needs 33 idle ticks after a compaction. A claim that finds
  the index full before that is refused.

## Decision

1. The index holds 512 transactions and 736 message IDs.
2. What a compaction keeps does not change: all open transactions and at most
   256 delivered ones, in half a region.
3. The flash partition and the record format do not change.

## Rationale

With UUIDs a command takes 217 bytes, so a region is 75 % full after about 450
commands. The index is now larger than that. The background work compacts on an
idle tick, before a claim has to.

The real journal code ran 5000 commands on a simulated flash, with 3 idle ticks
after each command:

| Transactions | RAM | Compactions | In a claim | Erased sectors | Refused in 600 commands without an idle tick |
| --- | --- | --- | --- | --- | --- |
| 288 | 15,248 bytes | 148 | 148 | 4729 | 280 |
| 384 | 19,088 bytes | 37 | 37 | 1177 | 88 |
| 448 | 21,648 bytes | 24 | 24 | 768 | 0 |
| 512 | 24,208 bytes | 24 | 0 | 768 | 0 |

## Alternatives Considered

### Alternative A: Compact on an idle tick when the index is almost full

- Pros: needs no additional RAM.
- Cons: a compaction still leaves room for only 32 new commands, so a longer
  burst can still be refused. The 5000 commands need 279 compactions, not 24.
- Why not chosen: it does not help in a burst. The larger index costs 8960 bytes,
  which HW-C9 must confirm.

### Alternative B: A larger journal partition

- Pros: remembers more commands.
- Cons: a longer start, and a new flash layout.
- Why not chosen: the index was the limit, not the flash.

### Alternative C: Put the index in PSRAM

- Pros: no internal RAM.
- Cons: an unlock would depend on PSRAM, which
  [ADR-0091](0091-esp32-s3-as-the-only-firmware-target.md) rules out.
- Why not chosen: internal RAM is sufficient.

## Consequences

### Positive

- An unlock does not wait for a compaction at the pace of a real locker.
- One sixth of the flash erases for the same number of commands.

### Negative

- 8960 bytes more internal RAM.

### Risks

- A firmware with the old index reads more than 288 transactions as a corrupt
  journal and refuses all commands. A unit must not go back to such a firmware
  without erasing the journal.
- The erase also forgets which commands were executed, so a late duplicate would
  open a door again. Before the erase, make sure that no command waits in the
  backend queue or at the broker.
- Internal RAM with Wi-Fi and TLS is not measured with this index.

## Rollout / Migration

No unit is deployed. Over-the-air updates ([#59](https://github.com/Open-Locker/Open-Locker/issues/59))
must start with this index or a larger one.

## Confirmation

- `test_a_claim_does_not_wait_for_a_compaction` in `test_journal_retention`.
- HW-B6: 600 commands on a real flash.
- HW-C9: lowest free internal RAM with a broker connection.

## Supersedes / Superseded By

- Supersedes: ADR-0081 in part (the size of the index: 288 transactions and 512
  message IDs)
- Superseded by: none

## References

- Related issues: #455, #134
