---
alwaysApply: true
---
# Open-Locker Domain Guidelines

The current product grants users direct or group-based access to locker
compartments and coordinates asynchronous compartment opening.

## Core domain

- `LockerBank` represents a provisioned locker installation and its connection,
  heartbeat, and applied-configuration state.
- `Compartment` belongs to a locker bank and maps a compartment number to a
  unique `slave_id` and `address` pair within that bank.
- `CompartmentAccess` and projected `UserGroupCompartmentAccess` determine
  whether a user may open a compartment.
- `CompartmentOpenRequest` tracks asynchronous opening authorization, command,
  acknowledgement, detection, and failure state.
- `Group`, `UserRole`, and terms records are also event-sourced domain state.

## Event-sourced changes

- Use aggregates to record domain events when an aggregate/event path exists.
- Let projectors update read models and reactors perform side effects.
- Do not directly mutate projected state to bypass those flows.
- Give every new class in `app/StorableEvents` either
  `#[Audited(AuditCategory::..., 'Label')]` (shown in the admin audit log; add
  the label to `lang/de.json`) or `#[NotAudited('reason')]`.
  `AuditEventClassificationTest` enforces it.
- Keep message IDs and transaction IDs distinct as defined by the accepted
  MQTT ADRs.

## Component boundaries

- Controllers validate, authorize, invoke services, and return resources.
- Services and aggregates own domain workflows.
- The backend publishes typed MQTT commands and handles MQTT responses.
- Only `locker-client` and `locker-firmware` talk to the RS485 lock boards (ADR-0089).

## Authorization and tests

- Use `Permission` values with gates/policies for capabilities.
- Reserve role checks such as `isPlatformAdmin()` for role-identity rules, including
  last-admin protection.
- Decide access only through `CompartmentAccessService`
  (`hasActiveAccess`, `accessibleLockerBanksFor`, `userIdsWithActiveAccess`).
  A stored grant gives access only when the user is a member of the
  organization of the compartment. The database does not enforce this; only
  this service checks it. Outside `CompartmentAccessService`,
  `GroupAccessService`, the projectors, the aggregates, the models and the
  admin views that only list or count grants or warn about them, do not read
  the grant tables (`compartment_accesses`, `group_compartment_accesses`,
  `user_group_compartment_accesses`, `group_user`), their models or their
  relations. `GrantReadBoundaryTest` enforces this and lists the allowed
  classes.
- Save each change that needs a right through `AuthorizedChange::run()`. Give
  it the actor, the users whose roles the rule reads, the rule and the change.
  It locks these users, reads their roles again and checks the rule before the
  change. A check in the page or the controller alone can use an old role. Send
  mail and call other systems only after it returns.
  `AuthorizedChangeBoundaryTest` checks the four services that use it.
- Cover access grants, expiry/revocation, opening authorization, asynchronous
  command outcomes, and projector/reactor effects with feature tests.
- Mock MQTT-facing boundaries; backend tests must not require hardware.
