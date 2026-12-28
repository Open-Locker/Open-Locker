# Open-Locker System Architecture

## System boundaries

Open-Locker separates internet-facing application concerns from on-site
hardware access:

```mermaid
flowchart LR
    Mobile["Mobile app<br/>React Native + Expo"]
    Admin["Admin panel<br/>Filament 5"]
    API["Backend<br/>Laravel 12"]
    Reverb["Realtime<br/>Laravel Reverb"]
    DB[("PostgreSQL<br/>events + read models")]
    Broker["MQTT broker<br/>Mosquitto"]
    Client["Locker client<br/>Node.js on Raspberry Pi"]
    Firmware["Locker firmware<br/>ESP32"]
    Bus["Serialized RS485"]
    Hardware["RS485 lock boards<br/>and compartments"]

    Mobile -->|REST + Sanctum| API
    Admin --> API
    API --> DB
    API -->|commands and configuration| Broker
    Broker -->|responses, events, and state| API
    Broker <--> Client
    Broker <--> Firmware
    API --> Reverb
    Reverb -->|private channel updates| Mobile
    Client --> Bus
    Firmware --> Bus
    Bus --> Hardware
```

The backend has no hardware dependency and does not connect to lock boards. Its
hardware boundary is MQTT. The on-site client, `locker-client` or
`locker-firmware`, owns serial communication, command deduplication, local
runtime configuration, and hardware state reporting.

## Components

- **`locker-backend/`** — Laravel 12 REST API, Sanctum authentication,
  Filament 5 administration, event-sourced domain workflows, MQTT integration,
  Reverb broadcasting, and PostgreSQL persistence.
- **`mobile-app/`** — React Native and Expo client. Its RTK Query API bindings
  are generated from the backend's live OpenAPI document.
- **`locker-client/`** — TypeScript service deployed on a Raspberry Pi. It
  provisions over MQTT and translates validated commands into serialized RS485
  lock-board operations. It also provides a hardware-free fleet simulator.
- **`locker-firmware/`** — C firmware on ESP-IDF that replaces the Raspberry Pi
  for one RS485 lock panel. It speaks the same MQTT contract, so the backend
  cannot tell the two clients apart; a bank is driven by one or the other,
  never both (ADR-0072).
- **Mosquitto** — MQTT broker with HTTP authentication and authorization
  delegated to backend endpoints.
- **`website/`** — Astro site for the public project presence and published
  documentation.
- **`hardware/`** — 3D models and physical build references.

## Repository structure

```text
Open-Locker/
├── locker-backend/   # Laravel 12 API, Filament 5 admin, MQTT, and Reverb
├── locker-client/    # Raspberry Pi MQTT-to-RS485 bridge and fleet simulator
├── locker-firmware/  # ESP32 firmware for one RS485 lock panel
├── mobile-app/       # React Native and Expo client
├── website/          # Astro public website and published documentation
├── hardware/         # 3D models and build references
├── e2e/system-mqtt/  # System test: REST to MQTT to the simulated client and back
├── docs/             # Architecture, contracts, ADRs, and operating guides
├── .agents/          # Rules and skills for coding agents (see AGENTS.md)
└── Justfile          # Repository task runner
```

Deployment and setup belong in [the installation guide](Installation.md).
Operational details for the on-site bridge belong in the
[locker-client documentation](../locker-client/README.md).

## Backend domain and persistence

The current user-facing domain is based on locker banks and compartments, not
loans:

- A **locker bank** represents one provisioned on-site controller.
- A **compartment** has a physical mapping, observed door state, and a
  user-editable content note.
- **Direct compartment access** and **group compartment access** determine who
  may see and open compartments.
- **Groups** collect users and reusable access assignments.
- **Open requests** track authorization, command delivery, acknowledgement, and
  physical door outcomes.

The backend stores events and read models in PostgreSQL 17. Local development
and PHPUnit run against the same engine, with a local PHP or through Laravel
Sail; there is no SQLite test database.

State-changing workflows use `spatie/laravel-event-sourcing`. Aggregates record
domain events; projectors update PostgreSQL read models; reactors perform side
effects such as publishing MQTT commands or broadcasting client updates. Code
that changes domain state should use the aggregate/event path instead of
directly mutating a read model.

## Organizations

One installation can hold several organizations in one database (ADR-0067). There
is one code path: an installation with one organization uses the same ownership and
authorization code, and its data belongs to the organization with the slug
`default`. The flag `MULTI_ORGANIZATION` controls `organizations:create`, the
switcher, the role and removal actions in the panel, and who deletes accounts. While
the flag is off, "Change role" also changes the role in the default organization, and
no serving process starts with more than one organization (`OrganizationModeGuard`).
The
[operations guide](../website/src/content/docs/dokumentation/operations.md#multiple-organizations)
has the setup and the table of roles.

### Ownership

| Data | Owner |
| --- | --- |
| Locker banks | `organization_id`, set at creation. A bank never moves to another organization |
| Compartments | `organization_id`, the same as their locker bank |
| Groups | `organization_id`, set at creation |
| Direct grants, group grants, group memberships | `organization_id`, the same as their compartment or group |
| Open requests | No column: the organization of the compartment |
| Users | No owner. The membership (`organization_user`) connects a user to an organization and holds the role `member`, `manager` or `admin` |
| Terms, privacy policy, audit log, `platform_admin` role | The installation |

Composite foreign keys refuse a relation between records of two organizations.
They do not check that a user is a member. The services refuse a grant for a user
who is not a member, and `CompartmentAccessService` ignores such a grant when it
decides access.

Memberships and their roles are event-sourced. `OrganizationRoles` is the only
reader of roles, and `Gate::before` in `AuthorizationServiceProvider` checks each
permission in one organization. Only a `platform_admin` passes every check.

### How the backend finds the organization

| Entry point | Source of the organization |
| --- | --- |
| Admin panel request | The slug in the URL, `/admin/{slug}/...`. Filament checks that the user may open it, and `SetOrganizationContext` copies it to `OrganizationContext`. Each resource filters its query with `TenantScope` or the membership, so a record of another organization gives a 404 |
| REST API request | The resource. The API has no organization header or parameter: opening a compartment uses the `organization_id` of the compartment, and the compartment list uses the memberships, organization roles and grants of the user. A `platform_admin` gets the compartments of all organizations |
| Queued job or reactor | The locker bank or compartment that the event names. A job has no `OrganizationContext` |
| Artisan command | The command names it: `organizations:create` uses the new organization, and `first-admin:create` uses the default one |
| MQTT message | The locker bank. Its UUID is in the topic, and a registration finds the bank by the provisioning token. Topics and payloads contain no organization, so the on-site clients do not know it |
| Projector | The event, or for an old event the parent record or the default organization. A projector never reads `OrganizationContext`, so a replay gives the same result |

Without a panel organization, `OrganizationContext::current()` and `require()` fall
back to the default organization. The permission check in `Gate::before` does not use
this fallback: it uses the organization of the resource, or refuses. In new code for the API, a job or
MQTT, take the organization from the resource.

## Communication paths

### App to backend

REST handles authentication, accessible-compartment queries, content-note
updates, and open requests. The current mobile app applies Reverb door-state
and content-note updates to its cache, then refetches accessible compartments
after a disconnect or foreground transition. The backend also provides
open-progress events and a polling endpoint, but the current app does not
consume them.

The detailed client flow and channel contract live in
[the app communication guide](app_communication.md). Scramble generates the
OpenAPI document live from the backend at `/docs/api.json`; no exported
`api.json` is committed as the canonical contract. The mobile app generates its
RTK Query client from that document with `pnpm generate:api`, and
`mobile-app/src/store/generatedApi.ts` is never edited by hand. After an API
change, regenerate the client with the backend running; the OpenAPI mobile
drift workflow fails when the committed client no longer matches the backend.

### Backend to locker client

The backend publishes typed commands and configuration over MQTT, through the
publishers in `locker-backend/app/Mqtt/` (ADR-0008). Message IDs and transaction
IDs are separate (ADR-0002). The locker
client publishes command responses, spontaneous device events, heartbeats,
connection state, and retained compartment snapshots. Mosquitto asks the
backend to authenticate clients and evaluate topic ACLs.

The canonical topics, message schemas, and operation directions live in
[the AsyncAPI MQTT contract](asyncapi/mqtt.yaml). Do not duplicate that contract
in general architecture documentation.

### Locker client to hardware

Only the on-site clients talk to locker hardware. `locker-client` serializes
RS485 access to the dedicated lock boards behind the protocol-neutral
`LockerBusPort` (ADR-0089); each board times its own unlock pulse. Serial
operations run one at a time, an unlock goes ahead of polling (ADR-0063), and
an unlock that may have reached the board is never sent again automatically.
Hardware observations return through MQTT rather than through backend-side
polling.

The ESP32 firmware drives the same RS485 lock panel (ADR-0061, ADR-0071). It
records every command in a flash journal before touching the panel (ADR-0070).

Modbus support was removed. `slaveId` and `modbus_connected` remain only as wire
names in the MQTT contract.

## Sources of truth

- [Backend component documentation](../locker-backend/README.md)
- [Locker client component documentation](../locker-client/README.md)
- [ESP32 firmware internals](../website/src/content/docs/dokumentation/esp32-internals.mdx)
- [Installation and deployment](Installation.md)
- [REST and realtime app communication](app_communication.md)
- [MQTT AsyncAPI contract](asyncapi/mqtt.yaml)
- [Architecture decision records](adr/)
