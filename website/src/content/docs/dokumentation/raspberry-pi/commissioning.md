---
title: Commission
description: Enroll the Raspberry Pi client with the backend and send it the compartment mapping.
sidebar:
  order: 5
---

Commissioning gives the client the broker address and a one-time token. The client then enrolls,
stores its own MQTT login, and the bank shows as online in the admin panel. Then you send the
compartment mapping to the client from the admin panel.

## Before you start

- The client files from [Install the client](/dokumentation/raspberry-pi/install/).
- An admin account on the backend, with the `lockerbank.configure` permission.
- From your backend's administrator:
  - The broker URL, for example `mqtts://mqtt.example.com:8883`. The certificate must come from a
    public CA. The client runs in its own container, so a CA installed on the Pi does not count, and a
    private CA is not supported. Certificate checks cannot be turned off.
  - The bootstrap user and password: the backend's `MQTT_PROVISIONING_USERNAME` and
    `MQTT_PROVISIONING_PASSWORD`.

## Prepare the admin panel

There are no screenshots of these steps yet. The labels below come from the panel's source.

1. Under **Locker banks**, create a locker bank. A new bank uses the RS485 lock panel. Set
   **Lock feedback polarity** to the type of your locks. If you do not
   know it, choose **Active signal means door closing**, and change it if the
   [door state is inverted](/dokumentation/raspberry-pi/verify/#door-events-reach-the-app).
2. Add the compartments. For each, set **Number**, **Slave ID** (the panel's DIP address) and
   **Address** (the channel minus 1, so channel 1 is `0`).
3. Choose **Issue provisioning token**, then **Issue token** to confirm.
4. Copy the token from the dialog. It is valid for **24 hours**, works **once**, and is not
   shown again. If you lose it, choose **Restart provisioning** to get a new one.

## Start the client

1. In `locker-client/.env` on the Pi, set these values:

   ```bash
   PROVISIONING_TOKEN=<the token from the dialog>
   MQTT_BROKER_URL=mqtts://mqtt.example.com:8883
   MQTT_DEFAULT_USERNAME=<MQTT_PROVISIONING_USERNAME of the backend>
   MQTT_DEFAULT_PASSWORD=<MQTT_PROVISIONING_PASSWORD of the backend>
   ```

2. Start the client and watch its log:

   ```bash
   docker compose up -d
   docker compose logs -f locker-client
   ```

3. After it connects to the broker, the client waits up to 30 seconds for the backend to answer. If enrollment fails, the log shows `Fatal startup error`
   and the container restarts. See [Troubleshooting](/dokumentation/raspberry-pi/troubleshooting/#enrollment).
4. When the bank shows online in the admin panel, choose **Send config to client** on the bank. The
   client gets the compartment mapping only from this action.

The client reads the token only until it has its own login in `data/`. After that, the token in
`.env` is not used.

## Check that it worked

On the locker bank in the admin panel:

- **Provisioning token status** shows **Consumed**, and **Provisioned at** has a time.
- **Status** in the list shows online.
- **Config status** shows **Clean (confirmed by client)**: the client confirmed the mapping. If it
  shows **Dirty (not confirmed by client yet)**, choose **Send config to client** again.

Then [verify the bank end to end](/dokumentation/raspberry-pi/verify/).

## Commissioning record

Keep one record per bank. Never write the token here.

| Field | Value |
| --- | --- |
| Locker bank | |
| Pi host name | |
| Adapter path in `/dev/serial/by-id/` | |
| Panel DIP address | |
| Image tag | |
| Date | |
| Operator | |

## Next

[Verify end to end](/dokumentation/raspberry-pi/verify/).
