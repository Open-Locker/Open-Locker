---
title: Maintain and update
description: Update, back up, re-enroll and move the Raspberry Pi locker client.
sidebar:
  order: 7
---

Run every command on this page in the `locker-client` folder on the Pi.

## Update the client

With `latest`, Watchtower updates the client by itself. With a release tag such as `client-v1.0.0-beta.2`:

1. Set the new tag as `LOCKER_CLIENT_IMAGE_TAG` in `.env`.
2. Pull and restart:

   ```bash
   docker compose pull
   docker compose up -d
   ```

3. Check that the bank shows online again in the admin panel.

A stop waits up to 60 seconds, so that an open in progress can finish. Do not force it.

## Back up the client

Copy `config/`, `data/` and `.env` to a safe place after commissioning and after each change to
the bank. `data/` holds the client's MQTT login, its compartment mapping and the record of
handled commands. Keep the backup as private as the Pi, because the login opens this bank.

Never delete files in `data/` as a routine fix. The client refuses to start on a damaged file,
on purpose: restore only that file from the backup.

A backup is older than the live folder. Restoring `.mqtt-dedup-state.json` from it removes the
record of every command handled since, so a command the broker delivers again can run again. Restore
that file only when it is the damaged one, and then watch the bank until it is back to normal.

## Move the client to a new Pi or card

1. Stop the old client with `docker compose down`.
2. [Install the client](/dokumentation/raspberry-pi/install/) on the new Pi, but do not start it.
3. Copy `config/`, `data/` and `.env` from the stopped old Pi, not from an older backup, into the new `locker-client` folder. Keep
   `data/` at mode `700`.
4. Start it with `docker compose up -d`. It uses the stored login, so it needs no new token.

## Enroll the client again

Do this when the login is lost or after **Restart provisioning** was chosen for the bank. The
old login stops working at that moment.

1. On the bank in the admin panel, choose **Restart provisioning** and copy the new token.
2. Stop the client with `docker compose down`.
3. Move the old login out of the way. Keep it until the new enrollment works:

   ```bash
   mv data/.mqtt-credentials.json data/.mqtt-credentials.json.old
   ```

4. Set the new token as `PROVISIONING_TOKEN` in `.env`.
5. Start the client with `docker compose up -d`, and [check that it worked](/dokumentation/raspberry-pi/commissioning/#check-that-it-worked).

## Change the panel or the compartments

Edit the compartments of the bank in the admin panel and choose **Send config to client**. The
mapping lives in the backend, so you change nothing on the Pi. If you change the adapter, update
the `devices` line in `docker-compose.yml` and run `docker compose up -d`.

## Hand the bank to an ESP32

1. Stop the client with `docker compose down`, then disconnect the RS485 pair from the panel.
2. [Commission the ESP32](/dokumentation/esp32/commissioning/) with a new token. Choosing
   **Restart provisioning** stops the Pi's login.

Never leave both controllers connected to one panel.
