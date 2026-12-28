# ADR-0067: Optional multi-organization support with shared-schema ownership

## Status

Accepted

- 2026-12-05: PHPUnit and backend CI now run on PostgreSQL 17.
- 2026-12-22: Decision 3 no longer links direct grants and group memberships
  to the organization membership. Decision 7 maps old grant events to the
  organization of their group or compartment (#489).
- 2026-12-22: Decision 10 names four installation-scoped permissions.
  Decision 20 states when an organization admin may change an account or
  grant access, and that an existing account gets a notice instead of a reset
  link (#490).
- 2026-12-23: Decision 20 lets an organization admin revoke or remove any
  other user in the own organization. The admin does not act on the own
  account in the panel. An installation manager does not revoke or remove
  an admin (#490).
- 2026-12-23: Decision 12 names the recipients of alerts and broadcasts. A
  content note leaves the installation-wide broadcast (#493).
- 2026-12-23: Decision 9 states how the role of a member changes. Decision 13
  states what a role change does while multi-organization mode is off. The
  rollout section states how the upgrade stores the roles and deprecates the
  old `admin` value (#485).
- 2026-12-24: Decision 13 no longer protects the last admin of an
  organization. Decision 4 states what a removal records. Decision 9 states
  who changes the organization role. Decision 20 states who may delete an
  account or remove a member, and who sees an account without an organization
  (#486, #487).
- 2026-12-24: `is_admin` is removed from the user API, as decision 15 states.
  One difference from decision 14 stays for now: a `platform_admin` still sees
  and opens every compartment in the app. This keeps the change small (#495).
- 2026-12-25: The manager role belongs to one organization (#491). Where the
  decisions below name an "installation manager", this note applies:
  - A manager has rights only in the organizations where they hold the role:
    users, groups, access and the right to open compartments. The app list
    still shows a manager only the compartments with their own access.
  - A manager does not hold `system.configure` or `audit.access.view`. Only
    platform admins edit the terms and the privacy policy and see the audit
    log. These limits also apply while multi-organization mode is off.
  - A manager or admin of the organization sees the history of each of its
    compartments: openings and access changes.
  - Only a `platform_admin` gives or takes the manager role (decision 9).
  - A manager changes an account only with a manager or admin role in every
    organization of that user, and never the account of an admin
    (decision 20).
  - The name and the email of a manager have one more rule, because the email
    gives access to the account. In each organization where the person is a
    manager, the actor must be an admin. A `platform_admin` changes all of
    them. Managers change their own name and email on the profile page. The
    user form also allows it, but only with a manager or admin role in every
    organization of the manager. The password reset and the verification
    email follow only the rule above.
  - While the mode is on, only a `platform_admin` deletes accounts. A manager
    may remove members of the own organization, but no admin, no other
    manager and not themselves.
  - While the mode is off, the panel offers no removal. A manager and an
    organization admin then delete accounts, but never the account of an
    admin (decision 20).
  - An organization admin may do everything that a manager may do to other
    people, groups and compartments (ADR-0022). Only the own account differs:
    an organization admin does not act on it in the panel (decision 20).
  - Help requests, deviation alerts and content-note broadcasts go to the
    admins and the managers of the owning organization, and to each
    `platform_admin` who is a member of it (decision 12). "Remove
    manager role", "Remove from organization", "Delete" and "Change role"
    warn when nobody is left who gets the alerts. The change stays allowed.
  - While the mode is off, "Change role" also offers the manager role. It
    stores `manager` instead of `member` in the default organization
    (decision 13).
  - `platform_admin` is the only installation role. An organization admin
    treats a manager of the own organization like any other member. A manager
    does not: see the rules for the name, the email and the removal above.

## Date

2026-10-14

## Context

Open-Locker assumes one operator per installation. #238 asks for several
organizations on one installation, each managing its own locker banks, users,
groups, and access, without seeing each other's data.

PR #309 implements this in one change (138 files, ~7,000 lines) and reserves
ADR-0065. It is too large to review with confidence and is used only as a
checklist of cases. This ADR records the decisions for an incremental rollout;
#238 tracks the delivery slices.

Constraints from the current code:

- Groups, accesses, open requests, roles, and terms are event-sourced read
  models. Projectors are synchronous and run inside admin-panel requests.
- Locker banks and compartments are plain rows that projectors only update.
- `Gate::before` treats `admin` as a global super-role (ADR-0022), and about
  40 permission checks pass no resource.
- Tests run on SQLite; development and production run PostgreSQL.
- Self-hosted single-operator installations must keep working without any
  extra steps.

## Decision

### Ownership model

1. **Shared schema.** One database; owned rows carry an explicit
   `organization_id`.
2. **One code path.** Every installation has a default organization that owns
   all existing data. Single- and multi-organization mode use the same
   ownership and authorization code.
3. **Composite foreign keys** enforce same-organization relations:
   compartment to locker bank, group grants to group and compartment, direct
   grants to compartment, and group memberships to group. A test proves the
   constraint fires on SQLite; a PostgreSQL CI job is the fallback if SQLite
   cannot express it.
   No foreign key links direct grants and group memberships to the
   organization membership `(user_id, organization_id)`. Revoked rows stay,
   so such a key stops the removal of a member (decision 4). Old grant
   events also come before the membership events, so a replay fails on it
   (decision 8). Three checks replace it:
   - At write time, the services refuse a grant or a group membership for a
     user who is not a member.
   - At read time, `CompartmentAccessService` ignores a grant of a user who
     is not a member of the organization of the compartment. It is the only
     class that applies this rule.
   - An architecture test (`GrantReadBoundaryTest`) fails when code outside
     the allowed classes reads the grant tables, their models or their
     relations. The allowed classes are `CompartmentAccessService`,
     `GroupAccessService`, the projectors, the aggregates, the models and
     the admin views that only list or count grants or warn about them.
4. **Membership is required.** Users get compartments only from organizations
   they belong to. Removing a member revokes their grants and group
   memberships in that organization through events. The revokes and the
   removal are one transaction. The account, the other organizations and the
   access of other people stay the same. A user who joins again starts
   without the old access. A grant locks the row of the user, and so does a
   removal. Thus a grant at the moment of a removal is revoked or refused.
5. **Locker banks are owned from provisioning.** `LockerProvisioningTokenIssued`
   carries the organization; it is fixed afterwards. Moving banks between
   organizations is out of scope, and a reset keeps the organization.

### Event sourcing

6. **Memberships are event-sourced** through an organization membership
   aggregate. The migration backfills existing users through the aggregate.
7. **Events carry the organization.** Each slice that adds `organization_id`
   to a projected table adds an optional `organizationId` to the matching
   events. Projectors map a missing value to the organization of the parent
   record: a group membership or group grant takes the organization of its
   group, and a direct grant the organization of its compartment. A record
   without a parent, such as a group, takes the default organization.
   A projector skips an event that a composite foreign key refuses: a group
   grant across organizations, or an `organizationId` that differs from the
   one of the group or compartment.
8. **Projectors never read ambient state**: no organization context, no
   Filament tenant, no model global scopes. A replay must produce the same
   read models as the live run.

### Authorization

9. **Roles are stored per organization.** A global `platform_admin` role holds
   installation-scoped rights. "Installation admin" in this ADR means a user
   with this role. Only a `platform_admin` grants or revokes it.
   `UserOrganizationRoleChanged` changes the role of an existing member and
   keeps the join date. Only a `platform_admin` gives or takes the `admin`
   role of an organization.
10. **Every permission declares a scope.** Four permissions are
    installation-scoped; all other permissions are organization-scoped:
    - `system.configure`: legal and system-wide configuration.
    - `audit.view` and `audit.access.view`: the audit log is not split by
      organization (decision 18).
    - `roles.manage`: it grants the installation roles, which are valid in
      every organization.

    `Gate::before` short-circuits only for `platform_admin`. An organization
    `admin` holds every organization-scoped permission in their own
    organization.
11. **Organization resolution** for a check: the organization of the resource
    when one is passed, otherwise `OrganizationContext`, otherwise deny.
    `OrganizationContext` is set only by the admin panel and CLI commands;
    API requests never have one.
12. **All role reads go through one service** (`OrganizationRoles`). This
    covers recipient lists for help requests, deviation alerts, and status
    broadcasts. An architecture test fails on direct `UserRole` queries
    elsewhere.

    Help requests, deviation alerts and content-note broadcasts hold personal
    data or free text. Of the role holders, only the admins of the owning
    organization and the installation roles that are members of it receive
    them. Door-state and connection broadcasts also go to all installation
    roles that hold `compartment.open`, because these roles can open
    compartments in every organization. Users with access still receive the
    broadcasts, and no alerts. If nobody qualifies for an alert, the backend
    logs a warning and sends nothing.

    An installation admin who is not a member of the owning organization can
    still open a content note. This admin sees a changed note only after a
    reload.
13. **Last-admin protection** keeps at least one `platform_admin` per
    installation (global lock).

    An organization may have no `admin`. Platform admins and installation
    managers can still manage it, and some customers do not want
    organization admins. The panel warns before a role change, a removal or
    a deletion takes the last `admin` of an organization. The warning names
    only organizations that the actor may see. It also says who still
    receives alerts (decision 12).

    While multi-organization mode is off, a change of the installation role
    also changes the role in the default organization, in one transaction. A
    `platform_admin` becomes its `admin`, and every other user a `member`.
    Thus a demotion removes all admin rights, as before organizations. While
    the mode is on, the organization roles stay.

### Mobile API

14. **The mobile API stays organization-agnostic**: no organization header, no
    switcher. A user sees the compartments assigned to them, directly or
    through a group, in all organizations they belong to. An organization
    admin also sees all compartments of their organizations. `platform_admin`
    has no mobile shortcut.
15. **`is_admin` is removed from `UserResource`.** No mobile code reads it.
    This is the only API contract change and requires one client
    regeneration.

### Admin panel

16. **Filament native tenancy** provides the switcher, tenant URLs, and
    `Filament::getTenant()`. It is always enabled, so there is one URL scheme.
    Automatic scoping is disabled (`scopeToTenant(false)`) because its global
    scope and `creating` observer would also apply to synchronous projectors.
17. **Explicit scoping.** Each resource scopes `getEloquentQuery()` and its
    relation pickers to the tenant. Middleware copies the tenant into
    `OrganizationContext`. A coverage test fails for unscoped resources of
    organization-owned models; another organization's record returns 404.
18. **The audit log** is visible to `platform_admin` only.

### User creation

19. **New users join the organization from `OrganizationContext`**;
    `CreateFirstAdmin` uses the default organization. Without a context,
    creation fails.
20. **Creating an existing email** adds that user to the organization. The
    existing profile is never changed, and the admin sees the same success
    notification. The existing account gets a notice that names the
    organization, with no password reset link. A new account gets the reset
    link to set its password.

    An account change is a change to the profile, the email, the password
    reset or the verification email. An organization admin may change the
    account of a user only when the admin administers every organization of
    that user. A changed email loses its verification.

    "Delete" and "remove from organization" are two actions:
    - **Delete** removes the account in all organizations. Only a
      `platform_admin` may do it. While multi-organization mode is off, the
      admins and managers of the only organization may also do it, but they
      do not delete an admin.
    - **Remove from organization** ends one membership (decision 4) and keeps
      the account. The panel offers it only while multi-organization mode is
      on. A platform admin may remove every member. An organization admin may
      remove members of the own organization, also a user with an installation
      role. The organization admin does not remove another admin of the same
      organization. The note of 2026-12-25 states what a manager may remove.

    A user who loses the last membership keeps the account, without any
    access. Only platform admins see these accounts, in a separate tab of the
    user list. An admin adds such a user again with the same email.

    An organization admin does not act on the own account in the panel. This
    includes account changes, grants, revokes, group memberships and the
    removal from the organization. The admin changes the own profile through
    the self-service profile instead.

    An organization admin never changes the account of another admin. The
    same applies to a user who holds an installation role (manager or admin).
    The organization admin also never grants such a user compartment access
    or group membership. The rule applies when a user joins a group. A group
    grant does not check the existing members.

    In the own organization, an organization admin may revoke the grant of
    any other user, also of an installation admin. The admin may also remove
    any other user from a group.
    A revoke or a removal reduces access in one organization and does not
    change the account. Thus the ADR-0022 rule for installation admin
    accounts does not apply to it. An installation manager does not revoke
    the grant of an installation or organization admin. The manager also
    does not remove such an admin from a group (ADR-0022).

### Mode switch

21. **Multi-organization mode** (`organizations.multi_organization`, default
    `false`) controls organization management and the switcher. It is
    one-way: with more than one organization, turning it off is rejected at
    boot.

Terms stay installation-wide. MQTT topics, identities, and `locker-client`
are unchanged; inbound handlers derive the organization from the locker bank.

## Alternatives Considered

### Alternative A: database or schema per organization

- Pros: strongest isolation
- Cons: per-tenant migrations, connection routing, and event stores;
  cross-organization users impossible
- Why not chosen: too heavy for self-hosted installations; #238 needs users
  in several organizations

### Alternative B: one large change (PR #309)

- Pros: complete feature at once
- Cons: not reviewable with confidence
- Why not chosen: risk of undetected isolation gaps

### Alternative C: organization context in the mobile app

- Pros: explicit context for every request
- Cons: header, switcher, client changes; users must know organizations
- Why not chosen: ownership can always be derived from the resource

### Alternative D: Filament tenancy with automatic scoping

- Pros: less code per resource
- Cons: global scopes and creation observers apply to synchronous projectors,
  so live runs and replays diverge
- Why not chosen: event-sourcing integrity takes priority

### Alternative E: default-organization admins hold installation rights

- Pros: no new role
- Cons: makes the default organization a hidden super-tenant
- Why not chosen: breaks the single code path

### Alternative F: per-organization audit log

- Pros: organization admins see their own history
- Cons: needs an organization mapping for every audited event, including
  historical ones
- Why not chosen: no current need; deferred to a follow-up

### Alternative G: plain membership pivot table

- Pros: simpler slice
- Cons: not audited; roles could exist without membership
- Why not chosen: membership decides authorization and must be auditable

## Consequences

### Positive

- Single-organization installations keep their behavior; existing admins
  become `admin` of the default organization and `platform_admin`.
- The database rejects relationships between records of two organizations,
  not only services. It accepts a grant or a group membership of a user who
  is not a member; the services refuse one, and `CompartmentAccessService`
  ignores one. Read isolation still depends on scoped queries.
- Replays stay deterministic.
- Each slice can be reviewed and merged on its own.

### Negative

- Admin panel URLs change to include the tenant, also in single-organization
  mode.
- Every Filament resource needs explicit scoping.
- An admin creating an existing email can tell from the shown name that the
  account existed (low-severity enumeration).
- Organization admins have no audit log.
- Locker banks cannot move between organizations.

### Risks

- A role query or Filament resource that skips organization scoping leaks
  data. Mitigation: the `OrganizationRoles` architecture test and the
  resource coverage test.
- Code that reads grants outside `CompartmentAccessService` gives access to
  a user who is not a member. Mitigation: `GrantReadBoundaryTest`.
- SQLite may not enforce composite foreign keys added by table changes.
  Mitigation: constraint tests, with a PostgreSQL CI job as fallback.
- Old mobile app versions keep working because no app code reads `is_admin`.

## Rollout / Migration

Slices land on `main` one PR at a time, as tracked in #238. Until organization
management lands, users and admins see no behavior change, except for the
`is_admin` removal and the new admin panel URLs.

Migrations create the default organization, backfill memberships and roles
through aggregates, backfill `organization_id` on owned rows, and then add
non-null composite foreign keys. Historical events stay unchanged; projectors
map them as decision 7 says.

The #489 migration also changes stored data:

- For each active direct grant and group membership of a user who is not a
  member of its organization, it records a revoke event with a null
  `actorUserId`. The rows stay, revoked.
- For each group grant across organizations, it records a revoke event and
  then deletes the row.
- `actorUserId` is now nullable on `CompartmentAccessRevoked`,
  `GroupCompartmentAccessRevoked` and `UserRemovedFromGroup`. Code from
  before #489 cannot read these events after a rollback.

The #485 migration splits the global `admin` role. For each holder it records
two changes without an actor: a grant of `platform_admin`, and the `admin`
role of the default organization. `first-admin:create` gives the same two
roles.

The old `admin` value is deprecated:

- It gives no rights, has no name in the panel and cannot be selected.
- The stored row stays only for a rollback to the version before
  `platform_admin`. That version still finds its admins in it. A demotion
  removes the row together with `platform_admin`.
- New code does not grant it or give rights for it. `RoleReadBoundaryTest`
  enforces this.
- `first-admin:create` creates nothing while a holder of the old role waits
  for the upgrade. With `ADMIN_EMAIL` set, it prints a warning that names
  `platform-admins:upgrade`.
- A later release removes the rows, the value and the
  `platform-admins:upgrade` command together, when a rollback to a version
  before `platform_admin` is no longer supported.
- Old `admin` events stay readable without a time limit.

The older version does not see `platform_admin`. Before a rollback, the
operator checks who has an old `admin` row:
`SELECT user_id FROM user_roles WHERE role = 'admin'`.

- A trusted person has a row: empty `ADMIN_EMAIL`. This person is the admin of
  the older version.
- Nobody has a row, for example on an installation that is newer than the
  upgrade: set `ADMIN_EMAIL` to a trusted address that receives email and has no
  account yet. The older version creates its admin with this address at the
  start. The person sets a password with "forgot password". With the
  address of a platform admin, the start can fail, because the older version
  cannot read `UserOrganizationRoleChanged`. With an empty `ADMIN_EMAIL`,
  nobody can manage roles there.

After such a rollback, a user who became `platform_admin` after the upgrade
has no installation role. The older code does not know
`UserOrganizationRoleChanged`. A replay there skips the event, so the admin
becomes a `member` until a replay on the newer version. An action that adds
such an admin to the organization again fails there.

The older version knows only the old `admin` role. It gives that role to new
admins, and it revokes `platform_admin` when somebody saves the role of an
upgraded admin again. The next upgrade does not run the migration a second
time. Thus the operator runs `php artisan platform-admins:upgrade` after every
upgrade that follows a rollback. It records the same events as the migration
for each holder of the old role who is not a `platform_admin`, and changes
nothing else. A second run changes nothing. The command is deprecated together
with the old value.

A user whom the older version demoted stays `admin` of the default
organization. While multi-organization mode is off, "Change role" selects no
role for this user. The choice of "User" or "Manager" there removes the admin
role.

The #491 migration makes each holder of the global `manager` role a manager of
the default organization, without an actor. An admin of the default
organization stays an admin. The old `manager` value follows the rules of the
old `admin` value:

- It gives no rights. The stored row stays only for a rollback, and the older
  version finds its managers in it. There, they have rights in every
  organization again.
- A user who loses the manager role of the default organization also loses the
  row.
- A manager from after the upgrade has no row. After a rollback, a platform
  admin gives the role again.
- `platform-admins:upgrade` also repairs the managers that the older version
  made. With the mode on, a manager whom the older version demoted stays
  manager of the default organization. A person who still has the old row, but
  whom the older version removed from the default organization, becomes its
  manager again: in the older version, the row still gave them rights there. A
  platform admin removes that role.
- With the mode on, another organization can lose its last recipient of help
  requests and locker alerts: old managers who are only members there no
  longer get them. After the upgrade, a platform admin gives at least one
  person the manager or admin role there.
- A later release removes the value together with the old `admin` value.

`organizations:create` stays a command-line command. The panel has no screen
for it.

To enable multi-organization mode, a platform admin sets the flag and creates
organizations. The switch cannot be reverted once a second organization exists.

## Supersedes / Superseded By

- Supersedes: ADR-0022 in part (`admin` as a global super-role in
  `Gate::before`)
- Superseded by: none

## References

- #238 (multi-organization support), PR #309 (reference implementation)
- #323 (email-only user invitation, follow-up)
- ADR-0022 (role-based access control), ADR-0030 and ADR-0066 (audit log)
