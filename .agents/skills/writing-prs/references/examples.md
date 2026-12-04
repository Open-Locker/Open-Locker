# PR examples

Two finished bodies, shortened. Match their density, not their length.

## One-way door: a data migration

Title: `fix(backend): default locker banks to rs485_lock_board (#398)`

````markdown
Closes #398. Completes ADR-0089 rollout step 5 for the backend.

## Summary

The locker client (#312) and the ESP32 firmware accept only `rs485_lock_board`.
The backend now uses only that adapter type.

```diff
 locker_banks.adapter_type
-  default 'waveshare_modbus'
+  default 'rs485_lock_board'
+  migration: waveshare_modbus rows -> rs485_lock_board

 LockerService::applyConfig
-  if adapter is RS485: require slave_id 1-31
+  require slave_id 1-31
```

`adapter_type` is a plain column that the admin form writes. It has no domain
event or aggregate path, so the migration updates the rows directly.

## Evidence

- **Before:** a new locker bank gets `waveshare_modbus`, and a client built
  after #312 rejects its `apply_config`.
- **After:**
  ```text
  test_new_locker_banks_default_to_the_rs485_lock_board              PASS
  test_migration_moves_legacy_waveshare_banks_to_the_rs485_lock_board PASS
  ```
  Full backend suite OK. Pint and PHPStan level 8 pass.

## Decision record

- [x] None: follows ADR-0089, which already decided the change.

## Merge danger

**Door:** one-way. The migration rewrites stored rows, and `down()` does
nothing, because the new code cannot read `waveshare_modbus`.

**Blast radius:** deployed banks and the admin panel. Each migrated bank gets a
new `config_hash`, so operators must send the configuration again.
````

## Two-way door: tooling only

Title: `docs(review): add REVIEW.md for pull request reviews`

````markdown
Refs #89

## Summary

Adds a root `REVIEW.md` with review-only rules: what counts as Important in
Open-Locker, a cap of five nits, what CI already enforces, and what every PR
must have.

```diff
 AGENTS.md          # project rules, unchanged
+REVIEW.md          # review-only rules
```

## Evidence

- **Before:** reviews apply the project rules with default severities.
- **After:** the `reviewing-prs` skill and CodeRabbit read `REVIEW.md`. Each
  rule was checked against the CI workflows and the ADRs it names.

## Decision record

- [x] None: review guidance only, no architecture change.

## Merge danger

**Door:** two-way. Edit or delete the file to change review behavior.

**Blast radius:** review comments only. Code, CI and builds stay the same.
````
