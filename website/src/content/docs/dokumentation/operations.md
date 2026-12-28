---
title: Operations
description: Production deployment of the backend, multiple organizations, the locker client on site, monitoring, and hosting options.
sidebar:
  order: 4
---

## Deploying the cloud backend

The backend runs as a Docker Compose stack on a central server (VPS or cloud
instance). A standalone deployment adds the maintained Traefik edge:

```bash
cd locker-backend
docker compose \
  -f docker-compose.prod.yml \
  -f docker-compose.prod.traefik.yml \
  up -d
```

Set `APP_DOMAIN`, `REVERB_DOMAIN`, `MQTT_DOMAIN`, and `ACME_EMAIL` first. The
public contract is HTTPS on 443 and MQTTS on 8883. Mosquitto port 1883 is
plaintext only inside the Docker network and is not published in production.

For Coolify v4, use the Git-based **Docker Compose** build pack and set
**Docker Compose Location** to
`/locker-backend/docker-compose.prod.coolify.yml`. That file inlines the
production stack because Coolify does not resolve Compose `extends` or
`include`. Coolify's similarly named custom Compose override configures
Coolify's own infrastructure and is not an application overlay. The
managed Traefik proxy **must** publish a TCP `mqtts` entrypoint on 8883.
Coolify does not create that entrypoint from the app Compose file. In
**Servers → your server → Proxy → Configuration**, merge these into the
existing `ports` and `command` lists (do not replace the HTTP/HTTPS settings),
then **restart the proxy**:

```yaml
ports:
  - "8883:8883"

command:
  - "--entrypoints.mqtts.address=:8883"
```

The adapter then routes HostSNI(*) through that entrypoint to
Mosquitto port 1883. Coolify does not interpolate `${VAR}` in Compose labels. A normal HTTPS domain route or a `1883:1883` mapping does
not secure MQTT. If Coolify resets the proxy config, re-apply this step.
Follow the installation guide for DNS, firewall, and the MQTTS smoke test.

The complete standalone and Coolify procedures, including firewall, DNS,
certificate, and smoke-test steps, are maintained in the repository
[installation guide](https://github.com/Open-Locker/Open-Locker/blob/main/docs/Installation.md).

### Pin the image version

For beta and production deployments, pin the image to an immutable release tag
in `locker-backend/.env`; do not deploy `latest`:

```bash
BACKEND_IMAGE_TAG=backend-v1.0.0-beta.1
```

```bash
docker compose \
  -f docker-compose.prod.yml \
  -f docker-compose.prod.traefik.yml \
  pull
docker compose \
  -f docker-compose.prod.yml \
  -f docker-compose.prod.traefik.yml \
  up -d --force-recreate
```

The running version is exposed via `GET /api/identify` as `version`.

### MQTT authentication

The Mosquitto broker authenticates clients against the Laravel API
(`mosquitto-go-auth`). The configuration is generated from the template:

```bash
just setup-mqtt
```

Without `just`: copy `mosquitto.conf` from the example and add
`mosq_secret=<MOSQ_HTTP_PASS>` to the webhook URIs, then restart the
Mosquitto container.

Locker clients use `mqtts://<mqtt-domain>:8883` and validate the public
certificate and hostname. Before accepting a deployment, test an authenticated
MQTT round trip through 8883 and confirm that port 1883 is unreachable from
outside the Docker host.

Set the same valid Laravel `APP_KEY` on every backend instance. The backend
derives a domain-separated provisioning-token HMAC subkey from it; no additional
provisioning HMAC secret is required. Rotating `APP_KEY` invalidates outstanding,
unconsumed provisioning tokens, so issue new tokens for those open
provisionings. Already provisioned devices continue to use their MQTT
credentials.

### Create an admin user

Set `ADMIN_EMAIL` before the first deployment, or run:

```bash
docker compose exec app php artisan first-admin:create admin@example.com
```

Mail delivery must work so the administrator can set a password. The admin
panel is available at `https://<your-domain>/admin`.

## Multiple organizations

One installation can serve several organizations, for example a library and a
sports club. Each organization has its own locker banks, compartments, groups,
access and members. Its managers and admins do not see the other organizations.

Each installation starts with one organization, called "Default organization".
It owns all existing data.

### Decide if you need multi-organization mode

- **Leave the mode off** if one operator manages everything, also with several
  sites. Use locker banks and groups to keep sites apart.
- **Turn the mode on** if independent groups manage their own lockers and must
  not see each other's users.

All organizations share these things:

- The terms and the privacy policy. Only a platform administrator edits them,
  and a new version applies to everybody.
- The central audit log. It shows the events of all organizations, and only a
  platform administrator sees it.
- User accounts. A person has one account and one password, and can be a member
  of several organizations.
- The address of the app and the admin panel, the mail settings and the MQTT
  broker.

### Create an organization

:::caution[You cannot undo the second organization]
You can turn the mode off only while one organization exists. No command or
screen deletes or renames an organization. A locker bank cannot move to another
organization. The only way back is to
[restore a backup](#restore-the-backup), and you lose all changes that are newer
than the backup.
:::

Run the commands in `locker-backend/` on the server. They are for the standalone
deployment. In Coolify, first make a database backup that you know how to restore;
this guide has no tested Coolify procedure for that. Then set the variable in the
resource, redeploy, and run the `php artisan` command in a terminal of the `app`
container.

Your backend release must have the command. Check it; the list must contain
`organizations:create`:

```bash
docker compose -f docker-compose.prod.yml exec app php artisan list organizations
```

1. Make a database backup and check that it is readable. The file contains
   personal data, so keep it private and copy it to another computer.

   ```bash
   docker compose -f docker-compose.prod.yml exec -T db \
     sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' \
     > before-multi-organization.dump
   docker compose -f docker-compose.prod.yml exec -T db \
     pg_restore --list < before-multi-organization.dump
   ```

   The second command prints a list of tables.

2. Set the mode in `locker-backend/.env`:

   ```bash
   MULTI_ORGANIZATION=true
   ```

3. Recreate the containers. A restart keeps the old value.

   ```bash
   docker compose \
     -f docker-compose.prod.yml \
     -f docker-compose.prod.traefik.yml \
     up -d --force-recreate
   ```

4. In the admin panel, open **Users** and create the person who becomes the admin
   of the new organization. Skip this step if the person has an account. A new
   person gets an email to set a password.

5. Create the organization. Replace the name, the slug and the email. The slug is
   the part of the URL that names the organization.

   ```bash
   docker compose -f docker-compose.prod.yml exec app \
     php artisan organizations:create "Sports club" \
     --slug=sports-club --admin=sina@example.com
   ```

   You should see:
   `Created organization "Sports club" (sports-club) with admin sina@example.com.`

6. The new user from step 4 is also a member of the organization where you created
   the account. If the person does not belong there, open the user in that
   organization and select **Remove from organization**.

To check the result, let the new admin sign in at
`https://<your-domain>/admin/sports-club`. The menu shows **Compartments**,
**Users**, **Groups** and **Locker banks**, and the lists contain nothing from
other organizations.

A platform administrator changes the organization in the menu at the top of the
sidebar. New users, groups and locker banks belong to the organization that is
open.

If the command or the start fails:

| Message | Cause and fix |
| --- | --- |
| `Multi-organization mode is off.` | The container has the old value. Do steps 2 and 3 again |
| `Give --admin with the email of an existing user.` | The account does not exist. Do step 4 first |
| `The slug "…" is already used.` | Another organization has this slug. Choose another one |
| `The slug "…" is the name of an admin panel page.` | The slug is reserved, for example `login`. Choose another one |
| `Open-Locker does not start: the database has 2 organizations, but multi-organization mode is off.` | Set `MULTI_ORGANIZATION=true` and do step 3 again |

### Admin panel URLs

The URL of each admin panel page contains the slug of the organization, also with
one organization: `/admin/default/users`. The sign-in page stays at
`/admin/login`. After sign-in, `/admin` opens the default organization, or your
first organization if you do not manage the default one.

Old bookmarks without a slug, such as `/admin/users`, open the page in the default
organization. A person who does not manage it gets a 404 page and needs the new URL.
Do not use the name of a page, such as `users`, as a slug: then the old bookmark
opens that organization instead.

### Who may do what

A person has one role in each organization: member, manager or organization admin.
"Platform administrator" is a role for the whole installation.

| | Member | Manager | Organization admin | Platform administrator |
| --- | --- | --- | --- | --- |
| Works in the admin panel | no | organizations with this role | organizations with this role | all organizations |
| Sees compartments in the app | with own access | with own access | all of the organization | all |
| Opens each compartment in the admin panel and sees its history | no | yes | yes | yes |
| Manages users, groups and access | no | yes ¹ | yes ¹ | yes |
| Adds and sets up locker banks | no | no | yes | yes |
| Gets help requests and locker alerts by email | no | yes | yes | only as a member of the organization |
| Removes people from the organization, mode on | no | members only | all except organization admins | everybody |
| Deletes accounts, mode on | no | no | no | yes ² |
| Deletes accounts, mode off | no | yes, but no admins | yes, but no admins | yes ² |
| Gives and takes roles | no | no | no | yes ² |
| Terms, privacy policy, central audit log | no | no | no | yes |

¹ With these limits:

- Managers and organization admins change the name or email of a person, or send a
  password reset, only if they are manager or admin in every organization of that
  person. They never do this for an organization admin or a platform administrator.
- The name and email of another manager need an organization admin of each
  organization where that person is a manager.
- Neither role can give access or a group membership to an admin. An organization admin
  can take both away from another admin; a manager cannot.
- Organization admins do not act on their own account in the user list, also not to
  give or take access. They change their own name and email in their profile.

² The last platform administrator stays: nobody can delete this account or take the
role away.

To change a role, open the person in the user list and select **Actions**:

- **Mode on:** **Make manager**, **Make organization admin**, **Remove manager role**
  and **Remove organization admin role** apply to the organization that is open. The
  person must be a member of it. To make an organization admin a manager, remove the
  admin role first. **Change role** gives or takes the platform administrator role.
- **Mode off:** **Change role** offers **User**, **Manager** and **Platform
  administrator**. It does not offer the organization admin role, and there is no
  **Remove from organization**.

A platform administrator is not a member of a new organization, so this person gets
no help requests and alerts from it. To get them, open the new organization and
create a user with your own email. Your account stays the same and joins the
organization.

### Update from a version with installation-wide managers

In older versions, a manager worked in the whole installation. The update makes
each of these managers a manager of the default organization only. Managers also no
longer see the terms, the privacy policy and the central audit log. Make a backup
before you update.

With one organization, there is nothing more to do. With several organizations, sign
in as a platform administrator after the update and do these checks:

1. Open the user list of the default organization. If a manager does not work for
   it, select **Remove manager role**.
2. Open each other organization. Give its managers the role with **Make manager**. If
   a person is not in the list, first create a user with the same email there.
3. In each organization, look at the **Roles** column in the **Members** tab. At
   least one person needs the badge **Manager**, **Organization admin** or
   **Platform administrator**. Without such a person, nobody gets the help requests
   and locker alerts of this organization.

### Restore the backup

This replaces the whole database. You lose all changes that are newer than the
backup, in all organizations.

1. Stop the services that use the database:

   ```bash
   docker compose -f docker-compose.prod.yml stop \
     app queue-worker event-worker mqtt-listener scheduler reverb
   ```

2. Replace the database with the backup. The last command deletes waiting jobs, so
   that an old open command does not run after the restore:

   ```bash
   docker compose -f docker-compose.prod.yml exec -T db \
     sh -c 'dropdb -U "$POSTGRES_USER" --force "$POSTGRES_DB" && createdb -U "$POSTGRES_USER" "$POSTGRES_DB"'
   docker compose -f docker-compose.prod.yml exec -T db \
     sh -c 'pg_restore -U "$POSTGRES_USER" --exit-on-error -d "$POSTGRES_DB"' \
     < before-multi-organization.dump
   docker compose -f docker-compose.prod.yml exec redis redis-cli FLUSHALL
   ```

3. If the backup has only one organization and you do not want the mode, set
   `MULTI_ORGANIZATION=false`.

4. Recreate the containers as in step 3 of
   [Create an organization](#create-an-organization). Then sign in and check the
   user list.

## Monitoring

- **Health endpoint**: `GET /up` (Laravel)
- **MQTT listener**: reports liveness via a heartbeat in the cache;
  `php artisan mqtt:health` is the Docker healthcheck of the `mqtt-listener`
  container. An `autoheal` sidecar automatically restarts unhealthy
  containers. Note: `autoheal` uses the Docker restart API — restarts show up
  in the `autoheal` logs, not in `RestartCount`.
- **Offline detection**: the scheduler runs
  `php artisan locker:detect-offline` every minute

## Locker client on site

The locker client runs as a Docker container on a Raspberry Pi and drives an
RS485 lock panel. Parts, wiring, installation, commissioning, updates and
troubleshooting are in the [Raspberry Pi controller](/dokumentation/raspberry-pi/)
section.

## Hosting options

- **Self-hosting**: run everything yourself — full control, no software costs
- **Hosted backend**: if you don't want to host it yourself, the central
  backend can be hosted for you — see the [offer on the website](/#hosting)
